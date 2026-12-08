<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

final class NotificationActionUrl
{
    /**
     * Normalize stored notification data so internal action links match the active application origin.
     *
     * @return array<string, mixed>
     */
    public static function normalizeData(mixed $data, Request $request): array
    {
        if (! is_array($data)) {
            return [];
        }

        if (array_key_exists('action_url', $data)) {
            $data['action_url'] = self::normalizeForRequest($data['action_url'], $request);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    public static function normalizeForRequest(mixed $actionUrl, Request $request): ?string
    {
        if (! is_string($actionUrl)) {
            return null;
        }

        $trimmed = trim($actionUrl);
        if ($trimmed === '' || str_starts_with($trimmed, '//')) {
            return null;
        }

        if (str_starts_with($trimmed, '/')) {
            return $trimmed;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $configuredHost = parse_url((string) config('app.url', ''), PHP_URL_HOST);
        $internalHosts = array_filter([
            is_string($configuredHost) ? strtolower($configuredHost) : null,
            strtolower($request->getHost()),
            'malon.test',
            'malonstays.com',
            'www.malonstays.com',
            'staging.malonstays.com',
            'malonstays.in',
            'www.malonstays.in',
            'malon.test',
            'malon.com',
            'localhost',
            '127.0.0.1',
        ]);

        if (! in_array($host, $internalHosts, true)) {
            return $trimmed;
        }

        $path = (string) ($parts['path'] ?? '/');
        if ($path === '' || ! str_starts_with($path, '/')) {
            $path = '/'.ltrim($path, '/');
        }

        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#'.$parts['fragment'] : '';

        return $path.$query.$fragment;
    }
}
