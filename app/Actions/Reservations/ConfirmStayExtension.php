<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Enums\CaseCategory;
use App\Enums\CaseFaultAttribution;
use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\RelocationStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Models\CustomerProtectionCase;
use App\Models\CustomerProtectionCaseMessage;
use App\Models\Property;
use App\Models\PropertyRoom;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationFulfillmentEvent;
use App\Models\ReservationPayment;
use App\Models\ReservationRelocation;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\ReservationAvailabilityService;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ConfirmStayExtension
{
    public function __construct(
        private readonly StayTimingPolicy $timing,
        private readonly ReservationAvailabilityService $availability,
        private readonly FinancialLedgerService $ledger,
    ) {}

    /**
     * Confirm a captured payment against a locked extension within an outer Property -> Reservation transaction,
     * OR safely move the extension into RequiresReconciliation without ever corrupting the parent reservation.
     */
    public function confirmPaid(
        Reservation $lockedReservation,
        ReservationExtension $lockedExtension,
        ReservationPayment $lockedPayment,
    ): ReservationExtension {
        if ($lockedPayment->status !== PaymentStatus::Captured
            || $lockedPayment->gateway_payment_id === null
            || $lockedPayment->user_id !== $lockedReservation->user_id
            || $lockedPayment->reservation_id !== $lockedReservation->id
            || $lockedPayment->reservation_extension_id !== $lockedExtension->id
            || $lockedPayment->amount_minor !== $lockedExtension->total_amount_minor
            || strtoupper($lockedPayment->currency) !== strtoupper($lockedExtension->currency_code)) {
            throw ValidationException::withMessages([
                'payment' => 'A matching captured extension payment is required to confirm this stay extension.',
            ]);
        }

        $this->ledger->recordPaymentCaptured($lockedPayment);

        // Idempotent replay when extension was already confirmed for this exact payment
        if ($lockedExtension->status === ReservationExtensionStatus::Confirmed) {
            $otherCapture = $lockedExtension->payments()
                ->where('payment_purpose', PaymentPurpose::StayExtension->value)
                ->whereKeyNot($lockedPayment->id)
                ->whereIn('status', [
                    PaymentStatus::Captured->value,
                    PaymentStatus::RefundPending->value,
                    PaymentStatus::PartiallyRefunded->value,
                    PaymentStatus::Refunded->value,
                ])
                ->exists();

            if ($otherCapture) {
                return $this->flagForReconciliation(
                    $lockedReservation,
                    $lockedExtension,
                    $lockedPayment,
                    'A duplicate captured payment was received for an already-confirmed stay extension.',
                    preserveExtensionConfirmed: true,
                );
            }

            return $lockedExtension;
        }

        if ($lockedExtension->status !== ReservationExtensionStatus::AwaitingPayment) {
            return $this->flagForReconciliation(
                $lockedReservation,
                $lockedExtension,
                $lockedPayment,
                'Extension payment captured after extension entered state: '.$lockedExtension->status->value.'.',
            );
        }

        // Reject silently confirming if parent stay became terminal/checked-out/relocated/no-show
        $relocated = ReservationRelocation::query()
            ->where('source_reservation_id', $lockedReservation->id)
            ->where('status', RelocationStatus::Accepted->value)
            ->exists();

        if ($lockedReservation->status !== ReservationStatus::Confirmed
            || $lockedReservation->checked_out_at !== null
            || $lockedReservation->fulfillment_status === ReservationFulfillmentStatus::CheckedOut
            || $lockedReservation->isNoShow()
            || $lockedReservation->isFulfillmentReviewRequired()
            || $relocated) {
            return $this->flagForReconciliation(
                $lockedReservation,
                $lockedExtension,
                $lockedPayment,
                'Extension payment was captured after the parent stay checked out or became ineligible for extension.',
            );
        }

        // Check continuation continuity from current effective checkout boundary
        if (! $lockedExtension->previous_checkout_date->isSameDay($lockedReservation->effectiveCheckoutDate())) {
            return $this->flagForReconciliation(
                $lockedReservation,
                $lockedExtension,
                $lockedPayment,
                'Extension checkout boundary is out of sync with the reservation current effective checkout date.',
            );
        }

        // Lock room type + allocated rooms (id ASC) to re-verify physical continuity atomically
        $roomType = PropertyRoomType::query()
            ->whereKey($lockedReservation->property_room_type_id)
            ->where('property_id', $lockedReservation->property_id)
            ->lockForUpdate()
            ->first();

        $allocatedRoomIds = $lockedReservation->allocations()
            ->orderBy('property_room_id')
            ->pluck('property_room_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        if ($allocatedRoomIds !== []) {
            PropertyRoom::query()
                ->where('property_id', $lockedReservation->property_id)
                ->whereIn('id', $allocatedRoomIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $avail = $roomType !== null && $roomType->is_active
            ? $this->availability->extensionSameRoomAvailability(
                $lockedReservation,
                $lockedExtension->previous_checkout_date->toDateString(),
                $lockedExtension->new_checkout_date->toDateString(),
                excludingExtensionId: $lockedExtension->id,
            )
            : ['available' => false, 'reason' => 'Room category is no longer active.'];

        // If hold expired AND a late capture occurred AFTER hold deadline, route strictly to reconciliation
        $capturedAt = $lockedPayment->captured_at ?? now();
        $expiredBeyondCapture = $lockedExtension->isPaymentDeadlineExpired()
            && $lockedExtension->payment_deadline_at !== null
            && $capturedAt->greaterThan($lockedExtension->payment_deadline_at);

        if (! $avail['available'] || $expiredBeyondCapture) {
            return $this->flagForReconciliation(
                $lockedReservation,
                $lockedExtension,
                $lockedPayment,
                'Extension payment was captured, but continuous accommodation in the allocated room is no longer available.',
            );
        }

        $now = CarbonImmutable::now($this->timing->timezone());

        $lockedExtension->forceFill([
            'status' => ReservationExtensionStatus::Confirmed->value,
            'confirmed_at' => $now,
        ])->save();

        $lockedReservation->forceFill([
            'effective_checkout_date' => $lockedExtension->new_checkout_date->toDateString(),
            'confirmed_extension_days' => (int) $lockedReservation->confirmed_extension_days + (int) $lockedExtension->additional_days,
            'confirmed_extensions_count' => (int) $lockedReservation->confirmed_extensions_count + 1,
            'extended_total_amount_minor' => (int) $lockedReservation->extended_total_amount_minor + (int) $lockedExtension->total_amount_minor,
        ])->save();

        ReservationFulfillmentEvent::record(
            reservation: $lockedReservation,
            eventType: 'stay_extended',
            previousStatus: $lockedReservation->fulfillment_status,
            newStatus: $lockedReservation->fulfillment_status,
            actorType: 'customer',
            actorId: $lockedReservation->user_id,
            reason: sprintf(
                'Customer extended stay (%s, +%d day%s) until %s.',
                $lockedExtension->extension_reference,
                $lockedExtension->additional_days,
                $lockedExtension->additional_days === 1 ? '' : 's',
                $lockedExtension->new_checkout_date->format('d M Y'),
            ),
            metadata: [
                'extension_id' => $lockedExtension->id,
                'extension_reference' => $lockedExtension->extension_reference,
                'duration_type' => $lockedExtension->duration_type,
                'additional_days' => $lockedExtension->additional_days,
                'previous_checkout_date' => $lockedExtension->previous_checkout_date->toDateString(),
                'new_checkout_date' => $lockedExtension->new_checkout_date->toDateString(),
                'amount_minor' => $lockedExtension->total_amount_minor,
                'payment_id' => $lockedPayment->id,
            ],
            idempotencyKey: 'stay_extended_'.$lockedExtension->id,
        );

        $extensionId = $lockedExtension->id;
        $paymentId = $lockedPayment->id;

        $this->dispatchConfirmedNotifications($extensionId, $paymentId);

        return $lockedExtension->fresh() ?? $lockedExtension;
    }

    private function flagForReconciliation(
        Reservation $lockedReservation,
        ReservationExtension $lockedExtension,
        ReservationPayment $lockedPayment,
        string $reason,
        bool $preserveExtensionConfirmed = false,
    ): ReservationExtension {
        if (! $preserveExtensionConfirmed) {
            $lockedExtension->forceFill([
                'status' => ReservationExtensionStatus::RequiresReconciliation->value,
                'failed_at' => now(),
                'failure_reason' => $reason,
                'requires_refund_review' => true,
            ])->save();
        } else {
            $lockedExtension->forceFill([
                'requires_refund_review' => true,
            ])->save();
        }

        $lockedReservation->forceFill(['requires_refund_review' => true])->save();

        $lockedReservation->loadMissing('property');
        $ownerId = $lockedReservation->property?->owner_id;
        if ($ownerId !== null) {
            $nowUtc = CarbonImmutable::now();
            $caseRef = 'TPC-'.$nowUtc->format('Y').'-'.strtoupper(Str::ulid()->toBase32());
            $desc = sprintf(
                'Extension %s payment %s requires refund reconciliation: %s',
                $lockedExtension->extension_reference,
                $lockedPayment->gateway_payment_id ?? $lockedPayment->gateway_order_id,
                $reason,
            );

            $case = CustomerProtectionCase::create([
                'case_reference' => $caseRef,
                'reservation_id' => $lockedReservation->id,
                'user_id' => $lockedReservation->user_id,
                'property_id' => $lockedReservation->property_id,
                'owner_id' => $ownerId,
                'category' => CaseCategory::PaymentProblem,
                'status' => CaseStatus::RefundReview,
                'fault_attribution' => CaseFaultAttribution::PlatformOrPayment,
                'priority' => CasePriority::High,
                'description' => $desc,
                'sla_due_at' => $nowUtc->addDays((int) config('malon.customer_protection.sla.resolution_days', 30)),
            ]);

            CustomerProtectionCaseMessage::create([
                'customer_protection_case_id' => $case->id,
                'sender_type' => 'system',
                'sender_id' => 0,
                'sender_name' => 'MalonStays Payment Reconciliation',
                'message' => $desc,
                'is_internal_note' => false,
            ]);
        }

        $res = $lockedReservation->loadMissing(['user', 'property']);
        $ext = $lockedExtension;
        $pay = $lockedPayment;

        $dispatcher = app(NotificationDispatcher::class);
        $tz = $this->timing->timezone();

        $dispatcher->dispatchToAdmins(
            eventType: 'admin.payment_exception',
            variables: [
                'booking_reference' => $res->booking_reference,
                'payment_reference' => $pay->gateway_payment_id ?? $pay->gateway_order_id,
                'exception_type' => 'Extension Captured Payment Requires Review',
                'error_description' => sprintf('[%s] %s Manual refund review required.', $ext->extension_reference, $reason),
                'created_at' => now()->setTimezone($tz)->format('d M Y, H:i T'),
                'action_url' => route('admin.reservations.show', $res),
            ],
            related: $res,
            relatedReference: $ext->extension_reference,
            idempotencySeed: 'extension_reconciliation_admin_'.$ext->id.'_'.$pay->id,
        );

        if ($res->user !== null && $res->property !== null) {
            $dispatcher->dispatch(
                eventType: 'reservation.extension_reconciliation_required',
                recipients: $res->user,
                variables: [
                    'customer_name' => $res->user->name,
                    'booking_reference' => $res->booking_reference,
                    'extension_reference' => $ext->extension_reference,
                    'property_name' => $res->property->name,
                    'amount' => '₹'.number_format($pay->amount_minor / 100, 2),
                    'previous_checkout_date' => $ext->previous_checkout_date->format('d M Y'),
                    'new_checkout_date' => $ext->new_checkout_date->format('d M Y'),
                    'additional_days' => (string) $ext->additional_days,
                    'reason' => $reason,
                    'action_url' => route('reservations.show', $res),
                ],
                related: $res,
                relatedReference: $ext->extension_reference,
                idempotencySeed: 'extension_reconciliation_customer_'.$ext->id.'_'.$pay->id,
            );
        }

        return $lockedExtension->fresh() ?? $lockedExtension;
    }

    private function dispatchConfirmedNotifications(int $extensionId, int $paymentId): void
    {
        $ext = ReservationExtension::query()->with(['reservation.user', 'reservation.property.owner', 'roomType'])->find($extensionId);
        if ($ext === null || $ext->reservation->user === null || $ext->reservation->property === null) {
            return;
        }

        $res = $ext->reservation;
        $tz = $this->timing->timezone();
        $dispatcher = app(NotificationDispatcher::class);
        $checkoutTime = $this->timing->getStandardCheckOutTime().' IST';
        $amountFormatted = '₹'.number_format($ext->total_amount_minor / 100, 2);
        $payment = ReservationPayment::query()->find($paymentId);
        $paymentRef = $payment !== null
            ? ($payment->gateway_payment_id ?: $payment->gateway_order_id)
            : $ext->extension_reference;

        $dispatcher->dispatch(
            eventType: 'reservation.extension_confirmed',
            recipients: $res->user,
            variables: [
                'customer_name' => $res->user->name,
                'booking_reference' => $res->booking_reference,
                'extension_reference' => $ext->extension_reference,
                'property_name' => $res->property->name,
                'room_type' => $ext->roomType->name ?: $res->snapshot_room_type_name,
                'previous_checkout_date' => $ext->previous_checkout_date->format('d M Y'),
                'new_checkout_date' => $ext->new_checkout_date->format('d M Y'),
                'checkout_time' => $checkoutTime,
                'additional_days' => (string) $ext->additional_days,
                'extension_duration_label' => $ext->durationLabel(),
                'amount' => $amountFormatted,
                'payment_reference' => $paymentRef,
                'confirmed_at' => ($ext->confirmed_at ?? now())->setTimezone($tz)->format('d M Y, H:i T'),
                'action_url' => route('reservations.show', $res),
            ],
            related: $res,
            relatedReference: $ext->extension_reference,
            idempotencySeed: 'extension_confirmed_customer_'.$ext->id,
        );

        if ($res->property->owner !== null) {
            $dispatcher->dispatch(
                eventType: 'partner.reservation_extension_confirmed',
                recipients: $res->property->owner,
                variables: [
                    'owner_name' => $res->property->owner->name,
                    'booking_reference' => $res->booking_reference,
                    'extension_reference' => $ext->extension_reference,
                    'property_name' => $res->property->name,
                    'guest_name' => $res->contact_name,
                    'previous_checkout_date' => $ext->previous_checkout_date->format('d M Y'),
                    'new_checkout_date' => $ext->new_checkout_date->format('d M Y'),
                    'checkout_time' => $checkoutTime,
                    'additional_days' => (string) $ext->additional_days,
                    'extension_duration_label' => $ext->durationLabel(),
                    'amount' => $amountFormatted,
                    'action_url' => route('owner.reservations.show', $res),
                ],
                related: $res,
                relatedReference: $ext->extension_reference,
                idempotencySeed: 'extension_confirmed_partner_'.$ext->id,
            );
        }
    }
}
