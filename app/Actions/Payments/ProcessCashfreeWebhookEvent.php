<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Financial\ReconcilePartnerTransfer;
use App\Actions\Financial\UpdatePartnerSettlementTransferStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Models\PartnerSettlement;
use App\Models\PaymentWebhookEvent;
use App\Models\ProviderTransfer;
use App\Models\ProviderTransferReversal;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use App\Support\CashfreeJson;
use App\Support\MoneyConverter;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Authoritative, idempotent processor for official Cashfree Payments & Easy Split webhooks.
 *
 * Uses raw-body HMAC-SHA256 verification (x-webhook-timestamp + rawPayload signed with Client Secret),
 * unique event identity (x-idempotency-key or composite event key — never order_id alone),
 * atomic row claiming with retryable failed states, and monotonic domain transitions.
 */
class ProcessCashfreeWebhookEvent
{
    public const PAYMENT_EVENTS = [
        'PAYMENT_SUCCESS_WEBHOOK',
        'PAYMENT_FAILED_WEBHOOK',
        'PAYMENT_USER_DROPPED_WEBHOOK',
    ];

    public const REFUND_EVENTS = [
        'REFUND_STATUS_WEBHOOK',
        'AUTO_REFUND_STATUS_WEBHOOK',
    ];

    public const SETTLEMENT_EVENTS = [
        'SETTLEMENT_SUCCESS',
        'VENDOR_SETTLEMENT_SUCCESS',
        'SETTLEMENT_INITIATED',
        'VENDOR_SETTLEMENT_INITIATED',
        'SETTLEMENT_FAILED',
        'VENDOR_SETTLEMENT_FAILED',
        'SETTLEMENT_REVERSED',
        'VENDOR_SETTLEMENT_REVERSED',
        'SPLIT_REVERSED',
    ];

    public function __construct(
        private readonly CashfreeGateway $gateway,
        private readonly RecordCapturedPayment $capture,
        private readonly ?NotificationDispatcher $notificationDispatcher = null,
    ) {}

    /**
     * @return array{status: string, message?: string, event_id: string, event_type: string}
     */
    public function execute(
        string $rawPayload,
        string $signature,
        string $timestamp,
        ?string $idempotencyHeader = null,
        ?string $webhookAttempt = null,
    ): array {
        $authenticity = [
            'valid' => true,
            'fresh' => true,
            'signature_valid' => true,
            'timestamp_valid' => true,
            'state' => 'valid',
            'timestamp_ms' => null,
            'age_seconds' => null,
        ];

        if (! $this->gateway->verifyWebhookSignature($rawPayload, $signature, $timestamp)) {
            $evaluated = $this->gateway->evaluateWebhookAuthenticity($rawPayload, $signature, $timestamp);
            if ($evaluated['valid'] !== true) {
                Log::warning('Cashfree webhook signature verification failed.', [
                    'reason' => $evaluated['state'],
                    'webhook_attempt' => $webhookAttempt,
                ]);
                throw new RuntimeException('Invalid Cashfree webhook signature.');
            }
            $authenticity = $evaluated;
        }

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = CashfreeJson::decodeAssoc($rawPayload, 'Cashfree webhook');
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Malformed Cashfree webhook JSON payload.', 0, $exception);
        }

        $eventType = strtoupper(trim((string) ($decoded['type'] ?? '')));
        if ($eventType === '') {
            throw new RuntimeException('Missing Cashfree webhook event type.');
        }

        $orderId = (string) (data_get($decoded, 'data.order.order_id')
            ?? data_get($decoded, 'data.refund.order_id')
            ?? data_get($decoded, 'data.auto_refund.order_id')
            ?? data_get($decoded, 'data.settlement.order_id')
            ?? data_get($decoded, 'data.reversal.order_id')
            ?? '');

        try {
            $cfPaymentId = CashfreeJson::extractExactId(
                data_get($decoded, 'data.payment.cf_payment_id')
                ?? data_get($decoded, 'data.refund.cf_payment_id')
                ?? data_get($decoded, 'data.auto_refund.cf_payment_id')
            ) ?? '';
            $cfOrderId = CashfreeJson::extractExactId(data_get($decoded, 'data.order.cf_order_id')) ?? '';
            $refundId = CashfreeJson::extractExactId(
                data_get($decoded, 'data.refund.refund_id')
                ?? data_get($decoded, 'data.refund.cf_refund_id')
                ?? data_get($decoded, 'data.auto_refund.refund_id')
                ?? data_get($decoded, 'data.auto_refund.cf_refund_id')
            ) ?? '';
            $settlementId = CashfreeJson::extractExactId(
                data_get($decoded, 'data.settlement.settlement_id')
                ?? data_get($decoded, 'data.reversal.settlement_id')
            ) ?? '';
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Cashfree webhook contains imprecise numeric provider identifier.', 0, $exception);
        }

        $entityStatus = strtoupper(trim((string) (
            data_get($decoded, 'data.payment.payment_status')
            ?? data_get($decoded, 'data.refund.refund_status')
            ?? data_get($decoded, 'data.auto_refund.refund_status')
            ?? data_get($decoded, 'data.settlement.status')
            ?? data_get($decoded, 'data.reversal.status')
            ?? ''
        )));

        $payloadHash = hash('sha256', $rawPayload);
        $eventTime = (string) ($decoded['event_time'] ?? $timestamp);
        $modeScope = $this->gateway->getMode();

        $eventId = $this->resolveUniqueEventId(
            modeScope: $modeScope,
            eventType: $eventType,
            orderId: $orderId,
            cfOrderId: $cfOrderId,
            paymentId: $cfPaymentId,
            refundId: $refundId,
            settlementId: $settlementId,
            entityStatus: $entityStatus,
            eventTime: $eventTime,
            payloadHash: $payloadHash,
        );

        if ($authenticity['state'] === 'delayed_retry') {
            $decoded['_webhook_delivery'] = array_filter([
                'delayed_retry' => true,
                'age_seconds' => $authenticity['age_seconds'],
                'attempt' => $webhookAttempt,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');
        }

        $event = $this->storeEvent(
            eventId: $eventId,
            eventType: $eventType,
            orderId: $orderId !== '' ? $orderId : null,
            paymentId: $cfPaymentId !== '' ? $cfPaymentId : null,
            refundId: $refundId !== '' ? $refundId : null,
            payload: $decoded,
            payloadHash: $payloadHash,
            headerIdempotencyKey: $idempotencyHeader !== null && trim($idempotencyHeader) !== '' ? Str::limit(trim($idempotencyHeader), 120, '') : null,
        );

        if ($event->status === 'processed') {
            return [
                'status' => 'ignored',
                'message' => 'Event already processed.',
                'event_id' => $event->event_id,
                'event_type' => $eventType,
            ];
        }

        $status = $this->replayStoredEvent($event);

        return [
            'status' => $status,
            ...($status === 'ignored' ? ['message' => 'Event already processed.'] : []),
            'event_id' => $event->event_id,
            'event_type' => $eventType,
        ];
    }

    public function replayStoredEvent(PaymentWebhookEvent $event): string
    {
        if ($event->gateway !== CashfreeGateway::GATEWAY_NAME || $event->status === 'processed') {
            return 'ignored';
        }

        $unprocessed = PaymentWebhookEvent::query()->whereKey($event->id)->where('status', '!=', 'processed');

        try {
            $completed = match (true) {
                in_array($event->event_type, self::PAYMENT_EVENTS, true) => $this->handlePaymentEvent($event),
                in_array($event->event_type, self::REFUND_EVENTS, true) => $this->handleRefundEvent($event),
                in_array($event->event_type, self::SETTLEMENT_EVENTS, true) => $this->handleSettlementEvent($event),
                default => true, // Acknowledge unsupported signed informational Cashfree events cleanly without side effects
            };

            $unprocessed->update([
                'status' => $completed ? 'processed' : 'unresolved',
                'processed_at' => $completed ? CarbonImmutable::now() : null,
                'error_message' => $completed ? null : 'Waiting for matching authoritative Cashfree record.',
            ]);

            return $completed ? 'success' : 'unresolved';
        } catch (Throwable $exception) {
            $unprocessed->update([
                'status' => 'failed',
                'processed_at' => null,
                'error_message' => Str::limit($exception->getMessage(), 500),
            ]);

            throw $exception;
        }
    }

    private function handlePaymentEvent(PaymentWebhookEvent $event): bool
    {
        $payload = $event->payload;
        $orderData = data_get($payload, 'data.order', []);
        $paymentData = data_get($payload, 'data.payment', []);

        if (! is_array($paymentData)) {
            return false;
        }

        $orderId = (string) ($event->gateway_order_id ?: (is_array($orderData) ? ($orderData['order_id'] ?? '') : ''));
        $normalized = $this->gateway->normalizePaymentEntity($paymentData, $orderId);
        $cfPaymentId = (string) ($normalized['id'] ?? '');

        if ($orderId === '') {
            return false;
        }

        if ($event->event_type === 'PAYMENT_SUCCESS_WEBHOOK') {
            if (($normalized['status'] ?? null) !== 'captured' || $cfPaymentId === '') {
                return false;
            }

            // Re-verify order_amount if present in envelope
            if (is_array($orderData) && isset($orderData['order_amount'])) {
                $envelopeOrder = $this->gateway->normalizeOrderResponse($orderData, $orderId);
                if (($envelopeOrder['amount'] ?? null) !== ($normalized['amount'] ?? null)) {
                    throw new RuntimeException('Cashfree webhook order_amount and payment_amount do not match.');
                }
            }

            return $this->capture->fromWebhook($orderId, $cfPaymentId, $normalized, CashfreeGateway::GATEWAY_NAME) !== null;
        }

        // PAYMENT_FAILED_WEBHOOK or PAYMENT_USER_DROPPED_WEBHOOK
        return DB::transaction(function () use ($orderId, $cfPaymentId, $normalized, $event): bool {
            /** @var ReservationPayment|null $payment */
            $payment = ReservationPayment::query()
                ->where('gateway', CashfreeGateway::GATEWAY_NAME)
                ->where('gateway_order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                return false;
            }

            // Monotonic protection: a failed/dropped attempt MUST NEVER overwrite an already captured payment.
            if ($payment->isCaptured() || $payment->status === PaymentStatus::Cancelled) {
                return true;
            }

            $errorCode = $event->event_type === 'PAYMENT_USER_DROPPED_WEBHOOK'
                ? 'USER_DROPPED'
                : (string) ($normalized['provider_status'] ?? 'PAYMENT_FAILED');
            $errorDescription = (string) ($normalized['payment_message'] ?? 'Cashfree payment attempt did not succeed.');

            $payment->forceFill([
                'gateway_payment_id' => $cfPaymentId !== '' ? $cfPaymentId : $payment->gateway_payment_id,
                'status' => PaymentStatus::Failed,
                'failure_code' => Str::limit($errorCode, 64, ''),
                'failure_description' => Str::limit($errorDescription, 500, ''),
                'metadata' => array_merge((array) $payment->metadata, ['webhook_payment_failed' => $normalized]),
            ])->save();

            $reservation = $payment->reservation()->with(['user', 'property'])->first();
            if ($reservation !== null && $reservation->user !== null && $reservation->property !== null) {
                $dispatcher = $this->notificationDispatcher ?? app(NotificationDispatcher::class);
                $dispatcher->dispatch(
                    eventType: 'payment.failed',
                    recipients: $reservation->user,
                    variables: [
                        'customer_name' => $reservation->user->name,
                        'booking_reference' => $reservation->booking_reference,
                        'property_name' => $reservation->snapshot_property_name ?: $reservation->property->name,
                        'amount' => '₹'.number_format(($payment->amount_minor ?: $reservation->total_amount_minor) / 100, 2),
                        'failure_reason' => Str::limit($errorDescription, 180),
                        'action_url' => route('reservations.show', $reservation),
                    ],
                    related: $reservation,
                    relatedReference: $reservation->booking_reference,
                    idempotencySeed: 'cf_pay_fail_'.$payment->id.'_'.$cfPaymentId,
                );
            }

            return true;
        }, 3);
    }

    private function handleRefundEvent(PaymentWebhookEvent $event): bool
    {
        if ($event->event_type === 'AUTO_REFUND_STATUS_WEBHOOK') {
            return $this->handleAutoRefundEvent($event);
        }

        $payload = $event->payload;
        $refundData = data_get($payload, 'data.refund');
        if (! is_array($refundData)) {
            return false;
        }

        $orderId = (string) ($refundData['order_id'] ?? $event->gateway_order_id ?? '');
        $refundId = CashfreeJson::extractExactId($refundData['refund_id'] ?? $refundData['cf_refund_id'] ?? $event->gateway_refund_id) ?? '';

        if ($orderId === '' || $refundId === '') {
            return false;
        }

        $reconciler = app(ReconcilePaymentRefund::class);
        $refund = $reconciler->byCashfreeOrderAndRefund($orderId, $refundId);

        return $refund !== null && in_array($refund->status, [RefundStatus::Processing, RefundStatus::Processed, RefundStatus::Failed], true);
    }

    /**
     * Reconcile Cashfree AUTO_REFUND_STATUS_WEBHOOK (`data.auto_refund`) cleanly without spurious refund calls.
     *
     * Handles both:
     * - Auto-refunds on the primary captured payment recorded in MalonStays' ledger; and
     * - Auto-refunds on duplicate/excess/late payment attempts NEVER posted to the ledger (no artificial negative balance).
     */
    private function handleAutoRefundEvent(PaymentWebhookEvent $event): bool
    {
        $payload = $event->payload;
        $autoRefundData = data_get($payload, 'data.auto_refund', data_get($payload, 'data.refund'));
        if (! is_array($autoRefundData)) {
            return false;
        }

        $orderId = trim((string) ($autoRefundData['order_id'] ?? $event->gateway_order_id ?? ''));
        $cfRefundId = CashfreeJson::extractExactId($autoRefundData['cf_refund_id'] ?? $event->gateway_refund_id);
        $cfPaymentId = CashfreeJson::extractExactId($autoRefundData['cf_payment_id'] ?? $event->gateway_payment_id);

        if ($orderId === '' || $cfRefundId === null) {
            return false;
        }

        $normalized = $this->gateway->normalizeRefundEntity($autoRefundData, $orderId, $cfPaymentId);
        $amountMinor = $normalized['amount'] ?? null;
        $currency = strtoupper((string) ($normalized['currency'] ?? 'INR'));
        if (! is_int($amountMinor) || $amountMinor <= 0 || $currency !== 'INR') {
            return false;
        }

        $normalized['cf_refund_id'] = $cfRefundId;
        if (blank($normalized['id'] ?? null)) {
            $normalized['id'] = $cfRefundId;
        }
        $refundType = strtoupper(trim((string) ($autoRefundData['refund_type'] ?? 'PAYMENT_AUTO_REFUND')));
        $reason = Str::limit(
            trim((string) ($autoRefundData['refund_reason'] ?? $autoRefundData['status_description'] ?? 'Cashfree automatic refund')),
            240,
            '',
        );
        $bankReference = is_string($autoRefundData['bank_reference'] ?? null) ? trim($autoRefundData['bank_reference']) : null;
        $refundArn = is_string($autoRefundData['refund_arn'] ?? null) ? trim($autoRefundData['refund_arn']) : null;

        $existingLinkedRefund = ReservationRefund::query()
            ->where('gateway', CashfreeGateway::GATEWAY_NAME)
            ->where(function ($q) use ($cfRefundId): void {
                $q->where('gateway_refund_id', $cfRefundId)
                    ->orWhere('provider_refund_reference', $cfRefundId);
            })
            ->first();

        $reconciler = app(ReconcilePaymentRefund::class);
        if ($existingLinkedRefund instanceof ReservationRefund) {
            $reconciled = $reconciler->apply($existingLinkedRefund, $normalized);

            return in_array($reconciled->status, [RefundStatus::Pending, RefundStatus::Processing, RefundStatus::Processed, RefundStatus::Failed], true);
        }

        /** @var ReservationPayment|null $payment */
        $payment = null;
        if ($cfPaymentId !== null) {
            $payment = ReservationPayment::query()
                ->where('gateway', CashfreeGateway::GATEWAY_NAME)
                ->where('gateway_payment_id', $cfPaymentId)
                ->first();
        }

        if ($payment === null) {
            $payment = ReservationPayment::query()
                ->where('gateway', CashfreeGateway::GATEWAY_NAME)
                ->whereIn('gateway_order_id', [$orderId, 'temp_'.$orderId])
                ->first();
        }

        if (! $payment instanceof ReservationPayment) {
            // Automatic refund arrived before local payment/order correlation (out-of-order recovery via scheduler).
            return false;
        }

        return DB::transaction(function () use (
            $payment,
            $cfRefundId,
            $cfPaymentId,
            $amountMinor,
            $normalized,
            $refundType,
            $reason,
            $bankReference,
            $refundArn,
            $reconciler,
            $autoRefundData,
        ): bool {
            /** @var ReservationPayment $lockedPayment */
            $lockedPayment = ReservationPayment::query()->lockForUpdate()->findOrFail($payment->id);
            $ledger = app(FinancialLedgerService::class);
            $captureInspection = $ledger->inspectPaymentCaptureJournal($lockedPayment);

            $belongsToOtherPaymentAttempt = $cfPaymentId !== null
                && filled($lockedPayment->gateway_payment_id)
                && $lockedPayment->gateway_payment_id !== $cfPaymentId;

            // Duplicate attempt or unposted late payment auto-refund: record audit metadata WITHOUT artificial negative ledger balances.
            if ($belongsToOtherPaymentAttempt || ! $lockedPayment->isCaptured() || $captureInspection['status'] !== 'complete') {
                $meta = is_array($lockedPayment->metadata) ? $lockedPayment->metadata : [];
                $autoRefunds = is_array($meta['auto_refunds'] ?? null) ? $meta['auto_refunds'] : [];
                $autoRefunds[$cfRefundId] = [
                    'cf_refund_id' => $cfRefundId,
                    'cf_payment_id' => $cfPaymentId,
                    'amount_minor' => $amountMinor,
                    'currency' => 'INR',
                    'refund_status' => $normalized['provider_status'] ?? 'UNKNOWN',
                    'canonical_status' => $normalized['status'] ?? 'unknown',
                    'refund_type' => $refundType,
                    'refund_arn' => $refundArn,
                    'bank_reference' => $bankReference,
                    'reason' => $reason,
                    'unposted_attempt' => true,
                    'recorded_at' => CarbonImmutable::now()->toIso8601String(),
                    'raw' => $autoRefundData,
                ];
                $meta['auto_refunds'] = $autoRefunds;
                $lockedPayment->forceFill(['metadata' => $meta])->save();

                return true;
            }

            if ($amountMinor > $lockedPayment->amount_minor) {
                Log::warning('Cashfree AUTO_REFUND_STATUS_WEBHOOK exceeded captured payment amount.', [
                    'payment_id' => $lockedPayment->id,
                    'cf_refund_id' => $cfRefundId,
                    'refund_amount_minor' => $amountMinor,
                    'payment_amount_minor' => $lockedPayment->amount_minor,
                ]);

                return false;
            }

            $activeCommittedRefunds = (int) $lockedPayment->refunds()
                ->whereNotIn('status', [RefundStatus::Failed->value, 'cancelled'])
                ->lockForUpdate()
                ->sum('amount_minor');

            if (($activeCommittedRefunds + $amountMinor) > $lockedPayment->amount_minor) {
                Log::warning('Cashfree AUTO_REFUND_STATUS_WEBHOOK causes refund total mismatch; flagging manual review.', [
                    'payment_id' => $lockedPayment->id,
                    'cf_refund_id' => $cfRefundId,
                    'committed_minor' => $activeCommittedRefunds,
                    'incoming_minor' => $amountMinor,
                    'payment_amount_minor' => $lockedPayment->amount_minor,
                ]);
                $lockedPayment->reservation->forceFill(['requires_refund_review' => true])->save();

                return false;
            }

            $idempotencyKey = 'cf_auto_rfnd_'.substr(hash('sha256', $cfRefundId), 0, 24);
            /** @var ReservationRefund|null $refund */
            $refund = ReservationRefund::query()
                ->where('idempotency_key', $idempotencyKey)
                ->orWhere(function ($q) use ($cfRefundId): void {
                    $q->where('gateway', CashfreeGateway::GATEWAY_NAME)
                        ->where(function ($sub) use ($cfRefundId): void {
                            $sub->where('gateway_refund_id', $cfRefundId)
                                ->orWhere('provider_refund_reference', $cfRefundId);
                        });
                })
                ->lockForUpdate()
                ->first();

            if (! $refund instanceof ReservationRefund) {
                $refund = ReservationRefund::create([
                    'reservation_payment_id' => $lockedPayment->id,
                    'reservation_id' => $lockedPayment->reservation_id,
                    'initiated_by_admin_id' => null,
                    'gateway' => CashfreeGateway::GATEWAY_NAME,
                    'gateway_refund_id' => $cfRefundId,
                    'provider_refund_reference' => $cfRefundId,
                    'refund_arn' => $refundArn,
                    'idempotency_key' => $idempotencyKey,
                    'amount_minor' => $amountMinor,
                    'currency' => 'INR',
                    'status' => RefundStatus::Pending,
                    'reason' => $reason,
                    'refund_source' => 'provider_auto_refund',
                    'provider_refund_type' => $refundType,
                    'metadata' => [
                        'auto_refund' => true,
                        'cf_payment_id' => $cfPaymentId,
                        'bank_reference' => $bankReference,
                        'refund_type' => $refundType,
                        'provider_payload' => $autoRefundData,
                    ],
                ]);

                $lockedPayment->reservation->forceFill(['requires_refund_review' => true])->save();
            }

            $normalized['id'] = $refund->gateway_refund_id;
            $normalized['payment_id'] = $lockedPayment->gateway_payment_id;
            $reconciled = $reconciler->apply($refund, $normalized);

            return in_array($reconciled->status, [RefundStatus::Pending, RefundStatus::Processing, RefundStatus::Processed, RefundStatus::Failed], true);
        }, 3);
    }

    private function handleSettlementEvent(PaymentWebhookEvent $event): bool
    {
        $payload = $event->payload;
        $settlementData = data_get($payload, 'data.settlement', data_get($payload, 'data.reversal', data_get($payload, 'data', [])));
        if (! is_array($settlementData)) {
            return false;
        }

        $splitId = CashfreeJson::extractExactId($settlementData['cf_split_id'] ?? $settlementData['split_id'] ?? $settlementData['transfer_id'] ?? null);
        $settlementId = CashfreeJson::extractExactId($settlementData['settlement_id'] ?? null);
        $vendorId = is_string($settlementData['vendor_id'] ?? $settlementData['merchant_vendor_id'] ?? null)
            ? trim((string) ($settlementData['vendor_id'] ?? $settlementData['merchant_vendor_id']))
            : null;
        $utr = is_string($settlementData['utr'] ?? null)
            ? trim($settlementData['utr'])
            : (is_string($settlementData['transfer_utr'] ?? null) ? trim($settlementData['transfer_utr']) : null);
        $orderId = is_string($settlementData['order_id'] ?? null) ? trim($settlementData['order_id']) : null;

        if ($splitId === null && $orderId === null && $settlementId === null) {
            return false;
        }

        $reportedStatus = strtoupper(trim((string) ($settlementData['status'] ?? '')));
        if (in_array($event->event_type, ['SETTLEMENT_SUCCESS', 'VENDOR_SETTLEMENT_SUCCESS'], true)
            && $reportedStatus !== ''
            && ! in_array($reportedStatus, ['SUCCESS', 'SETTLED', 'PROCESSED', 'COMPLETED'], true)) {
            return false;
        }

        $easySplit = app(CashfreeEasySplitService::class);
        $mode = $easySplit->credentialMode();
        if ($mode === null) {
            return false;
        }

        // If a real Cashfree VENDOR_SETTLEMENT_SUCCESS omits order_id/cf_split_id, query /recon/vendor safely before DB lock.
        $reconOrderIds = [];
        if ($splitId === null && $orderId === null && $settlementId !== null && $vendorId !== null) {
            $prematchedBySettlement = ProviderTransfer::query()
                ->where('gateway', CashfreeGateway::GATEWAY_NAME)
                ->where('provider_settlement_id', $settlementId)
                ->where('destination_account_id', $vendorId)
                ->exists();

            if (! $prematchedBySettlement) {
                try {
                    $recon = $easySplit->reconcileVendorSettlements(vendorId: $vendorId, settlementId: $settlementId, limit: 50);
                    $rows = is_array($recon['data'] ?? null) ? $recon['data'] : [];
                    foreach ($rows as $row) {
                        if (is_array($row) && is_string($row['order_id'] ?? null) && trim($row['order_id']) !== '') {
                            $reconOrderIds[] = trim($row['order_id']);
                        }
                    }
                    $reconOrderIds = array_values(array_unique($reconOrderIds));
                } catch (Throwable) {
                    $reconOrderIds = [];
                }
            }
        }

        return DB::transaction(function () use ($event, $orderId, $settlementId, $splitId, $vendorId, $reconOrderIds, $utr, $settlementData, $mode): bool {
            $query = ProviderTransfer::query()->where('gateway', CashfreeGateway::GATEWAY_NAME);
            if ($vendorId !== null && $vendorId !== '') {
                $query->where('destination_account_id', $vendorId);
            }

            if ($splitId !== null && $splitId !== '') {
                $query->where('gateway_transfer_id', $splitId);
            } elseif ($orderId !== null && $orderId !== '') {
                $paymentIds = ReservationPayment::query()
                    ->where('gateway', CashfreeGateway::GATEWAY_NAME)
                    ->where('gateway_order_id', $orderId)
                    ->pluck('id');
                $query->whereIn('reservation_payment_id', $paymentIds);
            } elseif ($settlementId !== null && $settlementId !== '') {
                $existingSettlementQuery = (clone $query)->where('provider_settlement_id', $settlementId);
                if ($existingSettlementQuery->exists()) {
                    $query = $existingSettlementQuery;
                } elseif ($reconOrderIds !== []) {
                    $paymentIds = ReservationPayment::query()
                        ->where('gateway', CashfreeGateway::GATEWAY_NAME)
                        ->whereIn('gateway_order_id', $reconOrderIds)
                        ->pluck('id');
                    $query->whereIn('reservation_payment_id', $paymentIds);
                } else {
                    return false;
                }
            }

            $transferIds = $query->orderBy('id')->pluck('id');
            if ($transferIds->isEmpty()) {
                return false;
            }

            $ledger = app(FinancialLedgerService::class);
            $statusUpdater = app(UpdatePartnerSettlementTransferStatus::class);
            $now = CarbonImmutable::now();

            $serviceChargeMinor = $this->extractOptionalMinorAmount($settlementData['service_charge'] ?? null);
            $serviceTaxMinor = $this->extractOptionalMinorAmount($settlementData['service_tax'] ?? null);

            foreach ($transferIds as $transferId) {
                /** @var ProviderTransfer|null $transfer */
                $transfer = ProviderTransfer::query()->with('settlement')->whereKey($transferId)->first();
                if ($transfer === null) {
                    continue;
                }

                $lockedSettlement = $transfer->partner_settlement_id !== null
                    ? PartnerSettlement::query()->lockForUpdate()->find($transfer->partner_settlement_id)
                    : null;

                /** @var ProviderTransfer $lockedTransfer */
                $lockedTransfer = ProviderTransfer::query()->lockForUpdate()->findOrFail($transfer->id);

                if (! $lockedTransfer->hasCashfreeSplitProvenance($mode)
                    || ! ProviderTransfer::isCashfreeTransferId($lockedTransfer->gateway_transfer_id)) {
                    return false;
                }

                if (in_array($event->event_type, ['SETTLEMENT_REVERSED', 'VENDOR_SETTLEMENT_REVERSED', 'SPLIT_REVERSED'], true)) {
                    $this->applyCashfreeReversal($lockedTransfer, $lockedSettlement, $settlementData, $ledger, $statusUpdater, $mode, $now);

                    continue;
                }

                $previousStatus = $lockedTransfer->status;
                $updates = [
                    'raw_response' => array_merge(is_array($lockedTransfer->raw_response) ? $lockedTransfer->raw_response : [], [
                        'settlement_webhook' => $settlementData,
                        'settlement_stage' => match ($event->event_type) {
                            'SETTLEMENT_SUCCESS', 'VENDOR_SETTLEMENT_SUCCESS' => 'settled',
                            'SETTLEMENT_INITIATED', 'VENDOR_SETTLEMENT_INITIATED' => 'settlement_initiated',
                            'SETTLEMENT_FAILED', 'VENDOR_SETTLEMENT_FAILED' => 'failed',
                            default => 'updated',
                        },
                    ]),
                ];
                if ($settlementId !== null && $settlementId !== '') {
                    $updates['provider_settlement_id'] = $settlementId;
                }
                if ($utr !== null && $utr !== '') {
                    $updates['utr'] = $utr;
                }
                if ($serviceChargeMinor !== null && $lockedTransfer->provider_fee_minor === null) {
                    $updates['provider_fee_minor'] = $serviceChargeMinor;
                }
                if ($serviceTaxMinor !== null && $lockedTransfer->provider_tax_minor === null) {
                    $updates['provider_tax_minor'] = $serviceTaxMinor;
                }

                if (in_array($event->event_type, ['SETTLEMENT_SUCCESS', 'VENDOR_SETTLEMENT_SUCCESS'], true)
                    && $lockedTransfer->status !== ProviderTransferStatus::Failed
                    && $lockedTransfer->status !== ProviderTransferStatus::Reversed) {
                    $updates['status'] = ProviderTransferStatus::Processed;
                    $updates['processed_at'] = $lockedTransfer->processed_at ?? $now;
                } elseif (in_array($event->event_type, ['SETTLEMENT_FAILED', 'VENDOR_SETTLEMENT_FAILED'], true)
                    && $lockedTransfer->status !== ProviderTransferStatus::Processed
                    && $lockedTransfer->status !== ProviderTransferStatus::Reversed) {
                    $updates['status'] = ProviderTransferStatus::Failed;
                    $updates['error_code'] = 'CASHFREE_SETTLEMENT_FAILED';
                    $updates['error_description'] = Str::limit(
                        (string) ($settlementData['reason'] ?? $settlementData['message'] ?? 'Cashfree settlement transfer failed.'),
                        250,
                        '',
                    );
                }

                $lockedTransfer->forceFill($updates)->save();

                if ($lockedSettlement !== null) {
                    if ($lockedTransfer->status === ProviderTransferStatus::Processed) {
                        $ledger->recordTransferCompleted($lockedTransfer->setRelation('settlement', $lockedSettlement));
                    }

                    if ($utr !== null && $utr !== '') {
                        $lockedSettlement->forceFill(['provider_utr' => $utr])->save();
                    }

                    $statusUpdater->execute($lockedSettlement, $now, $mode);

                    if ($lockedTransfer->status !== $previousStatus
                        && in_array($lockedTransfer->status, [ProviderTransferStatus::Processed, ProviderTransferStatus::Failed], true)) {
                        app(ReconcilePartnerTransfer::class)->notify($lockedTransfer, $lockedSettlement);
                    }
                }
            }

            return true;
        }, 3);
    }

    private function extractOptionalMinorAmount(mixed $value): ?int
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return MoneyConverter::rupeesToPaise($value);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $reversalData
     */
    private function applyCashfreeReversal(
        ProviderTransfer $transfer,
        ?PartnerSettlement $settlement,
        array $reversalData,
        FinancialLedgerService $ledger,
        UpdatePartnerSettlementTransferStatus $statusUpdater,
        string $mode,
        CarbonImmutable $now,
    ): void {
        if ($transfer->status !== ProviderTransferStatus::Processed && $transfer->status !== ProviderTransferStatus::Reversed) {
            throw new RuntimeException('Cashfree reported a split reversal before local split completion.');
        }

        $reversalId = trim((string) ($reversalData['reversal_id'] ?? $reversalData['id'] ?? ''));
        $amountMinor = isset($reversalData['amount_minor']) && is_int($reversalData['amount_minor'])
            ? $reversalData['amount_minor']
            : (isset($reversalData['amount']) && is_numeric($reversalData['amount'])
                ? MoneyConverter::rupeesToPaise($reversalData['amount'])
                : $transfer->amount_minor);

        $reversal = $reversalId !== ''
            ? ProviderTransferReversal::query()->where('gateway_reversal_id', $reversalId)->lockForUpdate()->first()
            : null;

        if ($reversal === null) {
            $reversal = ProviderTransferReversal::query()
                ->where('provider_transfer_id', $transfer->id)
                ->whereNull('gateway_reversal_id')
                ->lockForUpdate()
                ->first();
        }

        if ($reversal === null) {
            $reversal = ProviderTransferReversal::query()->create([
                'reversal_reference' => 'REV-CF-'.strtoupper(Str::random(10)),
                'provider_transfer_id' => $transfer->id,
                'gateway_reversal_id' => $reversalId !== '' ? $reversalId : null,
                'amount_minor' => max(1, $amountMinor),
                'currency' => (string) ($reversalData['currency'] ?? $transfer->currency),
                'status' => 'processed',
                'reason' => (string) ($reversalData['reason'] ?? 'Cashfree Easy Split reversal webhook'),
                'processed_at' => $now,
            ]);
        } elseif ($reversal->status !== 'processed' || ($reversalId !== '' && $reversal->gateway_reversal_id === null)) {
            $reversal->forceFill([
                'status' => 'processed',
                'processed_at' => $reversal->processed_at ?? $now,
                'gateway_reversal_id' => $reversalId !== '' ? $reversalId : $reversal->gateway_reversal_id,
            ])->save();
        }

        $reversedTotalMinor = (int) $transfer->reversals()->where('status', 'processed')->sum('amount_minor');
        $raw = is_array($transfer->raw_response) ? $transfer->raw_response : [];

        if ($reversedTotalMinor >= $transfer->amount_minor) {
            unset($raw['transfer_status']);
            $raw['amount_reversed'] = $reversedTotalMinor;
            $transfer->forceFill([
                'status' => ProviderTransferStatus::Reversed,
                'raw_response' => $raw,
            ])->save();
        } elseif ($reversedTotalMinor > 0) {
            $raw['transfer_status'] = 'partially_reversed';
            $raw['amount_reversed'] = $reversedTotalMinor;
            $transfer->forceFill(['raw_response' => $raw])->save();
        }

        $ledger->recordTransferReversal($reversal);

        if ($settlement !== null) {
            $statusUpdater->execute($settlement, $now, $mode);
        }
    }

    /**
     * Compute a tamper-resistant event ID exclusively from signed payload identity and raw payload hash.
     *
     * Never allows an unsigned `x-idempotency-key` header alone to suppress unrelated signed events.
     */
    private function resolveUniqueEventId(
        string $modeScope,
        string $eventType,
        string $orderId,
        string $cfOrderId,
        string $paymentId,
        string $refundId,
        string $settlementId,
        string $entityStatus,
        string $eventTime,
        string $payloadHash,
    ): string {
        $fingerprint = hash('sha256', implode('|', [
            CashfreeGateway::GATEWAY_NAME,
            $modeScope,
            $eventType,
            $orderId,
            $cfOrderId,
            $paymentId,
            $refundId,
            $settlementId,
            $entityStatus,
            $eventTime,
            $payloadHash,
        ]));

        return 'cf_evt_'.substr($fingerprint, 0, 48);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storeEvent(
        string $eventId,
        string $eventType,
        ?string $orderId,
        ?string $paymentId,
        ?string $refundId,
        array $payload,
        string $payloadHash,
        ?string $headerIdempotencyKey = null,
    ): PaymentWebhookEvent {
        try {
            $event = PaymentWebhookEvent::query()->firstOrCreate(
                ['event_id' => $eventId],
                [
                    'gateway' => CashfreeGateway::GATEWAY_NAME,
                    'event_type' => $eventType,
                    'gateway_order_id' => $orderId,
                    'gateway_payment_id' => $paymentId,
                    'gateway_refund_id' => $refundId,
                    'payload' => $payload,
                    'payload_hash' => $payloadHash,
                    'header_idempotency_key' => $headerIdempotencyKey,
                    'status' => 'received',
                ],
            );

            // Guard against synthetic/colliding event IDs when payload hashes differ
            if (is_string($event->payload_hash) && $event->payload_hash !== '' && ! hash_equals($event->payload_hash, $payloadHash)) {
                $disambiguatedId = Str::limit($eventId, 100, '').'_'.substr($payloadHash, 0, 12);

                return PaymentWebhookEvent::query()->firstOrCreate(
                    ['event_id' => $disambiguatedId],
                    [
                        'gateway' => CashfreeGateway::GATEWAY_NAME,
                        'event_type' => $eventType,
                        'gateway_order_id' => $orderId,
                        'gateway_payment_id' => $paymentId,
                        'gateway_refund_id' => $refundId,
                        'payload' => $payload,
                        'payload_hash' => $payloadHash,
                        'header_idempotency_key' => $headerIdempotencyKey,
                        'status' => 'received',
                    ],
                );
            }

            return $event;
        } catch (QueryException $e) {
            $existing = PaymentWebhookEvent::query()->where('event_id', $eventId)->first();
            if ($existing instanceof PaymentWebhookEvent) {
                return $existing;
            }

            throw $e;
        }
    }
}
