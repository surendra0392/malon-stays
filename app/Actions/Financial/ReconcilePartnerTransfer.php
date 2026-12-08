<?php

declare(strict_types=1);

namespace App\Actions\Financial;

use App\Enums\ProviderTransferStatus;
use App\Enums\RelocationSubsidyStatus;
use App\Enums\SettlementStatus;
use App\Models\PartnerSettlement;
use App\Models\PlatformRelocationSubsidy;
use App\Models\ProviderTransfer;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use App\Services\Payments\RazorpayRouteService;
use App\Support\CashfreeJson;
use App\Support\MoneyConverter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ReconcilePartnerTransfer
{
    public function __construct(
        private readonly CashfreeEasySplitService $easySplitService,
        private readonly RazorpayRouteService $routeService,
        private readonly FinancialLedgerService $ledgerService,
        private readonly UpdatePartnerSettlementTransferStatus $updateTransferStatus,
    ) {}

    public function byProviderId(string $providerId): ?ProviderTransfer
    {
        $mode = $this->routeService->credentialMode();

        if ($mode === null || ! ProviderTransfer::isRazorpayTransferId($providerId)) {
            return null;
        }

        $attempt = ProviderTransfer::query()->where('gateway_transfer_id', $providerId)->first();
        if ($attempt !== null && ! $attempt->hasRouteProvenance($mode)) {
            return null;
        }

        $response = $this->routeService->fetchTransfer($providerId);
        if (($response['id'] ?? null) !== $providerId) {
            throw new RuntimeException('Razorpay returned a different transfer identifier.');
        }

        if ($attempt === null) {
            $reference = data_get($response, 'notes.malon_transfer_reference');
            if (! is_string($reference)) {
                return null;
            }

            $attempt = ProviderTransfer::query()->where('transfer_reference', $reference)->first();
        }

        return $attempt?->hasRouteProvenance($mode) ? $this->apply($attempt, $response) : null;
    }

    public function lookup(ProviderTransfer $attempt): ?ProviderTransfer
    {
        if ($attempt->gateway === CashfreeGateway::GATEWAY_NAME) {
            return $this->lookupCashfree($attempt);
        }

        if (! $attempt->hasRouteProvenance($this->routeService->credentialMode())) {
            return null;
        }

        if (ProviderTransfer::isRazorpayTransferId($attempt->gateway_transfer_id)) {
            return $this->byProviderId($attempt->gateway_transfer_id);
        }

        if ($attempt->platform_relocation_subsidy_id !== null) {
            // Direct transfers have no customer payment collection to search after an ambiguous response.
            return null;
        }

        $matches = array_filter(
            $this->routeService->fetchPaymentTransfers((string) $attempt->gateway_payment_id),
            fn (array $transfer): bool => data_get($transfer, 'notes.malon_transfer_reference') === $attempt->transfer_reference,
        );

        // An empty collection can mean the provider has not exposed the transfer yet.
        return count($matches) === 1 ? $this->apply($attempt, reset($matches)) : null;
    }

    public function lookupCashfree(ProviderTransfer $attempt): ?ProviderTransfer
    {
        $mode = $this->easySplitService->credentialMode();
        if (! $this->easySplitService->canSplit() || ! $attempt->hasCashfreeSplitProvenance($mode)) {
            return null;
        }

        $payment = $attempt->relationLoaded('payment') ? $attempt->payment : $attempt->payment()->first();
        $orderId = $payment?->gateway_order_id;
        if (! is_string($orderId) || ! CashfreeGateway::isCashfreeOrderId($orderId)) {
            return null;
        }

        $orderSplits = $this->easySplitService->fetchOrderSplits($orderId);

        // Optionally enrich settlement UTR / fees via Cashfree Vendor Recon when vendor_id is valid
        $reconMatch = null;
        try {
            $recon = $this->easySplitService->reconcileVendorSettlements(
                vendorId: $attempt->destination_account_id,
                startDate: CarbonImmutable::instance($attempt->created_at ?? now())->subDay(),
                endDate: CarbonImmutable::now(),
                limit: 50,
            );
            $reconRows = is_array($recon['data'] ?? null) ? $recon['data'] : [];
            foreach ($reconRows as $row) {
                if (is_array($row) && ($row['order_id'] ?? null) === $orderId) {
                    $reconMatch = $row;
                    break;
                }
            }
        } catch (\Throwable) {
            // Vendor recon enrichment is best-effort; order split response remains authoritative.
        }

        if ($reconMatch !== null) {
            $orderSplits['_vendor_recon'] = $reconMatch;
        }

        return $this->applyCashfreeSplit($attempt, $orderSplits);
    }

    /**
     * Apply an authenticated Cashfree Easy Split API response (`POST /easy-split/orders/{order_id}/split`
     * or `GET /easy-split/orders/{order_id}`) to a local ProviderTransfer attempt.
     *
     * @param  array<string, mixed>  $response
     */
    public function applyCashfreeSplit(ProviderTransfer $attempt, array $response): ProviderTransfer
    {
        $mode = $this->easySplitService->credentialMode();
        if ($mode === null) {
            throw new RuntimeException('Cashfree Easy Split credentials are unavailable for reconciliation.');
        }

        $vendorEntry = $this->extractCashfreeVendorSplitEntry($response, $attempt->destination_account_id);
        $reconEntry = is_array($response['_vendor_recon'] ?? null) ? $response['_vendor_recon'] : [];

        $rawStatus = strtoupper(trim((string) (
            $vendorEntry['status']
            ?? $vendorEntry['split_status']
            ?? $response['split_status']
            ?? $response['status']
            ?? ''
        )));

        $status = match ($rawStatus) {
            'SUCCESS', 'SETTLED', 'PROCESSED', 'COMPLETED' => ProviderTransferStatus::Processed,
            'OK', 'SPLIT_CREATED', 'ACCEPTED', 'SCHEDULED', 'PENDING', 'INITIATED', 'IN_PROGRESS', 'PROCESSING', 'ACTIVE', 'CREATED' => ProviderTransferStatus::Pending,
            'FAILED', 'REJECTED', 'CANCELLED' => ProviderTransferStatus::Failed,
            'REVERSED', 'PARTIALLY_REVERSED' => ProviderTransferStatus::Reversed,
            default => throw new RuntimeException('Cashfree Easy Split returned an unknown split status.'),
        };

        $providerSplitId = $this->resolveCashfreeSplitReference($attempt, $response, $vendorEntry, $status, $rawStatus);
        $providerSettlementId = $this->firstNonEmptyString([
            $reconEntry['settlement_id'] ?? null,
            $vendorEntry['settlement_id'] ?? null,
            $response['settlement_id'] ?? null,
        ]);
        $utr = $this->firstNonEmptyString([
            $reconEntry['utr'] ?? null,
            $reconEntry['transfer_utr'] ?? null,
            $vendorEntry['utr'] ?? null,
            $response['utr'] ?? null,
        ]);

        $providerFeeMinor = $this->extractMinorAmount($reconEntry['service_charge'] ?? $vendorEntry['service_charge'] ?? null);
        $providerTaxMinor = $this->extractMinorAmount($reconEntry['service_tax'] ?? $vendorEntry['service_tax'] ?? null);

        $reportedAmountMinor = $this->extractMinorAmount(
            $vendorEntry['split_amount'] ?? $vendorEntry['amount'] ?? $response['split_amount'] ?? null
        );
        $reportedVendorId = $this->firstNonEmptyString([
            $vendorEntry['vendor_id'] ?? null,
            $reconEntry['merchant_vendor_id'] ?? null,
        ]);

        return DB::transaction(function () use (
            $attempt,
            $mode,
            $status,
            $rawStatus,
            $providerSplitId,
            $providerSettlementId,
            $utr,
            $providerFeeMinor,
            $providerTaxMinor,
            $reportedAmountMinor,
            $reportedVendorId,
            $response,
        ): ProviderTransfer {
            $settlement = $attempt->settlement()->lockForUpdate()->firstOrFail();
            $transfer = ProviderTransfer::query()->lockForUpdate()->findOrFail($attempt->id);

            if (! $transfer->hasCashfreeSplitProvenance($mode)
                || ! ProviderTransfer::isCashfreeTransferId($providerSplitId)
                || ($reportedVendorId !== null && $reportedVendorId !== $transfer->destination_account_id)
                || ($reportedAmountMinor !== null && $reportedAmountMinor !== $transfer->amount_minor)) {
                throw new RuntimeException('Cashfree Easy Split response does not match the stored transfer attempt.');
            }

            if ($transfer->status === ProviderTransferStatus::Failed && $status === ProviderTransferStatus::Processed) {
                throw new RuntimeException('Cashfree Easy Split reported completion of a previously failed split.');
            }

            if ($transfer->status === ProviderTransferStatus::Processed) {
                if ($status === ProviderTransferStatus::Reversed) {
                    $transfer->forceFill([
                        'status' => ProviderTransferStatus::Reversed,
                        'raw_response' => $response,
                    ])->save();
                    $this->updateTransferStatus->execute($settlement, CarbonImmutable::now(), $mode);

                    return $transfer;
                }

                // Enrich UTR / settlement ID / provider fees idempotently without re-posting ledger
                $enrich = ['raw_response' => $response];
                if ($providerSettlementId !== null && blank($transfer->provider_settlement_id)) {
                    $enrich['provider_settlement_id'] = $providerSettlementId;
                }
                if ($utr !== null && blank($transfer->utr)) {
                    $enrich['utr'] = $utr;
                }
                if ($providerFeeMinor !== null && $transfer->provider_fee_minor === null) {
                    $enrich['provider_fee_minor'] = $providerFeeMinor;
                }
                if ($providerTaxMinor !== null && $transfer->provider_tax_minor === null) {
                    $enrich['provider_tax_minor'] = $providerTaxMinor;
                }
                $transfer->forceFill($enrich)->save();
                $this->updateTransferStatus->execute($settlement, CarbonImmutable::now(), $mode);

                return $transfer;
            }

            if ($status === ProviderTransferStatus::Reversed) {
                throw new RuntimeException('Cashfree Easy Split reported a reversal before local split completion. Finance review is required.');
            }

            $previousStatus = $transfer->status;
            $now = CarbonImmutable::now();

            $transfer->forceFill([
                'gateway_transfer_id' => $providerSplitId,
                'provider_settlement_id' => $providerSettlementId ?? $transfer->provider_settlement_id,
                'utr' => $utr ?? $transfer->utr,
                'provider_fee_minor' => $providerFeeMinor ?? $transfer->provider_fee_minor,
                'provider_tax_minor' => $providerTaxMinor ?? $transfer->provider_tax_minor,
                'status' => $status,
                'processed_at' => $status === ProviderTransferStatus::Processed ? $now : null,
                'error_code' => $status === ProviderTransferStatus::Failed ? 'CASHFREE_SPLIT_FAILED' : null,
                'error_description' => $status === ProviderTransferStatus::Failed
                    ? Str::limit((string) ($response['message'] ?? 'Cashfree Easy Split failed.'), 250, '')
                    : null,
                'raw_response' => array_merge($response, [
                    'split_stage' => match ($status) {
                        ProviderTransferStatus::Processed => 'settled',
                        ProviderTransferStatus::Pending => in_array($rawStatus, ['OK', 'SPLIT_CREATED', 'ACCEPTED'], true)
                            ? 'split_accepted'
                            : 'split_pending',
                        default => 'failed',
                    },
                ]),
            ])->save();

            if ($status === ProviderTransferStatus::Processed) {
                $this->ledgerService->recordTransferCompleted($transfer->setRelation('settlement', $settlement));
            }

            $this->updateTransferStatus->execute($settlement, $now, $mode);

            if ($status !== $previousStatus && $status !== ProviderTransferStatus::Pending) {
                $this->notify($transfer, $settlement);
            }

            return $transfer;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function extractCashfreeVendorSplitEntry(array $response, string $vendorId): array
    {
        $lists = [
            $response['vendors'] ?? null,
            $response['splits'] ?? null,
            data_get($response, 'data.vendors'),
        ];

        foreach ($lists as $list) {
            if (! is_array($list)) {
                continue;
            }
            foreach ($list as $entry) {
                if (is_array($entry) && ($entry['vendor_id'] ?? null) === $vendorId) {
                    return $entry;
                }
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $vendorEntry
     */
    private function resolveCashfreeSplitReference(
        ProviderTransfer $attempt,
        array $response,
        array $vendorEntry,
        ProviderTransferStatus $status,
        string $rawStatus,
    ): string {
        $candidate = $this->firstNonEmptyString([
            $vendorEntry['cf_split_id'] ?? null,
            $vendorEntry['split_id'] ?? null,
            $response['cf_split_id'] ?? null,
            $response['split_id'] ?? null,
            $vendorEntry['settlement_id'] ?? null,
            $response['settlement_id'] ?? null,
            $attempt->gateway_transfer_id,
        ]);

        if ($candidate !== null && ProviderTransfer::isCashfreeTransferId($candidate)) {
            return $candidate;
        }

        if ($candidate !== null) {
            throw new RuntimeException('Cashfree Easy Split returned an invalid or simulated split identifier.');
        }

        // Official POST /pg/easy-split/orders/{order_id}/split returns {"message":"Order split created","status":"OK"}
        // without issuing a synchronous split/settlement ID yet; persist a deterministic pending tracking reference
        // strictly for explicit split acceptance responses (never on empty GET /orders PENDING lookups).
        if ($status === ProviderTransferStatus::Pending && in_array($rawStatus, ['OK', 'SPLIT_CREATED', 'ACCEPTED'], true)) {
            $seed = (string) ($attempt->idempotency_key ?: $attempt->transfer_reference ?: $attempt->id);

            return 'cf_split_ord_'.$attempt->id.'_'.substr(hash('sha256', $seed), 0, 12);
        }

        throw new RuntimeException('Cashfree Easy Split response omitted a valid split identifier.');
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstNonEmptyString(array $candidates): ?string
    {
        foreach ($candidates as $value) {
            $extracted = CashfreeJson::extractExactId($value);
            if ($extracted !== null) {
                return $extracted;
            }
        }

        return null;
    }

    private function extractMinorAmount(mixed $value): ?int
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return MoneyConverter::rupeesToPaise($value);
        }

        return null;
    }

    /**
     * The response must come from the authenticated Razorpay API, never the webhook body.
     *
     * @param  array<string, mixed>  $response
     */
    public function apply(ProviderTransfer $attempt, array $response): ProviderTransfer
    {
        $mode = $this->routeService->credentialMode();
        $providerId = $response['id'] ?? null;
        $status = match ($response['transfer_status'] ?? $response['status'] ?? null) {
            'created', 'pending' => ProviderTransferStatus::Pending,
            'processed' => ProviderTransferStatus::Processed,
            'failed' => ProviderTransferStatus::Failed,
            'reversed', 'partially_reversed' => ProviderTransferStatus::Reversed,
            default => throw new RuntimeException('Razorpay returned an unknown transfer status.'),
        };

        return DB::transaction(function () use ($attempt, $mode, $providerId, $status, $response): ProviderTransfer {
            $settlement = $attempt->settlement()->lockForUpdate()->firstOrFail();
            $transfer = ProviderTransfer::query()->lockForUpdate()->findOrFail($attempt->id);

            $expectedSource = $transfer->gateway_payment_id ?? $transfer->gateway_source_account_id;
            $sourceMatches = array_key_exists('source', $response)
                ? $response['source'] === $expectedSource
                : $transfer->platform_relocation_subsidy_id !== null;

            if (! $transfer->hasRouteProvenance($mode)
                || ! ProviderTransfer::isRazorpayTransferId($providerId)
                || ($transfer->gateway_transfer_id !== null && $providerId !== $transfer->gateway_transfer_id)
                || ! $sourceMatches
                || ($response['recipient'] ?? null) !== $transfer->destination_account_id
                || ($response['amount'] ?? null) !== $transfer->amount_minor
                || ($response['currency'] ?? null) !== $transfer->currency
                || data_get($response, 'notes.malon_transfer_reference') !== $transfer->transfer_reference) {
                throw new RuntimeException('Razorpay transfer does not match the stored transfer attempt.');
            }

            if ($transfer->status === ProviderTransferStatus::Failed && $status === ProviderTransferStatus::Processed) {
                throw new RuntimeException('Razorpay reported completion of a previously failed transfer.');
            }

            if (! in_array($transfer->status, [ProviderTransferStatus::Uncertain, ProviderTransferStatus::Pending], true)) {
                $reportedState = $response['transfer_status'] ?? $response['status'] ?? null;
                $amountReversed = isset($response['amount_reversed']) ? (int) $response['amount_reversed'] : null;
                $isPartialReversal = $reportedState === 'partially_reversed'
                    || ($amountReversed !== null && $amountReversed > 0 && $amountReversed < $transfer->amount_minor);

                if ($transfer->status === ProviderTransferStatus::Processed
                    && $status === ProviderTransferStatus::Reversed
                    && ($settlement->status !== SettlementStatus::OnHold || $settlement->provider_status === 'partially_reversed')) {
                    $transfer->forceFill([
                        'status' => $isPartialReversal ? ProviderTransferStatus::Processed : ProviderTransferStatus::Reversed,
                        'raw_response' => $response,
                    ])->save();
                    $this->updateTransferStatus->execute($settlement, CarbonImmutable::now(), $mode);

                    return $transfer;
                }

                if ($transfer->status === ProviderTransferStatus::Processed && $settlement->status === SettlementStatus::OnHold) {
                    if ($status !== ProviderTransferStatus::Processed) {
                        throw new RuntimeException('Razorpay no longer reports this held transfer as processed. Finance review is required.');
                    }

                    $this->updateTransferStatus->execute($settlement, CarbonImmutable::now(), $mode);
                }

                return $transfer;
            }

            if ($status === ProviderTransferStatus::Reversed) {
                throw new RuntimeException('Razorpay reported a reversal before local transfer completion. Finance review is required.');
            }

            $previousStatus = $transfer->status;
            $now = CarbonImmutable::now();
            $transfer->forceFill([
                'gateway_transfer_id' => $providerId,
                'status' => $status,
                'processed_at' => $status === ProviderTransferStatus::Processed ? $now : null,
                'error_code' => $status === ProviderTransferStatus::Failed ? Str::limit((string) data_get($response, 'error.code', 'TRANSFER_FAILED'), 64, '') : null,
                'error_description' => $status === ProviderTransferStatus::Failed ? data_get($response, 'error.description', 'Provider transfer failed.') : null,
                'raw_response' => $response,
            ])->save();

            if ($status === ProviderTransferStatus::Processed) {
                $this->ledgerService->recordTransferCompleted($transfer->setRelation('settlement', $settlement));
            }

            if ($transfer->platform_relocation_subsidy_id !== null) {
                $subsidy = PlatformRelocationSubsidy::query()->lockForUpdate()->findOrFail($transfer->platform_relocation_subsidy_id);
                if ($status === ProviderTransferStatus::Processed) {
                    $subsidy->update(['status' => RelocationSubsidyStatus::Funded, 'funding_reference' => $providerId]);
                } elseif ($status === ProviderTransferStatus::Failed) {
                    $subsidy->update(['status' => RelocationSubsidyStatus::Failed]);
                }
            }

            $this->updateTransferStatus->execute($settlement, $now, $mode);

            if ($status !== $previousStatus && $status !== ProviderTransferStatus::Pending) {
                $this->notify($transfer, $settlement);
            }

            return $transfer;
        }, 3);
    }

    public function rejectDirectTransfer(ProviderTransfer $attempt): void
    {
        DB::transaction(function () use ($attempt): void {
            $settlement = $attempt->settlement()->lockForUpdate()->firstOrFail();
            $transfer = ProviderTransfer::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($transfer->platform_relocation_subsidy_id === null || $transfer->status !== ProviderTransferStatus::Uncertain) {
                return;
            }

            $subsidy = PlatformRelocationSubsidy::query()->lockForUpdate()->findOrFail($transfer->platform_relocation_subsidy_id);
            $subsidy->update(['status' => RelocationSubsidyStatus::Failed]);
            $transfer->update([
                'status' => ProviderTransferStatus::Failed,
                'error_code' => 'DIRECT_TRANSFER_REJECTED',
                'error_description' => 'Razorpay rejected the platform transfer. Review the Route balance and account before retrying.',
            ]);
            $this->updateTransferStatus->execute($settlement, CarbonImmutable::now(), (string) $transfer->gateway_mode);
        }, 3);
    }

    public function notify(ProviderTransfer $transfer, PartnerSettlement $settlement): void
    {
        $owner = $settlement->owner;
        if ($owner === null) {
            return;
        }

        $processed = $transfer->status === ProviderTransferStatus::Processed;
        $variables = [
            'owner_name' => $owner->name,
            'amount' => '₹'.number_format($transfer->amount_minor / 100, 2),
            'settlement_reference' => $settlement->settlement_reference,
            'transfer_reference' => $transfer->gateway_transfer_id ?: $transfer->transfer_reference,
            'action_url' => route('owner.settlements.show', $settlement),
        ];

        if ($processed) {
            $variables['completed_at'] = ($transfer->processed_at ?? now())->setTimezone('Asia/Kolkata')->format('d M Y, H:i').' IST';
        } else {
            $variables['failure_reason'] = Str::limit($transfer->error_description ?? 'Provider transfer failed.', 180);
        }

        app(NotificationDispatcher::class)->dispatch(
            eventType: $processed ? 'partner.transfer_completed' : 'partner.transfer_failed',
            recipients: $owner,
            variables: $variables,
            related: $settlement,
            relatedReference: $settlement->settlement_reference,
            idempotencySeed: "transfer_{$transfer->status->value}_{$transfer->id}",
        );
    }
}
