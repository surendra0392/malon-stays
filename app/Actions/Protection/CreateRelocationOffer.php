<?php

declare(strict_types=1);

namespace App\Actions\Protection;

use App\Enums\AdminRole;
use App\Enums\CaseStatus;
use App\Enums\RelocationStatus;
use App\Models\Admin;
use App\Models\CustomerProtectionCase;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRelocation;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Protection\RelocationMatchingService;
use App\Services\ReservationAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateRelocationOffer
{
    public function __construct(
        private readonly ReservationAvailabilityService $availability,
        private readonly RelocationMatchingService $matching,
    ) {}

    /**
     * @param  array{
     *     destination_property_id: int,
     *     destination_room_type_id: int,
     *     destination_owner_accepted?: bool,
     *     admin_notes?: string|null,
     *     validity_hours?: int|null,
     * }  $data
     */
    public function execute(
        Reservation $sourceReservation,
        Admin $admin,
        array $data,
        ?CustomerProtectionCase $case = null,
    ): ReservationRelocation {
        if (! $admin->isActive() || (! $admin->hasPermission('relocations.manage') && ! $admin->hasPermission('bookings.manage') && ! $admin->isSuperAdmin() && $admin->role !== AdminRole::SuperAdmin)) {
            throw ValidationException::withMessages([
                'admin' => 'You are not authorised to create relocation offers.',
            ]);
        }

        $validityHours = (int) ($data['validity_hours'] ?? config('malon.customer_protection.relocation.default_offer_validity_hours', 24));
        $destinationOwnerAccepted = (bool) ($data['destination_owner_accepted'] ?? false);

        return DB::transaction(function () use ($sourceReservation, $admin, $case, $data, $validityHours, $destinationOwnerAccepted): ReservationRelocation {
            $property = Property::query()->whereKey($data['destination_property_id'])->lockForUpdate()->firstOrFail();
            $roomType = $property->roomTypes()->whereKey($data['destination_room_type_id'])->lockForUpdate()->firstOrFail();
            $lockedSource = Reservation::query()->whereKey($sourceReservation->id)->lockForUpdate()->firstOrFail();
            $case = $case?->newQuery()->whereKey($case->id)->lockForUpdate()->firstOrFail();
            $this->matching->assertSource($lockedSource, $case);

            if (! $this->matching->destinationEligible($lockedSource, $property, $roomType)) {
                throw ValidationException::withMessages(['destination_room_type_id' => 'Select an eligible alternative that accommodates this guest group.']);
            }

            $lockedSource->loadMissing('confirmedExtensions');
            $effectiveCheckout = $lockedSource->effectiveCheckoutDate();
            $combinedSourceTotalMinor = $lockedSource->combinedTotalAmountMinor();

            $capacity = $this->availability->stayCapacity(
                $roomType,
                $lockedSource->check_in_date->toDateString(),
                $effectiveCheckout->toDateString(),
                $lockedSource->quantity,
            );
            if (! $capacity['available']) {
                throw ValidationException::withMessages(['destination_room_type_id' => 'Selected room type does not have sufficient capacity for the stay dates.']);
            }

            $alternativePriceMinor = $this->matching->calculateCombinedStayPrice($roomType, $lockedSource);
            if ($alternativePriceMinor === null) {
                throw ValidationException::withMessages(['destination_room_type_id' => 'Selected room type has no active rate for this stay.']);
            }

            $now = CarbonImmutable::now();

            // Cancel any previous open relocation offers for this reservation
            ReservationRelocation::query()
                ->where('source_reservation_id', $lockedSource->id)
                ->whereIn('status', [RelocationStatus::Draft->value, RelocationStatus::Offered->value])
                ->update(['status' => RelocationStatus::Cancelled->value]);

            /** @var ReservationRelocation $relocation */
            $relocation = ReservationRelocation::create([
                'customer_protection_case_id' => $case?->id,
                'source_reservation_id' => $lockedSource->id,
                'destination_property_id' => $property->id,
                'destination_room_type_id' => $roomType->id,
                'destination_owner_id' => $property->owner_id,
                'status' => $destinationOwnerAccepted ? RelocationStatus::Offered : RelocationStatus::Draft,
                'offered_quantity' => $lockedSource->quantity,
                'offered_check_in_date' => $lockedSource->check_in_date,
                'offered_checkout_date' => $effectiveCheckout,
                'original_amount_minor' => $combinedSourceTotalMinor,
                'alternative_amount_minor' => $alternativePriceMinor,
                'price_difference_minor' => $combinedSourceTotalMinor - $alternativePriceMinor,
                'destination_owner_accepted_at' => $destinationOwnerAccepted ? $now : null,
                'offer_expires_at' => $now->addHours($validityHours),
                'created_by_admin_id' => $admin->id,
                'admin_notes' => $data['admin_notes'] ?? null,
            ]);

            if ($case instanceof CustomerProtectionCase && $destinationOwnerAccepted) {
                $case->forceFill(['status' => CaseStatus::RelocationOffered])->save();

                $lockedSource->loadMissing(['property']);
                $sourcePropName = $lockedSource->property->name;
                $caseId = $case->id;
                $relocId = $relocation->id;
                $destName = $property->name;
                $freshCase = CustomerProtectionCase::query()->with(['user', 'property'])->find($caseId);
                if ($freshCase !== null) {
                    app(NotificationDispatcher::class)->dispatch(
                        eventType: 'grievance.status_updated',
                        recipients: $freshCase->user,
                        variables: [
                            'customer_name' => $freshCase->user->name,
                            'case_reference' => $freshCase->case_reference,
                            'property_name' => $freshCase->property->name ?: $sourcePropName,
                            'case_status' => 'Relocation Offered',
                            'reason' => "Alternative accommodation offered at {$destName}. Review and accept or decline in Customer Support.",
                            'updated_at' => CarbonImmutable::now('Asia/Kolkata')->format('d M Y, H:i').' IST',
                            'action_url' => route('support.cases.show', $freshCase->case_reference),
                        ],
                        related: $freshCase,
                        relatedReference: $freshCase->case_reference,
                        idempotencySeed: 'relocation_offer_'.$relocId,
                    );
                }
            }

            return $relocation->fresh() ?? $relocation;
        }, 3);
    }
}
