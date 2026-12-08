<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CommissionBaseType;
use App\Enums\CommissionSnapshotStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationQuantityBasis;
use App\Enums\ReservationRateUnit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property string $extension_reference
 * @property int $reservation_id
 * @property int $user_id
 * @property int $property_id
 * @property int $property_room_type_id
 * @property int $sequence_number
 * @property string $submission_token
 * @property ReservationExtensionStatus $status
 * @property CarbonImmutable $previous_checkout_date
 * @property CarbonImmutable $new_checkout_date
 * @property string $duration_type
 * @property int $duration_quantity
 * @property int $additional_days
 * @property int $quantity
 * @property int $guest_count
 * @property ReservationQuantityBasis $quantity_basis
 * @property ReservationRateUnit $rate_unit
 * @property string $currency_code
 * @property int $unit_rate_minor
 * @property int $total_amount_minor
 * @property bool $snapshot_food_provided
 * @property bool $snapshot_breakfast_included
 * @property bool $snapshot_lunch_included
 * @property bool $snapshot_dinner_included
 * @property bool $food_differs_from_original
 * @property string|null $cancellation_policy_version
 * @property array<string, mixed>|null $cancellation_policy_snapshot
 * @property int|null $commission_agreement_id
 * @property string|null $commission_agreement_version
 * @property int|null $commission_rate_bps
 * @property CommissionBaseType|null $commission_base_type
 * @property int|null $commissionable_base_minor
 * @property int|null $commission_amount_minor
 * @property int|null $commission_tax_amount_minor
 * @property int|null $net_partner_payable_minor
 * @property string $commission_currency
 * @property CommissionSnapshotStatus $commission_status
 * @property array<int, array<string, mixed>> $allocated_room_snapshot
 * @property CarbonImmutable|null $payment_deadline_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $expired_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $failed_at
 * @property string|null $failure_reason
 * @property bool $requires_refund_review
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Reservation $reservation
 * @property-read User $user
 * @property-read Property $property
 * @property-read PropertyRoomType $roomType
 * @property-read PartnerCommissionAgreement|null $commissionAgreement
 * @property-read Collection<int, ReservationPayment> $payments
 * @property-read ReservationPayment|null $successfulPayment
 * @property-read Collection<int, PartnerSettlementItem> $settlementItems
 */
class ReservationExtension extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'extension_reference',
        'reservation_id',
        'user_id',
        'property_id',
        'property_room_type_id',
        'sequence_number',
        'submission_token',
        'status',
        'previous_checkout_date',
        'new_checkout_date',
        'duration_type',
        'duration_quantity',
        'additional_days',
        'quantity',
        'guest_count',
        'quantity_basis',
        'rate_unit',
        'currency_code',
        'unit_rate_minor',
        'total_amount_minor',
        'snapshot_food_provided',
        'snapshot_breakfast_included',
        'snapshot_lunch_included',
        'snapshot_dinner_included',
        'food_differs_from_original',
        'cancellation_policy_version',
        'cancellation_policy_snapshot',
        'commission_agreement_id',
        'commission_agreement_version',
        'commission_rate_bps',
        'commission_base_type',
        'commissionable_base_minor',
        'commission_amount_minor',
        'commission_tax_amount_minor',
        'net_partner_payable_minor',
        'commission_currency',
        'commission_status',
        'allocated_room_snapshot',
        'payment_deadline_at',
        'confirmed_at',
        'expired_at',
        'cancelled_at',
        'failed_at',
        'failure_reason',
        'requires_refund_review',
        'metadata',
    ];

    public function getRouteKeyName(): string
    {
        return 'extension_reference';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ReservationExtensionStatus::class,
            'sequence_number' => 'integer',
            'previous_checkout_date' => 'date',
            'new_checkout_date' => 'date',
            'duration_quantity' => 'integer',
            'additional_days' => 'integer',
            'quantity' => 'integer',
            'guest_count' => 'integer',
            'quantity_basis' => ReservationQuantityBasis::class,
            'rate_unit' => ReservationRateUnit::class,
            'unit_rate_minor' => 'integer',
            'total_amount_minor' => 'integer',
            'snapshot_food_provided' => 'boolean',
            'snapshot_breakfast_included' => 'boolean',
            'snapshot_lunch_included' => 'boolean',
            'snapshot_dinner_included' => 'boolean',
            'food_differs_from_original' => 'boolean',
            'cancellation_policy_snapshot' => 'array',
            'commission_rate_bps' => 'integer',
            'commissionable_base_minor' => 'integer',
            'commission_amount_minor' => 'integer',
            'commission_tax_amount_minor' => 'integer',
            'net_partner_payable_minor' => 'integer',
            'commission_base_type' => CommissionBaseType::class,
            'commission_status' => CommissionSnapshotStatus::class,
            'allocated_room_snapshot' => 'array',
            'payment_deadline_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'expired_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'failed_at' => 'datetime',
            'requires_refund_review' => 'boolean',
            'metadata' => 'array',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * @return BelongsTo<PropertyRoomType, $this>
     */
    public function roomType(): BelongsTo
    {
        return $this->belongsTo(PropertyRoomType::class, 'property_room_type_id');
    }

    /**
     * @return BelongsTo<PartnerCommissionAgreement, $this>
     */
    public function commissionAgreement(): BelongsTo
    {
        return $this->belongsTo(PartnerCommissionAgreement::class, 'commission_agreement_id');
    }

    /**
     * @return HasMany<ReservationPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(ReservationPayment::class, 'reservation_extension_id')
            ->orderByDesc('id');
    }

    /**
     * @return HasOne<ReservationPayment, $this>
     */
    public function successfulPayment(): HasOne
    {
        return $this->hasOne(ReservationPayment::class, 'reservation_extension_id')
            ->whereIn('status', [
                PaymentStatus::Captured->value,
                PaymentStatus::RefundPending->value,
                PaymentStatus::PartiallyRefunded->value,
                PaymentStatus::Refunded->value,
            ]);
    }

    /**
     * @return HasMany<PartnerSettlementItem, $this>
     */
    public function settlementItems(): HasMany
    {
        return $this->hasMany(PartnerSettlementItem::class, 'reservation_extension_id');
    }

    /**
     * Unexpired extension holds temporarily reserving continuous extension capacity.
     * Confirmed extensions already advance the parent reservation's effective_checkout_date.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActiveHold(Builder $query): Builder
    {
        return $query->where('status', ReservationExtensionStatus::AwaitingPayment->value)
            ->where(function (Builder $deadline): void {
                $deadline->whereNull('payment_deadline_at')
                    ->orWhere('payment_deadline_at', '>=', now());
            });
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOverlapping(Builder $query, string $checkIn, string $checkout): Builder
    {
        return $query->whereDate('previous_checkout_date', '<', $checkout)
            ->whereDate('new_checkout_date', '>', $checkIn);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('status', ReservationExtensionStatus::Confirmed->value);
    }

    public function isAwaitingPayment(): bool
    {
        return $this->status === ReservationExtensionStatus::AwaitingPayment;
    }

    public function isPaymentDeadlineExpired(): bool
    {
        return $this->payment_deadline_at !== null && $this->payment_deadline_at->isPast();
    }

    public function isConfirmed(): bool
    {
        return $this->status === ReservationExtensionStatus::Confirmed;
    }

    public function isActiveHold(): bool
    {
        return $this->isAwaitingPayment() && ! $this->isPaymentDeadlineExpired();
    }

    public function canAcceptPayment(): bool
    {
        return $this->isActiveHold();
    }

    public function durationLabel(): string
    {
        $days = (int) $this->additional_days;

        return $days === 1 ? '1 day' : "{$days} days";
    }
}
