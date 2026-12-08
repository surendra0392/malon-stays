<?php

declare(strict_types=1);

namespace App\Support;

final class WebPushEndpoint
{
    public static function isAllowed(string $endpoint): bool
    {
        if (filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($endpoint);

        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || ($parts['port'] ?? 443) !== 443
            || array_intersect_key($parts, array_flip(['user', 'pass', 'fragment'])) !== []) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');

        return in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com'], true)
            || str_ends_with($host, '.push.apple.com')
            || str_ends_with($host, '.notify.windows.com');
    }
}
