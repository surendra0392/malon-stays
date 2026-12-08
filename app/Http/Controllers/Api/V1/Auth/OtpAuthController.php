<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\OtpDeliveryUnavailable;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\CustomerProfileResource;
use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Support\CustomerPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class OtpAuthController extends ApiController
{
    public function __construct(private readonly OtpService $otpService) {}

    public function features(): JsonResponse
    {
        return $this->success([
            'customer_login' => OtpService::enabled('customer_login'),
            'customer_registration' => OtpService::enabled('customer_registration'),
            'customer_verification' => OtpService::enabled('customer_phone_verify'),
            'partner_registration' => OtpService::enabled('partner_registration'),
            'partner_verification' => OtpService::enabled('partner_phone_verify'),
        ]);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        if (! config('malon.otp.enabled')) {
            return $this->error('OTP authentication is disabled.', 'OTP_DISABLED', 503);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'purpose' => ['required', 'in:customer_registration,customer_login'],
            'device_id' => ['nullable', 'string', 'max:100'],
        ]);

        if (! OtpService::enabled($validated['purpose'])) {
            return $this->error('OTP authentication is disabled.', 'OTP_DISABLED', 503);
        }

        try {
            $challenge = $this->otpService->requestChallenge(
                purpose: $validated['purpose'],
                role: 'customer',
                phone: $validated['phone'],
                ipAddress: $request->ip(),
                deviceId: $validated['device_id'] ?? null,
            );
        } catch (InvalidArgumentException) {
            return $this->error('Invalid mobile number.', 'INVALID_PHONE', 422);
        } catch (OtpDeliveryUnavailable $failure) {
            return $this->error($failure->getMessage(), 'OTP_UNAVAILABLE', 503);
        } catch (RuntimeException) {
            return $this->error('Unable to request a code. Please try again later.', 'OTP_RATE_LIMITED', 429);
        }

        return $this->success([
            'challenge_id' => $challenge->reference,
            'expires_in' => max(0, (int) now()->diffInSeconds($challenge->expires_at, false)),
            'resend_in' => $this->otpService->resendIn($challenge),
        ], 'OTP requested.');
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        if (! config('malon.otp.enabled')) {
            return $this->error('OTP authentication is disabled.', 'OTP_DISABLED', 503);
        }

        $validated = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
            'phone' => ['required', 'string', 'max:32'],
            'purpose' => ['required', 'in:customer_registration,customer_login'],
        ]);

        $purpose = $validated['purpose'];
        if (! OtpService::enabled($purpose)) {
            return $this->error('OTP authentication is disabled.', 'OTP_DISABLED', 503);
        }

        $reference = $validated['challenge_id'];
        if (! $this->otpService->verifyChallenge($reference, $validated['code'], $purpose, $validated['phone'])) {
            return $this->error('Invalid or expired OTP.', 'INVALID_OTP', 422);
        }

        if ($purpose === 'customer_registration') {
            $grant = $this->otpService->issueRegistrationGrant($reference, 'customer');

            return $grant === null
                ? $this->error('Invalid or expired OTP.', 'INVALID_OTP', 422)
                : $this->success(['verified' => true, 'purpose' => $purpose, 'registration_token' => $grant, 'expires_in' => 600], 'OTP verified.');
        }

        return DB::transaction(function () use ($reference): JsonResponse {
            $challenge = OtpChallenge::query()->where('reference', $reference)->firstOrFail();
            $user = User::query()->whereKey($challenge->user_id)
                ->whereNotNull('phone_verified_at')->whereNull('account_closed_at')->lockForUpdate()->first();
            if (! $user instanceof User || $user->hasEnabledTwoFactorAuthentication()
                || CustomerPhone::indianMobileNumber((string) $user->phone) !== $challenge->phone) {
                return $this->error('Invalid or expired OTP.', 'INVALID_OTP', 422);
            }

            $expiresAt = now()->addDays(30);
            $token = $user->createToken('Customer Mobile Device', CustomerAuthController::CUSTOMER_ABILITIES, $expiresAt);

            return $this->success([
                'verified' => true,
                'purpose' => 'customer_login',
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toIso8601String(),
                'user' => new CustomerProfileResource($user->loadMissing('identityVerification')),
            ], 'OTP verified.');
        });
    }

    public function completeRegistration(Request $request, CustomerAuthController $auth): JsonResponse
    {
        if (! OtpService::enabled('customer_registration')) {
            return $this->error('OTP registration is disabled.', 'OTP_REGISTRATION_DISABLED', 503);
        }

        return $auth->register($request);
    }
}
