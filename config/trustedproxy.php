<?php

declare(strict_types=1);

$rawProxies = env('TRUSTED_PROXIES');

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Reverse proxy IP addresses/CIDRs (e.g. Cloudflare, Nginx, Load Balancer)
    | allowed to forward X-Forwarded-* client IP, host, and HTTPS protocol.
    | Empty values normalize to null so empty env vars never create wildcard trust.
    |
    */
    'proxies' => is_string($rawProxies) && trim($rawProxies) !== ''
        ? (in_array(trim($rawProxies), ['*', '**'], true)
            ? trim($rawProxies)
            : array_values(array_filter(array_map('trim', explode(',', $rawProxies)))))
        : null,
];
