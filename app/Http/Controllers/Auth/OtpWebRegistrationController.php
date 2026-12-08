<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\CreateNewUser;
use App\Http\Controllers\Controller;
use App\Services\Auth\OtpService;
use App\Support\CustomerPhone;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class OtpWebRegistrationController extends Controller
{
    public function __construct(private readonly OtpService $otpService) {}

    public function showRegister(): Response
    {
        abort_unless(OtpService::enabled('customer_registration'), 404);

        return Inertia::render('auth/otp-register');
    }

    public function requestOtp(Request $request): RedirectResponse
    {
        if (! (bool) config('malon.otp.enabled', false) || ! (bool) config('malon.otp.customer_registration_enabled', false)) {
            return back()->withErrors(['phone' => 'OTP registration is disabled.']);
        }

        $validated = $request->validate(['phone' => ['required', 'string']]);

        $phone = CustomerPhone::loginNumber($validated['phone']);
        if ($phone === null || preg_match('/^[6-9][0-9]{9}$/D', $phone) !== 1) {
            return back()->withErrors(['phone' => 'Invalid mobile number.']);
        }

        session()->forget(['otp_reg_token', 'otp_reg_challenge_id', 'otp_reg_phone']);

        try {
            $challenge = $this->otpService->requestChallenge(
                purpose: 'customer_registration',
                role: 'customer',
                phone: $phone,
                ipAddress: $request->ip(),
            );
            session(['otp_reg_challenge_id' => $challenge->reference, 'otp_reg_phone' => $phone]);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['phone' => $e->getMessage()]);
        }

        return back()->with('status', 'OTP sent successfully.');
    }

    public function verifyOtp(Request $request): RedirectResponse
    {
        if (! (bool) config('malon.otp.enabled', false) || ! (bool) config('malon.otp.customer_registration_enabled', false)) {
            return back()->withErrors(['code' => 'OTP registration is disabled.']);
        }

        $validated = $request->validate(['code' => ['required', 'string', 'size:6']]);

        $challengeId = (string) session('otp_reg_challenge_id', '');
        $phone = (string) session('otp_reg_phone', '');

        if ($challengeId === '' || $phone === '') {
            return back()->withErrors(['code' => 'No OTP request found.']);
        }

        $verified = $this->otpService->verifyChallenge(
            challengeId: $challengeId,
            code: $validated['code'],
            purpose: 'customer_registration',
            phone: $phone,
        );

        if (! $verified) {
            return back()->withErrors(['code' => 'Invalid or expired OTP.']);
        }

        $regToken = $this->otpService->issueRegistrationGrant($challengeId, 'customer');
        if ($regToken === null) {
            return back()->withErrors(['code' => 'Invalid or expired OTP.']);
        }

        session(['otp_reg_token' => $regToken]);
        session()->forget(['otp_reg_challenge_id', 'otp_reg_phone']);

        return back()->with('status', 'Phone verified. Complete your registration.');
    }

    public function completeRegistration(Request $request, CreateNewUser $register): RedirectResponse
    {
        abort_unless(OtpService::enabled('customer_registration'), 404);

        $user = $register->create($request->all());
        event(new Registered($user));
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }
}
