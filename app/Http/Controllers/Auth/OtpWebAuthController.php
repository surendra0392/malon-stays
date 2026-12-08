<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Support\CustomerPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OtpWebAuthController extends Controller
{
    public function __construct(private readonly OtpService $otpService) {}

    public function showLogin(): Response
    {
        abort_unless(OtpService::enabled('customer_login'), 404);

        return Inertia::render('auth/otp-login');
    }

    public function requestOtp(Request $request): RedirectResponse
    {
        abort_unless(OtpService::enabled('customer_login'), 404);

        $validated = $request->validate([
            'phone' => ['required', 'string'],
        ]);

        $phone = CustomerPhone::loginNumber($validated['phone']);
        if ($phone === null || preg_match('/^[6-9][0-9]{9}$/D', $phone) !== 1) {
            return back()->withErrors(['phone' => 'Invalid mobile number.']);
        }

        try {
            $challenge = $this->otpService->requestChallenge(
                purpose: 'customer_login',
                role: 'customer',
                phone: $phone,
                ipAddress: $request->ip(),
            );
            session(['otp_challenge_id' => $challenge->reference, 'otp_phone' => $phone]);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['phone' => $e->getMessage()]);
        }

        return back()->with('status', 'OTP sent successfully.');
    }

    public function verifyOtp(Request $request): RedirectResponse
    {
        abort_unless(OtpService::enabled('customer_login'), 404);

        $validated = $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        $challengeId = (string) session('otp_challenge_id', '');
        $phone = (string) session('otp_phone', '');

        if ($challengeId === '' || $phone === '') {
            return back()->withErrors(['code' => 'No OTP request found. Please request a new one.']);
        }

        $verified = $this->otpService->verifyChallenge(
            challengeId: $challengeId,
            code: $validated['code'],
            purpose: 'customer_login',
            phone: $phone,
        );

        if (! $verified) {
            return back()->withErrors(['code' => 'Invalid or expired OTP.']);
        }

        $loggedIn = DB::transaction(function () use ($challengeId, $phone, $request): bool {
            $accountId = OtpChallenge::query()->where('reference', $challengeId)->value('user_id');
            $user = User::query()->whereKey($accountId)
                ->whereNotNull('phone_verified_at')->whereNull('account_closed_at')->lockForUpdate()->first();
            if (! $user instanceof User || $user->hasEnabledTwoFactorAuthentication() || CustomerPhone::indianMobileNumber((string) $user->phone) !== $phone) {
                return false;
            }

            session()->forget(['otp_challenge_id', 'otp_phone']);
            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            return true;
        });

        if (! $loggedIn) {
            return back()->withErrors(['code' => 'Invalid or expired OTP.']);
        }

        return redirect()->intended(route('dashboard'));
    }
}
