<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CommissionBaseType;
use App\Enums\CommissionSnapshotStatus;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationQuantityBasis;
use App\Enums\ReservationRateUnit;
use App\Enums\ReservationStatus;
use Carbon\CarbonImmutable;
use Closure;
use Database\Factories\ReservationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property int $user_id
 * @property int $property_id
 * @property int $property_room_type_id
 * @property string $booking_reference
 * @property string $submission_token
 * @property CarbonImmutable $check_in_date
 * @property CarbonImmutable $checkout_date
 * @property CarbonImmutable|null $effective_checkout_date
 * @property string $duration_type
 * @property int $duration_quantity
 * @property int $total_stay_days
 * @property int $confirmed_extension_days
 * @property int $confirmed_extensions_count
 * @property int $quantity
 * @property int $guest_count
 * @property ReservationQuantityBasis $quantity_basis
 * @property string $guest_gender
 * @property string $guest_composition
 * @property string $contact_name
 * @property string $contact_email
 * @property string $contact_phone
 * @property bool $early_check_in_requested
 * @property string|null $requested_arrival_time
 * @property string $snapshot_property_name
 * @property string|null $snapshot_property_locality
 * @property string|null $snapshot_property_city
 * @property string|null $snapshot_property_state
 * @property string|null $snapshot_property_country_code
 * @property string|null $snapshot_category_name
 * @property string $snapshot_room_type_name
 * @property bool $snapshot_is_air_conditioned
 * @property string|null $snapshot_sharing_mode
 * @property int|null $snapshot_max_capacity
 * @property bool $snapshot_food_provided
 * @property bool $snapshot_breakfast_included
 * @property bool $snapshot_lunch_included
 * @property bool $snapshot_dinner_included
 * @property string $currency_code
 * @property int $unit_rate_minor
 * @property ReservationRateUnit $rate_unit
 * @property int $total_amount_minor
 * @property int $extended_total_amount_minor
 * @property ReservationStatus $status
 * @property ReservationFulfillmentStatus|null $fulfillment_status
 * @property CarbonImmutable $submitted_at
 * @property CarbonImmutable|null $payment_deadline_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $expired_at
 * @property int|null $cancelled_by_user_id
 * @property int|null $cancelled_by_owner_id
 * @property string|null $cancellation_reason
 * @property bool $requires_refund_review
 * @property CommissionSnapshotStatus $commission_status
 * @property CommissionBaseType $commission_base_type
 * @property CarbonImmutable|null $early_check_in_approved_at
 * @property string|null $early_check_in_approved_by_type
 * @property int|null $early_check_in_approved_by_id
 * @property CarbonImmutable|null $checked_in_at
 * @property string|null $checked_in_by_type
 * @property int|null $checked_in_by_id
 * @property string|null $check_in_notes
 * @property CarbonImmutable|null $checked_out_at
 * @property string|null $checked_out_by_type
 * @property int|null $checked_out_by_id
 * @property string|null $checkout_notes
 * @property bool $early_departure
 * @property string|null $departure_classification
 * @property string|null $departure_reason
 * @property CarbonImmutable|null $no_show_reported_at
 * @property string|null $no_show_reported_by_type
 * @property int|null $no_show_reported_by_id
 * @property string|null $no_show_reason
 * @property CarbonImmutable|null $no_show_confirmed_at
 * @property int|null $no_show_confirmed_by_admin_id
 * @property string|null $fulfillment_review_reason
 * @property CarbonImmutable|null $fulfillment_corrected_at
 * @property int|null $fulfillment_corrected_by_admin_id
 * @property array<int, array<string, mixed>>|null $room_allocation_history
 * @property-read Collection<int, ReservationRoomAllocation> $allocations
 * @property-read Collection<int, ReservationFulfillmentEvent> $fulfillmentEvents
 * @property-read Collection<int, ReservationPayment> $payments
 * @property-read Collection<int, ReservationPayment> $capturedPayments
 * @property-read Collection<int, ReservationRefund> $refunds
 * @property-read Collection<int, ReservationExtension> $extensions
 * @property-read Collection<int, ReservationExtension> $confirmedExtensions
 * @property-read ReservationExtension|null $activeExtension
 */
class Reservation extends Model
{
    /** @use HasFactory<ReservationFactory> */
    use HasFactory;

    /**
     * Reservations are mutated via controlled domain actions.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'property_id',
        'property_room_type_id',
        'booking_reference',
        'submission_token',
        'check_in_date',
        'checkout_date',
        'effective_checkout_date',
        'duration_type',
        'duration_quantity',
        'total_stay_days',
        'confirmed_extension_days',
        'confirmed_extensions_count',
        'quantity',
        'guest_count',
        'quantity_basis',
        'guest_gender',
        'guest_composition',
        'contact_name',
        'contact_email',
        'contact_phone',
        'early_check_in_requested',
        'requested_arrival_time',
        'early_check_in_approved_at',
        'early_check_in_approved_by_type',
        'early_check_in_approved_by_id',
        'snapshot_property_name',
        'snapshot_property_locality',
        'snapshot_property_city',
        'snapshot_property_state',
        'snapshot_property_country_code',
        'snapshot_category_name',
        'snapshot_room_type_name',
        'snapshot_is_air_conditioned',
        'snapshot_sharing_mode',
        'snapshot_max_capacity',
        'snapshot_food_provided',
        'snapshot_breakfast_included',
        'snapshot_lunch_included',
        'snapshot_dinner_included',
        'currency_code',
        'cancellation_policy_version',
        'cancellation_policy_snapshot',
        'unit_rate_minor',
        'rate_unit',
        'total_amount_minor',
        'extended_total_amount_minor',
        'original_amount_minor',
        'coupon_code_id',
        'coupon_code',
        'coupon_discount_minor',
        'coupon_funding_source',
        'coupon_property_share_minor',
        'points_redeemed',
        'points_discount_minor',
        'points_awarded_potential',
        'points_awarded_credited',
        'status',
        'fulfillment_status',
        'submitted_at',
        'payment_deadline_at',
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
        'confirmed_at',
        'cancelled_at',
        'expired_at',
        'cancelled_by_user_id',
        'cancelled_by_owner_id',
        'cancellation_reason',
        'requires_refund_review',
        'is_relocated_replacement',
        'original_reservation_id',
        'checked_in_at',
        'checked_in_by_type',
        'checked_in_by_id',
        'check_in_notes',
        'checked_out_at',
        'checked_out_by_type',
        'checked_out_by_id',
        'checkout_notes',
        'early_departure',
        'departure_classification',
        'departure_reason',
        'no_show_reported_at',
        'no_show_reported_by_type',
        'no_show_reported_by_id',
        'no_show_reason',
        'no_show_confirmed_at',
        'no_show_confirmed_by_admin_id',
        'fulfillment_review_reason',
        'fulfillment_corrected_at',
        'fulfillment_corrected_by_admin_id',
        'room_allocation_history',
    ];

    /**
     * Reservations are looked up by their public booking reference in routes.
     */
    public function getRouteKeyName(): string
    {
        return 'booking_reference';
    }

    /**
     * @return array{
     *     status: 'App\\Enums\\ReservationStatus',
     *     quantity_basis: 'App\\Enums\\ReservationQuantityBasis',
     *     rate_unit: 'App\\Enums\\ReservationRateUnit',
     *     check_in_date: 'date',
     *     checkout_date: 'date',
     *     submitted_at: 'datetime',
     *     payment_deadline_at: 'datetime',
     *     confirmed_at: 'datetime',
     *     cancelled_at: 'datetime',
     *     expired_at: 'datetime',
     *     early_check_in_requested: 'boolean',
     *     requires_refund_review: 'boolean',
     *     snapshot_is_air_conditioned: 'boolean',
     *     snapshot_food_provided: 'boolean',
     *     snapshot_breakfast_included: 'boolean',
     *     snapshot_lunch_included: 'boolean',
     *     snapshot_dinner_included: 'boolean',
     * }
     */
    protected function casts(): array
    {
        return [
            'status' => ReservationStatus::class,
            'fulfillment_status' => ReservationFulfillmentStatus::class,
            'quantity_basis' => ReservationQuantityBasis::class,
            'rate_unit' => ReservationRateUnit::class,
            'check_in_date' => 'date',
            'checkout_date' => 'date',
            'effective_checkout_date' => 'date',
            'confirmed_extension_days' => 'integer',
            'confirmed_extensions_count' => 'integer',
            'extended_total_amount_minor' => 'integer',
            'submitted_at' => 'datetime',
            'payment_deadline_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expired_at' => 'datetime',
            'early_check_in_approved_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'early_departure' => 'boolean',
            'no_show_reported_at' => 'datetime',
            'no_show_confirmed_at' => 'datetime',
            'fulfillment_corrected_at' => 'datetime',
            'room_allocation_history' => 'array',
            'early_check_in_requested' => 'boolean',
            'requires_refund_review' => 'boolean',
            'is_relocated_replacement' => 'boolean',
            'cancellation_policy_snapshot' => 'array',
            'snapshot_is_air_conditioned' => 'boolean',
            'snapshot_food_provided' => 'boolean',
            'snapshot_breakfast_included' => 'boolean',
            'snapshot_lunch_included' => 'boolean',
            'snapshot_dinner_included' => 'boolean',
            'commission_rate_bps' => 'integer',
            'commissionable_base_minor' => 'integer',
            'commission_amount_minor' => 'integer',
            'commission_tax_amount_minor' => 'integer',
            'net_partner_payable_minor' => 'integer',
            'commission_status' => CommissionSnapshotStatus::class,
            'commission_base_type' => CommissionBaseType::class,
            'original_amount_minor' => 'integer',
            'coupon_discount_minor' => 'integer',
            'coupon_property_share_minor' => 'integer',
            'points_redeemed' => 'integer',
            'points_discount_minor' => 'integer',
            'points_awarded_potential' => 'integer',
            'points_awarded_credited' => 'integer',
        ];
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
     * @return HasMany<ReservationRoomAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(ReservationRoomAllocation::class, 'reservation_id')
            ->orderBy('id');
    }

    /**
     * @return HasMany<ReservationFulfillmentEvent, $this>
     */
    public function fulfillmentEvents(): HasMany
    {
        return $this->hasMany(ReservationFulfillmentEvent::class, 'reservation_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * @return HasMany<ReservationPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(ReservationPayment::class, 'reservation_id')
            ->orderByDesc('id');
    }

    /**
     * @return BelongsTo<PartnerCommissionAgreement, $this>
     */
    public function commissionAgreement(): BelongsTo
    {
        return $this->belongsTo(PartnerCommissionAgreement::class, 'commission_agreement_id');
    }

    /**
     * @return HasMany<PartnerSettlementItem, $this>
     */
    public function settlementItems(): HasMany
    {
        return $this->hasMany(PartnerSettlementItem::class);
    }

    /**
     * @return HasOne<ReservationPayment, $this>
     */
    public function successfulPayment(): HasOne
    {
        return $this->hasOne(ReservationPayment::class, 'reservation_id')
            ->where('payment_purpose', PaymentPurpose::InitialBooking->value)
            ->whereIn('status', [
                PaymentStatus::Captured->value,
                PaymentStatus::RefundPending->value,
                PaymentStatus::PartiallyRefunded->value,
                PaymentStatus::Refunded->value,
            ]);
    }

    /**
     * @return HasMany<ReservationPayment, $this>
     */
    public function capturedPayments(): HasMany
    {
        return $this->hasMany(ReservationPayment::class, 'reservation_id')
            ->whereIn('status', [
                PaymentStatus::Captured->value,
                PaymentStatus::RefundPending->value,
                PaymentStatus::PartiallyRefunded->value,
                PaymentStatus::Refunded->value,
            ])
            ->orderBy('id');
    }

    /**
     * @return HasMany<ReservationExtension, $this>
     */
    public function extensions(): HasMany
    {
        return $this->hasMany(ReservationExtension::class, 'reservation_id')
            ->orderBy('sequence_number');
    }

    /**
     * @return HasMany<ReservationExtension, $this>
     */
    public function confirmedExtensions(): HasMany
    {
        return $this->hasMany(ReservationExtension::class, 'reservation_id')
            ->where('status', ReservationExtensionStatus::Confirmed->value)
            ->orderBy('sequence_number');
    }

    /**
     * @return HasOne<ReservationExtension, $this>
     */
    public function activeExtension(): HasOne
    {
        return $this->hasOne(ReservationExtension::class, 'reservation_id')
            ->where('status', ReservationExtensionStatus::AwaitingPayment->value)
            ->latest('id');
    }

    /**
     * @return HasMany<ReservationRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(ReservationRefund::class, 'reservation_id')
            ->orderByDesc('id');
    }

    /**
     * @return HasMany<CustomerProtectionCase, $this>
     */
    public function cases(): HasMany
    {
        return $this->hasMany(CustomerProtectionCase::class, 'reservation_id')
            ->orderByDesc('id');
    }

    /**
     * @return HasOne<PropertyReview, $this>
     */
    public function review(): HasOne
    {
        return $this->hasOne(PropertyReview::class, 'reservation_id');
    }

    /**
     * @return BelongsTo<CouponCode, $this>
     */
    public function couponCode(): BelongsTo
    {
        return $this->belongsTo(CouponCode::class, 'coupon_code_id');
    }

    /**
     * @return HasOne<CouponRedemption, $this>
     */
    public function couponRedemption(): HasOne
    {
        return $this->hasOne(CouponRedemption::class, 'reservation_id');
    }

    /**
     * @return HasOne<CouponHold, $this>
     */
    public function couponHold(): HasOne
    {
        return $this->hasOne(CouponHold::class, 'reservation_id');
    }

    /**
     * @return HasOne<PointsReservationHold, $this>
     */
    public function pointsHold(): HasOne
    {
        return $this->hasOne(PointsReservationHold::class, 'reservation_id');
    }

    /**
     * @return HasMany<ReservationRelocation, $this>
     */
    public function relocations(): HasMany
    {
        return $this->hasMany(ReservationRelocation::class, 'source_reservation_id')
            ->orderByDesc('id');
    }

    /**
     * @return BelongsTo<Reservation, $this>
     */
    public function originalReservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class, 'original_reservation_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    /**
     * @return BelongsTo<Owner, $this>
     */
    public function cancelledByOwner(): BelongsTo
    {
        return $this->belongsTo(Owner::class, 'cancelled_by_owner_id');
    }

    /**
     * Statuses that consume capacity for the duration of the stay.
     * Active awaiting payment reservations consume capacity only while within payment deadline.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeConsuming(Builder $query): Builder
    {
        return $query->where(function (Builder $sub): void {
            $sub->where('status', ReservationStatus::Confirmed)
                ->orWhere(function (Builder $q): void {
                    $q->where('status', ReservationStatus::AwaitingPayment)
                        ->where(function (Builder $deadline): void {
                            $deadline->whereNull('payment_deadline_at')
                                ->orWhere('payment_deadline_at', '>=', now());
                        });
                });
        });
    }

    /**
     * Reservations occupying the half-open interval [$checkIn, $checkout), honouring confirmed extensions.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOverlapping(Builder $query, string $checkIn, string $checkout): Builder
    {
        return $query->whereDate('check_in_date', '<', $checkout)
            ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) > ?', [$checkIn]);
    }

    public function effectiveCheckoutDate(): CarbonImmutable
    {
        return $this->effective_checkout_date ?? $this->checkout_date;
    }

    public function effectiveTotalStayDays(): int
    {
        return (int) $this->total_stay_days + (int) $this->confirmed_extension_days;
    }

    public function combinedTotalAmountMinor(): int
    {
        return (int) $this->total_amount_minor + (int) $this->extended_total_amount_minor;
    }

    public function hasConfirmedExtensions(): bool
    {
        return (int) $this->confirmed_extensions_count > 0;
    }

    public function totalCapturedAmountMinor(): int
    {
        if ($this->relationLoaded('capturedPayments')) {
            return (int) $this->capturedPayments->sum('amount_minor');
        }

        if ($this->relationLoaded('payments')) {
            return (int) $this->payments
                ->filter(static fn (ReservationPayment $p): bool => $p->isCaptured())
                ->sum('amount_minor');
        }

        return (int) $this->capturedPayments()->sum('amount_minor');
    }

    public function isConsuming(): bool
    {
        if ($this->status === ReservationStatus::Confirmed) {
            return true;
        }

        if ($this->status === ReservationStatus::AwaitingPayment) {
            return $this->payment_deadline_at === null || $this->payment_deadline_at->isFuture();
        }

        return false;
    }

    public function allocatedQuantity(): int
    {
        if ($this->relationLoaded('allocations')) {
            return (int) $this->allocations->sum('allocated_quantity');
        }

        return (int) $this->allocations()->sum('allocated_quantity');
    }

    public function remainingQuantity(): int
    {
        return max(0, (int) $this->quantity - $this->allocatedQuantity());
    }

    public function statusLabel(): string
    {
        return $this->status->label();
    }

    public function statusSemantic(): string
    {
        return $this->status->semantic();
    }

    public function isAwaitingPayment(): bool
    {
        return $this->status === ReservationStatus::AwaitingPayment;
    }

    public function isPaymentDeadlineExpired(): bool
    {
        return $this->payment_deadline_at !== null && $this->payment_deadline_at->isPast();
    }

    public function canAcceptPayment(): bool
    {
        return $this->status === ReservationStatus::AwaitingPayment
            && ($this->payment_deadline_at === null || $this->payment_deadline_at->isFuture());
    }

    public function paymentStatus(): ?PaymentStatus
    {
        if ($this->relationLoaded('successfulPayment')) {
            if ($this->successfulPayment !== null) {
                return $this->successfulPayment->status;
            }
        } elseif ($this->relationLoaded('payments')) {
            $successful = $this->payments->first(fn (ReservationPayment $payment): bool => in_array($payment->status, [
                PaymentStatus::Captured,
                PaymentStatus::RefundPending,
                PaymentStatus::PartiallyRefunded,
                PaymentStatus::Refunded,
            ], true));

            if ($successful !== null) {
                return $successful->status;
            }

            return $this->payments->sortByDesc('id')->first()?->status;
        } else {
            $successful = $this->successfulPayment()->first();
            if ($successful !== null) {
                return $successful->status;
            }

            return $this->payments()->latest('id')->first()?->status;
        }

        if ($this->relationLoaded('payments')) {
            return $this->payments->sortByDesc('id')->first()?->status;
        }

        return $this->payments()->latest('id')->first()?->status;
    }

    public function quantityBasisLabel(): string
    {
        return $this->quantity_basis->label();
    }

    public function durationLabel(): string
    {
        $days = (int) $this->total_stay_days;

        return $days === 1 ? '1 day' : "{$days} days";
    }

    public function isCheckedIn(): bool
    {
        return $this->checked_in_at !== null;
    }

    public function isCheckedOut(): bool
    {
        return $this->checked_out_at !== null;
    }

    public function isNoShow(): bool
    {
        return $this->fulfillment_status === ReservationFulfillmentStatus::NoShow
            || $this->no_show_reported_at !== null;
    }

    public function isFulfillmentReviewRequired(): bool
    {
        return $this->fulfillment_status === ReservationFulfillmentStatus::ReviewRequired;
    }

    public function isCheckedInPendingCheckOut(): bool
    {
        return ($this->fulfillment_status === ReservationFulfillmentStatus::CheckedIn
            || $this->checked_in_at !== null)
            && $this->checked_out_at === null;
    }

    public function effectiveFulfillmentStatus(): ?ReservationFulfillmentStatus
    {
        if ($this->fulfillment_status instanceof ReservationFulfillmentStatus) {
            return $this->fulfillment_status;
        }

        if ($this->checked_out_at !== null) {
            return ReservationFulfillmentStatus::CheckedOut;
        }

        if ($this->checked_in_at !== null) {
            return ReservationFulfillmentStatus::CheckedIn;
        }

        if ($this->no_show_reported_at !== null) {
            return ReservationFulfillmentStatus::NoShow;
        }

        if ($this->status === ReservationStatus::Confirmed) {
            return ReservationFulfillmentStatus::AwaitingArrival;
        }

        return null;
    }

    public function markCheckedIn(string $byType, int $byId, ?string $notes = null): void
    {
        $this->updateAttendance(function (Reservation $locked) use ($byType, $byId, $notes): void {
            if ($locked->isCheckedIn()) {
                return;
            }

            if ($locked->isCheckedOut()) {
                throw ValidationException::withMessages(['reservation' => 'Reverse check-out before marking check-in.']);
            }

            $locked->forceFill([
                'checked_in_at' => now(),
                'checked_in_by_type' => $byType,
                'checked_in_by_id' => $byId,
                'check_in_notes' => $notes ?: $locked->check_in_notes,
                'fulfillment_status' => ReservationFulfillmentStatus::CheckedIn->value,
            ])->save();
        });
    }

    public function undoCheckIn(): void
    {
        $this->updateAttendance(function (Reservation $locked): void {
            if ($locked->isCheckedOut()) {
                throw ValidationException::withMessages(['reservation' => 'Reverse check-out before reversing check-in.']);
            }

            $locked->forceFill([
                'checked_in_at' => null,
                'checked_in_by_type' => null,
                'checked_in_by_id' => null,
                'check_in_notes' => null,
                'fulfillment_status' => ReservationFulfillmentStatus::AwaitingArrival->value,
            ])->save();
        });
    }

    public function markCheckedOut(string $byType, int $byId, ?string $notes = null): void
    {
        $this->updateAttendance(function (Reservation $locked) use ($byType, $byId, $notes): void {
            if ($locked->isCheckedOut()) {
                return;
            }

            if (! $locked->isCheckedIn()) {
                throw ValidationException::withMessages(['reservation' => 'Guest must be checked in before marking check-out.']);
            }

            $locked->forceFill([
                'checked_out_at' => now(),
                'checked_out_by_type' => $byType,
                'checked_out_by_id' => $byId,
                'checkout_notes' => $notes ?: $locked->checkout_notes,
                'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut->value,
            ])->save();
        });
    }

    public function undoCheckOut(): void
    {
        $this->updateAttendance(function (Reservation $locked): void {
            $locked->forceFill([
                'checked_out_at' => null,
                'checked_out_by_type' => null,
                'checked_out_by_id' => null,
                'checkout_notes' => null,
                'early_departure' => false,
                'departure_classification' => null,
                'departure_reason' => null,
                'fulfillment_status' => $locked->isCheckedIn()
                    ? ReservationFulfillmentStatus::CheckedIn->value
                    : ReservationFulfillmentStatus::AwaitingArrival->value,
            ])->save();
        });
    }

    /** @param Closure(Reservation): void $change */
    private function updateAttendance(Closure $change): void
    {
        $locked = DB::transaction(function () use ($change): Reservation {
            $reservation = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            if ($reservation->status !== ReservationStatus::Confirmed) {
                throw ValidationException::withMessages(['reservation' => 'Only confirmed reservations can have attendance updated.']);
            }

            $change($reservation);

            return $reservation;
        }, 3);

        $this->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Complete chronological history of physical rooms allotted to or occupied by the guest until checkout.
     *
     * @return list<array{
     *     property_room_id: int,
     *     room_number: string,
     *     floor_number: string|null,
     *     allocated_quantity: int,
     *     status: string,
     *     status_label: string,
     *     action: string,
     *     previous_rooms: list<string>,
     *     replaced_by_rooms: list<string>,
     *     allocated_at: string|null,
     *     released_at: string|null
     * }>
     */
    public function resolvedRoomStayHistory(): array
    {
        $this->loadMissing('allocations.room');

        $rawHistory = is_array($this->room_allocation_history) ? $this->room_allocation_history : [];

        if ($rawHistory === [] && $this->allocations->isNotEmpty()) {
            foreach ($this->allocations as $allocation) {
                $rawHistory[] = [
                    'property_room_id' => (int) $allocation->property_room_id,
                    'room_number' => (string) $allocation->room->room_number,
                    'floor_number' => $allocation->room->floor_number,
                    'allocated_quantity' => (int) $allocation->allocated_quantity,
                    'status' => 'active',
                    'action' => 'initial_allocation',
                    'previous_rooms' => [],
                    'replaced_by_rooms' => [],
                    'allocated_at' => ($allocation->created_at ?? $this->confirmed_at ?? $this->created_at)?->toISOString(),
                    'released_at' => null,
                ];
            }
        }

        $isCheckedOut = $this->checked_out_at !== null;
        $isCheckedIn = $this->checked_in_at !== null;
        $checkedOutIso = $this->checked_out_at?->toISOString();

        $normalized = [];

        foreach ($rawHistory as $entry) {
            $rawStatus = (string) ($entry['status'] ?? 'active');
            $previousRooms = array_values(array_map(
                static fn (mixed $r): string => (string) $r,
                is_array($entry['previous_rooms'] ?? null) ? $entry['previous_rooms'] : [],
            ));
            $replacedByRooms = array_values(array_map(
                static fn (mixed $r): string => (string) $r,
                is_array($entry['replaced_by_rooms'] ?? null) ? $entry['replaced_by_rooms'] : [],
            ));

            $status = $rawStatus;
            $releasedAt = isset($entry['released_at']) && is_string($entry['released_at'])
                ? $entry['released_at']
                : null;

            if ($rawStatus === 'active' && $isCheckedOut) {
                $status = 'checked_out';
                $releasedAt = $releasedAt ?? $checkedOutIso;
            }

            $statusLabel = match ($status) {
                'checked_out' => 'Stayed Until Check-Out',
                'changed' => $replacedByRooms !== []
                    ? 'Changed to Room '.implode(', ', $replacedByRooms)
                    : 'Room Changed',
                'released' => 'Released',
                default => $isCheckedIn ? 'Occupying (In-House)' : 'Allotted for Stay',
            };

            $normalized[] = [
                'property_room_id' => (int) ($entry['property_room_id'] ?? 0),
                'room_number' => (string) ($entry['room_number'] ?? ''),
                'floor_number' => isset($entry['floor_number']) && $entry['floor_number'] !== ''
                    ? (string) $entry['floor_number']
                    : null,
                'allocated_quantity' => (int) ($entry['allocated_quantity'] ?? 1),
                'status' => $status,
                'status_label' => $statusLabel,
                'action' => (string) ($entry['action'] ?? 'initial_allocation'),
                'previous_rooms' => $previousRooms,
                'replaced_by_rooms' => $replacedByRooms,
                'allocated_at' => isset($entry['allocated_at']) && is_string($entry['allocated_at'])
                    ? $entry['allocated_at']
                    : null,
                'released_at' => $releasedAt,
            ];
        }

        return $normalized;
    }
}
