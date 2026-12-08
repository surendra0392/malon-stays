<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Enums\CommissionSnapshotStatus;
use App\Enums\PaymentPurpose;
use App\Enums\PropertyGuestComposition;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationStatus;
use App\Models\Owner;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Models\User;
use App\Services\Kyc\CustomerKycEligibilityService;
use App\Services\Reservations\ReservationFulfillmentService;
use App\Services\Reservations\StayExtensionEligibilityService;
use App\Services\Reviews\ReviewEligibilityService;
use App\Services\StayTimingPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Reservation
 */
class ReservationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $timing = app(StayTimingPolicy::class)->timingSummary();
        $compositionEnum = PropertyGuestComposition::tryFrom((string) $this->guest_composition);

        $checkInTime = strlen((string) ($timing['standard_check_in_time'] ?? '')) === 5
            ? $timing['standard_check_in_time'].':00'
            : '09:00:00';
        $checkOutTime = strlen((string) ($timing['standard_check_out_time'] ?? '')) === 5
            ? $timing['standard_check_out_time'].':00'
            : '08:00:00';

        $paymentStatus = $this->paymentStatus();
        $hasCapturedPayment = $this->relationLoaded('successfulPayment')
            ? $this->successfulPayment !== null
            : ($this->relationLoaded('payments')
                ? $this->payments->contains(static fn (ReservationPayment $payment): bool => $payment->status->isSuccess())
                : $this->successfulPayment()->exists());

        /** @var ReservationPayment|null $latestPayment */
        $latestPayment = null;
        if ($this->relationLoaded('successfulPayment') && $this->successfulPayment !== null) {
            $latestPayment = $this->successfulPayment;
        } elseif ($this->relationLoaded('payments')) {
            $initialPayments = $this->payments->filter(
                static fn (ReservationPayment $payment): bool => ($payment->payment_purpose ?? PaymentPurpose::InitialBooking) === PaymentPurpose::InitialBooking,
            );
            $latestPayment = $initialPayments->first(static fn (ReservationPayment $payment): bool => $payment->status->isSuccess())
                ?? $initialPayments->sortByDesc('id')->first()
                ?? $this->payments->first(static fn (ReservationPayment $payment): bool => $payment->status->isSuccess())
                ?? $this->payments->sortByDesc('id')->first();
        }

        $paymentSummary = $latestPayment !== null ? [
            'id' => $latestPayment->id,
            'payment_purpose' => ($latestPayment->payment_purpose ?? PaymentPurpose::InitialBooking)->value,
            'gateway' => $latestPayment->gateway,
            'gateway_order_id' => $latestPayment->gateway_order_id,
            'gateway_payment_id' => $latestPayment->gateway_payment_id,
            'status' => $latestPayment->status->value,
            'status_label' => $latestPayment->status->label(),
            'amount_minor' => (int) $latestPayment->amount_minor,
            'refunded_amount_minor' => (int) $latestPayment->refunded_amount_minor,
            'refundable_balance_minor' => $latestPayment->refundableBalanceMinor(),
            'currency_code' => $latestPayment->currency,
            'payment_method' => $latestPayment->payment_method,
            'captured_at' => $latestPayment->captured_at?->toIso8601String(),
            'failed_at' => $latestPayment->failed_at?->toIso8601String(),
            'failure_reason' => $latestPayment->failure_reason,
            'created_at' => $latestPayment->created_at->toIso8601String(),
        ] : null;

        $review = $this->relationLoaded('review') ? $this->review : null;
        $reviewEligibility = null;
        if ($this->relationLoaded('review')) {
            $actingUser = $request->user() instanceof User ? $request->user() : $this->user;
            $eligibilityResult = app(ReviewEligibilityService::class)->checkEligibility($this->resource, $actingUser);
            $reviewEligibility = [
                'is_eligible' => $eligibilityResult->isEligible,
                'reason' => $eligibilityResult->reason,
                'days_remaining' => $eligibilityResult->daysRemaining,
                'window_deadline' => $eligibilityResult->windowDeadline?->format('d M Y'),
            ];
        }

        $propertyCoords = $this->property?->resolvedCoordinates();
        $isOwner = $request->user() instanceof Owner;
        $fulfillmentSnapshot = app(ReservationFulfillmentService::class)->evaluateSnapshot($this->resource);
        $canCancel = $this->status->canBeCancelled()
            && $this->checked_in_at === null
            && $this->checked_out_at === null
            && ! $this->isNoShow();

        $extensionEligibility = null;
        $canExtend = false;
        if (! $isOwner && $this->relationLoaded('extensions')) {
            $actingCustomer = $request->user() instanceof User ? $request->user() : $this->user;
            $eval = app(StayExtensionEligibilityService::class)->evaluate($this->resource, $actingCustomer);
            $extensionEligibility = [
                'eligible' => $eval['eligible'],
                'reason_code' => $eval['reason_code'],
                'reason' => $eval['reason'],
                'has_reconciliation_issue' => $eval['has_reconciliation_issue'],
                'active_extension_reference' => $eval['active_extension']?->extension_reference,
            ];
            $canExtend = $eval['eligible']
                || $eval['active_extension'] !== null
                || $eval['has_reconciliation_issue']
                || $this->hasConfirmedExtensions();
        }

        return array_merge([
            'id' => $this->id,
            'reference' => $this->booking_reference,
            'booking_reference' => $this->booking_reference,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'status_semantic' => $this->status->semantic(),
            'is_cancellable' => $canCancel,
            'can_cancel' => $canCancel,
            'can_pay' => $this->canAcceptPayment(),
            'is_awaiting_payment' => $this->status === ReservationStatus::AwaitingPayment,
            'is_payment_deadline_expired' => $this->isPaymentDeadlineExpired(),
            'is_confirmed' => $this->status === ReservationStatus::Confirmed,
            'is_cancelled' => $this->status === ReservationStatus::Cancelled,
            'is_expired' => $this->status === ReservationStatus::Expired,
            'requires_refund_review' => (bool) $this->requires_refund_review,
            'has_captured_payment' => $hasCapturedPayment,
            'payment_status' => $paymentStatus?->value,
            'payment_status_label' => $paymentStatus?->label(),
            'payment_summary' => $paymentSummary,
            'check_in_date' => $this->check_in_date?->format('Y-m-d'),
            'check_out_date' => $this->effectiveCheckoutDate()->format('Y-m-d'),
            'original_checkout_date' => $this->checkout_date->format('Y-m-d'),
            'effective_checkout_date' => $this->effectiveCheckoutDate()->format('Y-m-d'),
            'is_extended' => $this->hasConfirmedExtensions(),
            'confirmed_extension_days' => (int) $this->confirmed_extension_days,
            'confirmed_extensions_count' => (int) $this->confirmed_extensions_count,
            'check_in_time' => $checkInTime,
            'check_out_time' => $checkOutTime,
            'duration_type' => $this->duration_type ?: 'monthly',
            'duration_quantity' => (int) $this->duration_quantity,
            'total_stay_days' => (int) ($this->total_stay_days ?? 0),
            'effective_total_stay_days' => $this->effectiveTotalStayDays(),
            'quantity' => (int) $this->quantity,
            'guest_count' => (int) $this->guest_count,
            'guest_gender' => $this->guest_gender,
            'guest_composition' => $this->guest_composition ?: PropertyGuestComposition::Individuals->value,
            'guest_composition_label' => $compositionEnum?->label() ?? 'Individuals',
            'contact_name' => $this->contact_name,
            'contact_email' => $this->contact_email,
            'contact_phone' => $this->contact_phone,
            'customer_name' => $this->contact_name ?: ($this->relationLoaded('user') ? $this->user?->name : null),
            'original_amount_paise' => (int) ($this->original_amount_minor ?? $this->total_amount_minor ?? 0),
            'total_amount_paise' => (int) ($this->total_amount_minor ?? 0),
            'extended_total_amount_paise' => (int) $this->extended_total_amount_minor,
            'combined_total_amount_paise' => $this->combinedTotalAmountMinor(),
            'coupon_code' => $this->coupon_code,
            'coupon_discount_paise' => (int) ($this->coupon_discount_minor ?? 0),
            'points_redeemed' => (int) ($this->points_redeemed ?? 0),
            'points_discount_paise' => (int) ($this->points_discount_minor ?? 0),
            'points_awarded_potential' => (int) ($this->points_awarded_potential ?? 0),
            'early_check_in_requested' => (bool) $this->early_check_in_requested,
            'requested_arrival_time' => $this->requested_arrival_time,
            'cancellation_reason' => $this->cancellation_reason,
            'property_name' => $this->snapshot_property_name ?: ($this->property?->name ?? 'Stay'),
            'room_type_name' => $this->snapshot_room_type_name ?: ($this->roomType?->name ?? 'Room'),
            'currency_code' => $this->currency_code,
            'payment_deadline_at' => $this->payment_deadline_at?->toIso8601String(),
            'expired_at' => $this->expired_at?->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'is_checked_in' => $this->checked_in_at !== null,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'is_checked_out' => $this->checked_out_at !== null,
            'checked_out_at' => $this->checked_out_at?->toIso8601String(),
            'fulfillment_status' => $fulfillmentSnapshot['fulfillment_status'],
            'is_no_show' => $fulfillmentSnapshot['is_no_show'],
            'early_check_in_approved' => $fulfillmentSnapshot['early_check_in_approved'],
            'early_check_in_approved_at' => $fulfillmentSnapshot['early_check_in_approved_at'],
            'early_departure' => $fulfillmentSnapshot['early_departure'],
            'departure_classification' => $fulfillmentSnapshot['departure_classification'],
            'departure_reason' => $fulfillmentSnapshot['departure_reason'],
            'no_show_reported_at' => $fulfillmentSnapshot['no_show_reported_at'],
            'no_show_confirmed_at' => $fulfillmentSnapshot['no_show_confirmed_at'],
            'no_show_reason' => $fulfillmentSnapshot['no_show_reason'],
            'fulfillment' => $fulfillmentSnapshot,
            'created_at' => $this->created_at?->toIso8601String(),
            'food_inclusions' => [
                'provided' => (bool) ($this->snapshot_food_provided ?? ($this->property ? $this->property->food_provided : false)),
                'breakfast' => (bool) ($this->snapshot_breakfast_included ?? ($this->property ? $this->property->breakfast_included : false)),
                'lunch' => (bool) ($this->snapshot_lunch_included ?? ($this->property ? $this->property->lunch_included : false)),
                'dinner' => (bool) ($this->snapshot_dinner_included ?? ($this->property ? $this->property->dinner_included : false)),
            ],
            'property' => $this->property ? [
                'id' => $this->property->id,
                'name' => $this->property->name,
                'slug' => $this->property->slug,
                'locality' => $this->property->locality ?: $this->property->city?->name,
                'city' => $this->property->city?->name,
                'address' => $this->property->address_line_1,
                'latitude' => $propertyCoords['latitude'] ?? null,
                'longitude' => $propertyCoords['longitude'] ?? null,
                'has_coordinates' => $propertyCoords !== null,
                'location_precision' => $propertyCoords !== null ? 'exact' : 'area_only',
                'cover_image_url' => $this->property->coverImageUrl(),
                'food_provided' => (bool) $this->property->food_provided,
                'breakfast_included' => (bool) $this->property->breakfast_included,
                'lunch_included' => (bool) $this->property->lunch_included,
                'dinner_included' => (bool) $this->property->dinner_included,
            ] : null,
            'room_type' => $this->roomType ? [
                'id' => $this->roomType->id,
                'name' => $this->roomType->name,
                'accommodation_mode' => $this->roomType->accommodation_mode?->value ?? 'private',
                'is_air_conditioned' => (bool) $this->roomType->is_air_conditioned,
            ] : null,
            'refunds' => $this->relationLoaded('refunds')
                ? $this->refunds->map(static fn (ReservationRefund $r): array => [
                    'id' => $r->id,
                    'amount_minor' => (int) $r->amount_minor,
                    'currency' => $r->currency,
                    'status' => $r->status->value,
                    'status_label' => $r->status->label(),
                    'reason' => $r->reason,
                    'gateway_refund_id' => $r->gateway_refund_id,
                    'utr' => (string) ($r->metadata['utr'] ?? $r->metadata['acquirer_data']['rrn'] ?? $r->gateway_refund_id ?? ''),
                    'gateway_processed_at' => $r->gateway_processed_at?->toIso8601String(),
                    'created_at' => $r->created_at->toIso8601String(),
                ])->values()->all()
                : [],
            'is_reviewed' => $this->relationLoaded('review') ? $review !== null : null,
            'review' => $review !== null ? [
                'id' => $review->id,
                'overall_rating' => (int) $review->overall_rating,
                'cleanliness_rating' => $review->cleanliness_rating !== null ? (int) $review->cleanliness_rating : null,
                'food_quality_rating' => $review->food_quality_rating !== null ? (int) $review->food_quality_rating : null,
                'communication_rating' => $review->communication_rating !== null ? (int) $review->communication_rating : null,
                'value_rating' => $review->value_rating !== null ? (int) $review->value_rating : null,
                'title' => $review->title,
                'content' => $review->content,
                'status' => $review->status->value,
                'status_label' => $review->status->label(),
                'submitted_at' => $review->submitted_at?->toIso8601String(),
                'published_at' => $review->published_at?->toIso8601String(),
                'created_at' => $review->created_at->toIso8601String(),
            ] : null,
            'review_eligibility' => $reviewEligibility,
            'can_extend' => $canExtend,
            'extension_eligibility' => $extensionEligibility,
            'extensions' => $this->relationLoaded('extensions')
                ? $this->extensions->sortBy('sequence_number')->map(static function (ReservationExtension $ext): array {
                    $extPayment = $ext->relationLoaded('payments')
                        ? ($ext->payments->first(static fn (ReservationPayment $p): bool => $p->isCaptured()) ?? $ext->payments->sortByDesc('id')->first())
                        : null;

                    return [
                        'id' => $ext->id,
                        'extension_reference' => $ext->extension_reference,
                        'sequence_number' => (int) $ext->sequence_number,
                        'status' => $ext->status->value,
                        'status_label' => $ext->status->label(),
                        'status_semantic' => $ext->status->semantic(),
                        'duration_type' => $ext->duration_type,
                        'duration_label' => match ($ext->duration_type) {
                            'daily' => 'Daily Stay (+1 day)',
                            'weekly' => 'Weekly Stay (+7 days)',
                            'monthly' => 'Monthly Stay (+30 days)',
                            default => $ext->durationLabel(),
                        },
                        'duration_quantity' => (int) $ext->duration_quantity,
                        'additional_days' => (int) $ext->additional_days,
                        'previous_checkout_date' => $ext->previous_checkout_date->toDateString(),
                        'new_checkout_date' => $ext->new_checkout_date->toDateString(),
                        'unit_rate_paise' => (int) $ext->unit_rate_minor,
                        'total_amount_paise' => (int) $ext->total_amount_minor,
                        'currency_code' => $ext->currency_code,
                        'payment_deadline_at' => $ext->payment_deadline_at?->toIso8601String(),
                        'confirmed_at' => $ext->confirmed_at?->toIso8601String(),
                        'expired_at' => $ext->expired_at?->toIso8601String(),
                        'cancelled_at' => $ext->cancelled_at?->toIso8601String(),
                        'failed_at' => $ext->failed_at?->toIso8601String(),
                        'failure_reason' => $ext->failure_reason,
                        'requires_refund_review' => (bool) $ext->requires_refund_review,
                        'reconciliation_reason' => is_array($ext->metadata) && isset($ext->metadata['reconciliation_reason'])
                            ? (string) $ext->metadata['reconciliation_reason']
                            : $ext->failure_reason,
                        'is_awaiting_payment' => $ext->isAwaitingPayment(),
                        'is_confirmed' => $ext->isConfirmed(),
                        'requires_reconciliation' => $ext->status === ReservationExtensionStatus::RequiresReconciliation,
                        'can_pay' => $ext->canAcceptPayment(),
                        'can_cancel' => $ext->isAwaitingPayment(),
                        'payment_summary' => $extPayment !== null ? [
                            'id' => $extPayment->id,
                            'gateway_payment_id' => $extPayment->gateway_payment_id,
                            'status' => $extPayment->status->value,
                            'status_label' => $extPayment->status->label(),
                            'amount_minor' => (int) $extPayment->amount_minor,
                            'payment_method' => $extPayment->payment_method,
                            'captured_at' => $extPayment->captured_at?->toIso8601String(),
                        ] : null,
                    ];
                })->values()->all()
                : [],
            'payments' => $this->relationLoaded('payments')
                ? $this->payments->map(static fn (ReservationPayment $p): array => [
                    'id' => $p->id,
                    'payment_purpose' => ($p->payment_purpose ?? PaymentPurpose::InitialBooking)->value,
                    'extension_reference' => $p->relationLoaded('extension') ? $p->extension?->extension_reference : null,
                    'gateway_order_id' => $p->gateway_order_id,
                    'gateway_payment_id' => $p->gateway_payment_id,
                    'status' => $p->status->value,
                    'status_label' => $p->status->label(),
                    'amount_paise' => (int) $p->amount_minor,
                    'refunded_amount_paise' => (int) $p->refunded_amount_minor,
                    'payment_method' => $p->payment_method,
                    'captured_at' => $p->captured_at?->toIso8601String(),
                    'created_at' => $p->created_at->toIso8601String(),
                ])->values()->all()
                : [],
            'timing' => $timing,
        ], $isOwner ? [
            'is_allocated' => $this->relationLoaded('allocations')
                ? $this->allocations->isNotEmpty()
                : $this->allocatedQuantity() > 0,
            'primary_room_number' => $this->relationLoaded('allocations')
                ? $this->allocations->first()?->room?->room_number
                : null,
            'allocations' => $this->relationLoaded('allocations')
                ? $this->allocations->map(static fn ($a): array => [
                    'id' => $a->id,
                    'property_room_id' => $a->property_room_id,
                    'room_number' => $a->room->room_number,
                    'floor_number' => $a->room->floor_number,
                    'allocated_quantity' => (int) $a->allocated_quantity,
                ])->values()->all()
                : [],
            'check_in_notes' => $this->check_in_notes,
            'checkout_notes' => $this->checkout_notes,
            'room_stay_history' => $this->resolvedRoomStayHistory(),
            'customer_kyc' => $this->relationLoaded('user') && $this->user !== null
                ? app(CustomerKycEligibilityService::class)->ownerSummary($this->user)
                : null,
            'commission_amount_paise' => (int) ($this->commission_amount_minor ?? 0),
            'commission_tax_paise' => (int) ($this->commission_tax_amount_minor ?? 0),
            'owner_payable_paise' => (int) ($this->net_partner_payable_minor ?? 0),
            'estimated_partner_payout_paise' => match ($this->commission_status) {
                CommissionSnapshotStatus::Snapshotted,
                CommissionSnapshotStatus::SettlementPending,
                CommissionSnapshotStatus::Settled => $this->net_partner_payable_minor,
                default => null,
            },
            'confirmed_extensions_commission_paise' => $this->relationLoaded('extensions')
                ? (int) $this->extensions
                    ->where('status', ReservationExtensionStatus::Confirmed)
                    ->sum(static fn (ReservationExtension $e): int => (int) ($e->commission_amount_minor ?? 0))
                : 0,
            'confirmed_extensions_commission_tax_paise' => $this->relationLoaded('extensions')
                ? (int) $this->extensions
                    ->where('status', ReservationExtensionStatus::Confirmed)
                    ->sum(static fn (ReservationExtension $e): int => (int) ($e->commission_tax_amount_minor ?? 0))
                : 0,
            'confirmed_extensions_owner_payable_paise' => $this->relationLoaded('extensions')
                ? (int) $this->extensions
                    ->where('status', ReservationExtensionStatus::Confirmed)
                    ->sum(static fn (ReservationExtension $e): int => (int) ($e->net_partner_payable_minor ?? 0))
                : 0,
        ] : []);
    }
}
