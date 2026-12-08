<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Services\Rewards\LoyaltyPointsService;
use App\Services\Rewards\ReferralService;
use App\Support\CustomerPhone;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): User
    {
        if (! (bool) PlatformSetting::get('features.allow_customer_registration', true)) {
            throw ValidationException::withMessages([
                'email' => 'Customer registration is currently paused. Please try again later.',
            ]);
        }

        if (! OtpService::enabled('customer_registration')) {
            return $this->createUser($input);
        }

        $grant = (string) session('otp_reg_token', '');
        $user = app(OtpService::class)->completeRegistration($grant, 'customer', function (string $phone) use ($input): User {
            if (isset($input['phone']) && (! is_string($input['phone']) || CustomerPhone::loginNumber($input['phone']) !== $phone)) {
                throw ValidationException::withMessages(['phone' => 'Verify the mobile number entered on this form.']);
            }
            if (OtpService::phoneIsRegistered('customer', $phone)) {
                throw ValidationException::withMessages(['phone' => 'This mobile number is already linked to an account.']);
            }

            return $this->createUser([...$input, 'phone' => $phone], phoneVerified: true);
        });
        if (! $user instanceof User) {
            throw ValidationException::withMessages(['phone' => 'Verify your mobile number before registering.']);
        }

        session()->forget('otp_reg_token');

        return $user;
    }

    /** @param array<string, mixed> $input */
    private function createUser(array $input, bool $phoneVerified = false): User
    {
        if (is_string($input['phone'] ?? null)) {
            $input['phone'] = CustomerPhone::loginNumber($input['phone']);
        }

        Validator::make($input, [
            ...$this->profileRules(),
            'phone' => [
                'required',
                'string',
                'max:20',
                'regex:/^[0-9]{10}$/',
                Rule::unique(User::class, 'phone'),
            ],
            'password' => $this->passwordRules(),
            'terms' => ['accepted'],
        ], [
            'phone.required' => 'A mobile number is required to register.',
            'phone.regex' => 'Please enter a valid mobile number.',
            'phone.unique' => 'This mobile number is already registered.',
            'terms.accepted' => 'You must accept the Terms and Conditions to register.',
        ])->validate();

        /** @var User $user */
        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'phone' => $input['phone'],
            'password' => $input['password'],
            'terms_accepted_at' => now(),
        ]);
        if ($phoneVerified) {
            $user->forceFill(['phone_verified_at' => now()])->save();
        }

        // Initialize wallet & referral profile
        app(LoyaltyPointsService::class)->getOrCreateWallet($user);
        app(ReferralService::class)->getOrCreateProfile($user);

        // Attribute referral if present in payload or cookie
        $referralCode = $input['referral_code'] ?? request()->cookie('malon_referral_code');
        if (is_string($referralCode) && trim($referralCode) !== '') {
            app(ReferralService::class)->attributeReferral(
                referredUser: $user,
                referralCode: trim($referralCode),
                ip: request()->ip(),
                userAgent: request()->userAgent(),
            );
        }

        return $user;
    }
}
