<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Enums\OwnerStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\PasswordUpdateRequest;
use App\Http\Requests\Owner\ProfileUpdateRequest;
use App\Models\Owner;
use App\Services\Auth\OtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        return Inertia::render('owner/profile', [
            'status' => $request->session()->get('status'),
            'phoneVerifiedAt' => $request->user('owner')->phone_verified_at?->toISOString(),
            'otpEnabled' => OtpService::enabled('partner_phone_verify'),
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        /** @var Owner $owner */
        $owner = $request->user('owner');

        /** @var array{name: string, email: string, phone: string|null} $validated */
        $validated = $request->validated();

        $emailChanged = $validated['email'] !== $owner->email;
        $phoneChanged = $validated['phone'] !== $owner->phone;
        if ($phoneChanged && OtpService::enabled('partner_phone_change')) {
            throw ValidationException::withMessages(['phone' => 'Use mobile verification to change your number.']);
        }

        $owner->fill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'],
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

        return redirect()
            ->route('owner.profile.edit')
            ->with('status', $emailChanged ? 'profile-updated-verify-email' : 'profile-updated');
    }

    public function updatePassword(PasswordUpdateRequest $request): RedirectResponse
    {
        /** @var Owner $owner */
        $owner = $request->user('owner');

        $owner->update([
            'password' => $request->string('password')->toString(),
        ]);

        $owner->tokens()->delete();
        OtpService::invalidateAccountChallenges($owner);

        return redirect()
            ->route('owner.profile.edit')
            ->with('status', 'password-updated');
    }
}
