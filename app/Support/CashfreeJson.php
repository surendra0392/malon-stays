<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

/**
 * Lossless JSON parsing and canonical UUID idempotency utilities for Cashfree PG / Easy Split.
 *
 * Ensures large 64-bit numeric provider identifiers (beyond JS Number.MAX_SAFE_INTEGER and up to
 * 19+ digits) are never coerced to floats before becoming opaque strings, and normalizes arbitrary
 * domain idempotency references into deterministic RFC-4122 UUIDs required by Cashfree headers.
 */
final class CashfreeJson
{
    /**
     * Decode a Cashfree JSON payload with JSON_BIGINT_AS_STRING to preserve large provider IDs.
     *
     * @throws InvalidArgumentException
     */
    public static function decodeAssoc(string $body, string $context = 'Cashfree payload'): mixed
    {
        if (trim($body) === '') {
            throw new InvalidArgumentException("Empty {$context} body.");
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("Invalid {$context} JSON: {$exception->getMessage()}", 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException("Decoded {$context} must be a JSON object or array.");
        }

        return $decoded;
    }

    /**
     * Extract a lossless string identifier from JSON_BIGINT_AS_STRING-decoded values.
     *
     * Rejects floats so already-rounded identifiers never masquerade as exact strings.
     */
    public static function extractExactId(mixed $value): ?string
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed !== '' ? $trimmed : null;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            throw new InvalidArgumentException('Floating-point Cashfree identifier detected; lossless string or bigint encoding is required.');
        }

        return null;
    }

    /**
     * Derive a deterministic RFC-4122 UUID string from a domain operation key.
     *
     * Passes through an existing canonical UUID unchanged (lowercased); otherwise deterministically
     * maps scope + source key into a version-5-style RFC-4122 UUID so retries produce identical keys.
     */
    public static function deterministicUuid(string $namespaceScope, string $sourceKey): string
    {
        $trimmed = trim($sourceKey);
        if (Str::isUuid($trimmed)) {
            return strtolower($trimmed);
        }

        $hex = hash('sha256', "malonstays.cashfree.{$namespaceScope}.{$trimmed}");
        $bytes = substr($hex, 0, 32);

        $timeHi = (hexdec(substr($bytes, 12, 4)) & 0x0FFF) | 0x5000;
        $clockSeq = (hexdec(substr($bytes, 16, 4)) & 0x3FFF) | 0x8000;

        return sprintf(
            '%s-%s-%04x-%04x-%s',
            substr($bytes, 0, 8),
            substr($bytes, 8, 4),
            $timeHi,
            $clockSeq,
            substr($bytes, 20, 12),
        );
    }
}
