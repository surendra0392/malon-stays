<?php

declare(strict_types=1);

namespace App\Actions\Financial;

use App\Enums\CaseStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Financial\RelocationSettlementFunding;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Payments\CashfreeEasySplitService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovePartnerSettlement
{
    public function __construct(
        private readonly FinancialLedgerService $ledgerService,
        private readonly RelocationSettlementFunding $relocationFunding,
    ) {}

    public function execute(PartnerSettlement $settlement, Admin $admin): PartnerSettlement
    {
        abort_unless($admin->hasPermission('settlements.manage'), 403);

        return DB::transaction(function () use ($settlement, $admin): PartnerSettlement {
            /** @var PartnerSettlement $locked */
            $locked = PartnerSettlement::query()->whereKey($settlement->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [SettlementStatus::Draft, SettlementStatus::PendingApproval], true)) {
                throw ValidationException::withMessages([
                    'settlement' => 'Only draft or pending-approval settlements can be approved.',
                ]);
            }

            $items = $locked->items()->lockForUpdate()->get();
            if ($items->isEmpty() && $locked->net_settlement_amount_minor > 0) {
                throw ValidationException::withMessages([
                    'settlement' => 'Settlement has no items matching its net payable amount.',
                ]);
            }

            if ($items->contains(fn (PartnerSettlementItem $item): bool => $item->net_payable_minor < 0)) {
                throw ValidationException::withMessages([
                    'settlement' => 'Settlement contains negative line balances and requires manual Finance adjustment before approval.',
                ]);
            }

            $payableItems = $items->filter(fn (PartnerSettlementItem $item): bool => $item->net_payable_minor > 0)->values();
            if ((int) $payableItems->sum('net_payable_minor') !== $locked->net_settlement_amount_minor) {
                throw ValidationException::withMessages([
                    'settlement' => 'Sum of payable settlement items differs from the net settlement amount.',
                ]);
            }

            if ($payableItems->pluck('reservation_payment_id')->filter()->duplicates()->isNotEmpty()
                || $payableItems->contains(fn (PartnerSettlementItem $item): bool => $item->platform_relocation_subsidy_id !== null)) {
                throw ValidationException::withMessages([
                    'settlement' => 'Each payable settlement item must reference a distinct captured reservation payment.',
                ]);
            }

            $reservations = Reservation::query()
                ->whereKey($payableItems->pluck('reservation_id')->filter()->unique()->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($payableItems as $item) {
                $reservation = $reservations->get($item->reservation_id);
                if ($reservation === null
                    || $reservation->status !== ReservationStatus::Confirmed
                    || $reservation->requires_refund_review
                    || $reservation->isCheckedInPendingCheckOut()
                    || $reservation->isNoShow()
                    || $reservation->isFulfillmentReviewRequired()
                    || $reservation->cases()
                        ->whereNotIn('status', [CaseStatus::Resolved->value, CaseStatus::Closed->value])
                        ->lockForUpdate()
                        ->exists()
                    || $reservation->extensions()
                        ->whereIn('status', [
                            ReservationExtensionStatus::AwaitingPayment->value,
                            ReservationExtensionStatus::RequiresReconciliation->value,
                        ])
                        ->lockForUpdate()
                        ->exists()
                    || $reservation->refunds()
                        ->where(function ($q): void {
                            $q->whereIn('status', [
                                RefundStatus::Requested->value,
                                RefundStatus::Approved->value,
                                RefundStatus::Pending->value,
                                RefundStatus::Uncertain->value,
                                RefundStatus::Processing->value,
                            ])->orWhere(function ($legacyFailed): void {
                                $legacyFailed->where('status', RefundStatus::Failed->value)
                                    ->whereNull('gateway_refund_id');
                            });
                        })
                        ->lockForUpdate()
                        ->exists()) {
                    throw ValidationException::withMessages([
                        'settlement' => "Reservation {$item->reservation_id} has an unresolved fulfillment state (pending check-out, no-show, or review hold), customer protection case, refund review, or non-confirmed status and cannot be approved for payout.",
                    ]);
                }

                $this->relocationFunding->assertSourceCleared($reservation);
                $payment = $item->reservation_payment_id === null ? null : ReservationPayment::query()
                    ->whereKey($item->reservation_payment_id)->lockForUpdate()->first();

                $fundingReservationId = $reservation->is_relocated_replacement
                    ? $reservation->original_reservation_id
                    : $reservation->id;
                if (($payment === null && (! $reservation->is_relocated_replacement || $item->reservation_payment_id !== null))
                    || ($payment !== null && ($payment->reservation_id !== $fundingReservationId
                    || ($item->reservation_extension_id !== null && $payment->reservation_extension_id !== $item->reservation_extension_id)
                    || ! in_array($payment->status, [PaymentStatus::Captured, PaymentStatus::PartiallyRefunded], true)
                    || strtoupper((string) $payment->currency) !== strtoupper((string) $locked->currency)))) {
                    throw ValidationException::withMessages([
                        'settlement' => "Payment for reservation {$item->reservation_id} is not an eligible captured payment in {$locked->currency}.",
                    ]);
                }

                $available = $this->availablePaymentFunds($payment);
                if ($item->net_payable_minor > $available) {
                    if (! $reservation->is_relocated_replacement) {
                        throw ValidationException::withMessages([
                            'settlement' => "Insufficient captured payment funds on payment {$payment?->id} to cover net payable {$item->net_payable_minor} (platform discount or refund shortfall requires Finance funding resolution).",
                        ]);
                    }

                    $subsidyAmount = max(CashfreeEasySplitService::MINIMUM_SPLIT_MINOR, $item->net_payable_minor - $available);
                    $paymentAmount = $item->net_payable_minor - $subsidyAmount;
                    if ($paymentAmount > 0 && $paymentAmount < CashfreeEasySplitService::MINIMUM_SPLIT_MINOR) {
                        $subsidyAmount = $item->net_payable_minor;
                        $paymentAmount = 0;
                    }

                    if ($paymentAmount < 0) {
                        throw ValidationException::withMessages(['settlement' => 'The relocation payable is below Cashfree Easy Split’s minimum transfer amount.']);
                    }

                    $subsidy = $this->relocationFunding->requireSubsidy($reservation, $subsidyAmount, $locked->currency);
                    $item->update([
                        'gross_amount_minor' => $item->gross_amount_minor - $subsidyAmount,
                        'net_payable_minor' => $paymentAmount,
                    ]);
                    $locked->items()->create([
                        'reservation_id' => $reservation->id,
                        'platform_relocation_subsidy_id' => $subsidy->id,
                        'item_type' => SettlementItemType::RelocationAdjustment,
                        'gross_amount_minor' => $subsidyAmount,
                        'net_payable_minor' => $subsidyAmount,
                        'notes' => "Platform subsidy {$subsidy->subsidy_reference}",
                    ]);
                }
            }

            $now = CarbonImmutable::now();

            $locked->forceFill([
                'status' => SettlementStatus::Approved,
                'approved_by_admin_id' => $admin->id,
                'approved_at' => $now,
            ])->save();

            // Post balanced journal entries
            $this->ledgerService->recordSettlementApproved($locked);

            $approved = $locked;
            $approved->loadMissing('owner');
            if ($approved->owner !== null) {
                app(NotificationDispatcher::class)->dispatch(
                    eventType: 'partner.settlement_available',
                    recipients: $approved->owner,
                    variables: [
                        'owner_name' => $approved->owner->name,
                        'settlement_reference' => $approved->settlement_reference,
                        'amount' => '₹'.number_format($approved->net_settlement_amount_minor / 100, 2),
                        'period_start' => $approved->period_start->format('d M Y'),
                        'period_end' => $approved->period_end->format('d M Y'),
                        'action_url' => route('owner.settlements.show', $approved),
                    ],
                    related: $approved,
                    relatedReference: $approved->settlement_reference,
                    idempotencySeed: 'settlement_available_'.$approved->id
                );
            }

            return $approved;
        }, 3);
    }

    private function availablePaymentFunds(?ReservationPayment $payment): int
    {
        if ($payment === null) {
            return 0;
        }

        $priorTransfers = (int) ProviderTransfer::query()->where('reservation_payment_id', $payment->id)
            ->whereIn('status', [ProviderTransferStatus::Processed, ProviderTransferStatus::Pending, ProviderTransferStatus::Uncertain])
            ->lockForUpdate()->pluck('amount_minor')->sum();
        $refunds = (int) $payment->refunds()->whereNotIn('status', [RefundStatus::Failed, 'cancelled'])
            ->lockForUpdate()->pluck('amount_minor')->sum();

        return max(0, $payment->amount_minor - $priorTransfers - $refunds);
    }
}
