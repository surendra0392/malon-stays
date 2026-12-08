<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Services\Auth\Providers\FakeOtpDeliveryProvider;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MySqlOtpConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! str_ends_with(DB::getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires an isolated MySQL database ending in _test.');
        }

        config([
            'cache.default' => 'database',
            'malon.otp.enabled' => true,
            'malon.otp.customer_registration_enabled' => true,
            'malon.otp.provider' => 'fake',
            'malon.otp.test_mode' => true,
            'malon.otp.secret' => str_repeat('test-process-separation', 2),
        ]);
    }

    public function test_concurrent_normalized_requests_reserve_only_one_challenge(): void
    {
        $phone = $this->phone();

        try {
            $results = $this->race(['action' => 'send', 'phone' => $phone], ['action' => 'send', 'phone' => '+91 '.$phone]);
            $this->assertEqualsCanonicalizing([true, false], $results);
            $this->assertSame(1, OtpChallenge::query()->where('phone', $phone)->count());
        } finally {
            OtpChallenge::query()->where('phone', $phone)->delete();
        }
    }

    public function test_concurrent_correct_codes_consume_one_challenge_only_once(): void
    {
        [$service, $provider] = $this->service();
        $phone = $this->phone();
        $challenge = $service->requestChallenge('customer_registration', 'customer', $phone);

        try {
            $attempt = ['action' => 'verify', 'phone' => $phone, 'reference' => $challenge->reference, 'code' => $provider->getLastCode()];
            $this->assertEqualsCanonicalizing([true, false], $this->race($attempt, $attempt));
            $this->assertSame(1, $challenge->fresh()->attempts);
        } finally {
            $challenge->delete();
        }
    }

    public function test_concurrent_wrong_codes_never_exceed_the_persisted_attempt_limit(): void
    {
        [$service, $provider] = $this->service();
        $phone = $this->phone();
        $challenge = $service->requestChallenge('customer_registration', 'customer', $phone);
        $wrong = $provider->getLastCode() === '000000' ? '000001' : '000000';

        try {
            foreach (range(1, 4) as $attempt) {
                $this->assertFalse($service->verifyChallenge($challenge->reference, $wrong, 'customer_registration', $phone));
            }
            $attempt = ['action' => 'verify', 'phone' => $phone, 'reference' => $challenge->reference, 'code' => $wrong];
            $this->assertSame([false, false], $this->race($attempt, $attempt));
            $this->assertSame(5, $challenge->fresh()->attempts);
            $this->assertFalse($service->verifyChallenge($challenge->reference, $provider->getLastCode(), 'customer_registration', $phone));
        } finally {
            $challenge->delete();
        }
    }

    public function test_concurrent_registration_grant_consumption_creates_one_account(): void
    {
        [$service, $provider] = $this->service();
        $phone = $this->phone();
        $challenge = $service->requestChallenge('customer_registration', 'customer', $phone);
        $this->assertTrue($service->verifyChallenge($challenge->reference, $provider->getLastCode(), 'customer_registration', $phone));
        $grant = $service->issueRegistrationGrant($challenge->reference, 'customer');

        try {
            $request = ['action' => 'register', 'grant' => $grant];
            $this->assertEqualsCanonicalizing([true, false], $this->race($request, $request));
            $this->assertSame(1, User::query()->where('phone', $phone)->count());
            $this->assertNull($challenge->fresh()->registration_grant_hash);
        } finally {
            User::query()->where('phone', $phone)->delete();
            $challenge->delete();
        }
    }

    public function test_concurrent_closure_and_otp_login_never_issue_token_for_closed_account(): void
    {
        config(['malon.otp.customer_login_enabled' => true]);
        $phone = $this->phone();
        $user = User::factory()->create(['phone' => $phone, 'phone_verified_at' => now()]);
        [$service, $provider] = $this->service();
        $challenge = $service->requestChallenge('customer_login', 'customer', $phone);

        try {
            $results = $this->race(
                ['action' => 'close', 'user_id' => $user->id],
                ['action' => 'login_token', 'phone' => $phone, 'reference' => $challenge->reference, 'code' => $provider->getLastCode()],
            );

            $this->assertTrue($results[0]);
            $this->assertContains($results[1], [true, false]);
            $this->assertNull(User::query()->whereKey($user->id)->whereNull('account_closed_at')->first());
            $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->count());
        } finally {
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->delete();
            User::query()->whereKey($user->id)->delete();
            $challenge->delete();
        }
    }

    public function test_concurrent_password_change_and_phone_change_never_apply_after_password_update(): void
    {
        config(['malon.otp.customer_verification_enabled' => true]);
        $user = User::factory()->create(['phone' => $this->phone(), 'password' => 'initial-password']);
        $nextPhone = $this->phone();
        [$service, $provider] = $this->service();
        $challenge = $service->requestChallenge('customer_phone_change', 'customer', $nextPhone, userId: $user->id, currentPassword: 'initial-password');

        try {
            $results = $this->race(
                ['action' => 'change_password', 'user_id' => $user->id, 'password' => 'updated-password'],
                ['action' => 'verify_phone_change', 'user_id' => $user->id, 'phone' => $nextPhone, 'reference' => $challenge->reference, 'code' => $provider->getLastCode()],
            );

            $this->assertTrue($results[0]);
            if ($results[1] === true) {
                $this->assertSame($nextPhone, $user->fresh()->phone);
            } else {
                $this->assertNotSame($nextPhone, $user->fresh()->phone);
                $this->assertSame('superseded', $challenge->fresh()->status);
            }
        } finally {
            DB::table('notifications')->where('notifiable_id', $user->id)->delete();
            User::query()->whereKey($user->id)->delete();
            $challenge->delete();
        }
    }

    /** @return array{OtpService, FakeOtpDeliveryProvider} */
    private function service(): array
    {
        $provider = new FakeOtpDeliveryProvider;

        return [new OtpService($provider), $provider];
    }

    private function phone(): string
    {
        return '9'.random_int(100000000, 999999999);
    }

    /**
     * @param  array<string, string|null>  ...$requests
     * @return list<bool>
     */
    private function race(array ...$requests): array
    {
        $workers = [];
        $credentials = config('database.connections.mysql');
        $environment = [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'APP_CONFIG_CACHE' => base_path('bootstrap/cache/config-auth01-unavailable.php'),
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => '',
            'DB_DATABASE' => DB::getDatabaseName(),
            'DB_HOST' => $credentials['host'],
            'DB_PORT' => (string) $credentials['port'],
            'DB_USERNAME' => $credentials['username'],
            'DB_PASSWORD' => (string) $credentials['password'],
            'CACHE_STORE' => 'database',
            'MALON_OTP_ENABLED' => 'true',
            'MALON_OTP_PROVIDER' => 'fake',
            'MALON_OTP_TEST_MODE' => 'true',
            'MALON_OTP_CUSTOMER_REGISTRATION_ENABLED' => 'true',
            'MALON_OTP_CUSTOMER_LOGIN_ENABLED' => 'true',
            'MALON_OTP_CUSTOMER_VERIFICATION_ENABLED' => 'true',
            'MALON_OTP_SECRET' => str_repeat('test-process-separation', 2),
        ];

        try {
            foreach ($requests as $request) {
                $input = new InputStream;
                $process = new Process([PHP_BINARY, '-r', self::worker()], base_path(), $environment, $input, 20);
                $workers[] = [$process, $input, $request];
                $process->start();
            }

            foreach ($workers as [$process]) {
                $this->assertTrue($process->waitUntil(fn (string $type, string $output): bool => $type === Process::OUT && str_contains($output, 'ready')), $process->getErrorOutput());
            }

            foreach ($workers as [$process, $input, $request]) {
                $input->write(json_encode($request, JSON_THROW_ON_ERROR)."\n");
                $input->close();
            }

            $results = [];
            foreach ($workers as [$process]) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $results[] = json_decode(trim(substr($process->getOutput(), strlen("ready\n"))), true, flags: JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($workers as [$process]) {
                $process->stop(1);
            }
        }
    }

    private static function worker(): string
    {
        return <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (Illuminate\Support\Facades\DB::getDriverName() !== 'mysql'
                || ! str_ends_with(Illuminate\Support\Facades\DB::getDatabaseName(), '_test')
                || ! $app->environment('testing')) {
                exit(2);
            }

            echo "ready\n";
            $request = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $service = $app->make(App\Services\Auth\OtpService::class);
            $result = match ($request['action']) {
                'send' => (function () use ($service, $request): bool {
                    try {
                        $service->requestChallenge('customer_registration', 'customer', $request['phone']);
                        return true;
                    } catch (RuntimeException $exception) {
                        if ($exception->getMessage() !== 'Please wait before requesting a new code.') {
                            throw $exception;
                        }
                        return false;
                    }
                })(),
                'verify' => $service->verifyChallenge($request['reference'], $request['code'], 'customer_registration', $request['phone']),
                'register' => $service->completeRegistration($request['grant'], 'customer',
                    fn (string $phone) => App\Models\User::factory()->create(['phone' => $phone])->id) !== null,
                'close' => (function () use ($request): bool {
                    app(App\Services\Accounts\AccountDeletionService::class)
                        ->requestCustomerDeletion(App\Models\User::query()->findOrFail($request['user_id']), 'race');

                    return true;
                })(),
                'login_token' => (function () use ($service, $request): bool {
                    if (! $service->verifyChallenge($request['reference'], $request['code'], 'customer_login', $request['phone'])) {
                        return false;
                    }

                    return Illuminate\Support\Facades\DB::transaction(function () use ($request): bool {
                        $challenge = App\Models\OtpChallenge::query()->where('reference', $request['reference'])->firstOrFail();
                        $user = App\Models\User::query()->whereKey($challenge->user_id)->whereNotNull('phone_verified_at')->whereNull('account_closed_at')->lockForUpdate()->first();
                        if (! $user instanceof App\Models\User) {
                            return false;
                        }
                        $user->createToken('Race Device', ['customer:*'], now()->addDays(30));

                        return true;
                    });
                })(),
                'change_password' => Illuminate\Support\Facades\DB::transaction(function () use ($request): bool {
                    $user = App\Models\User::query()->whereKey($request['user_id'])->lockForUpdate()->firstOrFail();
                    $user->update(['password' => $request['password']]);
                    App\Services\Auth\OtpService::invalidateAccountChallenges($user);

                    return true;
                }),
                'verify_phone_change' => $service->verifyChallenge($request['reference'], $request['code'], 'customer_phone_change', $request['phone'], userId: (int) $request['user_id']),
            };

            echo json_encode($result, JSON_THROW_ON_ERROR);
            PHP;
    }
}
