<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Payments\ReconcileExpiredExtensions;
use App\Actions\Payments\ReconcileExpiredReservations;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ExpireUnpaidReservationsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'malon:expire-reservations';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reconcile and expire unpaid reservations whose checkout deadline has passed.';

    /**
     * Execute the console command.
     */
    public function handle(ReconcileExpiredReservations $reconciler, ReconcileExpiredExtensions $extensionReconciler): int
    {
        $start = microtime(true);
        $results = $reconciler->execute();
        $extResults = $extensionReconciler->execute();
        $durationMs = (int) round((microtime(true) - $start) * 1000);

        Cache::put('malon:heartbeat:expire-reservations', [
            'last_run_at' => CarbonImmutable::now('Asia/Kolkata')->toIso8601String(),
            'status' => 'success',
            'duration_ms' => $durationMs,
            'details' => array_merge($results, ['extensions' => $extResults]),
        ], now()->addDays(7));

        $this->info("Expired: {$results['expired']}, Confirmed: {$results['confirmed']}, Errors: {$results['errors']} | Extensions Expired: {$extResults['expired']}, Confirmed: {$extResults['confirmed']}, Reconciliation: {$extResults['reconciliation']}, Errors: {$extResults['errors']}");

        return self::SUCCESS;
    }
}
