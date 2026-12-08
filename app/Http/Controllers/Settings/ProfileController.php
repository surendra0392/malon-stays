<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Auth\LogoutPortalGuard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Services\Accounts\AccountDeletionService;
use App\Services\Auth\OtpService;
use App\Services\Kyc\CustomerKycEligibilityService;
use App\Services\Kyc\CustomerKycOrchestrator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class ProfileController extends Controller
{
    /**
     * Show the customer's profile settings page.
     */
    public function edit(Request $request, CustomerKycEligibilityService $kycEligibility): Response
    {
        $user = $request->user('web');

        if (! $user instanceof User) {
            abort(403);
        }

        return Inertia::render('settings/profile', [
            'customer' => $user->toCustomerAccountArray(),
            'kycSummary' => $kycEligibility->customerSummary($user),
            'mustVerifyEmail' => Features::enabled(Features::emailVerification()),
            'status' => $request->session()->get('status'),
            'otpEnabled' => OtpService::enabled('customer_phone_verify'),
        ]);
    }

    /**
     * Update the customer's profile information.
     */
    public function update(ProfileUpdateRequest $request, CustomerKycOrchestrator $kycOrchestrator): RedirectResponse
    {
        $user = $request->user('web');

        if (! $user instanceof User) {
            abort(403);
        }

        /** @var array{name: string, email: string, phone?: string} $validated */
        $validated = $request->validated();

        $nameChanged = trim($validated['name']) !== trim($user->name);
        $emailChanged = $validated['email'] !== $user->email;
        $phoneProvided = array_key_exists('phone', $validated);
        $phoneChanged = $phoneProvided && $validated['phone'] !== $user->phone;
        if ($phoneChanged && OtpService::enabled('customer_phone_change')) {
            throw ValidationException::withMessages(['phone' => 'Use mobile verification to change your number.']);
        }

        $user->fill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $phoneProvided ? $validated['phone'] : $user->phone,
        ]);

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
            $kycOrchestrator->handleProfileIdentityChange($user, 'Account holder name changed on customer profile.');
        }

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        Inertia::flash('toast', [
            'type' => $emailChanged ? 'info' : 'success',
            'message' => $emailChanged
                ? __('Profile saved. Please verify your new email address.')
                : __('Profile updated.'),
        ]);

        return to_route('profile.edit')->with(
            'status',
            $emailChanged ? 'profile-updated-verify-email' : 'profile-updated',
        );
    }

    /**
     * Permanently delete the authenticated customer account without touching sibling portal guards.
     */
    public function destroy(
        ProfileDeleteRequest $request,
        LogoutPortalGuard $logoutPortalGuard,
        AccountDeletionService $accountDeletionService,
    ): RedirectResponse {
        $user = $request->user('web');

        if (! $user instanceof User) {
            abort(403);
        }

        $result = $accountDeletionService->requestCustomerDeletion($user, 'web');

        if ($result->status === 'deferred') {
            Inertia::flash('toast', [
                'type' => 'warning',
                'message' => $result->message.' You can resolve the listed obligations and try again.',
            ]);

            return to_route('profile.edit')->with('deletion_deferred', $result->blockers);
        }

        $logoutPortalGuard->execute($request, 'web', cycleRememberToken: false);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $result->message,
        ]);

        return to_route('home');
    }
}
