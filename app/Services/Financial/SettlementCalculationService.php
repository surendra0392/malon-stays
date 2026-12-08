<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\Enums\CaseStatus;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Owner;
use App\Models\PartnerSettlementItem;
use App\Models\PlatformSetting;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SettlementCalculationService
{
    public function __construct(
        private readonly StayTimingPolicy $timingPolicy,
        private readonly CommissionCalculationService $commissionService,
        private readonly TaxCalculationService $taxService,
    ) {}

    /**
     * @return Collection<int, Reservation>
     */
    public function getEligibleReservations(Owner $owner, ?CarbonImmutable $asOf = null): Collection
    {
        $now = $asOf ?? CarbonImmutable::now($this->timingPolicy->timezone());
        $holdHours = (int) (PlatformSetting::get('financial.hold_interval_hours') ?? config('malon.settlements.hold_interval_hours', 24));

        // Fetch properties belonging to owner
        $propertyIds = $owner->properties()->pluck('id');
        if ($propertyIds->isEmpty()) {
            return collect();
        }

        /** @var Collection<int, Reservation> $reservations */
        $reservations = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed)
            ->where('requires_refund_review', false)
            ->where(function (Builder $query): void {
                $query->whereNull('fulfillment_status')
                    ->orWhereNotIn('fulfillment_status', [
                        ReservationFulfillmentStatus::CheckedIn->value,
                        ReservationFulfillmentStatus::NoShow->value,
                        ReservationFulfillmentStatus::ReviewRequired->value,
                    ]);
            })
            ->where(function (Builder $query): void {
                $query->whereNull('checked_in_at')
                    ->orWhereNotNull('checked_out_at');
            })
            ->where(function (Builder $query): void {
                $query->whereHas('payments', function (Builder $payQuery): void {
                    $payQuery->whereIn('status', [PaymentStatus::Captured, PaymentStatus::PartiallyRefunded]);
                })->orWhere('is_relocated_replacement', true)
                    ->orWhere(function (Builder $zeroPayQuery): void {
                        $zeroPayQuery->where('total_amount_minor', 0)
                            ->whereRaw('COALESCE(original_amount_minor, 0) > COALESCE(coupon_property_share_minor, 0)');
                    });
            })
            ->where(function (Builder $query): void {
                $query->where('is_relocated_replacement', false)
                    ->orWhereHas('originalReservation', function (Builder $source): void {
                        $source->whereDoesntHave('refunds', fn (Builder $refunds) => $refunds->whereIn('status', [
                            RefundStatus::Requested, RefundStatus::Approved, RefundStatus::Pending, RefundStatus::Processing, RefundStatus::Uncertain,
                        ]))->whereDoesntHave('cases', fn (Builder $cases) => $cases->whereNotIn('status', [CaseStatus::Resolved, CaseStatus::Closed]));
                    });
            })
            // Exclude reservations with active awaiting-payment or reconciliation extensions
            ->whereDoesntHave('extensions', function (Builder $query): void {
                $query->whereIn('status', [
                    ReservationExtensionStatus::AwaitingPayment->value,
                    ReservationExtensionStatus::RequiresReconciliation->value,
                ]);
            })
            // Include reservations with EITHER an unsettled base booking OR an unsettled confirmed extension
            ->where(function (Builder $query): void {
                $query->whereDoesntHave('settlementItems', function (Builder $itemQuery): void {
                    $itemQuery->whereNull('reservation_extension_id')
                        ->whereHas('settlement', function (Builder $subQuery): void {
                            $subQuery->whereNotIn('status', [SettlementStatus::Cancelled, SettlementStatus::Failed]);
                        });
                })->orWhereHas('confirmedExtensions', function (Builder $extQuery): void {
                    $extQuery->whereDoesntHave('settlementItems', function (Builder $itemQuery): void {
                        $itemQuery->whereHas('settlement', function (Builder $subQuery): void {
                            $subQuery->whereNotIn('status', [SettlementStatus::Cancelled, SettlementStatus::Failed]);
                        });
                    });
                });
            })
            // Exclude reservations with pending or unresolved refunds
            ->whereDoesntHave('refunds', function (Builder $query): void {
                $query->where(function (Builder $refundQuery): void {
                    $refundQuery->whereIn('status', [
                        RefundStatus::Requested,
                        RefundStatus::Approved,
                        RefundStatus::Pending,
                        RefundStatus::Uncertain,
                        RefundStatus::Processing,
                    ])->orWhere(function (Builder $legacyFailed): void {
                        $legacyFailed->where('status', RefundStatus::Failed)
                            ->whereNull('gateway_refund_id');
                    });
                });
            })
            // Exclude reservations with open customer protection cases
            ->whereDoesntHave('cases', function (Builder $query): void {
                $query->whereNotIn('status', [CaseStatus::Resolved, CaseStatus::Closed]);
            })
            ->with([
                'payments.refunds',
                'refunds.payment',
                'cases',
                'property',
                'originalReservation.payments.refunds',
                'settlementItems.settlement',
                'confirmedExtensions.payments.refunds',
            ])
            ->get();

        // Filter by StayTimingPolicy standard checkout time (08:00 AM IST) using effective checkout date + hold hours
        return $reservations->filter(function (Reservation $reservation) use ($now, $holdHours): bool {
            // Exclude paid reservations where combined captured value has been fully refunded
            $processedRefunds = (int) $reservation->refunds
                ->where('status', RefundStatus::Processed)
                ->sum('amount_minor');

            $combinedTotal = $reservation->combinedTotalAmountMinor();
            if ($combinedTotal > 0 && $processedRefunds >= $combinedTotal) {
                return false;
            }

            $checkoutDate = $reservation->effectiveCheckoutDate();
            $checkoutTime = $this->timingPolicy->getStandardCheckOutTime(); // e.g. "08:00"
            [$hour, $minute] = explode(':', $checkoutTime);

            $checkoutTimestamp = CarbonImmutable::parse($checkoutDate->toDateString(), $this->timingPolicy->timezone())
                ->setHour((int) $hour)
                ->setMinute((int) $minute)
                ->setSecond(0);

            $eligibleAfter = $checkoutTimestamp->addHours($holdHours);

            return $now->greaterThanOrEqualTo($eligibleAfter);
        })->values();
    }

    /**
     * @param  Collection<int, Reservation>  $reservations
     * @return array{
     *     currency: string,
     *     gross_booking_value_minor: int,
     *     commission_amount_minor: int,
     *     commission_tax_amount_minor: int,
     *     statutory_deductions_minor: int,
     *     refund_adjustments_minor: int,
     *     relocation_adjustments_minor: int,
     *     other_adjustments_minor: int,
     *     net_settlement_amount_minor: int,
     *     payable_items_total_minor: int,
     *     negative_items_deficit_minor: int,
     *     platform_discount_total_minor: int,
     *     payment_funding_shortfall_minor: int,
     *     items: list<array<string, mixed>>,
     *     tax_review_required: bool,
     *     tax_review_reasons: list<string>,
     *     funding_review_required: bool,
     *     funding_review_reasons: list<string>,
     * }
     */
    public function calculateSettlementSummary(
        Owner $owner,
        Collection $reservations,
        ?CarbonImmutable $periodEnd = null,
    ): array {
        $profile = $owner->financialProfile;
        $date = $periodEnd ?? CarbonImmutable::now($this->timingPolicy->timezone());

        $currency = 'INR';
        $grossTotal = 0;
        $commissionTotal = 0;
        $commissionTaxTotal = 0;
        $statutoryTotal = 0;
        $refundTotal = 0;
        $payableItemsTotal = 0;
        $negativeItemsDeficitTotal = 0;
        $platformDiscountTotal = 0;
        $paymentFundingShortfallTotal = 0;
        $items = [];
        $taxReasons = [];
        $fundingReasons = [];

        $taxEval = $this->taxService->evaluateTaxes($owner, $profile, 0, $date);
        $taxReviewRequired = $taxEval['is_tax_review_required'];
        if ($taxEval['tax_review_reason'] !== null) {
            $taxReasons[] = $taxEval['tax_review_reason'];
        }

        foreach ($reservations as $reservation) {
            $reservation->loadMissing([
                'settlementItems.settlement',
                'confirmedExtensions.payments.refunds',
                'payments.refunds',
                'refunds.payment',
                'originalReservation.payments.refunds',
                'property',
            ]);

            $resCurrency = strtoupper(trim((string) ($reservation->currency_code ?: 'INR')));
            if ($resCurrency !== '') {
                $currency = $resCurrency;
            }

            $hasSettledBase = $reservation->settlementItems->contains(
                static fn (PartnerSettlementItem $item): bool => $item->reservation_extension_id === null
                    && ! in_array($item->settlement->status, [SettlementStatus::Cancelled, SettlementStatus::Failed], true),
            );

            if (! $hasSettledBase) {
                // Snapshot commission if not yet snapshotted
                if ($reservation->commission_amount_minor === null) {
                    $reservation = $this->commissionService->snapshotCommissionOnReservation($reservation);
                }

                $bookingGross = ($reservation->original_amount_minor !== null && $reservation->original_amount_minor > 0)
                    ? max(0, $reservation->original_amount_minor - ($reservation->coupon_property_share_minor ?? 0))
                    : $reservation->total_amount_minor;
                $commAmount = $reservation->commission_amount_minor ?? 0;
                $commTax = $reservation->commission_tax_amount_minor ?? 0;

                /** @var ReservationPayment|null $payment */
                $fundingReservation = $reservation->is_relocated_replacement ? $reservation->originalReservation : $reservation;
                $payment = $fundingReservation?->payments->first(function (ReservationPayment $payment): bool {
                    return ! $payment->isStayExtension()
                        && in_array($payment->status, [
                            PaymentStatus::Captured,
                            PaymentStatus::PartiallyRefunded,
                        ], true);
                });

                $completedRefunds = $reservation->is_relocated_replacement
                    ? (int) ($payment?->refunds->where('status', RefundStatus::Processed)->sum('amount_minor') ?? 0)
                    : (int) ($payment !== null
                        ? $payment->refunds->where('status', RefundStatus::Processed)->sum('amount_minor')
                        : $reservation->refunds
                            ->where('status', RefundStatus::Processed)
                            ->filter(static fn ($refund): bool => ! $refund->payment->isStayExtension())
                            ->sum('amount_minor'));

                if (! ($reservation->total_amount_minor > 0 && $completedRefunds >= $reservation->total_amount_minor)) {
                    // Tax evaluation for this line (exclude this already-confirmed reservation to avoid double-counting FY turnover)
                    $resTax = $this->taxService->evaluateTaxes($owner, $profile, $bookingGross, $date, excludeReservationId: $reservation->id);
                    $tdsAmount = $resTax['tds_amount_minor'];

                    // Preserve signed net payable so refund/commission deficits are never silently hidden
                    $lineNet = $bookingGross - $commAmount - $commTax - $tdsAmount - $completedRefunds;

                    $grossTotal += $bookingGross;
                    $commissionTotal += $commAmount;
                    $commissionTaxTotal += $commTax;
                    $statutoryTotal += $tdsAmount;
                    $refundTotal += $completedRefunds;

                    $platformDiscountMinor = max(0, $bookingGross - $reservation->total_amount_minor);
                    $platformDiscountTotal += $platformDiscountMinor;

                    $fundingRefunds = $completedRefunds;
                    $availablePaymentFunds = max(0, ($payment->amount_minor ?? 0) - $fundingRefunds);
                    $secondarySplits = [];
                    $allocatedToSecondary = 0;

                    if ($reservation->is_relocated_replacement && $lineNet > $availablePaymentFunds && $fundingReservation !== null) {
                        $sourceCandidates = $fundingReservation->payments
                            ->filter(static fn (ReservationPayment $cand): bool => ($payment === null || $cand->id !== $payment->id)
                                && in_array($cand->status, [PaymentStatus::Captured, PaymentStatus::PartiallyRefunded], true))
                            ->sortBy(static fn (ReservationPayment $cand): array => [$cand->payment_purpose === PaymentPurpose::InitialBooking ? 0 : 1, $cand->id]);

                        $existingTransfersByPayment = $sourceCandidates->isEmpty()
                            ? collect()
                            : ProviderTransfer::query()
                                ->whereIn('reservation_payment_id', $sourceCandidates->pluck('id')->all())
                                ->whereIn('status', [ProviderTransferStatus::Processed, ProviderTransferStatus::Pending, ProviderTransferStatus::Uncertain])
                                ->selectRaw('reservation_payment_id, SUM(amount_minor) as total_transferred')
                                ->groupBy('reservation_payment_id')
                                ->pluck('total_transferred', 'reservation_payment_id');

                        $maxTransferableFromSecondary = $lineNet - max(CashfreeEasySplitService::MINIMUM_SPLIT_MINOR, min($lineNet, $availablePaymentFunds));
                        $neededFromSecondary = max(0, min($maxTransferableFromSecondary, $lineNet - $availablePaymentFunds));

                        foreach ($sourceCandidates as $cand) {
                            if ($neededFromSecondary < CashfreeEasySplitService::MINIMUM_SPLIT_MINOR) {
                                break;
                            }

                            $candRefunds = (int) $cand->refunds->whereIn('status', [
                                RefundStatus::Requested,
                                RefundStatus::Approved,
                                RefundStatus::Pending,
                                RefundStatus::Processing,
                                RefundStatus::Uncertain,
                                RefundStatus::Processed,
                            ])->sum('amount_minor');
                            $candTransferred = (int) ($existingTransfersByPayment[$cand->id] ?? 0);
                            $candAvail = max(0, $cand->amount_minor - $candRefunds - $candTransferred);

                            if ($candAvail < CashfreeEasySplitService::MINIMUM_SPLIT_MINOR) {
                                continue;
                            }

                            $take = min($candAvail, $neededFromSecondary);
                            $secondarySplits[] = ['payment' => $cand, 'amount' => $take];
                            $allocatedToSecondary += $take;
                            $neededFromSecondary -= $take;
                        }
                    }

                    $primaryNet = $lineNet - $allocatedToSecondary;
                    $primaryGross = max(0, $bookingGross - $allocatedToSecondary);
                    $lineShortfall = $primaryNet > 0 ? max(0, $primaryNet - $availablePaymentFunds) : 0;
                    $paymentFundingShortfallTotal += $lineShortfall;

                    if ($lineNet > 0) {
                        $payableItemsTotal += $lineNet;
                    } elseif ($lineNet < 0) {
                        $negativeItemsDeficitTotal += abs($lineNet);
                        $fundingReasons[] = "Booking {$reservation->booking_reference} has a negative line balance ({$lineNet} minor) requiring clawback or credit adjustment.";
                    }

                    if ($lineShortfall > 0) {
                        $fundingReasons[] = "Booking {$reservation->booking_reference} requires {$lineShortfall} minor in platform discount or subsidy funding beyond captured payment balance.";
                    }

                    $items[] = [
                        'reservation_id' => $reservation->id,
                        'reservation_payment_id' => $payment?->id,
                        'reservation_extension_id' => null,
                        'settlement_scope_key' => 'base',
                        'booking_reference' => $reservation->booking_reference,
                        'item_type' => SettlementItemType::BookingPayable,
                        'gross_amount_minor' => $primaryGross,
                        'commission_amount_minor' => $commAmount,
                        'commission_tax_amount_minor' => $commTax,
                        'tax_deduction_minor' => $tdsAmount,
                        'refund_deduction_minor' => $completedRefunds,
                        'net_payable_minor' => $primaryNet,
                        'notes' => "Fulfilled stay at {$reservation->property?->name}",
                    ];

                    foreach ($secondarySplits as $split) {
                        /** @var ReservationPayment $splitPay */
                        $splitPay = $split['payment'];
                        $splitAmount = (int) $split['amount'];
                        $items[] = [
                            'reservation_id' => $reservation->id,
                            'reservation_payment_id' => $splitPay->id,
                            'reservation_extension_id' => null,
                            'settlement_scope_key' => 'reloc_ext:'.$splitPay->id,
                            'booking_reference' => $reservation->booking_reference,
                            'item_type' => SettlementItemType::BookingPayable,
                            'gross_amount_minor' => $splitAmount,
                            'commission_amount_minor' => 0,
                            'commission_tax_amount_minor' => 0,
                            'tax_deduction_minor' => 0,
                            'refund_deduction_minor' => 0,
                            'net_payable_minor' => $splitAmount,
                            'notes' => "Relocation stay funding from extended stay payment #{$splitPay->id} at {$reservation->property?->name}",
                        ];
                    }
                }
            }

            // Include unsettled confirmed stay extensions (each backed by its own captured payment for Cashfree Easy Split transfer integrity)
            foreach ($reservation->confirmedExtensions as $extension) {
                $hasSettledExtension = $reservation->settlementItems->contains(
                    static fn (PartnerSettlementItem $item): bool => $item->reservation_extension_id === $extension->id
                        && ! in_array($item->settlement->status, [SettlementStatus::Cancelled, SettlementStatus::Failed], true),
                );
                if ($hasSettledExtension) {
                    continue;
                }

                if ($extension->commission_amount_minor === null) {
                    $extension = $this->commissionService->snapshotCommissionOnExtension($extension);
                }

                $extPayment = $extension->payments->first(static function (ReservationPayment $p): bool {
                    return in_array($p->status, [
                        PaymentStatus::Captured,
                        PaymentStatus::PartiallyRefunded,
                    ], true);
                });

                $extGross = (int) $extension->total_amount_minor;
                $extComm = (int) ($extension->commission_amount_minor ?? 0);
                $extCommTax = (int) ($extension->commission_tax_amount_minor ?? 0);
                $extRefunds = $extPayment !== null
                    ? (int) $extPayment->refunds->where('status', RefundStatus::Processed)->sum('amount_minor')
                    : 0;

                if ($extGross > 0 && $extRefunds >= $extGross) {
                    continue;
                }

                $extTax = $this->taxService->evaluateTaxes(
                    $owner,
                    $profile,
                    $extGross,
                    $date,
                    excludeReservationId: null,
                    excludeExtensionId: $extension->id,
                );
                $extTds = $extTax['tds_amount_minor'];
                $extNet = $extGross - $extComm - $extCommTax - $extTds - $extRefunds;

                $grossTotal += $extGross;
                $commissionTotal += $extComm;
                $commissionTaxTotal += $extCommTax;
                $statutoryTotal += $extTds;
                $refundTotal += $extRefunds;

                $extAvailableFunds = max(0, ($extPayment->amount_minor ?? 0) - $extRefunds);
                $extShortfall = $extNet > 0 ? max(0, $extNet - $extAvailableFunds) : 0;
                $paymentFundingShortfallTotal += $extShortfall;

                if ($extNet > 0) {
                    $payableItemsTotal += $extNet;
                } elseif ($extNet < 0) {
                    $negativeItemsDeficitTotal += abs($extNet);
                    $fundingReasons[] = "Extension {$extension->extension_reference} ({$reservation->booking_reference}) has a negative line balance ({$extNet} minor) requiring clawback or credit adjustment.";
                }

                if ($extShortfall > 0) {
                    $fundingReasons[] = "Extension {$extension->extension_reference} requires {$extShortfall} minor funding beyond captured extension payment balance.";
                }

                $items[] = [
                    'reservation_id' => $reservation->id,
                    'reservation_payment_id' => $extPayment?->id,
                    'reservation_extension_id' => $extension->id,
                    'settlement_scope_key' => 'ext:'.$extension->id,
                    'booking_reference' => $reservation->booking_reference,
                    'extension_reference' => $extension->extension_reference,
                    'item_type' => SettlementItemType::StayExtensionPayable,
                    'gross_amount_minor' => $extGross,
                    'commission_amount_minor' => $extComm,
                    'commission_tax_amount_minor' => $extCommTax,
                    'tax_deduction_minor' => $extTds,
                    'refund_deduction_minor' => $extRefunds,
                    'net_payable_minor' => $extNet,
                    'notes' => "Stay extension {$extension->extension_reference} (+{$extension->additional_days}d) at {$reservation->property?->name}",
                ];
            }
        }

        $netTotal = max(0, $grossTotal - $commissionTotal - $commissionTaxTotal - $statutoryTotal - $refundTotal);
        if ($payableItemsTotal !== $netTotal) {
            $fundingReasons[] = "Sum of positive payable items ({$payableItemsTotal} minor) differs from net settlement total ({$netTotal} minor).";
        }

        $fundingReviewRequired = $paymentFundingShortfallTotal > 0
            || $negativeItemsDeficitTotal > 0
            || $payableItemsTotal !== $netTotal;

        return [
            'currency' => $currency,
            'gross_booking_value_minor' => $grossTotal,
            'commission_amount_minor' => $commissionTotal,
            'commission_tax_amount_minor' => $commissionTaxTotal,
            'statutory_deductions_minor' => $statutoryTotal,
            'refund_adjustments_minor' => $refundTotal,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => $netTotal,
            'payable_items_total_minor' => $payableItemsTotal,
            'negative_items_deficit_minor' => $negativeItemsDeficitTotal,
            'platform_discount_total_minor' => $platformDiscountTotal,
            'payment_funding_shortfall_minor' => $paymentFundingShortfallTotal,
            'items' => $items,
            'tax_review_required' => $taxReviewRequired,
            'tax_review_reasons' => array_values(array_unique($taxReasons)),
            'funding_review_required' => $fundingReviewRequired,
            'funding_review_reasons' => array_values(array_unique($fundingReasons)),
        ];
    }
}
