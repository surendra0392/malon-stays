<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class LogoutPortalGuard
{
    /**
     * Log out only the specified authentication guard without invalidating sibling portal guards.
     */
    public function execute(Request $request, string $guard, bool $cycleRememberToken = true): void
    {
        $authGuard = Auth::guard($guard);

        if (! $cycleRememberToken && $authGuard instanceof SessionGuard) {
            $authGuard->logoutCurrentDevice();
        } else {
            $authGuard->logout();
        }

        if ($guard === 'admin' && $request->hasSession()) {
            $request->session()->forget('admin_login');
        }

        if ($request->hasSession()) {
            $request->session()->regenerate(true);
        }
    }
}
