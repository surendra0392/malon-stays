<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\Enums\CaseStatus;
use App\Enums\RefundStatus;
use App\Enums\RelocationSubsidyStatus;
use App\Models\PlatformRelocationSubsidy;
use App\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class RelocationSettlementFunding
{
    public function requireSubsidy(Reservation $replacement, int $amount, string $currency, ?int $subsidyId = null): PlatformRelocationSubsidy
    {
        $subsidy = $replacement->is_relocated_replacement && $currency === 'INR'
            ? PlatformRelocationSubsidy::query()
                ->where('replacement_reservation_id', $replacement->id)
                ->where('source_reservation_id', $replacement->original_reservation_id)
                ->where('currency', $currency)
                ->where('subsidy_amount_minor', '>=', $amount)
                ->whereIn('status', $subsidyId === null
                    ? [RelocationSubsidyStatus::Approved]
                    : [RelocationSubsidyStatus::Approved, RelocationSubsidyStatus::Failed])
                ->when($subsidyId !== null, fn (Builder $query) => $query->whereKey($subsidyId))
                ->lockForUpdate()
                ->first()
            : null;

        if ($subsidy === null) {
            throw ValidationException::withMessages([
                'settlement' => "Booking {$replacement->booking_reference} needs an approved platform subsidy covering {$amount} minor.",
            ]);
        }

        return $subsidy;
    }

    public function assertSourceCleared(Reservation $replacement): void
    {
        if (! $replacement->is_relocated_replacement) {
            return;
        }

        $source = $replacement->originalReservation()->lockForUpdate()->first();

        if ($source === null || $source->requires_refund_review
            || $source->cases()->whereNotIn('status', [CaseStatus::Resolved, CaseStatus::Closed])->lockForUpdate()->exists()
            || $source->refunds()->where(function (Builder $query): void {
                $query->whereIn('status', [
                    RefundStatus::Requested, RefundStatus::Approved, RefundStatus::Pending, RefundStatus::Processing, RefundStatus::Uncertain,
                ])->orWhere(fn (Builder $failed) => $failed->where('status', RefundStatus::Failed)->whereNull('gateway_refund_id'));
            })->lockForUpdate()->exists()) {
            throw ValidationException::withMessages([
                'settlement' => "Original booking for {$replacement->booking_reference} still requires customer protection or refund review.",
            ]);
        }
    }
}
