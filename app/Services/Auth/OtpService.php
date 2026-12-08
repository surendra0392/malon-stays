<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Contracts\OtpDeliveryProvider;
use App\Exceptions\OtpDeliveryUnavailable;
use App\Models\OtpChallenge;
use App\Models\Owner;
use App\Models\User;
use App\Services\Auth\Providers\FakeOtpDeliveryProvider;
use App\Services\Auth\Providers\Msg91OtpDeliveryProvider;
use App\Services\Auth\Providers\TwilioVerifyOtpDeliveryProvider;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\CustomerPhone;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class OtpService
{
    private const FLAGS = [
        'customer_registration' => 'customer_registration_enabled',
        'customer_login' => 'customer_login_enabled',
        'customer_phone_verify' => 'customer_verification_enabled',
        'customer_phone_change' => 'customer_verification_enabled',
        'partner_registration' => 'partner_registration_enabled',
        'partner_phone_verify' => 'partner_verification_enabled',
        'partner_phone_change' => 'partner_verification_enabled',
    ];

    public function __construct(private readonly ?OtpDeliveryProvider $testProvider = null) {}

    public static function enabled(string $purpose): bool
    {
        return isset(self::FLAGS[$purpose]) && config('malon.otp.enabled') && config('malon.otp.'.self::FLAGS[$purpose]);
    }

    public function requestChallenge(
        string $purpose,
        string $role,
        string $phone,
        ?int $userId = null,
        ?int $ownerId = null,
        ?string $ipAddress = null,
        ?string $deviceId = null,
        #[\SensitiveParameter] ?string $currentPassword = null,
    ): OtpChallenge {
        if (! self::enabled($purpose)) {
            throw new RuntimeException('OTP verification is disabled.');
        }

        $normalized = CustomerPhone::indianMobileNumber($phone);
        if ($normalized === null) {
            throw new InvalidArgumentException('Invalid mobile number.');
        }

        if (! str_starts_with($purpose, $role.'_') || ($userId !== null && $role !== 'customer') || ($ownerId !== null && $role !== 'partner')
            || (str_contains($purpose, '_phone_') && $userId === null && $ownerId === null)
            || (str_ends_with($purpose, '_registration') && ($userId !== null || $ownerId !== null))) {
            throw new InvalidArgumentException('Invalid OTP account or purpose.');
        }

        $profileSnapshot = null;
        if ($purpose === 'customer_login') {
            $user = $this->customerForOtp($normalized);
            $userId = $user && ! $user->hasEnabledTwoFactorAuthentication() ? $user->id : null;
            if ($userId !== null) {
                $profileSnapshot = ['password' => hash('sha256', $user->getAuthPassword())];
            }
        } elseif (str_contains($purpose, '_phone_')) {
            $profileSnapshot = $this->profileSnapshot($purpose, $normalized, $userId, $ownerId, $currentPassword);
        }
        [$provider, $transport] = $this->provider();
        $service = $transport instanceof TwilioVerifyOtpDeliveryProvider ? $transport->serviceSid() : null;
        $secret = $service === null ? $this->secret() : null;
        $reference = (string) Str::uuid();
        $code = $service === null ? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT) : '';
        $ttl = max(1, min(5, (int) config('malon.otp.ttl_minutes', 5)));

        $ineligible = match ($purpose) {
            'customer_login' => $userId === null,
            'customer_registration', 'partner_registration' => self::phoneIsRegistered($role, $normalized),
            default => false,
        };

        $challenge = Cache::lock('malon:otp:reserve', 30)->get(function () use ($purpose, $role, $normalized, $ipAddress, $deviceId, $userId, $ownerId, $provider, $service, $secret, $reference, $code, $ttl, $profileSnapshot, $ineligible): OtpChallenge {
            return DB::transaction(function () use ($purpose, $role, $normalized, $ipAddress, $deviceId, $userId, $ownerId, $provider, $service, $secret, $reference, $code, $ttl, $profileSnapshot, $ineligible): OtpChallenge {
                if (! $ineligible && ($userId !== null || $ownerId !== null)) {
                    $active = $this->activeAccount($userId, $ownerId, lock: true);
                    if ($purpose === 'customer_login') {
                        if (! $active instanceof User || $active->phone_verified_at === null || $active->hasEnabledTwoFactorAuthentication()
                            || CustomerPhone::indianMobileNumber((string) $active->phone) !== $normalized) {
                            $ineligible = true;
                            $userId = null;
                            $profileSnapshot = null;
                        }
                    } elseif ($active === null) {
                        throw ValidationException::withMessages(['phone' => 'Account is no longer active.']);
                    }
                }

                $this->checkSendLimits($normalized, $ipAddress, $deviceId, $userId, $ownerId);
                $forPhone = OtpChallenge::query()->where('phone', $normalized);
                if ((clone $forPhone)->where('provider_reserved_until', '>', now())->exists()) {
                    throw new RuntimeException('Please wait before requesting a new code.');
                }

                (clone $forPhone)->where('purpose', $purpose)->whereIn('status', ['sending', 'pending'])->update(['status' => 'superseded', 'code_hash' => '']);

                return OtpChallenge::query()->create([
                    'reference' => $reference,
                    'purpose' => $purpose,
                    'role' => $role,
                    'phone' => $normalized,
                    'code_hash' => $secret === null || $ineligible ? '' : $this->digest($reference, $purpose, $role, $normalized, $code, $secret),
                    'status' => $ineligible ? 'ineligible' : 'sending',
                    'max_attempts' => max(1, min(5, (int) config('malon.otp.max_attempts', 5))),
                    'ip_address' => $ipAddress,
                    'device_id' => $deviceId,
                    'user_id' => $userId,
                    'owner_id' => $ownerId,
                    'metadata' => $profileSnapshot,
                    'provider' => $provider,
                    'provider_service' => $service,
                    'provider_reserved_until' => $service === null || $ineligible ? null
                        : now()->addSeconds($this->twilioReservationSeconds()),
                    'expires_at' => now()->addMinutes($ttl),
                ]);
            });
        });

        if (! $challenge instanceof OtpChallenge) {
            throw new RuntimeException('Please wait before requesting a new code.');
        }

        if ($challenge->status === 'ineligible') {
            return $challenge;
        }

        $providerReference = null;
        try {
            if ($transport instanceof TwilioVerifyOtpDeliveryProvider) {
                $providerReference = $transport->initiate($normalized, $service);
            } else {
                $delivery = $transport->send($normalized, $code, $ttl);
                $providerReference = $delivery['success'] ? $delivery['reference'] : null;
            }
        } catch (RuntimeException) {
            // Preserve the reservation if delivery may have reached the provider.
        } finally {
            $accepted = is_string($providerReference) && $providerReference !== '';
            $updated = OtpChallenge::query()->whereKey($challenge->id)->where('status', 'sending')
                ->where('expires_at', '>', now())
                ->update([
                    'status' => $accepted ? 'pending' : 'delivery_failed',
                    'code_hash' => $accepted ? $challenge->code_hash : '',
                    'provider_reference' => $accepted ? $providerReference : null,
                    'provider_accepted_at' => $accepted ? now() : null,
                ]);
        }

        if (! $accepted || $updated !== 1) {
            throw new OtpDeliveryUnavailable;
        }

        return $challenge->refresh();
    }

    public function verifyChallenge(string $challengeId, string $code, string $purpose, string $phone, ?int $userId = null, ?int $ownerId = null): bool
    {
        if (! self::enabled($purpose) || preg_match('/^[0-9]{6}$/D', $code) !== 1) {
            return false;
        }

        $normalized = CustomerPhone::loginNumber($phone);
        if ($normalized === null) {
            return false;
        }

        if ($purpose === 'customer_login') {
            $userId = $this->customerForOtp($normalized)?->id;
            if ($userId === null) {
                return false;
            }
        }

        $lockKey = hash_hmac('sha256', $normalized, (string) config('app.key'));

        return Cache::lock('malon:otp:check:'.$lockKey, 20)->get(function () use ($challengeId, $code, $purpose, $normalized, $userId, $ownerId): bool {
            $challenge = DB::transaction(function () use ($challengeId, $purpose, $normalized, $userId, $ownerId): ?OtpChallenge {
                $challenge = OtpChallenge::query()->where('reference', $challengeId)->lockForUpdate()->first();
                if (! $challenge instanceof OtpChallenge || $challenge->purpose !== $purpose || $challenge->phone !== $normalized
                    || $challenge->user_id !== $userId || $challenge->owner_id !== $ownerId
                    || $challenge->role !== (str_starts_with($purpose, 'partner_') ? 'partner' : 'customer')
                    || $challenge->status !== 'pending' || $challenge->provider_accepted_at === null || $challenge->isExpired()) {
                    return null;
                }

                if ($challenge->attempts >= $challenge->max_attempts || OtpChallenge::query()->where('phone', $normalized)
                    ->where('created_at', '>=', now()->subHour())->sum('attempts') >= 10) {
                    return null;
                }

                $challenge->increment('attempts');

                return $challenge;
            });

            if ($challenge === null || ! $this->matches($challenge, $code)) {
                return false;
            }

            return DB::transaction(function () use ($challenge): bool {
                if (! self::enabled($challenge->purpose)) {
                    return false;
                }

                $account = $this->accountForChallenge($challenge);
                if (! str_ends_with($challenge->purpose, '_registration') && $account === null) {
                    return false;
                }

                $consumed = OtpChallenge::query()->whereKey($challenge->id)->where('status', 'pending')
                    ->where('expires_at', '>', now())->update([
                        'status' => 'consumed',
                        'code_hash' => '',
                        'consumed_at' => now(),
                        'submitted_at' => now(),
                        'metadata' => null,
                    ]) === 1;

                if ($consumed && $account !== null && str_contains($challenge->purpose, '_phone_')) {
                    $changingPhone = str_ends_with($challenge->purpose, '_change');
                    if (self::phoneIsRegistered($challenge->role, $challenge->phone, $account->id)) {
                        throw ValidationException::withMessages(['phone' => 'This mobile number is already in use.']);
                    }

                    $account->forceFill([
                        'phone' => $challenge->phone,
                        'phone_verified_at' => now(),
                    ])->save();

                    if ($changingPhone) {
                        self::invalidateAccountChallenges($account);
                        app(NotificationDispatcher::class)->dispatch(
                            eventType: 'auth.security_alert',
                            recipients: $account,
                            variables: [
                                'customer_name' => $account->name,
                                'reason' => 'The mobile number on your MalonStays account was changed',
                                'created_at' => now()->setTimezone('Asia/Kolkata')->format('d M Y, H:i').' IST',
                                'action_url' => route($account instanceof User ? 'profile.edit' : 'owner.profile.edit'),
                            ],
                            related: $account,
                            idempotencySeed: 'otp_phone_change_'.$challenge->id,
                        );
                    }
                }

                return $consumed;
            });
        }) === true;
    }

    public function resendIn(OtpChallenge $challenge): int
    {
        $seconds = $challenge->provider === 'twilio_verify'
            ? $this->twilioReservationSeconds()
            : max(60, (int) config('malon.otp.resend_cooldown_seconds', 60));

        return max(0, (int) ceil(now()->diffInSeconds($challenge->created_at->copy()->addSeconds($seconds), false)));
    }

    private function twilioReservationSeconds(): int
    {
        return max(600, min(86400, (int) config('malon.twilio.verification_ttl_seconds', 600))) + 15;
    }

    /** @return array{phone: string, password: string} */
    private function profileSnapshot(string $purpose, string $phone, ?int $userId, ?int $ownerId, #[\SensitiveParameter] ?string $currentPassword): array
    {
        $account = $this->activeAccount($userId, $ownerId);
        $changingPhone = str_ends_with($purpose, '_change');
        if ($account === null || ($changingPhone && ($currentPassword === null || ! Hash::check($currentPassword, $account->getAuthPassword())))) {
            throw ValidationException::withMessages(['current_password' => 'Confirm your current password.']);
        }

        $currentPhone = CustomerPhone::loginNumber((string) $account->phone) ?? '';
        if ($changingPhone ? $currentPhone === $phone : $currentPhone !== $phone) {
            throw ValidationException::withMessages(['phone' => 'Choose a valid mobile number for this account.']);
        }

        if (self::phoneIsRegistered($account instanceof User ? 'customer' : 'partner', $phone, $account->id)) {
            throw ValidationException::withMessages(['phone' => 'This mobile number is already linked to another account.']);
        }

        return ['phone' => (string) $account->phone, 'password' => hash('sha256', $account->getAuthPassword())];
    }

    private function accountForChallenge(OtpChallenge $challenge): User|Owner|null
    {
        $account = $this->activeAccount($challenge->user_id, $challenge->owner_id, lock: true);
        if ($account === null || ! hash_equals($challenge->metadata['password'] ?? '', hash('sha256', $account->getAuthPassword()))) {
            return null;
        }

        if ($challenge->purpose === 'customer_login') {
            return $account instanceof User && CustomerPhone::indianMobileNumber((string) $account->phone) === $challenge->phone && $account->phone_verified_at !== null
                && ! $account->hasEnabledTwoFactorAuthentication() ? $account : null;
        }

        if (($challenge->metadata['phone'] ?? null) !== (string) $account->phone) {
            return null;
        }

        return $account;
    }

    private function activeAccount(?int $userId, ?int $ownerId, bool $lock = false): User|Owner|null
    {
        if ($userId !== null) {
            return User::query()->whereKey($userId)->whereNull('account_closed_at')->when($lock, fn ($query) => $query->lockForUpdate())->first();
        }

        if ($ownerId !== null) {
            $owner = Owner::query()->whereKey($ownerId)->whereNull('account_closed_at')->when($lock, fn ($query) => $query->lockForUpdate())->first();

            return $owner?->canSignIn() ? $owner : null;
        }

        return null;
    }

    public static function phoneIsRegistered(string $role, string $phone, ?int $exceptId = null): bool
    {
        $accounts = $role === 'partner' ? Owner::query() : User::query();

        return $accounts->whereNull('account_closed_at')
            ->where('phone', 'like', self::phonePattern($phone))
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->select(['id', 'phone'])->lazyById()
            ->contains(fn (User|Owner $account): bool => CustomerPhone::indianMobileNumber((string) $account->phone) === $phone);
    }

    private function customerForOtp(string $phone): ?User
    {
        $users = User::query()->whereNull('account_closed_at')->where('phone', 'like', self::phonePattern($phone))
            ->lazyById()->filter(fn (User $user): bool => CustomerPhone::indianMobileNumber((string) $user->phone) === $phone)
            ->take(2)->collect();
        $customer = $users->count() === 1 ? $users->first() : null;

        return $customer?->phone_verified_at !== null ? $customer : null;
    }

    private static function phonePattern(string $phone): string
    {
        return '%'.implode('%', str_split($phone)).'%';
    }

    public static function invalidateAccountChallenges(User|Owner $account): void
    {
        OtpChallenge::query()->where($account instanceof User ? 'user_id' : 'owner_id', $account->getKey())
            ->whereIn('status', ['sending', 'pending'])
            ->update(['status' => 'superseded', 'code_hash' => '', 'metadata' => null]);
    }

    private function matches(OtpChallenge $challenge, string $code): bool
    {
        try {
            [$provider, $transport] = $this->provider();
            if ($challenge->provider !== $provider) {
                return false;
            }

            if ($transport instanceof TwilioVerifyOtpDeliveryProvider) {
                return $challenge->provider_service === $transport->serviceSid()
                    && $transport->check($challenge->phone, $challenge->provider_service, $challenge->provider_reference, $code);
            }

            return hash_equals($challenge->code_hash, $this->digest(
                $challenge->reference, $challenge->purpose, $challenge->role, $challenge->phone, $code, $this->secret(),
            ));
        } catch (RuntimeException) {
            return false;
        }
    }

    private function checkSendLimits(string $phone, ?string $ip, ?string $device, ?int $userId, ?int $ownerId): void
    {
        $daily = OtpChallenge::query()->where('created_at', '>=', now()->subDay());
        $byPhone = (clone $daily)->where('phone', $phone);
        $hourly = (clone $byPhone)->where('created_at', '>=', now()->subHour());
        $cooldown = max(60, (int) config('malon.otp.resend_cooldown_seconds', 60));

        if ((clone $hourly)->where('created_at', '>', now()->subSeconds($cooldown))->exists()
            || $hourly->count() >= max(1, min(5, (int) config('malon.otp.max_sends_per_hour', 5)))
            || $byPhone->count() >= max(1, min(10, (int) config('malon.otp.max_sends_per_day', 10)))
            || $daily->count() >= max(1, (int) config('malon.otp.max_daily_global_sends', 1000))) {
            throw new RuntimeException('Please wait before requesting a new code.');
        }

        foreach (['ip_address' => $ip, 'device_id' => $device, 'user_id' => $userId, 'owner_id' => $ownerId] as $column => $value) {
            if ($value !== null && (clone $daily)->where($column, $value)->count() >= 20) {
                throw new RuntimeException('Please wait before requesting a new code.');
            }
        }
    }

    /** @return array{string, OtpDeliveryProvider|TwilioVerifyOtpDeliveryProvider} */
    private function provider(): array
    {
        $cacheDriver = config('cache.stores.'.config('cache.default').'.driver');
        if (! app()->environment('testing') && ! in_array($cacheDriver, ['database', 'redis', 'memcached', 'dynamodb'], true)) {
            throw new OtpDeliveryUnavailable;
        }

        return match (config('malon.otp.provider')) {
            'twilio_verify' => ['twilio_verify', new TwilioVerifyOtpDeliveryProvider],
            'msg91' => ['msg91', new Msg91OtpDeliveryProvider],
            'fake' => app()->environment('testing') && config('malon.otp.test_mode')
                ? ['fake', $this->testProvider ?? new FakeOtpDeliveryProvider]
                : throw new OtpDeliveryUnavailable,
            default => throw new OtpDeliveryUnavailable,
        };
    }

    private function secret(): string
    {
        $secret = (string) config('malon.otp.secret');
        if (strlen($secret) < 32) {
            throw new OtpDeliveryUnavailable;
        }

        return $secret;
    }

    private function digest(string $reference, string $purpose, string $role, string $phone, string $code, string $secret): string
    {
        return hash_hmac('sha256', implode('|', [$reference, $purpose, $role, $phone, $code]), $secret);
    }

    public function issueRegistrationGrant(string $reference, string $role): ?string
    {
        $grant = bin2hex(random_bytes(32));
        $issued = OtpChallenge::query()->where('reference', $reference)
            ->where('purpose', $role.'_registration')->where('role', $role)
            ->where('status', 'consumed')->where('consumed_at', '>=', now()->subMinute())
            ->whereNull('registration_grant_expires_at')
            ->update(['registration_grant_hash' => hash('sha256', $grant), 'registration_grant_expires_at' => now()->addMinutes(10)]);

        return $issued === 1 ? $grant : null;
    }

    public function completeRegistration(string $grant, string $role, Closure $register): mixed
    {
        return DB::transaction(function () use ($grant, $role, $register): mixed {
            $challenge = OtpChallenge::query()->where('registration_grant_hash', hash('sha256', $grant))
                ->where('role', $role)->where('purpose', $role.'_registration')->where('status', 'consumed')
                ->where('registration_grant_expires_at', '>', now())->lockForUpdate()->first();

            if ($challenge === null || ! self::enabled($role.'_registration')) {
                return null;
            }

            $result = $register($challenge->phone);
            $challenge->forceFill(['registration_grant_hash' => null])->save();

            return $result;
        });
    }
}
