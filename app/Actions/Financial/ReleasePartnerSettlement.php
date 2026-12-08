<?php

declare(strict_types=1);

namespace App\Actions\Financial;

use App\Enums\CaseStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementStatus;
use App\Jobs\DispatchDelayedCashfreeSplitJob;
use App\Models\Admin;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Services\Financial\RelocationSettlementFunding;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class ReleasePartnerSettlement
{
    public function __construct(
        private readonly CashfreeEasySplitService $easySplitService,
        private readonly ReconcilePartnerTransfer $reconcileTransfer,
        private readonly UpdatePartnerSettlementTransferStatus $updateTransferStatus,
        private readonly RelocationSettlementFunding $relocationFunding,
    ) {}

    public function execute(PartnerSettlement $settlement, Admin $admin): PartnerSettlement
    {
        abort_unless($admin->hasPermission('settlements.release'), 403);

        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Settlement release requires an independent transaction for its durable transfer claim.');
        }

        $retryableIds = array_values($settlement->providerTransfers()->where('status', ProviderTransferStatus::Failed)
            ->get(['id'])->map(fn (ProviderTransfer $transfer): int => $transfer->id)->all());

        while (true) {
            $claim = $this->claimNextTransfer($settlement, $retryableIds);
            $deferredUntil = $claim['deferred_until'];
            $transfer = $claim['transfer'];

            if ($deferredUntil !== null) {
                DispatchDelayedCashfreeSplitJob::dispatch($settlement->id, $admin->id)->delay($deferredUntil);
                break;
            }

            if ($transfer === null) {
                break;
            }

            $payment = $transfer->payment()->first();
            $orderId = $payment?->gateway_order_id;
            if (! is_string($orderId) || ! CashfreeGateway::isCashfreeOrderId($orderId)) {
                throw ValidationException::withMessages([
                    'settlement' => "Transfer {$transfer->transfer_reference} is missing a valid Cashfree order identifier.",
                ]);
            }

            try {
                $tags = [
                    'settlement_reference' => $settlement->settlement_reference,
                    'malon_transfer_reference' => $transfer->transfer_reference,
                ];

                $response = $this->easySplitService->createOrderSplit(
                    orderId: $orderId,
                    vendorId: $transfer->destination_account_id,
                    amountMinor: $transfer->amount_minor,
                    tags: $tags,
                    disableSplit: true,
                    idempotencyKey: $transfer->idempotency_key,
                );

                $transfer = $this->reconcileTransfer->applyCashfreeSplit($transfer, $response);
            } catch (Throwable $exception) {
                Log::warning('Cashfree Easy Split transfer requires reconciliation after dispatch.', [
                    'transfer_reference' => $transfer->transfer_reference,
                    'exception' => $exception::class,
                    'error' => Str::limit($exception->getMessage(), 200, ''),
                    'origin' => basename($exception->getFile()).':'.$exception->getLine(),
                ]);

                throw ValidationException::withMessages([
                    'settlement' => "Transfer {$transfer->transfer_reference} has an uncertain outcome and requires Cashfree Easy Split reconciliation.",
                ]);
            }

            if ($transfer->status === ProviderTransferStatus::Failed) {
                break;
            }
        }

        return $settlement->refresh();
    }

    /**
     * @param  list<int>  $retryableIds
     * @return array{transfer: ?ProviderTransfer, deferred_until: ?CarbonImmutable}
     */
    private function claimNextTransfer(PartnerSettlement $settlement, array $retryableIds): array
    {
        return DB::transaction(function () use ($settlement, $retryableIds): array {
            $lockedSettlement = PartnerSettlement::query()->lockForUpdate()->findOrFail($settlement->id);

            if ($lockedSettlement->status === SettlementStatus::Settled) {
                return ['transfer' => null, 'deferred_until' => null];
            }

            if (! in_array($lockedSettlement->status, [SettlementStatus::Approved, SettlementStatus::Failed, SettlementStatus::TransferPending], true)) {
                throw ValidationException::withMessages(['settlement' => 'Only approved, pending or retriable failed settlements can be released.']);
            }

            $allItems = $lockedSettlement->items()->orderByRaw('reservation_payment_id IS NULL')
                ->orderBy('reservation_payment_id')->orderBy('id')->lockForUpdate()->get();

            if ($allItems->isEmpty()) {
                throw ValidationException::withMessages(['settlement' => 'Settlement contains no items to settle.']);
            }

            if ($allItems->contains(fn (PartnerSettlementItem $item): bool => $item->net_payable_minor < 0)) {
                throw ValidationException::withMessages([
                    'settlement' => 'Settlement contains negative item balances and cannot be released until adjusted by Finance.',
                ]);
            }

            $items = $allItems->filter(fn (PartnerSettlementItem $item): bool => $item->net_payable_minor > 0)->values();

            if ($lockedSettlement->currency !== 'INR' || (int) $items->sum('net_payable_minor') !== $lockedSettlement->net_settlement_amount_minor) {
                throw ValidationException::withMessages([
                    'settlement' => 'The transfer total differs from the approved INR settlement amount. Finance must review the batch before release.',
                ]);
            }

            $fundingKeys = $items->map(fn (PartnerSettlementItem $item): ?string => $item->fundingKey());
            if ($fundingKeys->containsStrict(null) || $fundingKeys->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(['settlement' => 'Each payable settlement item must identify a distinct captured payment.']);
            }

            $mode = $this->easySplitService->credentialMode();
            $profile = $lockedSettlement->financialProfile;
            $vendorId = $profile instanceof OwnerFinancialProfile
                ? (string) ($profile->cashfree_vendor_id ?? '')
                : '';
            $attempts = $lockedSettlement->providerTransfers()->latest('id')->lockForUpdate()->get()
                ->groupBy(fn (ProviderTransfer $transfer): string => $transfer->fundingKey() ?? '');

            if ($attempts->keys()->diff($fundingKeys)->isNotEmpty()) {
                throw ValidationException::withMessages(['settlement' => 'Existing transfers no longer match the approved settlement items.']);
            }

            if ($lockedSettlement->net_settlement_amount_minor === 0 && $items->isEmpty() && $attempts->isEmpty()) {
                $this->updateTransferStatus->execute(
                    $lockedSettlement,
                    CarbonImmutable::now(),
                    $mode ?? (string) config('cashfree.mode', 'sandbox'),
                );

                return ['transfer' => null, 'deferred_until' => null];
            }

            $unsent = $items->filter(function (PartnerSettlementItem $item) use ($attempts, $mode, $vendorId, $retryableIds): bool {
                $paymentAttempts = $attempts->get($item->fundingKey() ?? '');
                $latest = $paymentAttempts?->first();

                if ($latest === null) {
                    return true;
                }

                foreach ($paymentAttempts as $attempt) {
                    if (! $attempt->hasCashfreeSplitProvenance($mode)
                        || ! ProviderTransfer::isCashfreeTransferId($attempt->gateway_transfer_id)
                        || $attempt->status === ProviderTransferStatus::Uncertain
                        || $attempt->status === ProviderTransferStatus::Reversed
                        || $attempt->destination_account_id !== $vendorId
                        || $attempt->amount_minor !== $item->net_payable_minor
                        || $attempt->currency !== 'INR'
                        || ($attempt->id !== $latest->id && $attempt->status !== ProviderTransferStatus::Failed)) {
                        throw ValidationException::withMessages(['settlement' => 'An existing Cashfree split attempt is uncertain or does not match the approved batch. Reconciliation is required.']);
                    }
                }

                return $latest->status === ProviderTransferStatus::Failed && in_array($latest->id, $retryableIds, true);
            });

            $newFailure = $attempts->contains(fn ($paymentAttempts): bool => $paymentAttempts->first()?->status === ProviderTransferStatus::Failed
                && ! in_array($paymentAttempts->first()->id, $retryableIds, true));

            if ($attempts->isNotEmpty() && ($unsent->isEmpty() || $newFailure)) {
                return ['transfer' => null, 'deferred_until' => null];
            }

            if (! config('malon.settlements.enabled', false) || ! $this->easySplitService->canSplit() || $mode === null) {
                throw ValidationException::withMessages([
                    'settlement' => 'Partner payouts require enabled settlements and Cashfree Easy Split with valid credentials for the current mode.',
                ]);
            }

            if ($profile === null || ! $profile->isCashfreeVendorEligible() || ! CashfreeEasySplitService::isCashfreeVendorId($vendorId)) {
                throw ValidationException::withMessages([
                    'settlement' => 'Partner must have an ACTIVE Cashfree Easy Split vendor account before payout release.',
                ]);
            }

            $next = $unsent->first();

            if ($next === null) {
                $this->updateTransferStatus->execute($lockedSettlement, CarbonImmutable::now(), $mode);

                return ['transfer' => null, 'deferred_until' => null];
            }

            $reservations = Reservation::query()
                ->whereKey($unsent->pluck('reservation_id')->filter()->unique()->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $payments = ReservationPayment::query()
                ->whereKey($unsent->pluck('reservation_payment_id')->filter()->all())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($unsent as $item) {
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
                        'settlement' => "Payout blocked: reservation {$item->reservation_id} has an unresolved fulfillment state (pending check-out, no-show, or review hold), customer protection grievance, pending refund review, or non-confirmed status.",
                    ]);
                }

                $this->relocationFunding->assertSourceCleared($reservation);
                if ($item->platform_relocation_subsidy_id !== null) {
                    throw ValidationException::withMessages([
                        'settlement' => 'Platform relocation subsidies are not order-linked Cashfree payments and require manual Finance disbursement outside Easy Split.',
                    ]);
                }

                $payment = $payments->get($item->reservation_payment_id ?? 0);
                $fundingReservationId = $reservation->is_relocated_replacement
                    ? $reservation->original_reservation_id
                    : $reservation->id;

                if ($payment === null || $payment->reservation_id !== $fundingReservationId || $payment->currency !== 'INR') {
                    throw ValidationException::withMessages([
                        'settlement' => "Payment for reservation {$item->reservation_id} is missing an eligible INR payment record.",
                    ]);
                }

                if ($payment->gateway !== CashfreeGateway::GATEWAY_NAME) {
                    throw ValidationException::withMessages([
                        'settlement' => "Payment for reservation {$item->reservation_id} was captured via historical {$payment->gateway} and cannot be split through Cashfree Easy Split.",
                    ]);
                }

                if (! CashfreeGateway::isCashfreeOrderId($payment->gateway_order_id)
                    || ! CashfreeGateway::isCashfreePaymentId($payment->gateway_payment_id)) {
                    throw ValidationException::withMessages([
                        'settlement' => "Payment for reservation {$item->reservation_id} is missing valid Cashfree order/payment identifiers.",
                    ]);
                }

                if (! in_array($payment->status, [PaymentStatus::Captured, PaymentStatus::PartiallyRefunded], true)) {
                    throw ValidationException::withMessages([
                        'settlement' => "Payment for reservation {$item->reservation_id} is not captured or partially refunded.",
                    ]);
                }

                $priorTransfers = (int) ProviderTransfer::query()->where('reservation_payment_id', $payment->id)
                    ->whereIn('status', [ProviderTransferStatus::Processed, ProviderTransferStatus::Pending, ProviderTransferStatus::Uncertain])
                    ->lockForUpdate()->pluck('amount_minor')->sum();
                $refunds = (int) $payment->refunds()->whereNotIn('status', ['failed', 'cancelled'])
                    ->lockForUpdate()->pluck('amount_minor')->sum();

                $eligibleOrderBalance = max(0, $payment->amount_minor - $priorTransfers - $refunds);
                if ($item->net_payable_minor > $eligibleOrderBalance) {
                    throw ValidationException::withMessages([
                        'settlement' => "Insufficient remaining balance on payment {$payment->id} to fund net payable {$item->net_payable_minor}.",
                    ]);
                }

                // Mathematical split conservation verification before submitting to Cashfree Easy Split
                $platformRetainedMinor = $eligibleOrderBalance - $item->net_payable_minor;
                CashfreeEasySplitService::validateSplitConservation(
                    orderAmountMinor: $eligibleOrderBalance,
                    splits: [['vendor_id' => $vendorId, 'amount_minor' => $item->net_payable_minor]],
                    platformRetainedMinor: $platformRetainedMinor,
                );
            }

            $now = CarbonImmutable::now();
            $targetPayment = $payments->get($next->reservation_payment_id ?? 0);
            $capturedAt = $targetPayment?->captured_at !== null
                ? CarbonImmutable::instance($targetPayment->captured_at)
                : null;

            if ($capturedAt !== null) {
                if ($this->easySplitService->isBeyondSplitWindow($capturedAt, $now)) {
                    $maxDays = $this->easySplitService->effectiveMaxSplitWindowDays();
                    $elapsedDays = (int) $capturedAt->diffInDays($now);
                    $hint = $this->easySplitService->isDeferredHoldEnabled()
                        ? 'Complete this partner settlement via Finance manual bank payout.'
                        : 'Enable Cashfree Deferred Settlement (up to 45 days) with Cashfree support or complete via Finance manual bank payout.';

                    throw ValidationException::withMessages([
                        'settlement' => "Cashfree Easy Split post-payment window exceeded ({$elapsedDays}d > {$maxDays}d allowed for current configuration). {$hint}",
                    ]);
                }

                if ($this->easySplitService->isBeforeStabilizationWindow($capturedAt, $now)) {
                    $readyAt = $this->easySplitService->stabilizationReadyAt($capturedAt);
                    $lockedSettlement->forceFill([
                        'gateway' => CashfreeGateway::GATEWAY_NAME,
                        'status' => SettlementStatus::TransferPending,
                        'transfer_initiated_at' => $lockedSettlement->transfer_initiated_at ?? $now,
                        'provider_status' => 'awaiting_split_delay',
                        'failure_reason' => null,
                    ])->save();

                    return ['transfer' => null, 'deferred_until' => $readyAt];
                }
            }

            $reference = "TRN-{$now->format('Y')}-".Str::ulid()->toBase32();

            $transfer = $lockedSettlement->providerTransfers()->create([
                'transfer_reference' => $reference,
                'reservation_payment_id' => $next->reservation_payment_id,
                'platform_relocation_subsidy_id' => null,
                'gateway' => CashfreeGateway::GATEWAY_NAME,
                'gateway_mode' => $mode,
                'gateway_payment_id' => $targetPayment?->gateway_payment_id,
                'gateway_source_account_id' => null,
                'destination_account_id' => $vendorId,
                'amount_minor' => $next->net_payable_minor,
                'currency' => 'INR',
                'idempotency_key' => $reference,
                'status' => ProviderTransferStatus::Uncertain,
            ]);

            $this->updateTransferStatus->execute($lockedSettlement, $now, $mode);

            return ['transfer' => $transfer, 'deferred_until' => null];
        }, 3);
    }
}
