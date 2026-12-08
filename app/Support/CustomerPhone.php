<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CustomerPhone
{
    public static function indianMobileNumber(string $value): ?string
    {
        $phone = self::loginNumber($value);

        return $phone !== null && preg_match('/^[6-9][0-9]{9}$/D', $phone) === 1 ? $phone : null;
    }

    public static function normalize(string $value): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $value);

        return strlen($digits) === 12 && str_starts_with($digits, '91') ? substr($digits, 2) : $digits;
    }

    public static function loginNumber(string $value): ?string
    {
        if (preg_match('/^[+0-9\s()\-]+$/D', $value) !== 1) {
            return null;
        }

        $normalized = self::normalize($value);

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * Atomically normalize stored customer phone numbers, clearing non-phone junk values
     * and aborting without data loss if two user rows normalize to the same canonical phone.
     */
    public static function reconcileStoredPhones(): void
    {
        DB::transaction(function (): void {
            $ownersByPhone = [];
            $updates = [];

            foreach (DB::table('users')->whereNotNull('phone')->select('id', 'phone')->lazyById() as $user) {
                $canonical = self::loginNumber((string) $user->phone) ?: null;
                if ($canonical !== null && isset($ownersByPhone[$canonical])) {
                    throw new RuntimeException(
                        "Resolve the duplicate customer phone for user IDs {$ownersByPhone[$canonical]} and {$user->id} before enforcing uniqueness."
                    );
                }
                if ($canonical !== null) {
                    $ownersByPhone[$canonical] = $user->id;
                }
                if ($canonical !== $user->phone) {
                    $updates[$user->id] = $canonical;
                }
            }

            foreach ($updates as $id => $phone) {
                $attributes = $phone === null
                    ? ['phone' => null, 'phone_verified_at' => null]
                    : ['phone' => $phone];
                DB::table('users')->where('id', $id)->update($attributes);
            }
        });
    }
}
