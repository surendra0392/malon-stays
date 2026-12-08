<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProviderTransferStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProviderTransfer extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'transfer_reference',
        'partner_settlement_id',
        'reservation_payment_id',
        'platform_relocation_subsidy_id',
        'gateway',
        'gateway_mode',
        'gateway_payment_id',
        'gateway_source_account_id',
        'gateway_transfer_id',
        'provider_settlement_id',
        'utr',
        'destination_account_id',
        'amount_minor',
        'provider_fee_minor',
        'provider_tax_minor',
        'currency',
        'idempotency_key',
        'status',
        'processed_at',
        'error_code',
        'error_description',
        'raw_response',
    ];

    /**
     * @return array{
     *     amount_minor: 'integer',
     *     provider_fee_minor: 'integer',
     *     provider_tax_minor: 'integer',
     *     status: 'App\\Enums\\ProviderTransferStatus',
     *     processed_at: 'datetime',
     *     raw_response: 'array',
     * }
     */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'provider_fee_minor' => 'integer',
            'provider_tax_minor' => 'integer',
            'status' => ProviderTransferStatus::class,
            'processed_at' => 'datetime',
            'raw_response' => 'array',
        ];
    }

    public static function isCashfreeTransferId(mixed $transferId): bool
    {
        return is_string($transferId)
            && preg_match('/^(cf_split_|mln_split_|split_|\d+)[a-zA-Z0-9_-]{0,60}$/D', $transferId) === 1
            && ! str_contains(strtolower($transferId), 'mock');
    }

    public static function isRazorpayTransferId(mixed $transferId): bool
    {
        return is_string($transferId)
            && preg_match('/^trf_[a-zA-Z0-9_]{1,60}$/D', $transferId) === 1
            && ! str_starts_with($transferId, 'trf_mock_');
    }

    public function hasCashfreeSplitProvenance(?string $mode): bool
    {
        return $mode !== null
            && $this->gateway === 'cashfree'
            && $this->gateway_mode === $mode
            && $this->fundingKey() !== null
            && filled($this->gateway_payment_id)
            && filled($this->destination_account_id)
            && ! str_starts_with($this->destination_account_id, 'acc_');
    }

    public function hasRouteProvenance(?string $mode): bool
    {
        return $mode !== null
            && $this->gateway === 'razorpay'
            && $this->gateway_mode === $mode
            && $this->fundingKey() !== null
            && filled($this->gateway_payment_id ?? $this->gateway_source_account_id)
            && ! str_starts_with($this->destination_account_id, 'acc_mock_');
    }

    public function fundingKey(): ?string
    {
        if ($this->reservation_payment_id !== null && $this->platform_relocation_subsidy_id === null && $this->gateway_source_account_id === null) {
            return 'payment:'.$this->reservation_payment_id;
        }

        if ($this->platform_relocation_subsidy_id !== null && $this->reservation_payment_id === null && $this->gateway_payment_id === null) {
            return 'subsidy:'.$this->platform_relocation_subsidy_id;
        }

        return null;
    }

    public function wasRejectedBeforeDirectTransfer(): bool
    {
        return $this->platform_relocation_subsidy_id !== null
            && $this->status === ProviderTransferStatus::Failed
            && $this->gateway_transfer_id === null
            && $this->error_code === 'DIRECT_TRANSFER_REJECTED';
    }

    /**
     * @return BelongsTo<PartnerSettlement, $this>
     */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(PartnerSettlement::class, 'partner_settlement_id');
    }

    /**
     * @return BelongsTo<ReservationPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(ReservationPayment::class, 'reservation_payment_id');
    }

    /**
     * @return HasMany<ProviderTransferReversal, $this>
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(ProviderTransferReversal::class);
    }
}
