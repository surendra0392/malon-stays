<?php

declare(strict_types=1);

namespace App\Actions\Financial;

use App\Enums\CommissionSnapshotStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\SettlementStatus;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\ProviderTransfer;
use Carbon\CarbonImmutable;

class UpdatePartnerSettlementTransferStatus
{
    /**
     * Call inside the transaction holding the settlement row lock.
     */
    public function execute(PartnerSettlement $settlement, CarbonImmutable $now, string $mode): void
    {
        if (! in_array($settlement->status, [SettlementStatus::Approved, SettlementStatus::TransferPending, SettlementStatus::Failed, SettlementStatus::Settled, SettlementStatus::OnHold, SettlementStatus::Reversed], true)) {
            return;
        }

        $previousStatus = $settlement->status;
        $held = $previousStatus === SettlementStatus::OnHold;
        $allItems = $settlement->items()->get();
        $hasNegativeItems = $allItems->contains(fn (PartnerSettlementItem $item): bool => $item->net_payable_minor < 0);
        $items = $allItems->filter(fn (PartnerSettlementItem $item): bool => $item->net_payable_minor > 0)->values();
        $transfers = $settlement->providerTransfers()->with('reversals')->latest('id')->lockForUpdate()->get();
        $latestByFunding = $transfers->unique(fn (ProviderTransfer $transfer): ?string => $transfer->fundingKey());
        $failed = $latestByFunding->first(fn (ProviderTransfer $transfer): bool => $transfer->status === ProviderTransferStatus::Failed);
        $isPartialReversal = static function (ProviderTransfer $transfer): bool {
            $raw = is_array($transfer->raw_response) ? $transfer->raw_response : [];
            if (($raw['transfer_status'] ?? $raw['status'] ?? null) === 'partially_reversed') {
                return true;
            }

            if (isset($raw['amount_reversed']) && (int) $raw['amount_reversed'] > 0 && (int) $raw['amount_reversed'] < $transfer->amount_minor) {
                return true;
            }

            $reversedMinor = (int) $transfer->reversals->where('status', 'processed')->sum('amount_minor');

            return $reversedMinor > 0 && $reversedMinor < $transfer->amount_minor;
        };
        $anyPartialReversal = $latestByFunding->contains($isPartialReversal);
        $anyReversedTransfer = $latestByFunding->contains(fn (ProviderTransfer $transfer): bool => $transfer->status === ProviderTransferStatus::Reversed);
        $hasValidProvenance = static fn (ProviderTransfer $transfer): bool => $transfer->gateway === 'cashfree'
            ? $transfer->hasCashfreeSplitProvenance($mode)
            : $transfer->hasRouteProvenance($mode);
        $hasValidProviderId = static fn (ProviderTransfer $transfer): bool => $transfer->gateway === 'cashfree'
            ? ProviderTransfer::isCashfreeTransferId($transfer->gateway_transfer_id)
            : ProviderTransfer::isRazorpayTransferId($transfer->gateway_transfer_id);

        $uncertain = $latestByFunding->contains(fn (ProviderTransfer $transfer): bool => $transfer->status === ProviderTransferStatus::Uncertain
            || ! $hasValidProvenance($transfer));
        $processed = $transfers->filter(fn (ProviderTransfer $transfer): bool => $transfer->status === ProviderTransferStatus::Processed
            && ! $isPartialReversal($transfer)
            && $hasValidProvenance($transfer)
            && $hasValidProviderId($transfer));
        $processedByFunding = $processed->keyBy(fn (ProviderTransfer $transfer): string => $transfer->fundingKey() ?? '');

        $hasReversedTargets = $items->isNotEmpty()
            ? $latestByFunding->count() === $items->count()
            : $latestByFunding->isNotEmpty();

        $allPayableFullyReversed = (! $held || $settlement->provider_status === 'partially_reversed')
            && ! $anyPartialReversal
            && ! $uncertain
            && $failed === null
            && $processed->isEmpty()
            && $hasReversedTargets
            && $latestByFunding->every(fn (ProviderTransfer $transfer): bool => $transfer->status === ProviderTransferStatus::Reversed
                && $hasValidProvenance($transfer));

        $isCleanZeroSettlement = ! $held
            && ! $hasNegativeItems
            && ! $anyReversedTransfer
            && ! $anyPartialReversal
            && $settlement->net_settlement_amount_minor === 0
            && $allItems->isNotEmpty()
            && $items->isEmpty()
            && $transfers->isEmpty();

        $paidInFull = $isCleanZeroSettlement || (
            ! $hasNegativeItems
            && ! $anyReversedTransfer
            && ! $anyPartialReversal
            && $items->isNotEmpty()
            && (! $held || $settlement->approved_at !== null)
            && $processed->count() === $items->count()
            && (int) $processed->sum('amount_minor') === $settlement->net_settlement_amount_minor
            && $items->every(fn (PartnerSettlementItem $item): bool => $processedByFunding->get($item->fundingKey() ?? '')?->amount_minor === $item->net_payable_minor)
        );

        $hasPartialBatchReversal = $anyPartialReversal || ($anyReversedTransfer && ! $allPayableFullyReversed);

        $status = match (true) {
            $allPayableFullyReversed => SettlementStatus::Reversed,
            $held && (! $paidInFull || $uncertain || $failed !== null || $anyReversedTransfer || $anyPartialReversal) => SettlementStatus::OnHold,
            $hasPartialBatchReversal => SettlementStatus::OnHold,
            $uncertain => SettlementStatus::TransferPending,
            $failed !== null => SettlementStatus::Failed,
            $paidInFull => SettlementStatus::Settled,
            default => SettlementStatus::TransferPending,
        };

        $completedAt = $held ? ($processed->max('processed_at') ?? $now) : $now;
        $latestProcessed = $processed->first();
        $firstTransfer = $transfers->first();
        $latestUtr = $processed->first(fn (ProviderTransfer $transfer): bool => filled($transfer->utr))?->utr;
        $resolvedGateway = $latestProcessed instanceof ProviderTransfer
            ? $latestProcessed->gateway
            : ($firstTransfer instanceof ProviderTransfer
                ? $firstTransfer->gateway
                : ($settlement->gateway ?: 'cashfree'));
        $resolvedTransferId = $latestProcessed instanceof ProviderTransfer
            ? ($latestProcessed->gateway_transfer_id ?? $settlement->provider_transfer_id)
            : $settlement->provider_transfer_id;

        $settlement->forceFill([
            'status' => $status,
            'gateway' => $resolvedGateway,
            'provider_transfer_id' => $resolvedTransferId,
            'provider_utr' => $latestUtr ?? $settlement->provider_utr,
            'transfer_initiated_at' => $settlement->transfer_initiated_at ?? ($transfers->isNotEmpty() ? $now : null),
            'settled_at' => match ($status) {
                SettlementStatus::Settled => $settlement->settled_at ?? $completedAt,
                SettlementStatus::Reversed => $settlement->settled_at,
                SettlementStatus::OnHold => $hasPartialBatchReversal ? $settlement->settled_at : ($held ? $settlement->settled_at : null),
                default => null,
            },
            'provider_status' => match ($status) {
                SettlementStatus::Reversed => 'reversed',
                SettlementStatus::Failed => 'failed',
                SettlementStatus::Settled => $transfers->isEmpty() ? null : 'processed',
                SettlementStatus::OnHold => match (true) {
                    $hasPartialBatchReversal => 'partially_reversed',
                    $processed->isNotEmpty() => 'partially_processed',
                    $uncertain => 'uncertain',
                    $failed !== null => 'failed',
                    default => 'pending',
                },
                default => $uncertain ? 'uncertain' : 'pending',
            },
            'failure_reason' => $uncertain ? null : $failed?->error_description,
        ])->save();

        if ($status === SettlementStatus::Settled || $previousStatus === SettlementStatus::Settled) {
            $commissionStatus = $status === SettlementStatus::Settled
                ? CommissionSnapshotStatus::Settled
                : CommissionSnapshotStatus::SettlementPending;

            $settlement->items()->with(['reservation', 'extension'])->get()->each(function (PartnerSettlementItem $item) use ($commissionStatus): void {
                if ($item->reservation_extension_id !== null) {
                    $item->extension?->forceFill(['commission_status' => $commissionStatus])->save();
                } else {
                    $item->reservation?->forceFill(['commission_status' => $commissionStatus])->save();
                }
            });
        }
    }
}
