<?php

declare(strict_types=1);

namespace App\Services\Rewards;

use App\Enums\PointsTransactionType;
use App\Enums\ReferralStatus;
use App\Models\CustomerReferral;
use App\Models\CustomerReferralProfile;
use App\Models\PlatformSetting;
use App\Models\Reservation;
use App\Models\RewardsSetting;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ReferralService
{
    public function __construct(
        private readonly LoyaltyPointsService $pointsService,
    ) {}

    /**
     * Get or create customer's unique referral profile and code.
     */
    public function getOrCreateProfile(User $user): CustomerReferralProfile
    {
        /** @var CustomerReferralProfile $profile */
        $profile = CustomerReferralProfile::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'referral_code' => $this->generateUniqueReferralCode($user),
                'total_referrals_count' => 0,
                'successful_referrals_count' => 0,
                'total_points_earned' => 0,
                'is_blocked' => false,
            ]
        );

        return $profile;
    }

    /**
     * Attribute a referred user to a referrer code with anti-self-referral fraud protection.
     */
    public function attributeReferral(
        User $referredUser,
        string $referralCode,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $deviceFingerprint = null,
    ): ?CustomerReferral {
        if (! (bool) PlatformSetting::get('features.referral_program_enabled', true)) {
            return null;
        }

        $normalizedCode = strtoupper(trim($referralCode));

        /** @var CustomerReferralProfile|null $profile */
        $profile = CustomerReferralProfile::query()
            ->with('user')
            ->where('referral_code', $normalizedCode)
            ->first();

        if ($profile === null || $profile->is_blocked) {
            return null;
        }

        $referrer = $profile->user;

        // Anti-Fraud Safeguard 1: Self-referral prohibition
        if ($referrer->id === $referredUser->id) {
            return null;
        }

        // Anti-Fraud Safeguard 2: Matching phone or email (case-insensitive & format-normalized)
        if (strtolower(trim((string) $referrer->email)) === strtolower(trim((string) $referredUser->email))) {
            return null;
        }

        $referrerPhone = $this->normalizePhone($referrer->phone);
        $referredPhone = $this->normalizePhone($referredUser->phone);
        if ($referrerPhone !== '' && $referredPhone !== '' && $referrerPhone === $referredPhone) {
            return null;
        }

        // Anti-Fraud Safeguard 3: Already attributed
        $alreadyAttributed = CustomerReferral::query()
            ->where('referred_user_id', $referredUser->id)
            ->exists();

        if ($alreadyAttributed) {
            return null;
        }

        $referral = DB::transaction(function () use ($referrer, $referredUser, $normalizedCode, $ip, $userAgent, $deviceFingerprint, $profile): ?CustomerReferral {
            User::query()->whereKey($referredUser->id)->lockForUpdate()->first();
            $lockedProfile = CustomerReferralProfile::query()->whereKey($profile->id)->lockForUpdate()->first();

            if ($lockedProfile === null || $lockedProfile->is_blocked) {
                return null;
            }

            if (CustomerReferral::query()->where('referred_user_id', $referredUser->id)->lockForUpdate()->exists()) {
                return null;
            }

            $referrerReward = (int) RewardsSetting::get('referral_referrer_reward_points', 500);
            $referredReward = (int) RewardsSetting::get('referral_referred_reward_points', 250);

            $referral = CustomerReferral::create([
                'referrer_user_id' => $referrer->id,
                'referred_user_id' => $referredUser->id,
                'referral_code_used' => $normalizedCode,
                'status' => ReferralStatus::Registered,
                'attribution_ip' => $ip,
                'attribution_user_agent' => $userAgent,
                'attribution_device_fingerprint' => $deviceFingerprint,
                'referrer_reward_points' => $referrerReward,
                'referred_reward_points' => $referredReward,
            ]);

            // Update user's referred_by_user_id
            $referredUser->update(['referred_by_user_id' => $referrer->id]);

            // Increment profile stats
            $lockedProfile->increment('total_referrals_count');

            // Credit Referee welcome bonus points immediately upon registration with valid referral code
            if ($referredReward > 0) {
                $this->pointsService->creditPoints(
                    user: $referredUser,
                    points: $referredReward,
                    type: PointsTransactionType::ReferralBonusReferred,
                    referenceType: User::class,
                    referenceId: $referredUser->id,
                    idempotencyKey: 'REG-REF-'.$referredUser->id.'-'.$referrer->id,
                    notes: "Welcome bonus for registering with referral code {$normalizedCode}",
                );
            }

            return $referral;
        });

        if ($referral === null) {
            return null;
        }

        try {
            $firstName = Str::before(trim($referredUser->name), ' ');
            $displayName = $firstName !== '' ? $firstName : 'A friend';
            app(NotificationDispatcher::class)->dispatch(
                eventType: 'rewards.referral_attributed',
                recipients: $referrer,
                variables: [
                    'customer_name' => $referrer->name,
                    'referral_code' => $normalizedCode,
                    'referred_customer_display_name' => $displayName,
                    'action_url' => url('/rewards'),
                ],
                related: $referral,
                relatedReference: $normalizedCode,
                idempotencySeed: 'referral_attributed_'.$referral->id
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch rewards.referral_attributed notification: '.$e->getMessage(), [
                'referral_id' => $referral->id,
            ]);
        }

        return $referral;
    }

    /**
     * Qualify referral and credit dual points strictly upon first completed stay.
     */
    public function qualifyReferralOnCompletedStay(Reservation $reservation): ?CustomerReferral
    {
        if (! $this->pointsService->isReservationEligibleForCompletionRewards($reservation)) {
            return null;
        }

        $pointsCredited = 0;

        $referral = DB::transaction(function () use ($reservation, &$pointsCredited): ?CustomerReferral {
            $lockedReservation = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->first();
            if ($lockedReservation === null
                || ! $this->pointsService->isReservationEligibleForCompletionRewards($lockedReservation)) {
                return null;
            }

            /** @var CustomerReferral|null $referral */
            $referral = CustomerReferral::query()
                ->lockForUpdate()
                ->where('referred_user_id', $lockedReservation->user_id)
                ->where('status', ReferralStatus::Registered)
                ->first();

            if ($referral === null) {
                return null;
            }

            // Minimum net paid booking value for referral qualification (default ₹1,000 = 100,000 minor)
            $minBooking = (int) RewardsSetting::get('referral_min_booking_value_minor', 100000);
            $netPaidMinor = $this->pointsService->netSettledPaidAmountMinor($lockedReservation);
            if ($lockedReservation->total_amount_minor < $minBooking || $netPaidMinor < $minBooking) {
                return null;
            }

            /** @var User $referrer */
            $referrer = User::query()->findOrFail($referral->referrer_user_id);
            /** @var User $referred */
            $referred = User::query()->findOrFail($referral->referred_user_id);

            /** @var CustomerReferralProfile $referrerProfile */
            $referrerProfile = CustomerReferralProfile::query()
                ->lockForUpdate()
                ->firstOrCreate(
                    ['user_id' => $referrer->id],
                    [
                        'referral_code' => $this->generateUniqueReferralCode($referrer),
                        'total_referrals_count' => 0,
                        'successful_referrals_count' => 0,
                        'total_points_earned' => 0,
                        'is_blocked' => false,
                    ],
                );

            if ($referrerProfile->is_blocked) {
                return null;
            }

            // Check max referral earning cap (default max 5 successful referrals) under row lock
            $maxReferrals = (int) RewardsSetting::get('referral_max_successful_referrals', 5);
            $currentSuccessful = (int) $referrerProfile->successful_referrals_count;

            // 1. Credit Referrer Points strictly if under max referral earnings cap
            if ($currentSuccessful < $maxReferrals) {
                $this->pointsService->creditPoints(
                    user: $referrer,
                    points: $referral->referrer_reward_points,
                    type: PointsTransactionType::ReferralBonusReferrer,
                    referenceType: Reservation::class,
                    referenceId: $lockedReservation->id,
                    idempotencyKey: 'REF-RFR-'.$referral->id.'-'.$referrer->id,
                    notes: "Referral reward: {$referred->name} completed stay #{$lockedReservation->booking_reference}",
                );
                $pointsCredited = $referral->referrer_reward_points;
            }

            $referral->update([
                'status' => ReferralStatus::RewardCredited,
                'qualifying_reservation_id' => $lockedReservation->id,
                'reward_points_credited_at' => CarbonImmutable::now(),
            ]);

            // Update referrer profile stats
            $referrerProfile->increment('successful_referrals_count');

            if ($pointsCredited > 0) {
                $referrerProfile->increment('total_points_earned', $pointsCredited);
            }

            return $referral;
        });

        if ($referral !== null && $pointsCredited > 0) {
            try {
                $referral->loadMissing('referrer');
                $referrerUser = $referral->referrer;
                $wallet = $this->pointsService->getOrCreateWallet($referrerUser);
                app(NotificationDispatcher::class)->dispatch(
                    eventType: 'rewards.referral_points_credited',
                    recipients: $referrerUser,
                    variables: [
                        'customer_name' => $referrerUser->name,
                        'points_credited' => number_format($pointsCredited),
                        'points_balance' => number_format($wallet->available_points),
                        'referral_reference' => $referral->referral_code_used ?? ('REF-'.$referral->id),
                        'action_url' => url('/rewards'),
                    ],
                    related: $referral,
                    relatedReference: $referral->referral_code_used ?? $reservation->booking_reference,
                    idempotencySeed: 'referral_points_credited_'.$referral->id
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to dispatch rewards.referral_points_credited notification: '.$e->getMessage(), [
                    'referral_id' => $referral->id,
                ]);
            }
        }

        return $referral;
    }

    private function normalizePhone(?string $phone): string
    {
        if ($phone === null) {
            return '';
        }

        $digits = (string) preg_replace('/[^0-9]/', '', $phone);
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }

    private function generateUniqueReferralCode(User $user): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $user->name) ?: 'MALON', 0, 4));

        do {
            $code = $prefix.strtoupper(Str::random(5));
        } while (CustomerReferralProfile::query()->where('referral_code', $code)->exists());

        return $code;
    }
}
