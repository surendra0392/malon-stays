<?php

declare(strict_types=1);

namespace App\Services\Reservations;

use App\Enums\CaseStatus;
use App\Enums\OwnerStatus;
use App\Enums\PropertyOperationalStatus;
use App\Enums\PropertyRoomStatus;
use App\Enums\RefundStatus;
use App\Enums\RelocationStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Models\CustomerProtectionCase;
use App\Models\Property;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationRefund;
use App\Models\ReservationRelocation;
use App\Models\User;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;

class StayExtensionEligibilityService
{
    public function __construct(
        private readonly StayTimingPolicy $timing,
        private readonly ReservationFulfillmentService $fulfillment,
    ) {}

    /**
     * Evaluate server-side eligibility for self-service continuous stay extension.
     *
     * @return array{
     *     eligible: bool,
     *     reason_code: string|null,
     *     reason: string|null,
     *     active_extension: ReservationExtension|null,
     *     has_reconciliation_issue: bool,
     * }
     */
    public function evaluate(Reservation $reservation, ?User $actingUser = null): array
    {
        $reservation->loadMissing([
            'property.owner',
            'property.city',
            'property.category',
            'roomType',
            'allocations.room',
            'successfulPayment',
            'activeExtension',
        ]);

        if ($actingUser instanceof User && $reservation->user_id !== $actingUser->id) {
            return $this->ineligible('unauthorized', 'You are not authorized to extend this reservation.');
        }

        if ($reservation->status !== ReservationStatus::Confirmed) {
            return $this->ineligible(
                'reservation_not_confirmed',
                match ($reservation->status) {
                    ReservationStatus::AwaitingPayment => 'Complete payment for your booking before extending your stay.',
                    ReservationStatus::Cancelled => 'Cancelled bookings cannot be extended.',
                    ReservationStatus::Expired => 'Expired bookings cannot be extended.',
                },
            );
        }

        $hasZeroPayableConfirmation = (int) $reservation->total_amount_minor === 0 && $reservation->confirmed_at !== null;
        if (! $hasZeroPayableConfirmation && ($reservation->successfulPayment === null || ! $reservation->successfulPayment->isCaptured())) {
            return $this->ineligible('unpaid_reservation', 'Valid captured booking payment is required before extending.');
        }

        if ($reservation->checked_out_at !== null || $reservation->fulfillment_status === ReservationFulfillmentStatus::CheckedOut) {
            return $this->ineligible(
                'already_checked_out',
                'You have already checked out of this stay. Please book a new reservation instead.',
            );
        }

        if ($reservation->no_show_confirmed_at !== null) {
            return $this->ineligible('confirmed_no_show', 'Bookings marked as confirmed no-show cannot be extended.');
        }

        if ($reservation->isNoShow() || $reservation->isFulfillmentReviewRequired()) {
            return $this->ineligible(
                'fulfillment_review_pending',
                'This reservation has an active arrival or fulfillment review and cannot be extended right now.',
            );
        }

        if ($reservation->requires_refund_review) {
            return $this->ineligible(
                'refund_review_active',
                'This reservation is under financial or refund review and cannot be extended right now.',
            );
        }

        $hasReconciliationExtension = $reservation->extensions()
            ->where('status', ReservationExtensionStatus::RequiresReconciliation->value)
            ->exists();
        if ($hasReconciliationExtension) {
            return $this->ineligible(
                'extension_reconciliation_pending',
                'A previous extension payment is undergoing verification or refund reconciliation. Our support team is reviewing it.',
                hasReconciliationIssue: true,
            );
        }

        $tz = $this->timing->timezone();
        $nowIst = CarbonImmutable::now($tz);
        $scheduledCheckOutAt = $this->fulfillment->scheduledCheckOutAt($reservation);
        $effectiveCheckout = $reservation->effectiveCheckoutDate();

        if ($reservation->checked_in_at === null) {
            if ($nowIst->greaterThanOrEqualTo($scheduledCheckOutAt)) {
                return $this->ineligible(
                    'stay_window_ended',
                    'The scheduled checkout window for this reservation has passed without recorded check-in.',
                );
            }
        } elseif ($nowIst->toDateString() > $effectiveCheckout->toDateString()) {
            return $this->ineligible(
                'checkout_date_passed',
                'The scheduled checkout date has passed. Please contact the front desk or book a new stay.',
            );
        }

        $openCaseExists = CustomerProtectionCase::query()
            ->where('reservation_id', $reservation->id)
            ->whereNotIn('status', [CaseStatus::Resolved->value, CaseStatus::Closed->value])
            ->exists();
        if ($openCaseExists) {
            return $this->ineligible(
                'open_protection_case',
                'Stay extensions are paused while an open customer protection or support case exists for this booking.',
            );
        }

        $activeRelocationExists = ReservationRelocation::query()
            ->where('source_reservation_id', $reservation->id)
            ->whereIn('status', [
                RelocationStatus::Draft->value,
                RelocationStatus::Offered->value,
                RelocationStatus::Accepted->value,
            ])
            ->exists();
        if ($activeRelocationExists) {
            return $this->ineligible(
                'relocation_in_progress',
                'This reservation is subject to an active relocation workflow and cannot be extended.',
            );
        }

        $unresolvedRefundExists = ReservationRefund::query()
            ->where('reservation_id', $reservation->id)
            ->whereIn('status', [
                RefundStatus::Requested->value,
                RefundStatus::Approved->value,
                RefundStatus::Pending->value,
                RefundStatus::Uncertain->value,
                RefundStatus::Processing->value,
            ])
            ->exists();
        if ($unresolvedRefundExists) {
            return $this->ineligible(
                'refund_in_progress',
                'Stay extensions cannot be initiated while a refund is being processed.',
            );
        }

        $property = $reservation->property;
        $roomType = $reservation->roomType;
        $owner = $property?->owner;
        if (
            ! $property instanceof Property
            || ! $property->is_verified
            || $property->status !== PropertyOperationalStatus::Active
            || ! $property->booking_eligible
            || $owner === null
            || $owner->status !== OwnerStatus::Active
            || $owner->email_verified_at === null
            || ! $property->city->is_active
            || ! $property->category->is_active
            || ! $roomType instanceof PropertyRoomType
            || ! $roomType->is_active
        ) {
            return $this->ineligible(
                'property_ineligible',
                'This property or room category is currently unavailable for extensions.',
            );
        }

        if ($reservation->allocations->isEmpty() || $reservation->allocatedQuantity() < (int) $reservation->quantity) {
            return $this->ineligible(
                'missing_room_allocation',
                'Room assignment is pending from the property partner. Once assigned, you can extend your stay here.',
            );
        }

        foreach ($reservation->allocations as $allocation) {
            if ($allocation->room->operational_status !== PropertyRoomStatus::Active) {
                return $this->ineligible(
                    'allocated_room_inactive',
                    'Your assigned room is currently inactive or unavailable for extension.',
                );
            }
        }

        $activeExtension = ReservationExtension::query()
            ->where('reservation_id', $reservation->id)
            ->where('status', ReservationExtensionStatus::AwaitingPayment->value)
            ->latest('id')
            ->first();

        if ($activeExtension instanceof ReservationExtension && $activeExtension->isActiveHold()) {
            return [
                'eligible' => false,
                'reason_code' => 'pending_extension_exists',
                'reason' => 'You have an extension awaiting payment for this reservation.',
                'active_extension' => $activeExtension,
                'has_reconciliation_issue' => false,
            ];
        }

        return [
            'eligible' => true,
            'reason_code' => null,
            'reason' => null,
            'active_extension' => null,
            'has_reconciliation_issue' => false,
        ];
    }

    /**
     * @return array{
     *     eligible: bool,
     *     reason_code: string|null,
     *     reason: string|null,
     *     active_extension: ReservationExtension|null,
     *     has_reconciliation_issue: bool,
     * }
     */
    private function ineligible(string $code, string $reason, bool $hasReconciliationIssue = false): array
    {
        return [
            'eligible' => false,
            'reason_code' => $code,
            'reason' => $reason,
            'active_extension' => null,
            'has_reconciliation_issue' => $hasReconciliationIssue,
        ];
    }
}
