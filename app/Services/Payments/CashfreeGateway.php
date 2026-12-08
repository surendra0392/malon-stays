<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Support\CashfreeJson;
use App\Support\MoneyConverter;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Official Cashfree Payment Gateway (PG API v2026-01-01) adapter for MalonStays.
 *
 * Enforces strict environment isolation, allowlisted Cashfree endpoints only,
 * exact paise <-> INR conversion via MoneyConverter, raw-body webhook HMAC-SHA256
 * verification with replay tolerance, and server-authoritative order/payment verification.
 */
class CashfreeGateway implements PaymentGateway
{
    public const GATEWAY_NAME = 'cashfree';

    public const DEFAULT_API_VERSION = '2026-01-01';

    public const SANDBOX_BASE_URL = 'https://sandbox.cashfree.com/pg';

    public const PRODUCTION_BASE_URL = 'https://api.cashfree.com/pg';

    private const ALLOWED_MODES = ['sandbox', 'production'];

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $mode = 'sandbox',
        private readonly string $apiVersion = self::DEFAULT_API_VERSION,
        private readonly bool $enabled = false,
        private readonly bool $liveEnabled = false,
        private readonly int $webhookToleranceSeconds = 300,
        private readonly int $webhookMaxRetryWindowSeconds = 86400,
        private readonly int $webhookFutureSkewSeconds = 60,
    ) {
        $this->assertValidModeAndApiVersion();

        if ($this->mode === 'production' && ! app()->isProduction()) {
            throw new RuntimeException('CRITICAL SAFETY SAFEGUARD: Cashfree production mode cannot be configured outside production.');
        }

        if ($this->liveEnabled && ! app()->isProduction()) {
            throw new RuntimeException('CRITICAL SAFETY SAFEGUARD: Cashfree live payments cannot be enabled outside production.');
        }
    }

    public function gatewayName(): string
    {
        return self::GATEWAY_NAME;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getApiVersion(): string
    {
        return $this->apiVersion;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function isLiveEnabled(): bool
    {
        return $this->liveEnabled && $this->mode === 'production' && app()->isProduction();
    }

    /**
     * Resolves the verified operational mode ('sandbox' or 'production'), or null if disabled/unsafe.
     */
    public function operationalMode(): ?string
    {
        if (! $this->enabled || ! $this->hasValidCredentials()) {
            return null;
        }

        if (app()->isProduction()) {
            return ($this->mode === 'production' && $this->liveEnabled) ? 'production' : null;
        }

        return ($this->mode === 'sandbox' && ! $this->liveEnabled) ? 'sandbox' : null;
    }

    public function baseUrl(): string
    {
        $this->assertSafeRuntimeConfiguration();

        return $this->mode === 'production'
            ? self::PRODUCTION_BASE_URL
            : self::SANDBOX_BASE_URL;
    }

    public function getPublicKey(): string
    {
        // Cashfree checkout uses server-generated payment_session_id + mode; NEVER expose client_secret.
        return $this->operationalMode() !== null ? $this->mode : '';
    }

    /**
     * @return array<string, mixed>
     */
    public function createOrder(Reservation $reservation, ReservationPayment $payment): array
    {
        $this->assertSafeRuntimeConfiguration();

        if ($payment->amount_minor < 100) {
            throw new InvalidArgumentException('Minimum Cashfree order amount is 100 paise (INR 1.00).');
        }

        if (strtoupper($payment->currency) !== 'INR') {
            throw new InvalidArgumentException('Cashfree orders currently support INR currency only.');
        }

        $merchantOrderId = self::merchantOrderIdFor($reservation, $payment);
        $phone = self::normalizeIndianPhone((string) $reservation->contact_phone);
        $expiryTime = ($reservation->payment_deadline_at !== null && $reservation->payment_deadline_at->isFuture())
            ? CarbonImmutable::instance($reservation->payment_deadline_at)->toIso8601String()
            : CarbonImmutable::now()->addMinutes(max(15, (int) config('malon.payments.checkout_expiry_minutes', 15)))->toIso8601String();

        $returnUrl = $this->buildReturnUrl($reservation, $payment, $merchantOrderId);
        $notifyUrl = $this->buildNotifyUrl();

        $payload = [
            'order_id' => $merchantOrderId,
            'order_amount' => MoneyConverter::paiseToRupeesFloat($payment->amount_minor),
            'order_currency' => 'INR',
            'customer_details' => [
                'customer_id' => 'mln_cust_'.$payment->user_id,
                'customer_name' => Str::limit(trim((string) $reservation->contact_name) ?: 'MalonStays Guest', 100, ''),
                'customer_email' => trim((string) $reservation->contact_email) ?: 'guest@malonstays.com',
                'customer_phone' => $phone,
            ],
            'order_meta' => array_filter([
                'return_url' => $returnUrl,
                'notify_url' => $notifyUrl,
            ], static fn (?string $v): bool => $v !== null && $v !== ''),
            'order_expiry_time' => $expiryTime,
            'order_note' => Str::limit("MalonStays {$reservation->booking_reference}", 200, ''),
            'order_tags' => array_filter([
                'reservation_id' => (string) $reservation->id,
                'booking_reference' => $reservation->booking_reference,
                'property_id' => (string) $reservation->property_id,
                'user_id' => (string) $payment->user_id,
                'payment_purpose' => $payment->payment_purpose->value,
                'reservation_extension_id' => $payment->reservation_extension_id !== null
                    ? (string) $payment->reservation_extension_id
                    : null,
            ], static fn (?string $v): bool => $v !== null && $v !== ''),
        ];

        $response = $this->client(retry: false)
            ->withHeaders(['x-idempotency-key' => CashfreeJson::deterministicUuid('order', $payment->idempotency_key)])
            ->post($this->baseUrl().'/orders', $payload);

        if ($response->status() === 401 || $response->status() === 403) {
            $error = $response->json('message') ?? 'Cashfree authentication failed.';
            throw new RuntimeException("Gateway Auth Error: {$error}", 401);
        }

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to create Cashfree order.';
            throw new RuntimeException("Gateway Order Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $raw */
        $raw = CashfreeJson::decodeAssoc($response->body(), 'Cashfree createOrder response');

        return $this->normalizeOrderResponse($raw, $merchantOrderId);
    }

    /**
     * Cashfree web/mobile checkout does NOT return a client-signed HMAC like Razorpay.
     * Authoritative payment confirmation MUST ALWAYS verify against Cashfree's Get Order / Get Payments APIs.
     * Therefore client-supplied checkout signatures are never accepted as standalone proof.
     */
    public function verifyCheckoutSignature(string $orderId, string $paymentId, string $signature): bool
    {
        return false;
    }

    /**
     * Official Cashfree Webhook Signature Verification (strict 13-digit ms timestamp + fresh replay window):
     * signature = Base64(HMAC-SHA256(x-webhook-timestamp + rawPayload, clientSecret))
     */
    public function verifyWebhookSignature(string $rawPayload, string $signature, ?string $timestamp = null): bool
    {
        $evaluation = $this->evaluateWebhookAuthenticity($rawPayload, $signature, $timestamp);

        return $evaluation['valid'] && $evaluation['fresh'];
    }

    /**
     * Evaluate Cashfree webhook authenticity while distinguishing replay tolerance from legitimate provider retries.
     *
     * Cashfree webhook retries retain the original signed `x-webhook-timestamp` (13-digit Unix ms) and signature.
     * Separating signature integrity from freshness ensures valid delayed retries (e.g. 10m / 30m) are never
     * silently lost while malformed, untrimmed, or 10-digit second timestamps remain strictly rejected.
     *
     * @return array{
     *     valid: bool,
     *     fresh: bool,
     *     signature_valid: bool,
     *     timestamp_valid: bool,
     *     state: 'valid'|'delayed_retry'|'future'|'stale'|'invalid_timestamp'|'invalid_signature',
     *     timestamp_ms: int|null,
     *     age_seconds: int|null,
     * }
     */
    public function evaluateWebhookAuthenticity(string $rawPayload, string $signature, ?string $timestamp = null): array
    {
        if ($rawPayload === '' || $signature === '' || $signature !== trim($signature) || $timestamp === null || $this->clientSecret === '') {
            return [
                'valid' => false,
                'fresh' => false,
                'signature_valid' => false,
                'timestamp_valid' => false,
                'state' => $timestamp === null ? 'invalid_timestamp' : 'invalid_signature',
                'timestamp_ms' => null,
                'age_seconds' => null,
            ];
        }

        if (preg_match('/^\d{13}$/D', $timestamp) !== 1) {
            return [
                'valid' => false,
                'fresh' => false,
                'signature_valid' => false,
                'timestamp_valid' => false,
                'state' => 'invalid_timestamp',
                'timestamp_ms' => null,
                'age_seconds' => null,
            ];
        }

        $expected = base64_encode(hash_hmac('sha256', $timestamp.$rawPayload, $this->clientSecret, true));
        if (! hash_equals($expected, $signature)) {
            return [
                'valid' => false,
                'fresh' => false,
                'signature_valid' => false,
                'timestamp_valid' => true,
                'state' => 'invalid_signature',
                'timestamp_ms' => (int) $timestamp,
                'age_seconds' => null,
            ];
        }

        $tsMs = (int) $timestamp;
        $nowMs = (int) CarbonImmutable::now()->getTimestampMs();
        $ageSeconds = intdiv($nowMs - $tsMs, 1000);

        $maxFutureMs = min($this->webhookFutureSkewSeconds, $this->webhookToleranceSeconds) * 1000;
        if ($tsMs > ($nowMs + $maxFutureMs)) {
            return [
                'valid' => false,
                'fresh' => false,
                'signature_valid' => true,
                'timestamp_valid' => false,
                'state' => 'future',
                'timestamp_ms' => $tsMs,
                'age_seconds' => $ageSeconds,
            ];
        }

        $toleranceMs = $this->webhookToleranceSeconds * 1000;
        if (($nowMs - $tsMs) <= $toleranceMs) {
            return [
                'valid' => true,
                'fresh' => true,
                'signature_valid' => true,
                'timestamp_valid' => true,
                'state' => 'valid',
                'timestamp_ms' => $tsMs,
                'age_seconds' => $ageSeconds,
            ];
        }

        $maxRetryMs = max($this->webhookToleranceSeconds, $this->webhookMaxRetryWindowSeconds) * 1000;
        if (($nowMs - $tsMs) <= $maxRetryMs) {
            return [
                'valid' => true,
                'fresh' => false,
                'signature_valid' => true,
                'timestamp_valid' => true,
                'state' => 'delayed_retry',
                'timestamp_ms' => $tsMs,
                'age_seconds' => $ageSeconds,
            ];
        }

        return [
            'valid' => false,
            'fresh' => false,
            'signature_valid' => true,
            'timestamp_valid' => false,
            'state' => 'stale',
            'timestamp_ms' => $tsMs,
            'age_seconds' => $ageSeconds,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchPayment(string $paymentId, ?string $orderId = null): array
    {
        $this->assertSafeRuntimeConfiguration();

        if (trim($paymentId) === '') {
            throw new InvalidArgumentException('Payment ID cannot be empty.');
        }

        $resolvedOrderId = $orderId;
        if ($resolvedOrderId === null || trim($resolvedOrderId) === '') {
            $stored = ReservationPayment::query()
                ->where('gateway', self::GATEWAY_NAME)
                ->where('gateway_payment_id', $paymentId)
                ->value('gateway_order_id');
            $resolvedOrderId = is_string($stored) ? $stored : '';
        }

        if ($resolvedOrderId === '') {
            throw new InvalidArgumentException('Cashfree payment lookup requires an associated order_id.');
        }

        $response = $this->client()
            ->get($this->baseUrl().'/orders/'.rawurlencode($resolvedOrderId).'/payments/'.rawurlencode($paymentId));

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to fetch Cashfree payment details.';
            throw new RuntimeException("Gateway Payment Fetch Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $raw */
        $raw = CashfreeJson::decodeAssoc($response->body(), 'Cashfree fetchPayment response');

        return $this->normalizePaymentEntity($raw, $resolvedOrderId);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchOrder(string $orderId): array
    {
        $this->assertSafeRuntimeConfiguration();

        if (trim($orderId) === '') {
            throw new InvalidArgumentException('Order ID cannot be empty.');
        }

        $response = $this->client()
            ->get($this->baseUrl().'/orders/'.rawurlencode($orderId));

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to fetch Cashfree order details.';
            throw new RuntimeException("Gateway Order Fetch Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $raw */
        $raw = CashfreeJson::decodeAssoc($response->body(), 'Cashfree fetchOrder response');

        return $this->normalizeOrderResponse($raw, $orderId);
    }

    /**
     * Because our deterministic merchant order_id is stored as receipt, lookup by receipt queries GET /orders/{receipt}.
     *
     * @return array<string, mixed>|null
     */
    public function fetchOrderByReceipt(string $receipt): ?array
    {
        $this->assertSafeRuntimeConfiguration();

        if (trim($receipt) === '') {
            return null;
        }

        $response = $this->client()
            ->get($this->baseUrl().'/orders/'.rawurlencode($receipt));

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Cashfree order lookup failed.';
            throw new RuntimeException("Gateway Order Lookup Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $raw */
        $raw = CashfreeJson::decodeAssoc($response->body(), 'Cashfree fetchOrderByReceipt response');

        return $this->normalizeOrderResponse($raw, $receipt);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchOrderPayments(string $orderId): array
    {
        $this->assertSafeRuntimeConfiguration();

        if (trim($orderId) === '') {
            throw new InvalidArgumentException('Order ID cannot be empty.');
        }

        $response = $this->client()
            ->get($this->baseUrl().'/orders/'.rawurlencode($orderId).'/payments');

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to fetch Cashfree order payments.';
            throw new RuntimeException("Gateway Order Payments Error: {$error}", $response->status());
        }

        $items = CashfreeJson::decodeAssoc($response->body(), 'Cashfree fetchOrderPayments response');
        if (! is_array($items) || ! array_is_list($items)) {
            throw new RuntimeException('Cashfree returned an invalid order payments collection.');
        }

        $normalized = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $normalized[] = $this->normalizePaymentEntity($item, $orderId);
        }

        return $normalized;
    }

    /**
     * Initiate full or partial refund via POST /orders/{order_id}/refunds.
     *
     * @param  list<array{vendor_id: string, amount_minor: int}>  $vendorSplits
     * @return array<string, mixed>
     */
    public function createRefund(
        ReservationPayment $payment,
        int $amountMinor,
        string $reason,
        string $idempotencyKey,
        array $vendorSplits = [],
    ): array {
        $this->assertSafeRuntimeConfiguration();

        if ($payment->gateway !== self::GATEWAY_NAME) {
            throw new InvalidArgumentException('Cashfree cannot refund a payment originated by another gateway.');
        }

        if (blank($payment->gateway_order_id)) {
            throw new InvalidArgumentException('Cannot refund a Cashfree payment without a gateway_order_id.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Refund amount must be positive.');
        }

        $merchantRefundId = self::merchantRefundIdFor($idempotencyKey);
        $payload = [
            'refund_id' => $merchantRefundId,
            'refund_amount' => MoneyConverter::paiseToRupeesFloat($amountMinor),
            'refund_note' => Str::limit(trim($reason) ?: 'MalonStays refund', 100, ''),
            'refund_speed' => 'STANDARD',
        ];

        if ($vendorSplits !== []) {
            $payload['refund_splits'] = array_map(static fn (array $split): array => [
                'vendor_id' => $split['vendor_id'],
                'amount' => MoneyConverter::paiseToRupeesFloat($split['amount_minor']),
            ], $vendorSplits);
        }

        $response = $this->client(retry: false)
            ->withHeaders(['x-idempotency-key' => CashfreeJson::deterministicUuid('refund', $idempotencyKey)])
            ->post($this->baseUrl().'/orders/'.rawurlencode($payment->gateway_order_id).'/refunds', $payload);

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to create Cashfree refund.';
            throw new RuntimeException("Gateway Refund Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $raw */
        $raw = CashfreeJson::decodeAssoc($response->body(), 'Cashfree createRefund response');

        return $this->normalizeRefundEntity($raw, $payment->gateway_order_id, (string) $payment->gateway_payment_id);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchRefund(string $refundId, ?string $orderId = null): array
    {
        $this->assertSafeRuntimeConfiguration();

        if (trim($refundId) === '') {
            throw new InvalidArgumentException('Refund ID cannot be empty.');
        }

        $resolvedOrderId = $orderId;
        $resolvedPaymentId = '';
        if ($resolvedOrderId === null || trim($resolvedOrderId) === '') {
            /** @var ReservationRefund|null $stored */
            $stored = ReservationRefund::query()
                ->with('payment')
                ->where('gateway_refund_id', $refundId)
                ->orWhere('provider_refund_reference', $refundId)
                ->first();
            $storedPayment = $stored?->payment;
            $resolvedOrderId = $storedPayment instanceof ReservationPayment ? $storedPayment->gateway_order_id : null;
            $resolvedPaymentId = $storedPayment instanceof ReservationPayment ? (string) ($storedPayment->gateway_payment_id ?? '') : '';
        }

        if (! is_string($resolvedOrderId) || trim($resolvedOrderId) === '') {
            throw new InvalidArgumentException('Cashfree refund lookup requires an associated order_id.');
        }

        $response = $this->client()
            ->get($this->baseUrl().'/orders/'.rawurlencode($resolvedOrderId).'/refunds/'.rawurlencode($refundId));

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to fetch Cashfree refund details.';
            throw new RuntimeException("Gateway Refund Fetch Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $raw */
        $raw = CashfreeJson::decodeAssoc($response->body(), 'Cashfree fetchRefund response');

        return $this->normalizeRefundEntity($raw, $resolvedOrderId, $resolvedPaymentId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchRefundByReceipt(string $paymentId, string $receipt): ?array
    {
        $this->assertSafeRuntimeConfiguration();

        $payment = ReservationPayment::query()
            ->where('gateway', self::GATEWAY_NAME)
            ->where(function ($query) use ($paymentId): void {
                $query->where('gateway_payment_id', $paymentId)
                    ->orWhere('gateway_order_id', $paymentId);
            })
            ->first();

        if (! $payment instanceof ReservationPayment || blank($payment->gateway_order_id)) {
            return null;
        }

        $response = $this->client()
            ->get($this->baseUrl().'/orders/'.rawurlencode($payment->gateway_order_id).'/refunds');

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw new RuntimeException('Cashfree refund collection lookup returned an invalid response.');
        }

        $items = CashfreeJson::decodeAssoc($response->body(), 'Cashfree fetchRefundByReceipt response');
        if (! is_array($items) || ! array_is_list($items)) {
            throw new RuntimeException('Cashfree returned an invalid refunds collection.');
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $refundId = (string) ($item['refund_id'] ?? '');
            if ($refundId === $receipt || $refundId === self::merchantRefundIdFor($receipt)) {
                return $this->normalizeRefundEntity($item, $payment->gateway_order_id, (string) $payment->gateway_payment_id);
            }
        }

        return null;
    }

    /**
     * Safe read-only credential & endpoint health check without creating an order.
     *
     * @return array{ok: bool, message: string, mode: string, api_version: string, endpoint: string}
     */
    public function testConnection(): array
    {
        $this->assertSafeRuntimeConfiguration();

        $endpoint = $this->baseUrl();
        $probeOrderId = 'mln_probe_'.strtolower(Str::random(10));

        $response = $this->client(retry: false)
            ->get($endpoint.'/orders/'.rawurlencode($probeOrderId));

        if ($response->status() === 401 || $response->status() === 403) {
            return [
                'ok' => false,
                'message' => (string) ($response->json('message') ?? 'Cashfree authentication rejected (HTTP '.$response->status().').'),
                'mode' => $this->mode,
                'api_version' => $this->apiVersion,
                'endpoint' => $endpoint,
            ];
        }

        if ($response->status() === 404 || $response->successful()) {
            return [
                'ok' => true,
                'message' => "Cashfree {$this->mode} credentials authenticated successfully (API {$this->apiVersion}).",
                'mode' => $this->mode,
                'api_version' => $this->apiVersion,
                'endpoint' => $endpoint,
            ];
        }

        return [
            'ok' => false,
            'message' => (string) ($response->json('message') ?? 'Cashfree connection probe returned HTTP '.$response->status().'.'),
            'mode' => $this->mode,
            'api_version' => $this->apiVersion,
            'endpoint' => $endpoint,
        ];
    }

    /**
     * Deterministic Cashfree merchant order_id (max 50 chars, alphanumeric + _/-).
     */
    public static function merchantOrderIdFor(Reservation $reservation, ReservationPayment $payment): string
    {
        $receipt = $payment->metadata['gateway_order_receipt'] ?? null;
        if (is_string($receipt) && preg_match('/^[a-zA-Z0-9_-]{4,50}$/D', $receipt) === 1) {
            return $receipt;
        }

        $suffix = substr(hash('sha256', $reservation->id.'|'.$payment->id.'|'.$payment->idempotency_key), 0, 20);

        return 'mln_ord_'.$suffix;
    }

    /**
     * Deterministic Cashfree merchant refund_id (max 40 chars, alphanumeric + _/-).
     */
    public static function merchantRefundIdFor(string $idempotencyKey): string
    {
        if (preg_match('/^(cf_rfnd_|mln_rfnd_)[a-zA-Z0-9_-]{4,30}$/D', $idempotencyKey) === 1) {
            return $idempotencyKey;
        }

        return 'mln_rfnd_'.substr(hash('sha256', $idempotencyKey), 0, 24);
    }

    public static function isCashfreeOrderId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^(mln_ord_|cf_ord_|order_)[A-Za-z0-9_-]{4,80}$/D', $id) === 1;
    }

    public static function isCashfreePaymentId(mixed $id): bool
    {
        return is_string($id)
            && ! str_starts_with($id, 'pay_')
            && preg_match('/^(cf_pay_)?[A-Za-z0-9_-]{4,80}$/D', $id) === 1;
    }

    public static function isCashfreeRefundId(mixed $id): bool
    {
        return is_string($id)
            && ! str_starts_with($id, 'rfnd_')
            && preg_match('/^(mln_rfnd_|cf_rfnd_|refund_|\d+)[A-Za-z0-9_-]{0,80}$/D', $id) === 1;
    }

    /**
     * Normalize a Cashfree PG Order API response into MalonStays' canonical provider shape.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function normalizeOrderResponse(array $raw, string $fallbackOrderId): array
    {
        $orderId = is_string($raw['order_id'] ?? null) && $raw['order_id'] !== ''
            ? $raw['order_id']
            : $fallbackOrderId;

        $amountMajor = $raw['order_amount'] ?? null;
        $amountMinor = is_int($amountMajor) || is_float($amountMajor) || is_string($amountMajor)
            ? MoneyConverter::rupeesToPaise($amountMajor)
            : null;

        $rawStatus = strtoupper(trim((string) ($raw['order_status'] ?? '')));
        $canonicalStatus = match ($rawStatus) {
            'ACTIVE' => 'created',
            'PAID' => 'paid',
            'EXPIRED' => 'expired',
            'TERMINATED', 'TERMINATION_REQUESTED' => 'cancelled',
            default => 'unknown',
        };

        return [
            'id' => $orderId,
            'order_id' => $orderId,
            'cf_order_id' => CashfreeJson::extractExactId($raw['cf_order_id'] ?? null),
            'receipt' => $orderId,
            'payment_session_id' => is_string($raw['payment_session_id'] ?? null) ? $raw['payment_session_id'] : null,
            'amount' => $amountMinor,
            'amount_paid' => $canonicalStatus === 'paid' ? ($amountMinor ?? 0) : 0,
            'currency' => strtoupper((string) ($raw['order_currency'] ?? 'INR')),
            'status' => $canonicalStatus,
            'order_status' => $rawStatus,
            'checkout_mode' => $this->mode,
            'gateway' => self::GATEWAY_NAME,
            'raw' => $raw,
        ];
    }

    /**
     * Normalize a Cashfree PG Payment entity (from Get Payments API or Webhook) into canonical provider shape.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function normalizePaymentEntity(array $raw, ?string $fallbackOrderId = null): array
    {
        $cfPaymentId = CashfreeJson::extractExactId($raw['cf_payment_id'] ?? null)
            ?? CashfreeJson::extractExactId($raw['id'] ?? null)
            ?? '';
        $orderId = is_string($raw['order_id'] ?? null) && $raw['order_id'] !== ''
            ? $raw['order_id']
            : (string) ($fallbackOrderId ?? '');

        $amountMajor = $raw['payment_amount'] ?? $raw['order_amount'] ?? null;
        $amountMinor = is_int($amountMajor) || is_float($amountMajor) || is_string($amountMajor)
            ? MoneyConverter::rupeesToPaise($amountMajor)
            : null;

        $rawStatus = strtoupper(trim((string) ($raw['payment_status'] ?? '')));
        $canonicalStatus = match ($rawStatus) {
            'SUCCESS' => 'captured',
            'FAILED', 'USER_DROPPED', 'CANCELLED' => 'failed',
            'PENDING', 'FLAGGED', 'INCOMPLETE' => 'pending',
            'NOT_ATTEMPTED' => 'created',
            'VOID' => 'cancelled',
            default => 'unknown',
        };

        $paymentTime = null;
        if (is_string($raw['payment_time'] ?? null) && $raw['payment_time'] !== '') {
            try {
                $paymentTime = CarbonImmutable::parse($raw['payment_time'])->timestamp;
            } catch (Throwable) {
                $paymentTime = null;
            }
        }

        return [
            'id' => $cfPaymentId,
            'cf_payment_id' => $cfPaymentId,
            'order_id' => $orderId,
            'amount' => $amountMinor,
            'currency' => strtoupper((string) ($raw['payment_currency'] ?? 'INR')),
            'status' => $canonicalStatus,
            'provider_status' => $rawStatus,
            'method' => is_string($raw['payment_group'] ?? null) ? $raw['payment_group'] : null,
            'bank_reference' => is_string($raw['bank_reference'] ?? null) ? $raw['bank_reference'] : null,
            'payment_message' => is_string($raw['payment_message'] ?? null) ? $raw['payment_message'] : null,
            'created_at' => $paymentTime,
            'gateway' => self::GATEWAY_NAME,
            'raw' => $raw,
        ];
    }

    /**
     * Normalize a Cashfree PG Refund entity into canonical provider shape.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function normalizeRefundEntity(array $raw, ?string $fallbackOrderId = null, ?string $fallbackPaymentId = null): array
    {
        $cfRefundId = CashfreeJson::extractExactId($raw['cf_refund_id'] ?? null);
        $merchantRefundId = is_string($raw['refund_id'] ?? null) && $raw['refund_id'] !== ''
            ? $raw['refund_id']
            : ($cfRefundId ?? '');
        $orderId = is_string($raw['order_id'] ?? null) && $raw['order_id'] !== ''
            ? $raw['order_id']
            : (string) ($fallbackOrderId ?? '');
        $cfPaymentId = CashfreeJson::extractExactId($raw['cf_payment_id'] ?? null)
            ?? (string) ($fallbackPaymentId ?? '');

        $amountMajor = $raw['refund_amount'] ?? null;
        $amountMinor = is_int($amountMajor) || is_float($amountMajor) || is_string($amountMajor)
            ? MoneyConverter::rupeesToPaise($amountMajor)
            : null;

        $rawStatus = strtoupper(trim((string) ($raw['refund_status'] ?? '')));
        $canonicalStatus = match ($rawStatus) {
            'SUCCESS' => 'processed',
            'PENDING', 'ONHOLD' => 'pending',
            'CANCELLED', 'FAILED' => 'failed',
            default => 'unknown',
        };

        $processedTs = null;
        $timeSource = $raw['processed_at'] ?? $raw['created_at'] ?? null;
        if (is_string($timeSource) && $timeSource !== '') {
            try {
                $processedTs = CarbonImmutable::parse($timeSource)->timestamp;
            } catch (Throwable) {
                $processedTs = null;
            }
        }

        return [
            'id' => $merchantRefundId,
            'refund_id' => $merchantRefundId,
            'cf_refund_id' => $cfRefundId,
            'order_id' => $orderId,
            'payment_id' => $cfPaymentId,
            'receipt' => $merchantRefundId,
            'amount' => $amountMinor,
            'currency' => strtoupper((string) ($raw['refund_currency'] ?? 'INR')),
            'status' => $canonicalStatus,
            'provider_status' => $rawStatus,
            'refund_arn' => is_string($raw['refund_arn'] ?? null) ? $raw['refund_arn'] : null,
            'status_description' => is_string($raw['status_description'] ?? null) ? $raw['status_description'] : null,
            'created_at' => $processedTs,
            'gateway' => self::GATEWAY_NAME,
            'raw' => $raw,
        ];
    }

    private function buildReturnUrl(Reservation $reservation, ReservationPayment $payment, string $orderId): string
    {
        $base = rtrim((string) config('app.url', 'http://malon.test'), '/');

        if ($payment->isStayExtension()) {
            return $base.'/reservations/'.rawurlencode($reservation->booking_reference)
                .'?cf_return=1&cf_purpose=stay_extension&cf_order_id='.rawurlencode($orderId);
        }

        return $base.'/reservations/'.rawurlencode($reservation->booking_reference)
            .'/payment/return?cf_order_id='.rawurlencode($orderId);
    }

    private function buildNotifyUrl(): ?string
    {
        $base = rtrim((string) config('app.url', ''), '/');
        if ($base === '' || ! str_starts_with($base, 'https://')) {
            // Cashfree notify_url requires HTTPS in live/sandbox; omit on local http://malon.test.
            return null;
        }

        return $base.'/webhooks/cashfree';
    }

    private static function normalizeIndianPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        if (preg_match('/^[6-9]\d{9}$/D', $digits) === 1) {
            return $digits;
        }

        return '9999999999';
    }

    private function hasValidCredentials(): bool
    {
        if (trim($this->clientId) === '' || trim($this->clientSecret) === '') {
            return false;
        }

        $lowerId = strtolower($this->clientId);
        $lowerSecret = strtolower($this->clientSecret);

        // Guard against accidentally pasting Razorpay keys or placeholder strings into Cashfree config
        if (str_starts_with($lowerId, 'rzp_') || str_contains($lowerId, 'placeholder') || str_contains($lowerSecret, 'placeholder')) {
            return false;
        }

        return true;
    }

    private function assertValidModeAndApiVersion(): void
    {
        if (! in_array($this->mode, self::ALLOWED_MODES, true)) {
            throw new InvalidArgumentException("Unsupported Cashfree mode '{$this->mode}'. Allowed modes: sandbox, production.");
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $this->apiVersion) !== 1) {
            throw new InvalidArgumentException("Invalid Cashfree API version '{$this->apiVersion}'. Expected YYYY-MM-DD.");
        }
    }

    private function assertSafeRuntimeConfiguration(): void
    {
        $this->assertValidModeAndApiVersion();

        if (! $this->enabled) {
            throw new RuntimeException('Cashfree Payments is currently disabled.', 503);
        }

        if (! $this->hasValidCredentials()) {
            throw new RuntimeException('Cashfree API credentials are missing or invalid.', 401);
        }

        if (app()->isProduction()) {
            if ($this->mode !== 'production' || ! $this->liveEnabled) {
                throw new RuntimeException('CRITICAL SAFETY SAFEGUARD: Cashfree production requires CASHFREE_MODE=production and explicit CASHFREE_LIVE_ENABLED=true.', 503);
            }
        } else {
            if ($this->mode === 'production' || $this->liveEnabled) {
                throw new RuntimeException('CRITICAL SAFETY SAFEGUARD: Cashfree live/production processing is blocked outside production.', 503);
            }
        }
    }

    private function client(bool $retry = true): PendingRequest
    {
        $this->assertSafeRuntimeConfiguration();

        $request = Http::withHeaders([
            'x-client-id' => $this->clientId,
            'x-client-secret' => $this->clientSecret,
            'x-api-version' => $this->apiVersion,
            'Accept' => 'application/json',
        ])
            ->asJson()
            ->withoutRedirecting()
            ->timeout(15);

        if ($retry) {
            $request = $request->retry(2, 200, static function (Throwable $exception): bool {
                if ($exception instanceof ConnectionException) {
                    return true;
                }

                if ($exception instanceof RequestException) {
                    $status = $exception->response->status();

                    return $status === 429 || $status >= 500;
                }

                return false;
            }, throw: false);
        }

        return $request;
    }
}
