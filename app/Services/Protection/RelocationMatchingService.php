<?php

declare(strict_types=1);

namespace App\Services\Protection;

use App\Enums\CaseCategory;
use App\Enums\OwnerStatus;
use App\Enums\PropertyGenderPolicy;
use App\Enums\PropertyOperationalStatus;
use App\Enums\RelocationStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationQuantityBasis;
use App\Enums\ReservationStatus;
use App\Models\CustomerProtectionCase;
use App\Models\Property;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Services\ReservationAvailabilityService;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class RelocationMatchingService
{
    public function __construct(
        private readonly ReservationAvailabilityService $availability,
        private readonly StayTimingPolicy $timing,
    ) {}

    /**
     * Search for eligible alternative food-inclusive accommodations.
     *
     * @return list<array<string, mixed>>
     */
    public function findAlternatives(Reservation $reservation): array
    {
        $reservation->loadMissing(['property', 'confirmedExtensions', 'extensions']);
        $cityId = $reservation->property->city_id;
        $checkIn = $reservation->check_in_date->toDateString();
        $checkout = $reservation->effectiveCheckoutDate()->toDateString();
        $quantity = $reservation->quantity;
        $combinedSourceTotalMinor = $reservation->combinedTotalAmountMinor();

        // Query verified, booking-eligible properties in the same city with active operational status and food provided
        $candidateProperties = Property::query()
            ->where('city_id', $cityId)
            ->where('id', '!=', $reservation->property_id)
            ->where('status', PropertyOperationalStatus::Active->value)
            ->where('is_verified', true)
            ->where('booking_eligible', true)
            ->where('food_provided', true)
            ->with(['city', 'category', 'owner', 'roomTypes.rooms'])
            ->get();

        $alternatives = [];

        foreach ($candidateProperties as $property) {
            foreach ($property->roomTypes as $roomType) {
                if (! $this->destinationEligible($reservation, $property, $roomType)) {
                    continue;
                }

                // Calculate alternative price in integer paise (skip if rate for any stay segment is missing/zero)
                $alternativePriceMinor = $this->calculateCombinedStayPrice($roomType, $reservation);
                if ($alternativePriceMinor === null || $alternativePriceMinor <= 0) {
                    continue;
                }

                // Check authoritative capacity over the entire effective stay interval
                $stayCapacity = $this->availability->stayCapacity(
                    $roomType,
                    $checkIn,
                    $checkout,
                    $quantity,
                );

                if (! $stayCapacity['available']) {
                    continue;
                }

                // Price difference: combined original - alternative.
                // Positive => alternative is cheaper, customer receives refund for the difference.
                // Negative => alternative is more expensive; customer NEVER pays extra.
                $priceDifferenceMinor = $combinedSourceTotalMinor - $alternativePriceMinor;

                $alternatives[] = [
                    'property_id' => $property->id,
                    'property_name' => $property->name,
                    'locality' => $property->locality,
                    'city_name' => $property->city?->name,
                    'property_owner_id' => $property->owner_id,
                    'room_type_id' => $roomType->id,
                    'room_type_name' => $roomType->name,
                    'is_air_conditioned' => (bool) $roomType->is_air_conditioned,
                    'sharing_mode' => $roomType->accommodation_mode->value,
                    'available_capacity' => $stayCapacity['minimum_remaining'],
                    'food_provided' => (bool) $property->food_provided,
                    'breakfast_included' => (bool) $property->breakfast_included,
                    'lunch_included' => (bool) $property->lunch_included,
                    'dinner_included' => (bool) $property->dinner_included,
                    'original_amount_minor' => $combinedSourceTotalMinor,
                    'alternative_amount_minor' => $alternativePriceMinor,
                    'price_difference_minor' => $priceDifferenceMinor,
                    'refund_due_to_customer_minor' => max(0, $priceDifferenceMinor),
                    'customer_additional_cost_minor' => 0, // Explicitly guaranteed 0 per product rules
                ];
            }
        }

        return $alternatives;
    }

    public function assertSource(
        Reservation $reservation,
        ?CustomerProtectionCase $case,
        ?CarbonImmutable $offeredAt = null,
    ): void {
        if ($case !== null && ($case->reservation_id !== $reservation->id
            || $case->user_id !== $reservation->user_id || $case->status->isTerminal())) {
            throw ValidationException::withMessages(['case' => 'Select an open protection case for this reservation.']);
        }

        $hostCancelled = $reservation->status === ReservationStatus::Cancelled
            && $reservation->cancelled_by_owner_id !== null
            && $reservation->cancelled_by_user_id === null
            && $case?->category === CaseCategory::OwnerCancelled
            && ($offeredAt === null || $reservation->cancelled_at?->lte($offeredAt) === true);
        if ((! $hostCancelled && $reservation->status !== ReservationStatus::Confirmed)
            || $reservation->is_relocated_replacement
            || $reservation->relocations()->where('status', RelocationStatus::Accepted)->exists()
            || $reservation->extensions()->where('status', ReservationExtensionStatus::AwaitingPayment->value)->exists()
            || $reservation->effectiveCheckoutDate()->toDateString() <= CarbonImmutable::now($this->timing->timezone())->toDateString()) {
            throw ValidationException::withMessages(['reservation' => 'This reservation is no longer eligible for relocation.']);
        }
    }

    public function destinationEligible(Reservation $source, Property $property, PropertyRoomType $roomType): bool
    {
        $source->loadMissing('property');
        $property->loadMissing(['owner', 'city', 'category']);

        $quantityBasis = $roomType->pricingBasis() === 'per_guest'
            ? ReservationQuantityBasis::GuestPlaces
            : ReservationQuantityBasis::PrivateRooms;
        $capacity = $quantityBasis === ReservationQuantityBasis::GuestPlaces
            ? $source->quantity
            : $source->quantity * $roomType->max_guests_per_room;

        return $property->id !== $source->property_id
            && $property->city_id === $source->property?->city_id
            && $roomType->property_id === $property->id
            && $property->status === PropertyOperationalStatus::Active
            && $property->is_verified && $property->booking_eligible && $property->food_provided
            && $property->city?->is_active && $property->category?->is_active
            && $property->owner?->status === OwnerStatus::Active
            && $property->owner->hasVerifiedEmail()
            && $roomType->is_active
            && $source->quantity_basis === $quantityBasis
            && $source->guest_count <= $capacity
            && $this->isGenderEligible($roomType, $source->guest_gender)
            && in_array($source->guest_composition, (array) $roomType->guest_composition_policy, true);
    }

    private function isGenderEligible(PropertyRoomType $roomType, string $gender): bool
    {
        $policy = $roomType->gender_policy instanceof PropertyGenderPolicy
            ? $roomType->gender_policy
            : PropertyGenderPolicy::tryFrom((string) $roomType->gender_policy);

        return match ($policy) {
            PropertyGenderPolicy::MaleOnly => $gender === 'male',
            PropertyGenderPolicy::FemaleOnly => $gender === 'female',
            PropertyGenderPolicy::AllGenders, PropertyGenderPolicy::NotApplicable, null => in_array($gender, ['male', 'female', 'mixed'], true),
        };
    }

    public function calculateCombinedStayPrice(
        PropertyRoomType $roomType,
        Reservation $reservation,
    ): ?int {
        $base = $this->calculateStayPrice(
            $roomType,
            $reservation->duration_type,
            $reservation->duration_quantity,
            $reservation->quantity,
        );

        if ($base === null) {
            return null;
        }

        $total = $base;
        $reservation->loadMissing('extensions');

        $confirmedSegments = $reservation->extensions->filter(
            static fn (ReservationExtension $ext): bool => $ext->status === ReservationExtensionStatus::Confirmed
                || ($ext->status === ReservationExtensionStatus::Cancelled && $ext->confirmed_at !== null),
        );

        foreach ($confirmedSegments as $ext) {
            $extPrice = $this->calculateStayPrice(
                $roomType,
                $ext->duration_type,
                $ext->duration_quantity,
                $ext->quantity,
            );
            if ($extPrice === null) {
                return null;
            }
            $total += $extPrice;
        }

        return $total;
    }

    public function calculateStayPrice(
        PropertyRoomType $roomType,
        string $durationType,
        int $durationQuantity,
        int $quantity,
    ): ?int {
        $unitRate = match ($durationType) {
            'monthly' => $roomType->monthly_rate_minor,
            'weekly' => $roomType->weekly_rate_minor,
            default => $roomType->daily_rate_minor,
        };

        if ($unitRate === null || (int) $unitRate <= 0) {
            return null;
        }

        return (int) $unitRate * $durationQuantity * $quantity;
    }
}
