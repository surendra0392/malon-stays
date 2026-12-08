<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Support\CustomerPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CustomerProfilePhoneController extends Controller
{
    public function __construct(private readonly OtpService $otpService) {}

    public function requestVerification(Request $request): RedirectResponse
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $user->phone) {
            return back()->withErrors(['phone' => 'No phone number on account.']);
        }

        if (! (bool) OtpService::enabled('customer_phone_verify')) {
            return back()->withErrors(['phone' => 'OTP verification is disabled.']);
        }

        try {
            $challenge = $this->otpService->requestChallenge(
                purpose: 'customer_phone_verify',
                role: 'customer',
                phone: $user->phone,
                userId: $user->id,
                ipAddress: $request->ip(),
            );
            session(['phone_verify_challenge_id' => $challenge->reference]);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->withErrors(['phone' => $e->getMessage()]);
        }

        return back()->with('status', 'Verification OTP sent.');
    }

    public function verifyPhone(Request $request): RedirectResponse
    {
        $user = $request->user('web');
        if (! $user instanceof User) {
            abort(403);
        }

        $validated = $request->validate(['code' => ['required', 'string', 'size:6']]);

        $challengeId = (string) session('phone_verify_challenge_id', '');
        if ($challengeId === '') {
            return back()->withErrors(['code' => 'No verification request found.']);
        }

        $verified = $this->otpService->verifyChallenge(
            challengeId: $challengeId,
            code: $validated['code'],
            purpose: 'customer_phone_verify',
            phone: (string) $user->phone,
            userId: $user->id,
        );

        if (! $verified) {
            return back()->withErrors(['code' => 'Invalid or expired OTP.']);
        }

        session()->forget('phone_verify_challenge_id');

        return back()->with('status', 'Mobile number verified successfully.');
    }

    public function requestPhoneChange(Request $request): RedirectResponse
    {
        $user = $request->user('web');
        if (! $user instanceof User) {
            abort(403);
        }

        $validated = $request->validate(['new_phone' => ['required', 'string', 'max:32'], 'current_password' => ['required', 'string', 'max:255']]);

        $newPhone = CustomerPhone::loginNumber($validated['new_phone']);
        if ($newPhone === null || preg_match('/^[6-9][0-9]{9}$/D', $newPhone) !== 1) {
            return back()->withErrors(['new_phone' => 'Invalid mobile number.']);
        }

        if ($newPhone === $user->phone) {
            return back()->withErrors(['new_phone' => 'This is already your current number.']);
        }

        if (User::query()->where('phone', $newPhone)->exists()) {
            return back()->withErrors(['new_phone' => 'This phone number is already in use.']);
        }

        if (! (bool) OtpService::enabled('customer_phone_change')) {
            return back()->withErrors(['new_phone' => 'OTP verification is disabled.']);
        }

        try {
            $challenge = $this->otpService->requestChallenge(
                purpose: 'customer_phone_change',
                role: 'customer',
                phone: $newPhone,
                userId: $user->id,
                currentPassword: $validated['current_password'],
                ipAddress: $request->ip(),
            );
            session(['phone_change_challenge_id' => $challenge->reference, 'phone_change_new' => $newPhone]);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->withErrors(['new_phone' => $e->getMessage()]);
        }

        return back()->with('status', 'OTP sent to new number.');
    }

    public function verifyPhoneChange(Request $request): RedirectResponse
    {
        $user = $request->user('web');
        if (! $user instanceof User) {
            abort(403);
        }

        $validated = $request->validate(['code' => ['required', 'string', 'size:6']]);

        $challengeId = (string) session('phone_change_challenge_id', '');
        $newPhone = (string) session('phone_change_new', '');

        if ($challengeId === '' || $newPhone === '') {
            return back()->withErrors(['code' => 'No phone change request found.']);
        }

        $verified = $this->otpService->verifyChallenge(
            challengeId: $challengeId,
            code: $validated['code'],
            purpose: 'customer_phone_change',
            phone: $newPhone,
            userId: $user->id,
        );

        if (! $verified) {
            return back()->withErrors(['code' => 'Invalid or expired OTP.']);
        }

        session()->forget(['phone_change_challenge_id', 'phone_change_new']);

        return back()->with('status', 'Mobile number changed and verified.');
    }
}
