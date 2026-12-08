<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Financial\ReconcilePartnerTransfer;
use App\Actions\Financial\ReleasePartnerSettlement;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Enums\AdminRole;
use App\Enums\ProviderTransferStatus;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\PartnerSettlement;
use App\Models\PaymentWebhookEvent;
use App\Models\ProviderTransfer;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class ReconcileSettlementTransfers extends Command
{
    protected $signature = 'malon:reconcile-settlements {--provider-id= : Cashfree split or legacy provider transfer ID to reconcile}';

    protected $description = 'Recover settlement webhooks and reconcile pending or held Cashfree Easy Split transfers without creating new splits.';

    public function handle(
        CashfreeEasySplitService $easySplitService,
        ReconcilePartnerTransfer $reconcileTransfer,
        ProcessCashfreeWebhookEvent $processCashfreeWebhook,
        ReleasePartnerSettlement $releaseSettlement,
    ): int {
        $mode = $easySplitService->credentialMode();
        if (! $easySplitService->canSplit() || $mode === null) {
            $this->error('Cashfree Easy Split credentials or activation flag for this environment are unavailable.');

            return self::FAILURE;
        }

        $providerId = $this->option('provider-id');
        if (is_string($providerId) && trim($providerId) !== '') {
            $attempt = ProviderTransfer::query()
                ->where('gateway', CashfreeGateway::GATEWAY_NAME)
                ->where('gateway_transfer_id', trim($providerId))
                ->first();

            $transfer = $attempt !== null
                ? $reconcileTransfer->lookupCashfree($attempt)
                : $reconcileTransfer->byProviderId(trim($providerId));

            if ($transfer === null || in_array($transfer->status, [ProviderTransferStatus::Pending, ProviderTransferStatus::Uncertain], true)) {
                $this->warn("Transfer {$providerId} is still awaiting provider confirmation.");

                return self::FAILURE;
            }

            $this->info("Transfer {$providerId} reconciled as {$transfer->status->value}.");

            return self::SUCCESS;
        }

        $attempts = ProviderTransfer::query()
            ->where('gateway', CashfreeGateway::GATEWAY_NAME)
            ->where('gateway_mode', $mode)
            ->where(function (Builder $query): void {
                $query->whereIn('status', [ProviderTransferStatus::Uncertain, ProviderTransferStatus::Pending])
                    ->orWhere(function (Builder $query): void {
                        $query->where('status', ProviderTransferStatus::Processed)
                            ->whereHas('settlement', fn (Builder $settlements) => $settlements->where('status', SettlementStatus::OnHold));
                    });
            });

        $unresolved = 0;
        foreach ($attempts->lazyById() as $attempt) {
            try {
                $result = $reconcileTransfer->lookupCashfree($attempt);
                if ($result === null || in_array($result->status, [ProviderTransferStatus::Pending, ProviderTransferStatus::Uncertain], true)) {
                    $unresolved++;
                    $this->warn("Transfer {$attempt->transfer_reference} is still awaiting Cashfree confirmation.");
                }
            } catch (Throwable $exception) {
                $unresolved++;
                $this->warn("Transfer {$attempt->transfer_reference} could not be reconciled.");
                report($exception);
            }
        }

        $events = PaymentWebhookEvent::query()
            ->where('gateway', CashfreeGateway::GATEWAY_NAME)
            ->whereIn('event_type', ProcessCashfreeWebhookEvent::SETTLEMENT_EVENTS)
            ->whereIn('status', ['received', 'failed', 'unresolved']);

        foreach ($events->lazyById() as $event) {
            try {
                if ($processCashfreeWebhook->replayStoredEvent($event) === 'unresolved') {
                    $unresolved++;
                    $this->warn("Webhook {$event->event_id} has an unresolved settlement.");
                }
            } catch (Throwable $exception) {
                $unresolved++;
                $this->warn("Webhook {$event->event_id} could not be reprocessed.");
                report($exception);
            }
        }

        $deferredSettlements = PartnerSettlement::query()
            ->where('status', SettlementStatus::TransferPending->value)
            ->where('provider_status', 'awaiting_split_delay')
            ->get();

        if ($deferredSettlements->isNotEmpty()) {
            $releaseAdmin = Admin::query()
                ->where('is_active', true)
                ->whereIn('role', [AdminRole::SuperAdmin->value, AdminRole::Finance->value])
                ->first();

            foreach ($deferredSettlements as $deferred) {
                $adminForSettlement = $deferred->approvedByAdmin()->where('is_active', true)->first() ?? $releaseAdmin;
                if (! $adminForSettlement instanceof Admin || ! $adminForSettlement->hasPermission('settlements.release')) {
                    $unresolved++;

                    continue;
                }

                try {
                    $updated = $releaseSettlement->execute($deferred, $adminForSettlement);
                    if ($updated->status === SettlementStatus::TransferPending && $updated->provider_status === 'awaiting_split_delay') {
                        $unresolved++;
                    }
                } catch (Throwable $exception) {
                    $unresolved++;
                    $this->warn("Deferred settlement {$deferred->settlement_reference} could not be released.");
                    report($exception);
                }
            }
        }

        $this->info("Cashfree Easy Split reconciliation completed with {$unresolved} unresolved results.");

        return $unresolved === 0 ? self::SUCCESS : self::FAILURE;
    }
}
