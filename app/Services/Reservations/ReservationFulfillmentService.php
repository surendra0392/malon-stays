<?php

declare(strict_types=1);

namespace App\Services\Reservations;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\PartnerSettlementItem;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationFulfillmentEvent;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReservationFulfillmentService
{
    public function __construct(
        private readonly StayTimingPolicy $timing,
        private readonly NotificationDispatcher $dispatcher,
    ) {}

    public function scheduledCheckInAt(Reservation $reservation): CarbonImmutable
    {
        return $this->timing->calculateArrivalTimestamp(
            $reservation->check_in_date->toDateString(),
            $this->timing->getStandardCheckInTime(),
        );
    }

    public function scheduledCheckOutAt(Reservation $reservation): CarbonImmutable
    {
        $tz = $this->timing->timezone();
        [$hour, $minute] = array_map('intval', explode(':', $this->timing->getStandardCheckOutTime()));

        return CarbonImmutable::parse($reservation->effectiveCheckoutDate()->toDateString(), $tz)
            ->setTime($hour, $minute, 0);
    }

    public function earliestPermittedCheckInAt(Reservation $reservation): CarbonImmutable
    {
        if (
            $reservation->early_check_in_requested
            && $reservation->early_check_in_approved_at !== null
            && is_string($reservation->requested_arrival_time)
            && trim($reservation->requested_arrival_time) !== ''
        ) {
            $shortTime = $this->normalizeTime($reservation->requested_arrival_time);
            if ($shortTime !== null && $this->timing->isValidEarlyCheckInTime($shortTime)) {
                return $this->timing->calculateArrivalTimestamp(
                    $reservation->check_in_date->toDateString(),
                    $shortTime,
                );
            }
        }

        return $this->scheduledCheckInAt($reservation);
    }

    /**
     * Derive read-only fulfillment metrics, timing state, and eligibility flags.
     *
     * @return array<string, mixed>
     */
    public function evaluateSnapshot(Reservation $reservation, ?CarbonImmutable $now = null): array
    {
        $tz = $this->timing->timezone();
        $clock = ($now ?? CarbonImmutable::now($tz))->setTimezone($tz);

        $scheduledIn = $this->scheduledCheckInAt($reservation);
        $scheduledOut = $this->scheduledCheckOutAt($reservation);
        $earliestIn = $this->earliestPermittedCheckInAt($reservation);
        $effectiveStatus = $reservation->effectiveFulfillmentStatus();

        $isConfirmed = $reservation->status === ReservationStatus::Confirmed;
        $isCheckedIn = $reservation->checked_in_at !== null;
        $isCheckedOut = $reservation->checked_out_at !== null;
        $isNoShow = $reservation->isNoShow();
        $isReviewRequired = $reservation->isFulfillmentReviewRequired();
        $isLegacyUnrecorded = $isConfirmed
            && $reservation->fulfillment_status === null
            && ! $isCheckedIn
            && ! $isCheckedOut
            && ! $isNoShow
            && $clock->greaterThanOrEqualTo($scheduledOut);

        $isOverdueArrival = $isConfirmed
            && ! $isCheckedIn
            && ! $isCheckedOut
            && ! $isNoShow
            && ! $isReviewRequired
            && $clock->greaterThan($scheduledIn)
            && $clock->lessThan($scheduledOut);

        $isCheckoutDue = $isConfirmed
            && $isCheckedIn
            && ! $isCheckedOut
            && ! $isNoShow
            && $clock->toDateString() === $scheduledOut->toDateString()
            && $clock->lessThanOrEqualTo($scheduledOut);

        $isOverdueCheckout = $isConfirmed
            && $isCheckedIn
            && ! $isCheckedOut
            && ! $isNoShow
            && $clock->greaterThan($scheduledOut);

        [$stayCondition, $stayConditionLabel] = match (true) {
            ! $isConfirmed => ['not_applicable', $reservation->statusLabel()],
            $isReviewRequired => ['fulfillment_review_required', 'Fulfillment Review Required'],
            $isNoShow && $reservation->no_show_confirmed_at !== null => ['no_show_confirmed', 'No-Show Confirmed'],
            $isNoShow => ['no_show_reported', 'No-Show Reported (Pending Review)'],
            $isCheckedOut && $reservation->early_departure => ['early_departure', 'Checked Out (Early Departure)'],
            $isCheckedOut && $reservation->departure_classification === 'delayed_checkout' => ['delayed_checkout', 'Checked Out (Delayed)'],
            $isCheckedOut => ['completed_on_time', 'Checked Out'],
            $isOverdueCheckout => ['checkout_overdue', 'Checkout Overdue'],
            $isCheckoutDue => ['checkout_due', 'Checkout Due Today'],
            $isCheckedIn => ['stay_in_progress', 'Stay in Progress (Checked In)'],
            $isLegacyUnrecorded => ['legacy_unrecorded', 'Completed Stay (Legacy Record)'],
            $isOverdueArrival => ['arrival_overdue', 'Arrival Overdue'],
            $clock->toDateString() === $scheduledIn->toDateString() => ['arriving_today', 'Arriving Today'],
            default => ['upcoming', 'Awaiting Arrival'],
        };

        $checkInBlock = $this->checkInBlocker($reservation, $clock, $earliestIn, $scheduledOut);
        $checkOutBlock = $this->checkOutBlocker($reservation);
        $noShowBlock = $this->noShowBlocker($reservation, $clock, $scheduledIn);

        $canApproveEarly = $isConfirmed
            && ! $isCheckedIn
            && ! $isCheckedOut
            && ! $isNoShow
            && ! $isReviewRequired
            && (bool) $reservation->early_check_in_requested
            && $reservation->early_check_in_approved_at === null
            && $this->earlyRequestEligibleForApproval($reservation);

        $isEarlyDepartureNow = $isConfirmed
            && $isCheckedIn
            && ! $isCheckedOut
            && $clock->lessThan($scheduledOut);

        $hoursOverdueArrival = $isOverdueArrival
            ? max(1, (int) $scheduledIn->diffInHours($clock))
            : 0;
        $hoursOverdueCheckout = $isOverdueCheckout
            ? max(1, (int) $scheduledOut->diffInHours($clock))
            : 0;

        return [
            'fulfillment_status' => $effectiveStatus?->value,
            'fulfillment_status_label' => $effectiveStatus?->label() ?? 'Not Started',
            'fulfillment_semantic' => $effectiveStatus?->semantic() ?? 'neutral',
            'stay_condition' => $stayCondition,
            'stay_condition_label' => $stayConditionLabel,
            'is_legacy_unrecorded' => $isLegacyUnrecorded,
            'is_overdue_arrival' => $isOverdueArrival,
            'is_overdue_checkout' => $isOverdueCheckout,
            'hours_overdue_arrival' => $hoursOverdueArrival,
            'hours_overdue_checkout' => $hoursOverdueCheckout,
            'scheduled_check_in_at' => $scheduledIn->toIso8601String(),
            'scheduled_checkout_at' => $scheduledOut->toIso8601String(),
            'earliest_permitted_check_in_at' => $earliestIn->toIso8601String(),
            'early_check_in_approved' => $reservation->early_check_in_approved_at !== null,
            'early_check_in_approved_at' => $reservation->early_check_in_approved_at?->toISOString(),
            'can_approve_early_check_in' => $canApproveEarly,
            'can_check_in' => $checkInBlock === null,
            'check_in_block_reason' => $checkInBlock,
            'can_check_out' => $checkOutBlock === null,
            'check_out_block_reason' => $checkOutBlock,
            'can_report_no_show' => $noShowBlock === null,
            'no_show_block_reason' => $noShowBlock,
            'is_early_departure_now' => $isEarlyDepartureNow,
            'early_departure' => (bool) $reservation->early_departure,
            'departure_classification' => $reservation->departure_classification,
            'departure_reason' => $reservation->departure_reason,
            'is_no_show' => $isNoShow,
            'no_show_reported_at' => $reservation->no_show_reported_at?->toISOString(),
            'no_show_confirmed_at' => $reservation->no_show_confirmed_at?->toISOString(),
            'no_show_reason' => $reservation->no_show_reason,
            'fulfillment_review_reason' => $reservation->fulfillment_review_reason,
            'fulfillment_corrected_at' => $reservation->fulfillment_corrected_at?->toISOString(),
        ];
    }

    /**
     * Confirm guest check-in using authoritative server-side timestamps under InnoDB row locks.
     *
     * @return array{reservation: Reservation, replayed: bool}
     */
    public function confirmCheckIn(
        Reservation $reservation,
        string $actorType,
        int $actorId,
        ?string $notes = null,
        ?string $idempotencyKey = null,
        bool $adminOverride = false,
        ?string $overrideReason = null,
    ): array {
        $tz = $this->timing->timezone();

        $result = DB::transaction(function () use (
            $reservation,
            $actorType,
            $actorId,
            $notes,
            $idempotencyKey,
            $adminOverride,
            $overrideReason,
            $tz,
        ): array {
            Property::query()->whereKey($reservation->property_id)->lockForUpdate()->firstOrFail();
            /** @var Reservation $locked */
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            $cleanIdemp = $this->normalizeIdempotencyKey($idempotencyKey);
            if ($cleanIdemp !== null && ReservationFulfillmentEvent::query()
                ->where('reservation_id', $locked->id)
                ->where('idempotency_key', $cleanIdemp)
                ->exists()) {
                return ['reservation' => $locked, 'replayed' => true, 'event_id' => null];
            }

            if ($locked->isCheckedIn()) {
                if ($locked->isCheckedOut()) {
                    throw ValidationException::withMessages([
                        'reservation' => 'Guest has already checked out of this reservation.',
                    ]);
                }

                return ['reservation' => $locked, 'replayed' => true, 'event_id' => null];
            }

            if ($adminOverride) {
                if ($actorType !== 'admin') {
                    throw ValidationException::withMessages([
                        'reservation' => 'Only authorized administrators may perform an override check-in.',
                    ]);
                }

                if ($overrideReason === null || mb_strlen(trim($overrideReason)) < 10) {
                    throw ValidationException::withMessages([
                        'reason' => 'Provide an administrative override reason of at least 10 characters.',
                    ]);
                }
            }

            $now = CarbonImmutable::now($tz);
            $earliestIn = $this->earliestPermittedCheckInAt($locked);
            $scheduledOut = $this->scheduledCheckOutAt($locked);
            $blocker = $this->checkInBlocker($locked, $now, $earliestIn, $scheduledOut, allowTimingBypass: $adminOverride);

            if ($blocker !== null) {
                throw ValidationException::withMessages([
                    'reservation' => $blocker,
                ]);
            }

            $prevStatus = $locked->effectiveFulfillmentStatus();
            $cleanNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

            $locked->forceFill([
                'checked_in_at' => $now,
                'checked_in_by_type' => $actorType,
                'checked_in_by_id' => $actorId,
                'check_in_notes' => $cleanNotes ?? $locked->check_in_notes,
                'fulfillment_status' => ReservationFulfillmentStatus::CheckedIn->value,
                'fulfillment_corrected_at' => $adminOverride ? $now : $locked->fulfillment_corrected_at,
                'fulfillment_corrected_by_admin_id' => $adminOverride ? $actorId : $locked->fulfillment_corrected_by_admin_id,
            ])->save();

            $event = ReservationFulfillmentEvent::record(
                reservation: $locked,
                eventType: $adminOverride ? 'admin_check_in_override' : 'check_in_confirmed',
                previousStatus: $prevStatus,
                newStatus: ReservationFulfillmentStatus::CheckedIn,
                actorType: $actorType,
                actorId: $actorId,
                reason: $adminOverride ? trim((string) $overrideReason) : $cleanNotes,
                metadata: [
                    'checked_in_at' => $now->toIso8601String(),
                    'scheduled_check_in_at' => $this->scheduledCheckInAt($locked)->toIso8601String(),
                    'earliest_permitted_check_in_at' => $earliestIn->toIso8601String(),
                    'admin_override' => $adminOverride,
                ],
                idempotencyKey: $cleanIdemp,
            );

            $lockedId = $locked->id;
            $eventId = $event->id;

            $this->dispatchCheckInNotification($lockedId, $eventId);

            return ['reservation' => $locked->fresh() ?? $locked, 'replayed' => false, 'event_id' => $eventId];
        }, 3);

        return [
            'reservation' => $result['reservation'],
            'replayed' => $result['replayed'],
        ];
    }

    /**
     * Approve a customer's requested early check-in window without marking arrival yet.
     */
    public function approveEarlyCheckIn(
        Reservation $reservation,
        string $actorType,
        int $actorId,
        ?string $notes = null,
    ): Reservation {
        $tz = $this->timing->timezone();

        return DB::transaction(function () use ($reservation, $actorType, $actorId, $notes, $tz): Reservation {
            Property::query()->whereKey($reservation->property_id)->lockForUpdate()->firstOrFail();
            /** @var Reservation $locked */
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ReservationStatus::Confirmed) {
                throw ValidationException::withMessages([
                    'reservation' => 'Only confirmed reservations can receive early check-in approval.',
                ]);
            }

            if ($locked->isCheckedIn() || $locked->isCheckedOut() || $locked->isNoShow()) {
                throw ValidationException::withMessages([
                    'reservation' => 'Early check-in cannot be approved after attendance or no-show has been recorded.',
                ]);
            }

            if (! $locked->early_check_in_requested || ! $this->earlyRequestEligibleForApproval($locked)) {
                throw ValidationException::withMessages([
                    'reservation' => 'This reservation does not have a valid early check-in request permitted by the room type.',
                ]);
            }

            if ($locked->early_check_in_approved_at !== null) {
                return $locked;
            }

            $now = CarbonImmutable::now($tz);
            $prevStatus = $locked->effectiveFulfillmentStatus();

            $locked->forceFill([
                'early_check_in_approved_at' => $now,
                'early_check_in_approved_by_type' => $actorType,
                'early_check_in_approved_by_id' => $actorId,
            ])->save();

            ReservationFulfillmentEvent::record(
                reservation: $locked,
                eventType: 'early_check_in_approved',
                previousStatus: $prevStatus,
                newStatus: $prevStatus,
                actorType: $actorType,
                actorId: $actorId,
                reason: $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                metadata: [
                    'requested_arrival_time' => $this->normalizeTime((string) $locked->requested_arrival_time),
                    'approved_at' => $now->toIso8601String(),
                ],
            );

            if ($locked->user !== null) {
                $this->dispatcher->dispatch(
                    eventType: 'reservation.early_check_in_approved',
                    recipients: $locked->user,
                    variables: [
                        'booking_reference' => $locked->booking_reference,
                        'action_url' => route('reservations.show', $locked),
                    ],
                    related: $locked,
                    relatedReference: $locked->booking_reference,
                    idempotencySeed: 'early_check_in_approved_'.$locked->id,
                );
            }

            return $locked->fresh() ?? $locked;
        }, 3);
    }

    /**
     * Confirm guest check-out using authoritative server-side timestamps under InnoDB row locks.
     * Preserves original reservation dates, stay duration, pricing snapshots, and capacity.
     *
     * @return array{reservation: Reservation, replayed: bool}
     */
    public function confirmCheckOut(
        Reservation $reservation,
        string $actorType,
        int $actorId,
        ?string $notes = null,
        ?string $departureReason = null,
        bool $isEarlyDepartureFlag = false,
        ?string $idempotencyKey = null,
    ): array {
        $tz = $this->timing->timezone();

        $result = DB::transaction(function () use (
            $reservation,
            $actorType,
            $actorId,
            $notes,
            $departureReason,
            $isEarlyDepartureFlag,
            $idempotencyKey,
            $tz,
        ): array {
            Property::query()->whereKey($reservation->property_id)->lockForUpdate()->firstOrFail();
            /** @var Reservation $locked */
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            $cleanIdemp = $this->normalizeIdempotencyKey($idempotencyKey);
            if ($cleanIdemp !== null && ReservationFulfillmentEvent::query()
                ->where('reservation_id', $locked->id)
                ->where('idempotency_key', $cleanIdemp)
                ->exists()) {
                return ['reservation' => $locked, 'replayed' => true];
            }

            if ($locked->isCheckedOut()) {
                return ['reservation' => $locked, 'replayed' => true];
            }

            $blocker = $this->checkOutBlocker($locked);
            if ($blocker !== null) {
                throw ValidationException::withMessages([
                    'reservation' => $blocker,
                ]);
            }

            $now = CarbonImmutable::now($tz);
            $scheduledOut = $this->scheduledCheckOutAt($locked);

            $isEarlyDeparture = $now->toDateString() < $locked->effectiveCheckoutDate()->toDateString()
                || ($isEarlyDepartureFlag && $now->lessThan($scheduledOut));
            $isDelayedCheckout = $now->greaterThan($scheduledOut);

            $classification = match (true) {
                $isEarlyDeparture => 'early_departure',
                $isDelayedCheckout => 'delayed_checkout',
                default => 'standard',
            };

            $cleanNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
            $cleanDepartureReason = $departureReason !== null && trim($departureReason) !== ''
                ? trim($departureReason)
                : ($isEarlyDeparture ? $cleanNotes : null);

            $prevStatus = $locked->effectiveFulfillmentStatus();

            $locked->forceFill([
                'checked_out_at' => $now,
                'checked_out_by_type' => $actorType,
                'checked_out_by_id' => $actorId,
                'checkout_notes' => $cleanNotes ?? $locked->checkout_notes,
                'early_departure' => $isEarlyDeparture,
                'departure_classification' => $classification,
                'departure_reason' => $cleanDepartureReason,
                'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut->value,
            ])->save();

            // Cancel any awaiting-payment extension holds deterministically upon check-out
            $locked->extensions()
                ->where('status', ReservationExtensionStatus::AwaitingPayment->value)
                ->lockForUpdate()
                ->get()
                ->each(function (ReservationExtension $ext): void {
                    $ext->forceFill([
                        'status' => ReservationExtensionStatus::Cancelled->value,
                        'cancelled_at' => now(),
                        'failure_reason' => 'Parent reservation checked out before extension payment confirmation.',
                    ])->save();

                    $ext->payments()
                        ->whereIn('status', [
                            PaymentStatus::Created->value,
                            PaymentStatus::Pending->value,
                            PaymentStatus::Authorized->value,
                        ])
                        ->update(['status' => PaymentStatus::Cancelled->value]);
                });

            $event = ReservationFulfillmentEvent::record(
                reservation: $locked,
                eventType: $isEarlyDeparture ? 'early_departure_recorded' : 'check_out_confirmed',
                previousStatus: $prevStatus,
                newStatus: ReservationFulfillmentStatus::CheckedOut,
                actorType: $actorType,
                actorId: $actorId,
                reason: $cleanDepartureReason ?? $cleanNotes,
                metadata: [
                    'checked_out_at' => $now->toIso8601String(),
                    'scheduled_checkout_at' => $scheduledOut->toIso8601String(),
                    'early_departure' => $isEarlyDeparture,
                    'departure_classification' => $classification,
                ],
                idempotencyKey: $cleanIdemp,
            );

            $lockedId = $locked->id;
            $eventId = $event->id;

            $this->dispatchCheckOutNotification($lockedId, $eventId, $classification);

            return ['reservation' => $locked->fresh() ?? $locked, 'replayed' => false];
        }, 3);

        return [
            'reservation' => $result['reservation'],
            'replayed' => $result['replayed'],
        ];
    }

    /**
     * Report a guest no-show after scheduled check-in time when arrival has not been recorded.
     *
     * @return array{reservation: Reservation, replayed: bool}
     */
    public function reportNoShow(
        Reservation $reservation,
        string $actorType,
        int $actorId,
        string $reason,
        ?string $idempotencyKey = null,
    ): array {
        $tz = $this->timing->timezone();

        $result = DB::transaction(function () use (
            $reservation,
            $actorType,
            $actorId,
            $reason,
            $idempotencyKey,
            $tz,
        ): array {
            Property::query()->whereKey($reservation->property_id)->lockForUpdate()->firstOrFail();
            /** @var Reservation $locked */
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            $cleanIdemp = $this->normalizeIdempotencyKey($idempotencyKey);
            if ($cleanIdemp !== null && ReservationFulfillmentEvent::query()
                ->where('reservation_id', $locked->id)
                ->where('idempotency_key', $cleanIdemp)
                ->exists()) {
                return ['reservation' => $locked, 'replayed' => true];
            }

            $cleanReason = trim($reason);
            if (mb_strlen($cleanReason) < 10) {
                throw ValidationException::withMessages([
                    'reason' => 'Provide a no-show explanation of at least 10 characters.',
                ]);
            }

            $now = CarbonImmutable::now($tz);
            $scheduledIn = $this->scheduledCheckInAt($locked);
            $blocker = $this->noShowBlocker($locked, $now, $scheduledIn);

            if ($blocker !== null) {
                throw ValidationException::withMessages([
                    'reservation' => $blocker,
                ]);
            }

            $prevStatus = $locked->effectiveFulfillmentStatus();

            $locked->forceFill([
                'fulfillment_status' => ReservationFulfillmentStatus::NoShow->value,
                'no_show_reported_at' => $now,
                'no_show_reported_by_type' => $actorType,
                'no_show_reported_by_id' => $actorId,
                'no_show_reason' => $cleanReason,
                'no_show_confirmed_at' => null,
                'no_show_confirmed_by_admin_id' => null,
                'fulfillment_review_reason' => 'Partner-reported no-show awaiting administrative review. Physical room allocation remains protected until operations review completes.',
            ])->save();

            $event = ReservationFulfillmentEvent::record(
                reservation: $locked,
                eventType: 'no_show_reported',
                previousStatus: $prevStatus,
                newStatus: ReservationFulfillmentStatus::NoShow,
                actorType: $actorType,
                actorId: $actorId,
                reason: $cleanReason,
                metadata: [
                    'no_show_reported_at' => $now->toIso8601String(),
                    'scheduled_check_in_at' => $scheduledIn->toIso8601String(),
                ],
                idempotencyKey: $cleanIdemp,
            );

            $lockedId = $locked->id;
            $eventId = $event->id;

            $this->dispatchNoShowNotifications($lockedId, $eventId, $cleanReason);

            return ['reservation' => $locked->fresh() ?? $locked, 'replayed' => false];
        }, 3);

        return [
            'reservation' => $result['reservation'],
            'replayed' => $result['replayed'],
        ];
    }

    /**
     * Audited administrative correction across fulfillment records with financial & permission guards.
     */
    public function adminCorrectFulfillment(
        Reservation $reservation,
        Admin $admin,
        string $action,
        string $reason,
        ?string $notes = null,
    ): Reservation {
        if (! $admin->isActive() || (! $admin->hasPermission('operations.manage') && ! $admin->hasPermission('bookings.manage'))) {
            throw ValidationException::withMessages([
                'authorization' => 'Administrator does not hold permission to correct reservation fulfillment.',
            ]);
        }

        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 10) {
            throw ValidationException::withMessages([
                'reason' => 'Provide an administrative correction reason of at least 10 characters.',
            ]);
        }

        $tz = $this->timing->timezone();

        return DB::transaction(function () use ($reservation, $admin, $action, $cleanReason, $notes, $tz): Reservation {
            Property::query()->whereKey($reservation->property_id)->lockForUpdate()->firstOrFail();
            /** @var Reservation $locked */
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ReservationStatus::Confirmed) {
                throw ValidationException::withMessages([
                    'reservation' => 'Only confirmed reservations can undergo fulfillment correction.',
                ]);
            }

            if (in_array($action, ['reverse_check_in', 'reverse_check_out', 'confirm_no_show', 'overturn_no_show'], true)) {
                $this->assertNotActivelySettled($locked);
            }

            $now = CarbonImmutable::now($tz);
            $prevStatus = $locked->effectiveFulfillmentStatus();
            $previousSnapshot = [
                'fulfillment_status' => $locked->fulfillment_status?->value,
                'checked_in_at' => $locked->checked_in_at?->toIso8601String(),
                'checked_out_at' => $locked->checked_out_at?->toIso8601String(),
                'early_departure' => (bool) $locked->early_departure,
                'departure_classification' => $locked->departure_classification,
                'no_show_reported_at' => $locked->no_show_reported_at?->toIso8601String(),
                'no_show_confirmed_at' => $locked->no_show_confirmed_at?->toIso8601String(),
            ];

            $newStatus = $prevStatus;
            $eventType = 'admin_'.$action;
            $summaryLabel = $cleanReason;

            switch ($action) {
                case 'reverse_check_in':
                    if ($locked->isCheckedOut()) {
                        throw ValidationException::withMessages(['reservation' => 'Reverse check-out before reversing check-in.']);
                    }
                    if (! $locked->isCheckedIn()) {
                        throw ValidationException::withMessages(['reservation' => 'Check-in has not been recorded for this reservation.']);
                    }
                    $locked->forceFill([
                        'checked_in_at' => null,
                        'checked_in_by_type' => null,
                        'checked_in_by_id' => null,
                        'check_in_notes' => null,
                        'fulfillment_status' => ReservationFulfillmentStatus::AwaitingArrival->value,
                    ]);
                    $newStatus = ReservationFulfillmentStatus::AwaitingArrival;
                    $summaryLabel = 'Check-in record reversed by operations team';
                    break;

                case 'reverse_check_out':
                    if (! $locked->isCheckedOut()) {
                        throw ValidationException::withMessages(['reservation' => 'Check-out has not been recorded for this reservation.']);
                    }
                    $newStatus = $locked->isCheckedIn()
                        ? ReservationFulfillmentStatus::CheckedIn
                        : ReservationFulfillmentStatus::AwaitingArrival;
                    $locked->forceFill([
                        'checked_out_at' => null,
                        'checked_out_by_type' => null,
                        'checked_out_by_id' => null,
                        'checkout_notes' => null,
                        'early_departure' => false,
                        'departure_classification' => null,
                        'departure_reason' => null,
                        'fulfillment_status' => $newStatus->value,
                    ]);
                    $summaryLabel = 'Check-out record reversed by operations team';
                    break;

                case 'confirm_no_show':
                    if ($locked->isCheckedIn() || $locked->isCheckedOut()) {
                        throw ValidationException::withMessages(['reservation' => 'Cannot confirm no-show for an already checked-in reservation.']);
                    }
                    if ($locked->no_show_reported_at === null) {
                        throw ValidationException::withMessages(['reservation' => 'Report no-show before confirming it.']);
                    }
                    if ($locked->no_show_confirmed_at !== null) {
                        throw ValidationException::withMessages(['reservation' => 'No-show has already been confirmed for this reservation.']);
                    }

                    $locked->loadMissing('allocations.room');
                    $history = $locked->resolvedRoomStayHistory();
                    $releasedIso = $now->toISOString();
                    foreach ($history as $idx => $entry) {
                        if ($entry['released_at'] === null && $entry['status'] !== 'changed') {
                            $history[$idx]['status'] = 'released';
                            $history[$idx]['status_label'] = 'Released';
                            $history[$idx]['released_at'] = $releasedIso;
                        }
                    }

                    $locked->forceFill([
                        'fulfillment_status' => ReservationFulfillmentStatus::NoShow->value,
                        'no_show_confirmed_at' => $now,
                        'no_show_confirmed_by_admin_id' => $admin->id,
                        'fulfillment_review_reason' => null,
                        'room_allocation_history' => $history !== [] ? $history : $locked->room_allocation_history,
                    ])->save();
                    $locked->allocations()->delete();

                    $locked->extensions()
                        ->where('status', ReservationExtensionStatus::AwaitingPayment->value)
                        ->lockForUpdate()
                        ->get()
                        ->each(function (ReservationExtension $ext): void {
                            $ext->forceFill([
                                'status' => ReservationExtensionStatus::Cancelled->value,
                                'cancelled_at' => now(),
                                'failure_reason' => 'No-show confirmed for parent reservation.',
                            ])->save();

                            $ext->payments()
                                ->whereIn('status', [
                                    PaymentStatus::Created->value,
                                    PaymentStatus::Pending->value,
                                    PaymentStatus::Authorized->value,
                                ])
                                ->update(['status' => PaymentStatus::Cancelled->value]);
                        });

                    $newStatus = ReservationFulfillmentStatus::NoShow;
                    $summaryLabel = 'No-show report confirmed after operations review';
                    break;

                case 'overturn_no_show':
                    if (! $locked->isNoShow()) {
                        throw ValidationException::withMessages(['reservation' => 'No no-show report exists to overturn.']);
                    }
                    $locked->forceFill([
                        'fulfillment_status' => ReservationFulfillmentStatus::AwaitingArrival->value,
                        'no_show_reported_at' => null,
                        'no_show_reported_by_type' => null,
                        'no_show_reported_by_id' => null,
                        'no_show_reason' => null,
                        'no_show_confirmed_at' => null,
                        'no_show_confirmed_by_admin_id' => null,
                        'fulfillment_review_reason' => null,
                    ]);
                    $newStatus = ReservationFulfillmentStatus::AwaitingArrival;
                    $summaryLabel = 'No-show classification overturned by operations review';
                    break;

                case 'flag_review_required':
                    $locked->forceFill([
                        'fulfillment_status' => ReservationFulfillmentStatus::ReviewRequired->value,
                        'fulfillment_review_reason' => $cleanReason,
                    ]);
                    $newStatus = ReservationFulfillmentStatus::ReviewRequired;
                    $summaryLabel = 'Stay flagged for administrative fulfillment review';
                    break;

                case 'clear_review_required':
                    if (! $locked->isFulfillmentReviewRequired()) {
                        throw ValidationException::withMessages(['reservation' => 'Reservation is not flagged for fulfillment review.']);
                    }
                    $resolvedStatus = match (true) {
                        $locked->isCheckedOut() => ReservationFulfillmentStatus::CheckedOut,
                        $locked->isCheckedIn() => ReservationFulfillmentStatus::CheckedIn,
                        $locked->no_show_reported_at !== null => ReservationFulfillmentStatus::NoShow,
                        default => ReservationFulfillmentStatus::AwaitingArrival,
                    };
                    $locked->forceFill([
                        'fulfillment_status' => $resolvedStatus->value,
                        'fulfillment_review_reason' => null,
                    ]);
                    $newStatus = $resolvedStatus;
                    $summaryLabel = 'Fulfillment review hold cleared by operations team';
                    break;

                case 'override_check_in':
                    return $this->confirmCheckIn(
                        reservation: $locked,
                        actorType: 'admin',
                        actorId: $admin->id,
                        notes: $notes,
                        adminOverride: true,
                        overrideReason: $cleanReason,
                    )['reservation'];

                case 'override_check_out':
                    $locked->forceFill([
                        'fulfillment_corrected_at' => $now,
                        'fulfillment_corrected_by_admin_id' => $admin->id,
                    ])->save();

                    return $this->confirmCheckOut(
                        reservation: $locked,
                        actorType: 'admin',
                        actorId: $admin->id,
                        notes: $notes ?: $cleanReason,
                        departureReason: $cleanReason,
                    )['reservation'];

                default:
                    throw ValidationException::withMessages([
                        'action' => 'Unsupported fulfillment correction action.',
                    ]);
            }

            $locked->forceFill([
                'fulfillment_corrected_at' => $now,
                'fulfillment_corrected_by_admin_id' => $admin->id,
            ])->save();

            $resultingSnapshot = [
                'fulfillment_status' => $locked->fulfillment_status?->value,
                'checked_in_at' => $locked->checked_in_at?->toIso8601String(),
                'checked_out_at' => $locked->checked_out_at?->toIso8601String(),
                'early_departure' => (bool) $locked->early_departure,
                'departure_classification' => $locked->departure_classification,
                'no_show_reported_at' => $locked->no_show_reported_at?->toIso8601String(),
                'no_show_confirmed_at' => $locked->no_show_confirmed_at?->toIso8601String(),
            ];

            $event = ReservationFulfillmentEvent::record(
                reservation: $locked,
                eventType: $eventType,
                previousStatus: $prevStatus,
                newStatus: $newStatus,
                actorType: 'admin',
                actorId: $admin->id,
                reason: $cleanReason,
                metadata: [
                    'previous' => $previousSnapshot,
                    'resulting' => $resultingSnapshot,
                    'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                ],
            );

            $lockedId = $locked->id;
            $eventId = $event->id;
            $notificationSummary = $summaryLabel.': '.$cleanReason;

            $this->dispatchCorrectionNotification($lockedId, $eventId, $notificationSummary);

            return $locked->fresh() ?? $locked;
        }, 3);
    }

    private function checkInBlocker(
        Reservation $reservation,
        CarbonImmutable $now,
        CarbonImmutable $earliestIn,
        CarbonImmutable $scheduledOut,
        bool $allowTimingBypass = false,
    ): ?string {
        if ($reservation->status !== ReservationStatus::Confirmed) {
            return 'Only confirmed reservations can be checked in.';
        }

        if ($reservation->isCheckedOut()) {
            return 'Guest has already checked out of this reservation.';
        }

        if ($reservation->isNoShow()) {
            return 'Cannot check in a guest while a no-show report is active. Overturn the no-show first if the guest arrived.';
        }

        if ($reservation->isFulfillmentReviewRequired() && ! $allowTimingBypass) {
            return 'Fulfillment is paused pending administrative review.';
        }

        if ($reservation->requires_refund_review) {
            return 'Reservation is under refund review and cannot be checked in.';
        }

        if (! $this->hasEligiblePaymentForCheckIn($reservation)) {
            return 'A verified captured payment is required before confirming check-in.';
        }

        if ($reservation->allocatedQuantity() < (int) $reservation->quantity || ! $reservation->allocations()->exists()) {
            return 'Assign physical rooms covering the full booked quantity before confirming check-in.';
        }

        if (! $allowTimingBypass) {
            if ($now->lessThan($earliestIn)) {
                $timeStr = $earliestIn->format('d M Y, H:i').' IST';

                return "Check-in cannot be recorded before permitted arrival time ({$timeStr}).";
            }

            if ($now->greaterThanOrEqualTo($scheduledOut)) {
                $outStr = $scheduledOut->format('d M Y, H:i').' IST';

                return "Scheduled stay window ended at {$outStr}; use administrative review to resolve late arrival.";
            }
        }

        return null;
    }

    private function checkOutBlocker(Reservation $reservation): ?string
    {
        if ($reservation->status !== ReservationStatus::Confirmed) {
            return 'Only confirmed reservations can be checked out.';
        }

        if ($reservation->isNoShow()) {
            return 'Reservation is marked as no-show and cannot be checked out.';
        }

        if (! $reservation->isCheckedIn()) {
            return 'Guest must be checked in before marking check-out.';
        }

        return null;
    }

    private function noShowBlocker(
        Reservation $reservation,
        CarbonImmutable $now,
        CarbonImmutable $scheduledIn,
    ): ?string {
        if ($reservation->status !== ReservationStatus::Confirmed) {
            return 'Only confirmed reservations can be reported as no-show.';
        }

        if ($reservation->isCheckedIn() || $reservation->isCheckedOut()) {
            return 'Cannot report no-show after guest check-in or check-out has been recorded.';
        }

        if ($reservation->isNoShow()) {
            return 'No-show has already been reported for this reservation.';
        }

        $graceHours = max(0, (int) config('malon.fulfillment.no_show_grace_hours', 0));
        $threshold = $scheduledIn->addHours($graceHours);

        if ($now->lessThan($threshold)) {
            $timeStr = $threshold->format('d M Y, H:i').' IST';

            return "No-show cannot be reported before scheduled arrival time ({$timeStr}).";
        }

        return null;
    }

    private function hasEligiblePaymentForCheckIn(Reservation $reservation): bool
    {
        if ((int) $reservation->total_amount_minor === 0) {
            return true;
        }

        if ($reservation->is_relocated_replacement && $reservation->original_reservation_id !== null) {
            $original = $reservation->relationLoaded('originalReservation')
                ? $reservation->originalReservation
                : $reservation->originalReservation()->first();

            if (! $original instanceof Reservation) {
                return false;
            }

            if ((int) $original->total_amount_minor === 0) {
                return true;
            }

            return $this->hasUnrefundedCapturedPayment($original);
        }

        return $this->hasUnrefundedCapturedPayment($reservation);
    }

    private function hasUnrefundedCapturedPayment(Reservation $reservation): bool
    {
        $hasCaptured = $reservation->payments()
            ->whereIn('status', [
                PaymentStatus::Captured->value,
                PaymentStatus::PartiallyRefunded->value,
            ])
            ->exists();

        if (! $hasCaptured) {
            return false;
        }

        $processedRefunds = (int) $reservation->refunds()
            ->where('status', RefundStatus::Processed->value)
            ->sum('amount_minor');

        return $processedRefunds < max($reservation->totalCapturedAmountMinor(), $reservation->combinedTotalAmountMinor());
    }

    private function earlyRequestEligibleForApproval(Reservation $reservation): bool
    {
        $roomType = $reservation->relationLoaded('roomType')
            ? $reservation->roomType
            : $reservation->roomType()->first();

        if ($roomType === null || ! $this->timing->isRoomTypeEarlyCheckInEnabled($roomType)) {
            return false;
        }

        $shortTime = is_string($reservation->requested_arrival_time)
            ? $this->normalizeTime($reservation->requested_arrival_time)
            : null;

        return $shortTime !== null && $this->timing->isValidEarlyCheckInTime($shortTime);
    }

    private function assertNotActivelySettled(Reservation $reservation): void
    {
        $hasActiveSettlement = PartnerSettlementItem::query()
            ->where('reservation_id', $reservation->id)
            ->whereHas('settlement', function ($q): void {
                $q->whereNotIn('status', [
                    SettlementStatus::Cancelled->value,
                    SettlementStatus::Failed->value,
                ]);
            })
            ->lockForUpdate()
            ->exists();

        if ($hasActiveSettlement) {
            throw ValidationException::withMessages([
                'settlement' => 'Fulfillment cannot be reversed because this stay is already included in an active or settled partner payout.',
            ]);
        }
    }

    private function normalizeTime(string $time): ?string
    {
        $clean = trim($time);
        if (strlen($clean) >= 5 && preg_match('/^\d{2}:\d{2}/', $clean) === 1) {
            return substr($clean, 0, 5);
        }

        return null;
    }

    private function normalizeIdempotencyKey(?string $key): ?string
    {
        if ($key === null) {
            return null;
        }

        $clean = trim($key);

        return $clean !== '' ? mb_substr($clean, 0, 128) : null;
    }

    private function dispatchCheckInNotification(int $reservationId, int $eventId): void
    {
        $res = Reservation::query()->with(['user', 'property'])->find($reservationId);
        if ($res === null || $res->user === null || $res->property === null || $res->checked_in_at === null) {
            return;
        }

        $tz = $this->timing->timezone();

        $this->dispatcher->dispatch(
            eventType: 'reservation.checked_in',
            recipients: $res->user,
            variables: [
                'customer_name' => $res->user->name,
                'booking_reference' => $res->booking_reference,
                'property_name' => $res->property->name,
                'actual_check_in_at' => $res->checked_in_at->setTimezone($tz)->format('d M Y, H:i').' IST',
                'checkout_date' => $res->effectiveCheckoutDate()->format('d M Y'),
                'checkout_time' => $this->timing->getStandardCheckOutTime().' IST',
                'action_url' => route('reservations.show', $res),
            ],
            related: $res,
            relatedReference: $res->booking_reference,
            idempotencySeed: "{$res->booking_reference}:checked_in:{$eventId}",
        );
    }

    private function dispatchCheckOutNotification(int $reservationId, int $eventId, string $classification): void
    {
        $res = Reservation::query()->with(['user', 'property'])->find($reservationId);
        if ($res === null || $res->user === null || $res->property === null || $res->checked_out_at === null) {
            return;
        }

        $tz = $this->timing->timezone();
        $departureType = match ($classification) {
            'early_departure' => 'Early Departure',
            'delayed_checkout' => 'Delayed Check-Out',
            default => 'Standard Check-Out',
        };

        $this->dispatcher->dispatch(
            eventType: 'reservation.checked_out',
            recipients: $res->user,
            variables: [
                'customer_name' => $res->user->name,
                'booking_reference' => $res->booking_reference,
                'property_name' => $res->property->name,
                'actual_checkout_at' => $res->checked_out_at->setTimezone($tz)->format('d M Y, H:i').' IST',
                'departure_type' => $departureType,
                'action_url' => route('reservations.show', $res),
            ],
            related: $res,
            relatedReference: $res->booking_reference,
            idempotencySeed: "{$res->booking_reference}:checked_out:{$eventId}",
        );
    }

    private function dispatchNoShowNotifications(int $reservationId, int $eventId, string $reason): void
    {
        $res = Reservation::query()->with(['user', 'property'])->find($reservationId);
        if ($res === null || $res->user === null || $res->property === null) {
            return;
        }

        $this->dispatcher->dispatch(
            eventType: 'reservation.no_show_reported',
            recipients: $res->user,
            variables: [
                'customer_name' => $res->user->name,
                'booking_reference' => $res->booking_reference,
                'property_name' => $res->property->name,
                'check_in_date' => $res->check_in_date->format('d M Y'),
                'no_show_reason' => $reason,
                'action_url' => route('reservations.show', $res),
            ],
            related: $res,
            relatedReference: $res->booking_reference,
            idempotencySeed: "{$res->booking_reference}:no_show_reported:{$eventId}",
        );

        $this->dispatcher->dispatchToAdmins(
            eventType: 'admin.fulfillment_review_required',
            variables: [
                'booking_reference' => $res->booking_reference,
                'property_name' => $res->property->name,
                'customer_name' => $res->user->name,
                'reason' => $reason,
                'action_url' => route('admin.reservations.show', $res),
            ],
            related: $res,
            relatedReference: $res->booking_reference,
            idempotencySeed: "{$res->booking_reference}:admin_no_show_review:{$eventId}",
        );
    }

    private function dispatchCorrectionNotification(int $reservationId, int $eventId, string $summary): void
    {
        $res = Reservation::query()->with(['user', 'property'])->find($reservationId);
        if ($res === null || $res->user === null || $res->property === null) {
            return;
        }

        $this->dispatcher->dispatch(
            eventType: 'reservation.fulfillment_corrected',
            recipients: $res->user,
            variables: [
                'customer_name' => $res->user->name,
                'booking_reference' => $res->booking_reference,
                'property_name' => $res->property->name,
                'correction_summary' => $summary,
                'action_url' => route('reservations.show', $res),
            ],
            related: $res,
            relatedReference: $res->booking_reference,
            idempotencySeed: "{$res->booking_reference}:fulfillment_corrected:{$eventId}",
        );
    }
}
