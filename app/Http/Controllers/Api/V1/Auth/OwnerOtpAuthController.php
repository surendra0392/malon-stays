<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\OtpDeliveryUnavailable;
use App\Http\Controllers\Api\V1\ApiController;
use App\Services\Auth\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class OwnerOtpAuthController extends ApiController
{
    private const PURPOSE = 'partner_registration';

    public function __construct(private readonly OtpService $otpService) {}

    public function requestOtp(Request $request): JsonResponse
    {
        if (! OtpService::enabled(self::PURPOSE)) {
            return $this->error('OTP authentication is disabled.', 'OTP_DISABLED', 503);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'purpose' => ['required', 'in:partner_registration'],
            'device_id' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $challenge = $this->otpService->requestChallenge(
                purpose: self::PURPOSE,
                role: 'partner',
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
        if (! OtpService::enabled(self::PURPOSE)) {
            return $this->error('OTP authentication is disabled.', 'OTP_DISABLED', 503);
        }

        $validated = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
            'phone' => ['required', 'string', 'max:32'],
            'purpose' => ['required', 'in:partner_registration'],
        ]);

        $reference = $validated['challenge_id'];
        if (! $this->otpService->verifyChallenge($reference, $validated['code'], self::PURPOSE, $validated['phone'])) {
            return $this->error('Invalid or expired OTP.', 'INVALID_OTP', 422);
        }

        $grant = $this->otpService->issueRegistrationGrant($reference, 'partner');

        return $grant === null
            ? $this->error('Invalid or expired OTP.', 'INVALID_OTP', 422)
            : $this->success(['verified' => true, 'purpose' => self::PURPOSE, 'registration_token' => $grant, 'expires_in' => 600], 'OTP verified.');
    }
}
