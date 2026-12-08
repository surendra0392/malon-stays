<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $reservation_id
 * @property int $user_id
 * @property PaymentPurpose $payment_purpose
 * @property int|null $reservation_extension_id
 * @property string $gateway
 * @property string|null $gateway_mode
 * @property string $gateway_order_id
 * @property string|null $provider_order_reference
 * @property string|null $payment_session_id
 * @property string|null $gateway_payment_id
 * @property string $idempotency_key
 * @property int $amount_minor
 * @property string $currency
 * @property PaymentStatus $status
 * @property string|null $failure_code
 * @property string|null $failure_description
 * @property CarbonImmutable|null $gateway_order_created_at
 * @property CarbonImmutable|null $captured_at
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Reservation $reservation
 * @property-read ReservationExtension|null $extension
 * @property-read User $user
 * @property-read Collection<int, ReservationRefund> $refunds
 */
class ReservationPayment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'reservation_id',
        'user_id',
        'payment_purpose',
        'reservation_extension_id',
        'gateway',
        'gateway_mode',
        'gateway_order_id',
        'provider_order_reference',
        'payment_session_id',
        'gateway_payment_id',
        'idempotency_key',
        'amount_minor',
        'currency',
        'status',
        'failure_code',
        'failure_description',
        'gateway_order_created_at',
        'captured_at',
        'metadata',
    ];

    /**
     * Never serialize payment_session_id in generic public payloads unless explicitly returned for checkout.
     *
     * @var list<string>
     */
    protected $hidden = [
        'payment_session_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_purpose' => PaymentPurpose::class,
            'status' => PaymentStatus::class,
            'amount_minor' => 'integer',
            'metadata' => 'array',
            'gateway_order_created_at' => 'datetime',
            'captured_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Reservation, $this>
     */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /**
     * @return BelongsTo<ReservationExtension, $this>
     */
    public function extension(): BelongsTo
    {
        return $this->belongsTo(ReservationExtension::class, 'reservation_extension_id');
    }

    public function isStayExtension(): bool
    {
        return $this->payment_purpose === PaymentPurpose::StayExtension
            || $this->reservation_extension_id !== null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<ReservationRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(ReservationRefund::class, 'reservation_payment_id')
            ->orderBy('id');
    }

    public function isCaptured(): bool
    {
        return in_array($this->status, [
            PaymentStatus::Captured,
            PaymentStatus::RefundPending,
            PaymentStatus::PartiallyRefunded,
            PaymentStatus::Refunded,
        ], true);
    }

    public function totalRefundedAmount(): int
    {
        return (int) $this->refunds()
            ->where('status', RefundStatus::Processed->value)
            ->sum('amount_minor');
    }

    public function getPaymentMethodAttribute(): ?string
    {
        return $this->metadata['gateway_payment']['method']
            ?? $this->metadata['method']
            ?? null;
    }

    public function getFailureReasonAttribute(): ?string
    {
        return $this->failure_description;
    }

    public function getFailedAtAttribute(): ?CarbonImmutable
    {
        return $this->status === PaymentStatus::Failed ? $this->updated_at : null;
    }

    public function getRefundedAmountMinorAttribute(): int
    {
        return $this->totalRefundedAmount();
    }

    public function pendingRefundAmount(): int
    {
        return (int) $this->refunds()
            ->whereIn('status', [
                RefundStatus::Pending->value,
                RefundStatus::Uncertain->value,
                RefundStatus::Processing->value,
                RefundStatus::Approved->value,
            ])
            ->sum('amount_minor');
    }

    public function hasUnresolvedRefund(): bool
    {
        return $this->refunds()
            ->whereNull('gateway_refund_id')
            ->whereIn('status', [
                RefundStatus::Pending->value,
                RefundStatus::Processing->value,
                RefundStatus::Uncertain->value,
                RefundStatus::Failed->value,
            ])
            ->exists();
    }

    public function remainingRefundableAmount(): int
    {
        $transferAmount = (int) ProviderTransfer::query()
            ->where('reservation_payment_id', $this->id)
            ->whereIn('status', [
                ProviderTransferStatus::Processed->value,
                ProviderTransferStatus::Pending->value,
                ProviderTransferStatus::Uncertain->value,
            ])
            ->sum('amount_minor');

        $nonRefundable = $this->totalRefundedAmount() + $this->pendingRefundAmount() + $transferAmount;

        return max(0, $this->amount_minor - $nonRefundable);
    }

    public function refundableBalanceMinor(): int
    {
        return $this->remainingRefundableAmount();
    }
}
