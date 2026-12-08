<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Financial\ReleasePartnerSettlement;
use App\Enums\AdminRole;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\PartnerSettlement;
use App\Services\Payments\CashfreeEasySplitService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dispatches deferred Cashfree Easy Split execution after the provider's 2-minute post-payment stabilization delay.
 */
class DispatchDelayedCashfreeSplitJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $settlementId,
        public readonly ?int $initiatedByAdminId = null,
    ) {}

    public function handle(
        ReleasePartnerSettlement $releaseSettlement,
        CashfreeEasySplitService $easySplitService,
    ): void {
        if (! config('malon.settlements.enabled', false) || ! $easySplitService->canSplit()) {
            return;
        }

        /** @var PartnerSettlement|null $settlement */
        $settlement = PartnerSettlement::query()->find($this->settlementId);
        if (! $settlement instanceof PartnerSettlement) {
            return;
        }

        if (! in_array($settlement->status, [SettlementStatus::Approved, SettlementStatus::TransferPending], true)) {
            return;
        }

        $admin = $this->initiatedByAdminId !== null
            ? Admin::query()->whereKey($this->initiatedByAdminId)->where('is_active', true)->first()
            : null;

        if (! $admin instanceof Admin) {
            $admin = $settlement->approvedByAdmin()->where('is_active', true)->first();
        }

        if (! $admin instanceof Admin) {
            $admin = Admin::query()
                ->where('is_active', true)
                ->whereIn('role', [AdminRole::SuperAdmin->value, AdminRole::Finance->value])
                ->first();
        }

        if (! $admin instanceof Admin || ! $admin->hasPermission('settlements.release')) {
            Log::warning('Delayed Cashfree Easy Split skipped because no authorised active admin context exists.', [
                'settlement_id' => $this->settlementId,
            ]);

            return;
        }

        try {
            $releaseSettlement->execute($settlement, $admin);
        } catch (Throwable $exception) {
            Log::warning('Delayed Cashfree Easy Split dispatch encountered an error.', [
                'settlement_id' => $this->settlementId,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }
}
