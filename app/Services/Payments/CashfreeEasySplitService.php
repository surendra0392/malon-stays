<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Support\CashfreeJson;
use App\Support\MoneyConverter;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Cashfree Easy Split marketplace vendor & split settlement service (PG API v2026-01-01).
 *
 * Strictly independent activation flag (`CASHFREE_EASY_SPLIT_ENABLED`) separate from
 * Payment Gateway collection (`CASHFREE_ENABLED`). Never simulates completed vendor
 * settlements and never reuses Razorpay linked-account (`acc_*`) identifiers.
 */
class CashfreeEasySplitService
{
    public const MINIMUM_SPLIT_MINOR = 100;

    public const DEFAULT_API_VERSION = '2026-01-01';

    private const ALLOWED_MODES = ['sandbox', 'production'];

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $mode = 'sandbox',
        private readonly string $apiVersion = self::DEFAULT_API_VERSION,
        private readonly bool $easySplitEnabled = false,
        private readonly bool $liveEnabled = false,
        private readonly int $defaultScheduleOption = 1,
        private readonly int $minSplitDelaySeconds = 120,
        private readonly int $maxSplitWindowDays = 2,
        private readonly bool $deferredHoldEnabled = false,
        private readonly int $deferredHoldMaxDays = 45,
    ) {
        if (! in_array($this->mode, self::ALLOWED_MODES, true)) {
            throw new InvalidArgumentException("Unsupported Cashfree Easy Split mode '{$this->mode}'.");
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $this->apiVersion) !== 1) {
            throw new InvalidArgumentException("Invalid Cashfree Easy Split API version '{$this->apiVersion}'.");
        }
    }

    public function isEasySplitEnabled(): bool
    {
        return $this->easySplitEnabled;
    }

    public function credentialMode(): ?string
    {
        if (! $this->hasValidCredentials()) {
            return null;
        }

        if (app()->isProduction()) {
            return ($this->mode === 'production' && $this->liveEnabled) ? 'production' : null;
        }

        return ($this->mode === 'sandbox' && ! $this->liveEnabled) ? 'sandbox' : null;
    }

    public function canSplit(): bool
    {
        return $this->easySplitEnabled && $this->credentialMode() !== null;
    }

    public function minSplitDelaySeconds(): int
    {
        return $this->minSplitDelaySeconds;
    }

    public function isDeferredHoldEnabled(): bool
    {
        return $this->deferredHoldEnabled;
    }

    public function effectiveMaxSplitWindowDays(): int
    {
        return $this->deferredHoldEnabled
            ? max($this->maxSplitWindowDays, min(45, $this->deferredHoldMaxDays))
            : min(45, $this->maxSplitWindowDays);
    }

    public function isBeforeStabilizationWindow(CarbonImmutable $capturedAt, ?CarbonImmutable $now = null): bool
    {
        if ($this->minSplitDelaySeconds <= 0) {
            return false;
        }

        $reference = $now ?? CarbonImmutable::now();

        return $capturedAt->addSeconds($this->minSplitDelaySeconds)->greaterThan($reference);
    }

    public function stabilizationReadyAt(CarbonImmutable $capturedAt): CarbonImmutable
    {
        return $capturedAt->addSeconds(max(0, $this->minSplitDelaySeconds));
    }

    public function isBeyondSplitWindow(CarbonImmutable $capturedAt, ?CarbonImmutable $now = null): bool
    {
        $reference = $now ?? CarbonImmutable::now();

        return $capturedAt->addDays($this->effectiveMaxSplitWindowDays())->lessThan($reference);
    }

    public function baseUrl(): string
    {
        $mode = $this->credentialMode();
        if ($mode === null) {
            throw new RuntimeException('Cashfree Easy Split credentials or environment mode are invalid.');
        }

        return $mode === 'production'
            ? CashfreeGateway::PRODUCTION_BASE_URL
            : CashfreeGateway::SANDBOX_BASE_URL;
    }

    public static function vendorIdFor(Owner $owner): string
    {
        return 'mln_vdr_'.$owner->id;
    }

    public static function isCashfreeVendorId(mixed $vendorId): bool
    {
        return is_string($vendorId)
            && preg_match('/^[a-zA-Z0-9_-]{4,64}$/D', $vendorId) === 1
            && ! str_starts_with($vendorId, 'acc_');
    }

    /**
     * Mathematical conservation check: sum(vendorSplits) + platformRetained === orderAmount.
     *
     * @param  list<array{vendor_id: string, amount_minor: int}>  $splits
     */
    public static function validateSplitConservation(int $orderAmountMinor, array $splits, int $platformRetainedMinor): void
    {
        if ($orderAmountMinor < self::MINIMUM_SPLIT_MINOR) {
            throw new InvalidArgumentException('Order amount must be at least 100 paise for Easy Split.');
        }

        if ($platformRetainedMinor < 0) {
            throw new InvalidArgumentException('Platform retained amount cannot be negative.');
        }

        $totalVendorMinor = 0;
        foreach ($splits as $split) {
            if (! self::isCashfreeVendorId($split['vendor_id'])) {
                throw new InvalidArgumentException('Invalid Cashfree vendor_id in split allocation.');
            }
            if ($split['amount_minor'] < self::MINIMUM_SPLIT_MINOR) {
                throw new InvalidArgumentException('Each Easy Split vendor allocation must be at least 100 paise.');
            }
            $totalVendorMinor += (int) $split['amount_minor'];
        }

        if ($totalVendorMinor > $orderAmountMinor) {
            throw new InvalidArgumentException('Total vendor split allocation exceeds eligible order amount.');
        }

        if (($totalVendorMinor + $platformRetainedMinor) !== $orderAmountMinor) {
            throw new InvalidArgumentException('Split conservation mismatch: vendor splits plus platform retained amount must equal order amount.');
        }
    }

    /**
     * Onboard a verified partner as a Cashfree Easy Split vendor via POST /easy-split/vendors.
     *
     * @return array<string, mixed>
     */
    public function createVendor(Owner $owner, OwnerFinancialProfile $profile, ?string $rawBankAccountNumber = null): array
    {
        $this->assertSplitOperational();

        if ($profile->owner_id !== $owner->id) {
            throw new InvalidArgumentException('Financial profile does not belong to the specified partner.');
        }

        $bankAccount = trim((string) ($rawBankAccountNumber ?? $profile->bank_account_number_encrypted ?? ''));
        if ($bankAccount === '' || blank($profile->bank_ifsc) || blank($profile->bank_beneficiary_name)) {
            throw new InvalidArgumentException('Partner bank account number, IFSC, and beneficiary name are required for Cashfree vendor onboarding.');
        }

        $vendorId = filled($profile->cashfree_vendor_id) && self::isCashfreeVendorId($profile->cashfree_vendor_id)
            ? (string) $profile->cashfree_vendor_id
            : self::vendorIdFor($owner);

        $payload = $this->buildVendorPayload($vendorId, $owner, $profile, $bankAccount);

        $response = $this->client(retry: false)
            ->post($this->baseUrl().'/easy-split/vendors', $payload);

        $errorCode = strtolower((string) ($response->json('code') ?? ''));
        $errorMsg = strtolower((string) ($response->json('message') ?? ''));
        if ($response->status() === 409
            || str_contains($errorCode, 'already_exists')
            || str_contains($errorMsg, 'already exists')) {
            return $this->fetchVendor($vendorId);
        }

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to onboard Cashfree Easy Split vendor.';
            throw new RuntimeException("Cashfree Easy Split Vendor Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $data */
        $data = CashfreeJson::decodeAssoc($response->body(), 'Cashfree createVendor response');

        return $this->normalizeVendorResponse($data, $vendorId);
    }

    /**
     * Update an existing Cashfree Easy Split vendor via PATCH /easy-split/vendors/{vendor_id}.
     *
     * @return array<string, mixed>
     */
    public function updateVendor(Owner $owner, OwnerFinancialProfile $profile, ?string $rawBankAccountNumber = null): array
    {
        $this->assertSplitOperational();

        if ($profile->owner_id !== $owner->id) {
            throw new InvalidArgumentException('Financial profile does not belong to the specified partner.');
        }

        $vendorId = (string) $profile->cashfree_vendor_id;
        if (! self::isCashfreeVendorId($vendorId)) {
            throw new InvalidArgumentException('Partner does not have a valid Cashfree vendor ID to update.');
        }

        $bankAccount = trim((string) ($rawBankAccountNumber ?? $profile->bank_account_number_encrypted ?? ''));
        if ($bankAccount === '' || blank($profile->bank_ifsc) || blank($profile->bank_beneficiary_name)) {
            throw new InvalidArgumentException('Partner bank details are incomplete for Cashfree vendor update.');
        }

        $payload = $this->buildVendorPayload($vendorId, $owner, $profile, $bankAccount);
        unset($payload['vendor_id']);

        $response = $this->client(retry: false)
            ->patch($this->baseUrl().'/easy-split/vendors/'.rawurlencode($vendorId), $payload);

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to update Cashfree Easy Split vendor.';
            throw new RuntimeException("Cashfree Easy Split Vendor Update Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $data */
        $data = CashfreeJson::decodeAssoc($response->body(), 'Cashfree updateVendor response');

        return $this->normalizeVendorResponse($data, $vendorId);
    }

    /**
     * Fetch vendor status and verification details via GET /easy-split/vendors/{vendor_id}.
     *
     * @return array<string, mixed>
     */
    public function fetchVendor(string $vendorId): array
    {
        $this->assertSplitOperational();

        if (! self::isCashfreeVendorId($vendorId)) {
            throw new InvalidArgumentException('Invalid Cashfree vendor ID.');
        }

        $response = $this->client()
            ->get($this->baseUrl().'/easy-split/vendors/'.rawurlencode($vendorId));

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to fetch Cashfree Easy Split vendor.';
            throw new RuntimeException("Cashfree Easy Split Vendor Fetch Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $data */
        $data = CashfreeJson::decodeAssoc($response->body(), 'Cashfree fetchVendor response');

        return $this->normalizeVendorResponse($data, $vendorId);
    }

    /**
     * Trigger deferred Split After Payment via POST /easy-split/orders/{order_id}/split.
     *
     * Preserves MalonStays' post-checkout deferred partner settlement timing:
     * funds are NEVER split early before checkout, grievance clearance, and finance approval.
     *
     * @param  array<string, string>  $tags
     * @return array<string, mixed>
     */
    public function createOrderSplit(
        string $orderId,
        string $vendorId,
        int $amountMinor,
        array $tags = [],
        bool $disableSplit = true,
        ?string $idempotencyKey = null,
    ): array {
        $this->assertSplitOperational();

        if (trim($orderId) === '') {
            throw new InvalidArgumentException('Cashfree order_id is required to create an Easy Split.');
        }

        if (! self::isCashfreeVendorId($vendorId)) {
            throw new InvalidArgumentException('Invalid Cashfree vendor_id for Easy Split.');
        }

        if ($amountMinor < self::MINIMUM_SPLIT_MINOR) {
            throw new InvalidArgumentException('Minimum Cashfree Easy Split amount is 100 paise (INR 1.00).');
        }

        $payload = [
            'split' => [
                [
                    'vendor_id' => $vendorId,
                    'amount' => MoneyConverter::paiseToRupeesFloat($amountMinor),
                    'tags' => $tags,
                ],
            ],
            'disable_split' => $disableSplit,
        ];

        $request = $this->client(retry: false);
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $request = $request->withHeaders(['x-idempotency-key' => CashfreeJson::deterministicUuid('split', $idempotencyKey)]);
        }

        $response = $request->post($this->baseUrl().'/easy-split/orders/'.rawurlencode($orderId).'/split', $payload);

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to create Cashfree Easy Split.';
            throw new RuntimeException("Cashfree Easy Split Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $data */
        $data = CashfreeJson::decodeAssoc($response->body(), 'Cashfree createOrderSplit response');

        return $data;
    }

    /**
     * Fetch split and settlement breakdown for an order via GET /easy-split/orders/{order_id}.
     *
     * @return array<string, mixed>
     */
    public function fetchOrderSplits(string $orderId): array
    {
        $this->assertSplitOperational();

        if (trim($orderId) === '') {
            throw new InvalidArgumentException('Order ID is required to fetch Easy Split status.');
        }

        $response = $this->client()
            ->get($this->baseUrl().'/easy-split/orders/'.rawurlencode($orderId));

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to fetch Easy Split order details.';
            throw new RuntimeException("Cashfree Easy Split Fetch Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $data */
        $data = CashfreeJson::decodeAssoc($response->body(), 'Cashfree fetchOrderSplits response');

        return $data;
    }

    /**
     * Reconcile vendor settlements, UTRs, fees, and adjustments via POST /recon/vendor.
     *
     * @return array<string, mixed>
     */
    public function reconcileVendorSettlements(
        string $vendorId,
        ?CarbonImmutable $startDate = null,
        ?CarbonImmutable $endDate = null,
        ?string $settlementId = null,
        int $limit = 50,
    ): array {
        $this->assertSplitOperational();

        if (! self::isCashfreeVendorId($vendorId)) {
            throw new InvalidArgumentException('Invalid Cashfree vendor ID for reconciliation.');
        }

        $filters = [
            'merchant_vendor_id' => $vendorId,
        ];

        if ($settlementId !== null && trim($settlementId) !== '') {
            $filters['settlement_id'] = trim($settlementId);
        } else {
            $from = ($startDate ?? CarbonImmutable::now()->subDays(7))->toIso8601String();
            $to = ($endDate ?? CarbonImmutable::now())->toIso8601String();
            $filters['start_date'] = $from;
            $filters['end_date'] = $to;
        }

        $payload = [
            'pagination' => ['limit' => max(1, min(100, $limit))],
            'filters' => $filters,
        ];

        $response = $this->client()
            ->post($this->baseUrl().'/recon/vendor', $payload);

        if (! $response->successful()) {
            $error = $response->json('message') ?? 'Failed to fetch Cashfree vendor reconciliation.';
            throw new RuntimeException("Cashfree Vendor Recon Error: {$error}", $response->status());
        }

        /** @var array<string, mixed> $data */
        $data = CashfreeJson::decodeAssoc($response->body(), 'Cashfree reconcileVendorSettlements response');

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildVendorPayload(
        string $vendorId,
        Owner $owner,
        OwnerFinancialProfile $profile,
        string $bankAccountNumber,
    ): array {
        $phone = preg_replace('/\D+/', '', (string) ($owner->phone ?? '')) ?? '';
        if (strlen($phone) === 12 && str_starts_with($phone, '91')) {
            $phone = substr($phone, 2);
        }

        $constitution = strtolower((string) ($profile->business_constitution ?: 'individual'));
        $accountType = $constitution === 'individual' ? 'INDIVIDUAL' : 'BUSINESS';
        $businessType = match ($constitution) {
            'private_limited' => 'PRIVATE_LIMITED',
            'public_limited' => 'PUBLIC_LIMITED',
            'partnership' => 'PARTNERSHIP',
            'llp' => 'LLP',
            'proprietorship' => 'PROPRIETORSHIP',
            'trust' => 'TRUST',
            'society' => 'SOCIETY',
            default => 'B2C',
        };

        $kyc = array_filter([
            'account_type' => $accountType,
            'business_type' => $businessType,
            'pan' => $profile->pan_number ? strtoupper(trim($profile->pan_number)) : null,
            'gst' => ($profile->gst_registered && filled($profile->gstin)) ? strtoupper(trim((string) $profile->gstin)) : null,
        ], static fn (?string $v): bool => $v !== null && $v !== '');

        return [
            'vendor_id' => $vendorId,
            'status' => 'ACTIVE',
            'name' => trim((string) ($profile->legal_business_name ?: $owner->name)),
            'email' => $owner->email,
            'phone' => $phone !== '' ? $phone : '9999999999',
            'verify_account' => true,
            'dashboard_access' => false,
            'schedule_option' => $profile->cashfree_settlement_schedule_option ?: $this->defaultScheduleOption,
            'bank' => [
                'account_number' => $bankAccountNumber,
                'account_holder' => trim((string) $profile->bank_beneficiary_name),
                'ifsc' => strtoupper(trim((string) $profile->bank_ifsc)),
            ],
            'kyc_details' => $kyc,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeVendorResponse(array $raw, string $fallbackVendorId): array
    {
        return [
            'vendor_id' => is_string($raw['vendor_id'] ?? null) && $raw['vendor_id'] !== '' ? $raw['vendor_id'] : $fallbackVendorId,
            'status' => strtoupper(trim((string) ($raw['status'] ?? 'IN_REVIEW'))),
            'name' => is_string($raw['name'] ?? null) ? $raw['name'] : null,
            'email' => is_string($raw['email'] ?? null) ? $raw['email'] : null,
            'schedule_option' => $raw['schedule_option'] ?? null,
            'raw' => $raw,
        ];
    }

    private function hasValidCredentials(): bool
    {
        if (trim($this->clientId) === '' || trim($this->clientSecret) === '') {
            return false;
        }

        $lowerId = strtolower($this->clientId);
        $lowerSecret = strtolower($this->clientSecret);

        if (str_starts_with($lowerId, 'rzp_') || str_contains($lowerId, 'placeholder') || str_contains($lowerSecret, 'placeholder')) {
            return false;
        }

        return true;
    }

    private function assertSplitOperational(): void
    {
        if (! $this->easySplitEnabled) {
            throw new RuntimeException('Cashfree Easy Split is currently disabled.', 503);
        }

        if ($this->credentialMode() === null) {
            throw new RuntimeException('Cashfree Easy Split credentials or environment mode are invalid for this environment.', 503);
        }
    }

    private function client(bool $retry = true): PendingRequest
    {
        $this->assertSplitOperational();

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
