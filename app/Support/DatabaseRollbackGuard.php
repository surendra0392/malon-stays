<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Enforces non-destructive rollback protections for consolidated baseline migrations
 * and critical Cashfree/financial records across environments.
 */
final class DatabaseRollbackGuard
{
    /**
     * Assert that dropping financial/Cashfree tables or columns is safe.
     *
     * Checks all 8 protected financial dimensions:
     * payment sessions/orders/provider payment IDs, webhook audit records,
     * refunds & automatic refunds, vendor IDs, settlements & bank UTRs,
     * settlement items, provider transfers, and financial ledger entries.
     *
     * @param  list<string>  $tables
     */
    public static function assertSafeToRollbackFinancial(string $domain, array $tables): void
    {
        if (self::allowDestructiveFinancialOverride()) {
            return;
        }

        if (app()->environment('production')) {
            throw new RuntimeException(
                "Refusing destructive rollback of [{$domain}] schema in production environment. "
                .'Use a forward corrective migration instead.'
            );
        }

        $blockingCounts = self::collectProtectedFinancialCounts($tables);

        if ($blockingCounts !== []) {
            throw new RuntimeException(
                "Refusing destructive rollback of [{$domain}] schema while protected Cashfree/financial records exist ("
                .implode(', ', $blockingCounts)
                .'). Archive/migrate records or set MALON_ALLOW_DESTRUCTIVE_CASHFREE_ROLLBACK=true explicitly.'
            );
        }

        self::assertSafeToRollbackBaseline($domain, $tables);
    }

    /**
     * Assert that dropping ordinary baseline domain tables is safe.
     *
     * Allows empty pre-transaction rollbacks and disposable test database rollbacks,
     * while blocking accidental destructive rollback on populated non-disposable schemas.
     *
     * @param  list<string>  $tables
     */
    public static function assertSafeToRollbackBaseline(string $domain, array $tables): void
    {
        if (self::allowDestructiveBaselineOverride()) {
            return;
        }

        if (app()->environment('production')) {
            throw new RuntimeException(
                "Refusing destructive rollback of baseline domain [{$domain}] in production environment."
            );
        }

        if (self::isDisposableTestDatabase()) {
            return;
        }

        $populated = [];
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $count = DB::table($table)->count();
            if ($count > 0) {
                $populated[] = "{$table}={$count}";
            }
        }

        if ($populated !== []) {
            throw new RuntimeException(
                "Refusing destructive rollback of populated baseline domain [{$domain}] ("
                .implode(', ', $populated)
                .'). Restore from backup or set MALON_ALLOW_DESTRUCTIVE_BASELINE_ROLLBACK=true explicitly.'
            );
        }
    }

    /**
     * Guard baseline migration #1 against executing on an already-populated unadopted database.
     */
    public static function assertNotUnadoptedPopulatedDatabase(): void
    {
        if (Schema::hasTable('users') || Schema::hasTable('reservations')) {
            throw new RuntimeException(
                'Detected an existing unadopted MalonStays database schema. '
                .'Do not run ordinary migrations directly on a pre-baseline database. '
                .'Run `php artisan malon:database:adopt-baseline --dry-run` first.'
            );
        }
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    private static function collectProtectedFinancialCounts(array $tables): array
    {
        $tableSet = array_flip($tables);
        $blockingCounts = [];

        if (isset($tableSet['reservation_payments']) && Schema::hasTable('reservation_payments')) {
            $count = DB::table('reservation_payments')
                ->where(static function ($q): void {
                    $q->where('gateway', 'cashfree')
                        ->orWhereNotNull('payment_session_id')
                        ->orWhereNotNull('provider_order_reference')
                        ->orWhereNotNull('gateway_payment_id');
                })
                ->count();
            if ($count > 0) {
                $blockingCounts[] = "reservation_payments={$count}";
            }
        }

        if (isset($tableSet['payment_webhook_events']) && Schema::hasTable('payment_webhook_events')) {
            $count = DB::table('payment_webhook_events')
                ->where(static function ($q): void {
                    $q->where('gateway', 'cashfree')
                        ->orWhereNotNull('payload_hash');
                })
                ->count();
            if ($count > 0) {
                $blockingCounts[] = "payment_webhook_events={$count}";
            }
        }

        if (isset($tableSet['reservation_refunds']) && Schema::hasTable('reservation_refunds')) {
            $count = DB::table('reservation_refunds')
                ->where(static function ($q): void {
                    $q->where('gateway', 'cashfree')
                        ->orWhereNotNull('provider_refund_reference')
                        ->orWhereNotNull('gateway_refund_id')
                        ->orWhereNotNull('refund_arn')
                        ->orWhereNull('initiated_by_admin_id')
                        ->orWhere('refund_source', '!=', 'admin_initiated');
                })
                ->count();
            if ($count > 0) {
                $blockingCounts[] = "reservation_refunds={$count}";
            }
        }

        if (isset($tableSet['owner_financial_profiles']) && Schema::hasTable('owner_financial_profiles')) {
            $count = DB::table('owner_financial_profiles')
                ->whereNotNull('cashfree_vendor_id')
                ->count();
            if ($count > 0) {
                $blockingCounts[] = "owner_financial_profiles={$count}";
            }
        }

        if (isset($tableSet['partner_settlements']) && Schema::hasTable('partner_settlements')) {
            $count = DB::table('partner_settlements')
                ->where(static function ($q): void {
                    $q->where('gateway', 'cashfree')
                        ->orWhereNotNull('provider_utr')
                        ->orWhereNotNull('provider_transfer_id');
                })
                ->count();
            if ($count > 0) {
                $blockingCounts[] = "partner_settlements={$count}";
            }
        }

        if (isset($tableSet['partner_settlement_items']) && Schema::hasTable('partner_settlement_items')) {
            $count = DB::table('partner_settlement_items')
                ->whereNotNull('platform_relocation_subsidy_id')
                ->count();
            if ($count > 0) {
                $blockingCounts[] = "partner_settlement_items={$count}";
            }
        }

        if (isset($tableSet['provider_transfers']) && Schema::hasTable('provider_transfers')) {
            $count = DB::table('provider_transfers')
                ->where(static function ($q): void {
                    $q->where('gateway', 'cashfree')
                        ->orWhereNotNull('provider_settlement_id')
                        ->orWhereNotNull('utr')
                        ->orWhereNotNull('platform_relocation_subsidy_id');
                })
                ->count();
            if ($count > 0) {
                $blockingCounts[] = "provider_transfers={$count}";
            }
        }

        if (isset($tableSet['financial_ledger_entries']) && Schema::hasTable('financial_ledger_entries')) {
            $count = DB::table('financial_ledger_entries')->count();
            if ($count > 0) {
                $blockingCounts[] = "financial_ledger_entries={$count}";
            }
        }

        return $blockingCounts;
    }

    private static function allowDestructiveFinancialOverride(): bool
    {
        return (bool) config('cashfree.allow_destructive_rollback', false)
            || (bool) config('app.allow_destructive_financial_rollback', false);
    }

    private static function allowDestructiveBaselineOverride(): bool
    {
        return self::allowDestructiveFinancialOverride()
            || (bool) config('malon.database.allow_destructive_baseline_rollback', false);
    }

    private static function isDisposableTestDatabase(): bool
    {
        if (! app()->environment('testing')) {
            return false;
        }

        $driver = DB::getDriverName();
        $database = (string) DB::connection()->getDatabaseName();

        if ($driver === 'sqlite') {
            return $database === ':memory:' || str_contains($database, 'test') || str_contains($database, 'tmp');
        }

        return str_ends_with($database, '_test') || str_contains($database, 'baseline');
    }
}
