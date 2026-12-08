<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\OtpDeliveryUnavailable;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\CustomerProfileResource;
use App\Http\Resources\Api\V1\OwnerProfileResource;
use App\Models\Owner;
use App\Models\User;
use App\Services\Auth\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class ProfilePhoneController extends ApiController
{
    public function __construct(private readonly OtpService $otpService) {}

    public function requestOtp(Request $request): JsonResponse
    {
        $account = $request->user();
        abort_unless($account instanceof User || $account instanceof Owner, 403);
        $validated = $request->validate([
            'action' => ['required', 'in:verify,change'],
            'phone' => ['required_if:action,change', 'nullable', 'string', 'max:32'],
            'current_password' => ['required_if:action,change', 'nullable', 'string', 'max:255'],
            'device_id' => ['nullable', 'string', 'max:100'],
        ]);
        $role = $account instanceof User ? 'customer' : 'partner';
        $purpose = $role.'_phone_'.$validated['action'];

        if (! OtpService::enabled($purpose)) {
            return $this->error('Mobile verification is disabled.', 'OTP_DISABLED', 503);
        }

        $phone = $validated['action'] === 'change' ? $validated['phone'] : (string) $account->phone;

        try {
            $challenge = $this->otpService->requestChallenge(
                purpose: $purpose,
                role: $role,
                phone: $phone,
                userId: $account instanceof User ? $account->id : null,
                ownerId: $account instanceof Owner ? $account->id : null,
                ipAddress: $request->ip(),
                deviceId: $validated['device_id'] ?? null,
                currentPassword: $validated['current_password'] ?? null,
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
        $account = $request->user();
        abort_unless($account instanceof User || $account instanceof Owner, 403);
        $validated = $request->validate([
            'action' => ['required', 'in:verify,change'],
            'phone' => ['required_if:action,change', 'nullable', 'string', 'max:32'],
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
        ]);
        $role = $account instanceof User ? 'customer' : 'partner';
        $purpose = $role.'_phone_'.$validated['action'];
        if (! OtpService::enabled($purpose)) {
            return $this->error('Mobile verification is disabled.', 'OTP_DISABLED', 503);
        }

        $phone = $validated['action'] === 'change' ? $validated['phone'] : (string) $account->phone;
        $verified = $this->otpService->verifyChallenge(
            challengeId: $validated['challenge_id'],
            code: $validated['code'],
            purpose: $purpose,
            phone: $phone,
            userId: $account instanceof User ? $account->id : null,
            ownerId: $account instanceof Owner ? $account->id : null,
        );

        if (! $verified) {
            return $this->error('Invalid or expired OTP.', 'INVALID_OTP', 422);
        }

        $account->refresh();

        return $this->success($account instanceof User
            ? new CustomerProfileResource($account->loadMissing('identityVerification'))
            : new OwnerProfileResource($account), 'Mobile number verified.');
    }
}
