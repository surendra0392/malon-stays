<?php

declare(strict_types=1);

namespace App\Actions\Protection;

use App\Actions\Financial\RecordRelocationSubsidy;
use App\Actions\Payments\InitiateAdminRefund;
use App\Enums\CaseStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\RelocationStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationStatus;
use App\Models\Admin;
use App\Models\CustomerProtectionCase;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\ReservationRelocation;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Protection\RelocationMatchingService;
use App\Services\ReservationAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProcessRelocationDecision
{
    public function __construct(
        private readonly ReservationAvailabilityService $availability,
        private readonly ?InitiateAdminRefund $refundAction = null,
    ) {}

    public function execute(
        ReservationRelocation $relocation,
        User $user,
        string $decision, // 'accepted' or 'declined'
    ): ReservationRelocation {
        if (! in_array($decision, ['accepted', 'declined'], true)) {
            throw ValidationException::withMessages([
                'decision' => 'Decision must be either accepted or declined.',
            ]);
        }

        if ($relocation->status !== RelocationStatus::Offered) {
            throw ValidationException::withMessages([
                'relocation' => 'This relocation offer is no longer actionable.',
            ]);
        }

        $now = CarbonImmutable::now();
        $capacityUnavailable = false;

        $result = DB::transaction(function () use ($relocation, $user, $decision, $now, &$capacityUnavailable): ReservationRelocation {
            $lockedRelocation = ReservationRelocation::query()->whereKey($relocation->id)->lockForUpdate()->firstOrFail();

            if ($lockedRelocation->status !== RelocationStatus::Offered) {
                throw ValidationException::withMessages([
                    'relocation' => 'This relocation offer is no longer actionable.',
                ]);
            }

            $source = Reservation::query()->whereKey($lockedRelocation->source_reservation_id)->lockForUpdate()->firstOrFail();
            if ($source->user_id !== $user->id) {
                throw ValidationException::withMessages(['relocation' => 'You are not authorised to respond to this relocation offer.']);
            }

            $case = $lockedRelocation->customer_protection_case_id !== null
                ? CustomerProtectionCase::query()->whereKey($lockedRelocation->customer_protection_case_id)->lockForUpdate()->firstOrFail()
                : null;
            $lockedRelocation->setRelation('case', $case);
            $matching = app(RelocationMatchingService::class);
            $matching->assertSource($source, $case, $lockedRelocation->created_at->toImmutable());

            if ($lockedRelocation->isExpired()) {
                $lockedRelocation->forceFill(['status' => RelocationStatus::Expired])->save();
                $source->forceFill(['requires_refund_review' => true])->save();
                $case?->forceFill(['status' => CaseStatus::RefundReview])->save();

                return $lockedRelocation;
            }

            $destinationProperty = $lockedRelocation->destinationProperty()->lockForUpdate()->firstOrFail();
            $destinationRoomType = $lockedRelocation->destinationRoomType()->lockForUpdate()->firstOrFail();

            if ($decision === 'declined') {
                $lockedRelocation->forceFill([
                    'status' => RelocationStatus::Declined,
                    'customer_decision' => 'declined',
                    'customer_decision_at' => $now,
                ])->save();

                $source->forceFill([
                    'requires_refund_review' => true,
                ])->save();

                if ($lockedRelocation->case !== null) {
                    $lockedRelocation->case->forceFill(['status' => CaseStatus::RefundReview])->save();
                }

                return $lockedRelocation;
            }

            // Customer ACCEPTED:
            // 1. Re-validate capacity on destination room type
            $checkIn = $source->check_in_date->toDateString();
            $checkout = $source->effectiveCheckoutDate()->toDateString();
            $capacity = $this->availability->stayCapacity(
                $destinationRoomType,
                $checkIn,
                $checkout,
                $source->quantity,
            );

            if ($source->quantity !== $lockedRelocation->offered_quantity
                || ! $source->check_in_date->isSameDay($lockedRelocation->offered_check_in_date)
                || ! $source->effectiveCheckoutDate()->isSameDay($lockedRelocation->offered_checkout_date)
                || $source->extensions()->where('status', ReservationExtensionStatus::AwaitingPayment->value)->exists()
                || ! $matching->destinationEligible($source, $destinationProperty, $destinationRoomType)
                || $destinationProperty->owner_id !== $lockedRelocation->destination_owner_id
                || ! $capacity['available']) {
                $source->forceFill(['requires_refund_review' => true])->save();
                $case?->forceFill(['status' => CaseStatus::RefundReview])->save();
                $lockedRelocation->forceFill([
                    'status' => RelocationStatus::Cancelled,
                    'admin_notes' => 'Alternative capacity became unavailable or stay dates changed prior to customer acceptance.',
                ])->save();
                $capacityUnavailable = true;

                return $lockedRelocation;
            }

            // 2. Commit linked replacement reservation using established booking architecture
            $newReference = 'MLR-'.CarbonImmutable::parse($checkIn)->format('Y').'-'.strtoupper(Str::ulid()->toBase32());

            /** @var Reservation $replacement */
            $replacement = Reservation::create([
                'user_id' => $source->user_id,
                'property_id' => $destinationProperty->id,
                'property_room_type_id' => $destinationRoomType->id,
                'booking_reference' => $newReference,
                'submission_token' => (string) Str::uuid(),
                'check_in_date' => $source->check_in_date,
                'checkout_date' => $source->effectiveCheckoutDate(),
                'duration_type' => $source->duration_type,
                'duration_quantity' => $source->duration_quantity,
                'total_stay_days' => $source->effectiveTotalStayDays(),
                'quantity' => $source->quantity,
                'guest_count' => $source->guest_count,
                'quantity_basis' => $source->quantity_basis,
                'guest_gender' => $source->guest_gender,
                'guest_composition' => $source->guest_composition,
                'contact_name' => $source->contact_name,
                'contact_email' => $source->contact_email,
                'contact_phone' => $source->contact_phone,
                'early_check_in_requested' => $source->early_check_in_requested,
                'requested_arrival_time' => $source->requested_arrival_time,
                // Destination snapshots
                'snapshot_property_name' => $destinationProperty->name,
                'snapshot_property_locality' => $destinationProperty->locality,
                'snapshot_property_city' => $destinationProperty->city?->name,
                'snapshot_property_state' => $destinationProperty->state,
                'snapshot_property_country_code' => $destinationProperty->country_code,
                'snapshot_category_name' => $destinationProperty->category?->name,
                'snapshot_room_type_name' => $destinationRoomType->name,
                'snapshot_is_air_conditioned' => (bool) $destinationRoomType->is_air_conditioned,
                'snapshot_sharing_mode' => $destinationRoomType->accommodation_mode->value,
                'snapshot_max_capacity' => (int) $destinationRoomType->max_guests_per_room,
                'snapshot_food_provided' => (bool) $destinationProperty->food_provided,
                'snapshot_breakfast_included' => (bool) $destinationProperty->breakfast_included,
                'snapshot_lunch_included' => (bool) $destinationProperty->lunch_included,
                'snapshot_dinner_included' => (bool) $destinationProperty->dinner_included,
                'currency_code' => $source->currency_code,
                'unit_rate_minor' => intdiv((int) $lockedRelocation->alternative_amount_minor, max(1, $source->duration_quantity * $source->quantity)),
                'rate_unit' => $source->rate_unit,
                'total_amount_minor' => $lockedRelocation->alternative_amount_minor,
                'cancellation_policy_version' => $source->cancellation_policy_version,
                'cancellation_policy_snapshot' => $source->cancellation_policy_snapshot,
                'status' => ReservationStatus::Confirmed,
                'submitted_at' => $now,
                'confirmed_at' => $now,
                'is_relocated_replacement' => true,
                'original_reservation_id' => $source->id,
            ]);

            // 3. Mark original reservation and any extensions as cancelled with relocation audit, releasing original inventory
            $source->forceFill([
                'status' => ReservationStatus::Cancelled,
                'cancelled_at' => $now,
                'cancellation_reason' => "Relocated to {$destinationProperty->name} ({$replacement->booking_reference})",
            ])->save();

            $source->extensions()->lockForUpdate()->get()->each(function (ReservationExtension $ext) use ($destinationProperty, $replacement, $now): void {
                if (in_array($ext->status, [ReservationExtensionStatus::AwaitingPayment, ReservationExtensionStatus::Confirmed], true)) {
                    $ext->forceFill([
                        'status' => ReservationExtensionStatus::Cancelled->value,
                        'cancelled_at' => $now,
                        'failure_reason' => "Source reservation relocated to {$destinationProperty->name} ({$replacement->booking_reference}).",
                    ])->save();
                }
            });

            // 4. Update relocation record
            $lockedRelocation->forceFill([
                'replacement_reservation_id' => $replacement->id,
                'status' => RelocationStatus::Accepted,
                'customer_decision' => 'accepted',
                'customer_decision_at' => $now,
            ])->save();

            // 5. If alternative is cheaper, distribute difference refunds across eligible captured payments
            $refundNeedsReview = false;
            $sourceCombinedTotal = $source->combinedTotalAmountMinor();
            if ($lockedRelocation->price_difference_minor > 0) {
                $refundNeedsReview = true;
                $remainingDiff = (int) $lockedRelocation->price_difference_minor;
                $capturedPayments = $source->payments()
                    ->whereIn('status', [PaymentStatus::Captured, PaymentStatus::PartiallyRefunded])
                    ->orderBy('id')
                    ->get()
                    ->sortByDesc(static fn (ReservationPayment $p): int => $p->remainingRefundableAmount() >= $remainingDiff ? 1 : 0)
                    ->values();

                if ($capturedPayments->isNotEmpty() && $this->refundAction !== null) {
                    $systemAdmin = Admin::query()->where('is_active', true)->where('role', 'super_admin')->first();
                    if ($systemAdmin !== null) {
                        $refundIndex = 0;
                        $allProcessed = true;

                        foreach ($capturedPayments as $candidatePayment) {
                            if ($remainingDiff <= 0) {
                                break;
                            }

                            $portion = min($remainingDiff, $candidatePayment->remainingRefundableAmount());
                            if ($portion <= 0) {
                                continue;
                            }

                            $refundIndex++;
                            $idemKey = $refundIndex === 1
                                ? 'relocation-'.$lockedRelocation->id
                                : 'relocation-'.$lockedRelocation->id.'-'.$candidatePayment->id;

                            try {
                                $refund = $this->refundAction->execute(
                                    $candidatePayment,
                                    $systemAdmin,
                                    $portion,
                                    "Relocation price difference refund for {$source->booking_reference}",
                                    $idemKey,
                                    $lockedRelocation->customer_protection_case_id,
                                );

                                if ($lockedRelocation->difference_refund_id === null) {
                                    $lockedRelocation->forceFill(['difference_refund_id' => $refund->id])->save();
                                }

                                if ($refund->status !== RefundStatus::Processed) {
                                    $allProcessed = false;
                                }

                                $remainingDiff -= $portion;
                            } catch (\Throwable $e) {
                                $allProcessed = false;
                                Log::error('Relocation price difference refund failed and requires admin follow-up: '.$e->getMessage(), [
                                    'exception' => $e,
                                    'relocation_id' => $lockedRelocation->id,
                                    'source_reservation_id' => $source->id,
                                    'payment_id' => $candidatePayment->id,
                                ]);
                            }
                        }

                        $refundNeedsReview = $remainingDiff > 0 || ! $allProcessed || $refundIndex === 0;
                    }
                }
            } elseif ($replacement->total_amount_minor > $sourceCombinedTotal) {
                // If alternative is more expensive, customer is never charged extra; platform absorbs difference
                try {
                    app(RecordRelocationSubsidy::class)->execute(
                        sourceReservation: $source,
                        replacementReservation: $replacement,
                        sourceAmountMinor: $sourceCombinedTotal,
                        destinationAmountMinor: (int) $replacement->total_amount_minor,
                        case: $lockedRelocation->case,
                    );
                } catch (\Throwable $e) {
                    Log::error('Relocation subsidy recording failed: '.$e->getMessage(), [
                        'exception' => $e,
                        'relocation_id' => $lockedRelocation->id,
                        'replacement_reservation_id' => $replacement->id,
                    ]);
                    throw $e;
                }
            }

            if ($refundNeedsReview) {
                $source->forceFill(['requires_refund_review' => true])->save();
            }

            // 6. Update linked protection case
            if ($lockedRelocation->case !== null) {
                $lockedRelocation->case->forceFill([
                    'status' => $refundNeedsReview ? CaseStatus::RefundReview : CaseStatus::Resolved,
                    'resolved_at' => $refundNeedsReview ? null : $now,
                    'resolution_type' => $refundNeedsReview ? 'relocation_refund_pending' : 'relocation_completed',
                    'resolution_summary' => "Customer accepted relocation to {$destinationProperty->name} ({$replacement->booking_reference}).",
                ])->save();
            }

            $relocId = $lockedRelocation->id;
            $sourceId = $source->id;
            $replacementId = $replacement->id;
            $caseId = $lockedRelocation->case?->id;
            $dispatcher = app(NotificationDispatcher::class);
            $freshReplacement = Reservation::query()->with(['property.owner', 'roomType'])->find($replacementId);
            $freshSource = Reservation::query()->with(['property.owner'])->find($sourceId);

            if ($freshReplacement !== null && $freshReplacement->property !== null && $freshReplacement->property->owner !== null) {
                $dispatcher->dispatch(
                    eventType: 'partner.reservation_confirmed',
                    recipients: $freshReplacement->property->owner,
                    variables: [
                        'owner_name' => $freshReplacement->property->owner->name,
                        'booking_reference' => $freshReplacement->booking_reference,
                        'property_name' => $freshReplacement->property->name,
                        'room_type' => $freshReplacement->snapshot_room_type_name ?: $freshReplacement->roomType->name,
                        'check_in_date' => $freshReplacement->check_in_date->format('d M Y'),
                        'checkout_date' => $freshReplacement->checkout_date->format('d M Y'),
                        'guest_count' => (string) $freshReplacement->guest_count,
                        'amount' => '₹'.number_format($freshReplacement->total_amount_minor / 100, 2),
                        'action_url' => route('owner.reservations.show', $freshReplacement),
                    ],
                    related: $freshReplacement,
                    relatedReference: $freshReplacement->booking_reference,
                    idempotencySeed: 'relocation_dest_confirmed_'.$relocId,
                );
            }

            if ($freshSource !== null && $freshSource->property !== null && $freshSource->property->owner !== null) {
                $dispatcher->dispatch(
                    eventType: 'partner.reservation_cancelled',
                    recipients: $freshSource->property->owner,
                    variables: [
                        'owner_name' => $freshSource->property->owner->name,
                        'booking_reference' => $freshSource->booking_reference,
                        'property_name' => $freshSource->property->name,
                        'cancelled_at' => CarbonImmutable::now('Asia/Kolkata')->format('d M Y, H:i').' IST',
                        'cancellation_reason' => (string) ($freshSource->cancellation_reason ?? 'Customer relocated to alternative accommodation'),
                        'inventory_release_status' => 'Room inventory released',
                        'action_url' => route('owner.reservations.show', $freshSource),
                    ],
                    related: $freshSource,
                    relatedReference: $freshSource->booking_reference,
                    idempotencySeed: 'relocation_src_cancelled_'.$relocId,
                );
            }

            if ($caseId !== null) {
                $freshCase = CustomerProtectionCase::query()->with(['user', 'property'])->find($caseId);
                if ($freshCase !== null) {
                    $eventType = $refundNeedsReview ? 'grievance.status_updated' : 'grievance.resolved';
                    $nowIst = CarbonImmutable::now('Asia/Kolkata')->format('d M Y, H:i').' IST';
                    $dispatcher->dispatch(
                        eventType: $eventType,
                        recipients: $freshCase->user,
                        variables: $refundNeedsReview
                            ? [
                                'customer_name' => $freshCase->user->name,
                                'case_reference' => $freshCase->case_reference,
                                'property_name' => $freshCase->property->name,
                                'case_status' => 'Refund Under Review',
                                'reason' => "Relocation confirmed ({$freshReplacement?->booking_reference}). Price-difference refund review is in progress.",
                                'updated_at' => $nowIst,
                                'action_url' => route('support.cases.show', $freshCase->case_reference),
                            ]
                            : [
                                'customer_name' => $freshCase->user->name,
                                'case_reference' => $freshCase->case_reference,
                                'property_name' => $freshCase->property->name,
                                'resolution_summary' => (string) $freshCase->resolution_summary,
                                'resolved_at' => $nowIst,
                                'action_url' => route('support.cases.show', $freshCase->case_reference),
                            ],
                        related: $freshCase,
                        relatedReference: $freshCase->case_reference,
                        idempotencySeed: 'relocation_accepted_case_'.$relocId,
                    );
                }
            }

            return $lockedRelocation;
        }, 3);

        if ($result->status === RelocationStatus::Expired) {
            throw ValidationException::withMessages([
                'relocation' => 'This relocation offer has expired. Our team will coordinate your refund review.',
            ]);
        }

        if ($capacityUnavailable) {
            throw ValidationException::withMessages([
                'relocation' => 'The alternative room became unavailable. We have alerted our operations team to find another option or process a full refund.',
            ]);
        }

        return $result;
    }
}
