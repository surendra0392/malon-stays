<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\PlatformSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Enforce the admin-controlled platform maintenance mode flag while keeping
 * administrator routes, health checks, and provider webhooks operational.
 */
class EnforcePlatformMaintenanceMode
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (
            $request->is('admin', 'admin/*', 'up', 'webhooks/*')
            || $request->routeIs('admin.*')
        ) {
            return $next($request);
        }

        try {
            $maintenanceEnabled = (bool) PlatformSetting::get('features.maintenance_mode', false);
        } catch (Throwable) {
            return $next($request);
        }

        if (! $maintenanceEnabled) {
            return $next($request);
        }

        $message = (string) PlatformSetting::get(
            'features.maintenance_message',
            'MalonStays is currently performing scheduled maintenance. We will be back shortly.',
        );

        if ($request->is('api/*') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
            return response()->json([
                'success' => false,
                'message' => $message,
                'error_code' => 'MAINTENANCE_MODE',
            ], 503, ['Retry-After' => '300']);
        }

        abort(503, $message);
    }
}
