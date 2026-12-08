<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Owner;
use App\Models\User;
use App\Support\CustomerPhone;
use Illuminate\Console\Command;

class AuditOtpPhones extends Command
{
    protected $signature = 'auth:otp-phone-preflight';

    protected $description = 'Report OTP phone data conflicts without displaying account identifiers or modifying records';

    public function handle(): int
    {
        $rows = [];
        $hasConflicts = false;

        foreach (['Customer' => User::query(), 'Partner' => Owner::query()] as $role => $query) {
            $closed = 0;
            $missing = 0;
            $invalid = 0;
            $verified = 0;
            $unverified = 0;
            $normalizedDiffers = 0;
            $seen = [];

            foreach ($query->select(['id', 'phone', 'phone_verified_at', 'account_closed_at'])->lazyById() as $account) {
                if ($account->account_closed_at !== null) {
                    $closed++;

                    continue;
                }

                if ($account->phone === null || trim($account->phone) === '') {
                    $missing++;

                    continue;
                }

                $canonical = CustomerPhone::indianMobileNumber($account->phone);
                if ($canonical === null) {
                    $invalid++;

                    continue;
                }

                $normalizedDiffers += (int) ($canonical !== $account->phone);
                $seen[$canonical] = ($seen[$canonical] ?? 0) + 1;
                if ($account->phone_verified_at !== null) {
                    $verified++;
                } else {
                    $unverified++;
                }
            }

            $duplicates = count(array_filter($seen, fn (int $count): bool => $count > 1));
            $rows[] = [$role, $closed, $missing, $invalid, $normalizedDiffers, $duplicates, $verified, $unverified];
            $hasConflicts = $hasConflicts || $duplicates > 0 || $invalid > 0;
        }

        $this->table(['Role', 'Closed', 'Missing', 'Invalid', 'Different format', 'Duplicate groups', 'Verified valid', 'Unverified valid'], $rows);

        return $hasConflicts ? self::FAILURE : self::SUCCESS;
    }
}
