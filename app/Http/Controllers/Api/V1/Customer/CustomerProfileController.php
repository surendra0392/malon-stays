<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\CustomerProfileResource;
use App\Models\User;
use App\Services\Accounts\AccountDeletionService;
use App\Services\Auth\OtpService;
use App\Services\Kyc\CustomerKycOrchestrator;
use App\Support\CustomerPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class CustomerProfileController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('identityVerification');

        return $this->success(new CustomerProfileResource($user));
    }

    public function update(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($request->has('email') && is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        }

        $phone = $request->input('phone');
        if (is_string($phone) && $phone !== '') {
            $request->merge(['phone' => CustomerPhone::loginNumber($phone) ?? 'invalid']);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class, 'email')->ignore($user->id),
            ],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]{7,15}$/', Rule::unique(User::class, 'phone')->ignore($user->id)],
            'marketing_consent' => ['nullable', 'boolean'],
        ]);

        $nameChanged = trim((string) $validated['name']) !== trim($user->name);
        $emailChanged = isset($validated['email']) && strtolower((string) $validated['email']) !== strtolower($user->email);
        $phoneChanged = array_key_exists('phone', $validated) && $validated['phone'] !== $user->phone;
        if ($phoneChanged && OtpService::enabled('customer_phone_change')) {
            throw ValidationException::withMessages(['phone' => 'Use mobile verification to change your number.']);
        }

        $user->fill($validated);

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        if ($phoneChanged) {
            $user->phone_verified_at = null;
        }

        $user->save();
        if ($phoneChanged) {
            OtpService::invalidateAccountChallenges($user);
        }

        if ($nameChanged) {
            app(CustomerKycOrchestrator::class)->handleProfileIdentityChange($user, 'Account holder name changed via mobile/API profile update.');
        }

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        $user->loadMissing('identityVerification');

        return $this->success(new CustomerProfileResource($user), 'Profile updated successfully');
    }

    public function updatePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', Password::min(8), 'confirmed'],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return $this->error('The provided current password does not match.', 'INVALID_PASSWORD', 422);
        }

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        $currentTokenId = optional($user->currentAccessToken())->getKey();
        $user->tokens()
            ->when($currentTokenId !== null, static fn ($q) => $q->where('id', '!=', $currentTokenId))
            ->delete();
        OtpService::invalidateAccountChallenges($user);

        return $this->success(null, 'Password changed successfully');
    }

    public function resendVerification(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return $this->success(['email_verified' => true], 'Your email address is already verified.');
        }

        $user->sendEmailVerificationNotification();

        return $this->success(['email_verified' => false], 'Verification link sent to your email address.');
    }

    public function destroy(Request $request, AccountDeletionService $accountDeletionService): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check($validated['password'], $user->password)) {
            return $this->error('The provided password is incorrect.', 'INVALID_PASSWORD', 422);
        }

        $result = $accountDeletionService->requestCustomerDeletion($user, 'customer_app');

        $status = match ($result->status) {
            'deleted', 'anonymized' => 200,
            'deferred' => 200,
            default => 422,
        };

        return $this->success(
            [
                'deletion_status' => $result->status,
                'request_reference' => $result->requestReference,
                'blocking_reasons' => $result->blockers,
            ],
            $result->message,
            $status,
        );
    }
}
