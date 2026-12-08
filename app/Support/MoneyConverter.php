<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact monetary conversion between internal integer minor units (paise)
 * and major INR units (rupees) required by Cashfree Payments APIs.
 *
 * Uses integer division/modulo and strict decimal parsing to eliminate
 * IEEE-754 floating-point drift across bookings, refunds, and splits.
 */
final class MoneyConverter
{
    public static function paiseToRupeesString(int $amountMinor): string
    {
        if ($amountMinor < 0) {
            throw new InvalidArgumentException('Monetary amount in paise cannot be negative.');
        }

        $rupees = intdiv($amountMinor, 100);
        $paise = $amountMinor % 100;

        return sprintf('%d.%02d', $rupees, $paise);
    }

    public static function paiseToRupeesFloat(int $amountMinor): float
    {
        return (float) self::paiseToRupeesString($amountMinor);
    }

    public static function rupeesToPaise(int|float|string $amountMajor): int
    {
        if (is_int($amountMajor)) {
            if ($amountMajor < 0) {
                throw new InvalidArgumentException('Monetary amount in rupees cannot be negative.');
            }

            return $amountMajor * 100;
        }

        if (is_float($amountMajor)) {
            if (! is_finite($amountMajor) || $amountMajor < 0) {
                throw new InvalidArgumentException('Monetary amount in rupees must be a finite non-negative number.');
            }

            $normalized = number_format($amountMajor, 2, '.', '');
        } else {
            $normalized = trim($amountMajor);
            if ($normalized === '' || ! preg_match('/^\d+(?:\.\d{1,2})?$/D', $normalized)) {
                throw new InvalidArgumentException("Invalid INR decimal amount: {$amountMajor}");
            }
        }

        [$whole, $frac] = array_pad(explode('.', $normalized, 2), 2, '00');
        $fracPadded = str_pad(substr($frac, 0, 2), 2, '0', STR_PAD_RIGHT);

        return ((int) $whole * 100) + (int) $fracPadded;
    }

    public static function formatInr(int $amountMinor): string
    {
        return '₹'.number_format($amountMinor / 100, 2);
    }
}
