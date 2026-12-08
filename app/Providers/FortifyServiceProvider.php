<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\CustomerLoginResponse;
use App\Http\Responses\CustomerLogoutResponse;
use App\Http\Responses\CustomerRegisterResponse;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Support\CustomerPhone;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\RegisterResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponse::class, CustomerLoginResponse::class);
        $this->app->singleton(TwoFactorLoginResponse::class, CustomerLoginResponse::class);
        $this->app->singleton(LogoutResponse::class, CustomerLogoutResponse::class);
        $this->app->singleton(RegisterResponse::class, CustomerRegisterResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        Fortify::authenticateUsing(function (Request $request): ?User {
            $login = trim((string) ($request->input('email') ?? $request->input('phone') ?? $request->input('login') ?? ''));

            if ($login === '') {
                return null;
            }

            $phoneDigits = CustomerPhone::loginNumber($login);

            $user = User::query()
                ->where('email', strtolower($login))
                ->when(filled($phoneDigits), fn ($query) => $query->orWhere('phone', $phoneDigits))
                ->first();

            if ($user instanceof User && Hash::check((string) $request->input('password'), $user->password)) {
                return $user;
            }

            return null;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'otpEnabled' => OtpService::enabled('customer_login'),
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn (Request $request) => Inertia::render('auth/register', [
            'otpEnabled' => OtpService::enabled('customer_registration'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'initialReferralCode' => strtoupper(trim((string) ($request->query('ref') ?? $request->cookie('malon_referral_code') ?? ''))),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $login = trim((string) ($request->input('email') ?? $request->input('phone') ?? $request->input('login') ?? ''));
            $throttleKey = Str::transliterate(Str::lower($login).'|'.$request->ip());
            $maxAttempts = max(3, min(20, (int) PlatformSetting::get('security.max_login_attempts', 5)));
            $lockoutMinutes = max(5, min(120, (int) PlatformSetting::get('security.lockout_duration_minutes', 15)));

            return Limit::perMinutes($lockoutMinutes, $maxAttempts)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
