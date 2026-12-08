<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\OwnerStatus;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\OwnerProfileResource;
use App\Models\Owner;
use App\Services\Accounts\AccountDeletionService;
use App\Services\Auth\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class OwnerProfileController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        return $this->success(new OwnerProfileResource($owner));
    }

    public function update(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        if ($request->has('email') && is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(Owner::class, 'email')->ignore($owner->id),
            ],
            'phone' => [
                'nullable',
                'string',
                'max:20',
                'regex:/^[+0-9\s\-()]{7,20}$/',
                Rule::unique(Owner::class, 'phone')->ignore($owner->id),
            ],
        ]);

        $normalizedEmail = Str::lower(trim((string) $validated['email']));
        $emailChanged = $normalizedEmail !== Str::lower($owner->email);
        $phoneChanged = isset($validated['phone']) && trim((string) $validated['phone']) !== $owner->phone;
        if ($phoneChanged && OtpService::enabled('partner_phone_change')) {
            throw ValidationException::withMessages(['phone' => 'Use mobile verification to change your number.']);
        }

        $owner->fill([
            'name' => $validated['name'],
            'email' => $normalizedEmail,
            'phone' => isset($validated['phone']) ? trim((string) $validated['phone']) : $owner->phone,
        ]);

        if ($emailChanged) {
            $owner->email_verified_at = null;

            if ($owner->status === OwnerStatus::PendingReview) {
                $owner->status = OwnerStatus::PendingVerification;
            }
        }

        if ($phoneChanged) {
            $owner->phone_verified_at = null;
        }
        $owner->save();
        if ($phoneChanged) {
            OtpService::invalidateAccountChallenges($owner);
        }

        if ($emailChanged) {
            $owner->sendEmailVerificationNotification();
        }

        return $this->success(
            new OwnerProfileResource($owner),
            $emailChanged ? 'Profile updated. Please verify your new email address.' : 'Profile updated successfully'
        );
    }

    public function updatePassword(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', Password::min(8), 'confirmed'],
        ]);

        if (! Hash::check($validated['current_password'], $owner->password)) {
            return $this->error('The provided current password does not match.', 'INVALID_PASSWORD', 422);
        }

        $owner->update([
            'password' => $validated['password'],
        ]);

        $currentTokenId = optional($owner->currentAccessToken())->getKey();
        $owner->tokens()
            ->when($currentTokenId !== null, static fn ($q) => $q->where('id', '!=', $currentTokenId))
            ->delete();
        OtpService::invalidateAccountChallenges($owner);

        return $this->success(null, 'Password updated successfully');
    }

    public function destroy(Request $request, AccountDeletionService $accountDeletionService): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check($validated['password'], $owner->password)) {
            return $this->error('The provided password is incorrect.', 'INVALID_PASSWORD', 422);
        }

        $result = $accountDeletionService->requestOwnerDeletion($owner, 'partner_app');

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
