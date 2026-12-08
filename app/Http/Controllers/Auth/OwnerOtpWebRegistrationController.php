<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Owner\Auth\RegisterOwner;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Auth\RegisteredOwnerController;
use App\Http\Requests\Owner\Auth\RegisterRequest;
use App\Services\Auth\OtpService;
use App\Support\CustomerPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OwnerOtpWebRegistrationController extends Controller
{
    public function __construct(private readonly OtpService $otpService) {}

    public function requestOtp(Request $request): RedirectResponse
    {
        if (! (bool) config('malon.otp.enabled', false) || ! (bool) config('malon.otp.partner_registration_enabled', false)) {
            return back()->withErrors(['phone' => 'Partner OTP registration is disabled.']);
        }

        $validated = $request->validate(['phone' => ['required', 'string']]);

        $phone = CustomerPhone::loginNumber($validated['phone']);
        if ($phone === null || preg_match('/^[6-9][0-9]{9}$/D', $phone) !== 1) {
            return back()->withErrors(['phone' => 'Invalid mobile number.']);
        }

        session()->forget(['otp_owner_reg_token', 'otp_owner_reg_challenge_id', 'otp_owner_reg_phone']);

        try {
            $challenge = $this->otpService->requestChallenge(
                purpose: 'partner_registration',
                role: 'partner',
                phone: $phone,
                ipAddress: $request->ip(),
            );
            session(['otp_owner_reg_challenge_id' => $challenge->reference, 'otp_owner_reg_phone' => $phone]);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['phone' => $e->getMessage()]);
        }

        return back()->with('status', 'OTP sent successfully.');
    }

    public function verifyOtp(Request $request): RedirectResponse
    {
        if (! (bool) config('malon.otp.enabled', false) || ! (bool) config('malon.otp.partner_registration_enabled', false)) {
            return back()->withErrors(['code' => 'Partner OTP registration is disabled.']);
        }

        $validated = $request->validate(['code' => ['required', 'string', 'size:6']]);

        $challengeId = (string) session('otp_owner_reg_challenge_id', '');
        $phone = (string) session('otp_owner_reg_phone', '');

        if ($challengeId === '' || $phone === '') {
            return back()->withErrors(['code' => 'No OTP request found.']);
        }

        $verified = $this->otpService->verifyChallenge(
            challengeId: $challengeId,
            code: $validated['code'],
            purpose: 'partner_registration',
            phone: $phone,
        );

        if (! $verified) {
            return back()->withErrors(['code' => 'Invalid or expired OTP.']);
        }

        $regToken = $this->otpService->issueRegistrationGrant($challengeId, 'partner');
        if ($regToken === null) {
            return back()->withErrors(['code' => 'Invalid or expired OTP.']);
        }

        session(['otp_owner_reg_token' => $regToken]);
        session()->forget(['otp_owner_reg_challenge_id', 'otp_owner_reg_phone']);

        return back()->with('status', 'Phone verified. Complete your registration.');
    }

    public function completeRegistration(RegisterRequest $request, RegisterOwner $registerOwner, RegisteredOwnerController $controller): RedirectResponse
    {
        abort_unless(OtpService::enabled('partner_registration'), 404);

        return $controller->store($request, $registerOwner);
    }
}
