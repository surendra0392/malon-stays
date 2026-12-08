<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PropertyAvailabilityBlockScope;
use App\Enums\PropertyAvailabilityBlockStatus;
use App\Enums\PropertyRoomStatus;
use App\Enums\ReservationStatus;
use App\Models\Property;
use App\Models\PropertyAvailabilityBlock;
use App\Models\PropertyRoom;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationRoomAllocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Derives bookable capacity from active physical rooms only and measures it
 * against consuming (pending/confirmed) reservations over half-open stays.
 */
/**
 * @phpstan-type SearchInventory array{Collection<int, PropertyAvailabilityBlock>, Collection<int, PropertyAvailabilityBlock>, Collection<int, PropertyRoom>, Collection<int, Reservation>, Collection<int, ReservationExtension>}
 */
class ReservationAvailabilityService
{
    public function __construct(private readonly StayTimingPolicy $timing) {}

    /**
     * Capacity of a room type for a single date, honouring active rooms and
     * active property / room-type / room blocks with inclusive end dates.
     */
    public function capacityForDate(PropertyRoomType $roomType, string $date): int
    {
        $roomType->loadMissing('property');

        if (! $roomType->is_active || ! $roomType->property instanceof Property) {
            return 0;
        }

        if ($this->propertyBlockedOnDate($roomType->property, $date)) {
            return 0;
        }

        if ($this->roomTypeBlockedOnDate($roomType, $date)) {
            return 0;
        }

        return (int) $roomType->rooms()->where('operational_status', PropertyRoomStatus::Active->value)
            ->whereDoesntHave('availabilityBlocks', function (Builder $q) use ($date): void {
                $q->whereDate('start_date', '<=', $date)
                    ->whereDate('end_date', '>=', $date)
                    ->where('scope', PropertyAvailabilityBlockScope::Room->value)
                    ->where('status', PropertyAvailabilityBlockStatus::Active->value);
            })
            ->count() * $this->placesPerRoom($roomType);
    }

    /**
     * @param  SearchInventory|null  $searchInventory
     * @return array{
     *     dates: array<string, array{capacity: int, occupied: int, remaining: int}>,
     *     capacity: int,
     *     occupied: int,
     *     remaining: int,
     *     minimum_remaining: int,
     *     available: bool,
     * }
     */
    public function stayCapacity(
        PropertyRoomType $roomType,
        string $checkInDate,
        string $checkoutDate,
        int $requestedQuantity,
        ?int $excludingReservationId = null,
        ?array $searchInventory = null,
        ?int $excludingExtensionId = null,
    ): array {
        $checkIn = CarbonImmutable::parse($checkInDate, $this->timing->timezone())->startOfDay();
        $checkout = CarbonImmutable::parse($checkoutDate, $this->timing->timezone())->startOfDay();

        if (! $checkIn->lessThan($checkout)) {
            return [
                'dates' => [],
                'capacity' => 0,
                'occupied' => 0,
                'remaining' => 0,
                'minimum_remaining' => 0,
                'available' => false,
            ];
        }

        if ($searchInventory !== null && $excludingReservationId === null && $excludingExtensionId === null) {
            [$propertyBlocks, $roomTypeBlocks, $rooms, $reservations, $extensionHolds] = $searchInventory;
        } else {
            $roomType->loadMissing('property');
            $propertyBlocks = $roomType->property->availabilityBlocks()
                ->where('scope', PropertyAvailabilityBlockScope::Property->value)
                ->where('status', PropertyAvailabilityBlockStatus::Active->value)
                ->whereDate('start_date', '<', $checkout->toDateString())
                ->whereDate('end_date', '>=', $checkIn->toDateString())
                ->get();
            $roomTypeBlocks = $roomType->availabilityBlocks()
                ->where('scope', PropertyAvailabilityBlockScope::RoomType->value)
                ->where('status', PropertyAvailabilityBlockStatus::Active->value)
                ->whereDate('start_date', '<', $checkout->toDateString())
                ->whereDate('end_date', '>=', $checkIn->toDateString())
                ->get();
            $rooms = $roomType->rooms()
                ->where('operational_status', PropertyRoomStatus::Active->value)
                ->with(['availabilityBlocks' => function ($query) use ($checkIn, $checkout): void {
                    $query->where('scope', PropertyAvailabilityBlockScope::Room->value)
                        ->where('status', PropertyAvailabilityBlockStatus::Active->value)
                        ->whereDate('start_date', '<', $checkout->toDateString())
                        ->whereDate('end_date', '>=', $checkIn->toDateString());
                }])
                ->get();
            $reservations = $this->consumingOverlapping(
                $roomType,
                $checkIn->toDateString(),
                $checkout->toDateString(),
            )->when($excludingReservationId !== null, fn (Builder $query) => $query->whereKeyNot($excludingReservationId))
                ->get(['check_in_date', 'checkout_date', 'effective_checkout_date', 'quantity']);
            $extensionHolds = $this->activeExtensionHoldsOverlapping(
                $roomType,
                $checkIn->toDateString(),
                $checkout->toDateString(),
            )->when($excludingExtensionId !== null, fn (Builder $query) => $query->whereKeyNot($excludingExtensionId))
                ->get(['previous_checkout_date', 'new_checkout_date', 'quantity']);
        }

        $dates = [];
        $minimumRemaining = null;
        $date = $checkIn->copy();

        while ($date->lessThan($checkout)) {
            $dateString = $date->toDateString();
            $globallyBlocked = $propertyBlocks->contains(
                fn ($block): bool => $this->blockCoversDate($block->start_date, $block->end_date, $date),
            ) || $roomTypeBlocks->contains(
                fn ($block): bool => $this->blockCoversDate($block->start_date, $block->end_date, $date),
            );
            $availableRoomCount = $globallyBlocked
                ? 0
                : $rooms->filter(fn (PropertyRoom $room): bool => ! $room->availabilityBlocks->contains(
                    fn ($block): bool => $this->blockCoversDate($block->start_date, $block->end_date, $date),
                ))->count();
            $capacity = $availableRoomCount * $this->placesPerRoom($roomType);
            $occupiedByReservations = (int) $reservations
                ->filter(fn (Reservation $reservation): bool => CarbonImmutable::parse(
                    $reservation->check_in_date->toDateString(),
                    $this->timing->timezone(),
                )->startOfDay()->lte($date)
                    && CarbonImmutable::parse(
                        $reservation->effectiveCheckoutDate()->toDateString(),
                        $this->timing->timezone(),
                    )->startOfDay()->gt($date))
                ->sum('quantity');
            $occupiedByExtensionHolds = (int) $extensionHolds
                ->filter(fn (ReservationExtension $extension): bool => CarbonImmutable::parse(
                    $extension->previous_checkout_date->toDateString(),
                    $this->timing->timezone(),
                )->startOfDay()->lte($date)
                    && CarbonImmutable::parse(
                        $extension->new_checkout_date->toDateString(),
                        $this->timing->timezone(),
                    )->startOfDay()->gt($date))
                ->sum('quantity');
            $occupied = $occupiedByReservations + $occupiedByExtensionHolds;
            $remaining = max(0, $capacity - $occupied);

            $dates[$dateString] = [
                'capacity' => $capacity,
                'occupied' => $occupied,
                'remaining' => $remaining,
            ];

            $minimumRemaining = $minimumRemaining === null
                ? $remaining
                : min($minimumRemaining, $remaining);

            $date = $date->addDay();
        }

        $minimumRemaining = $minimumRemaining ?? 0;

        return [
            'dates' => $dates,
            'capacity' => array_sum(array_column($dates, 'capacity')),
            'occupied' => array_sum(array_column($dates, 'occupied')),
            'remaining' => array_sum(array_column($dates, 'remaining')),
            'minimum_remaining' => $minimumRemaining,
            'available' => $minimumRemaining >= $requestedQuantity,
        ];
    }

    /**
     * @param  Collection<int, PropertyRoomType>  $roomTypes
     * @return array<int, SearchInventory>
     */
    public function loadSearchInventory(Collection $roomTypes, string $checkIn, string $checkout): array
    {
        if ($roomTypes->isEmpty()) {
            return [];
        }

        $typeIds = $roomTypes->pluck('id');
        $propertyIds = $roomTypes->pluck('property_id')->unique();
        $blocks = PropertyAvailabilityBlock::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', PropertyAvailabilityBlockStatus::Active)
            ->whereDate('start_date', '<', $checkout)
            ->whereDate('end_date', '>=', $checkIn)
            ->get();
        $propertyBlocks = $blocks->where('scope', PropertyAvailabilityBlockScope::Property)->groupBy('property_id');
        $typeBlocks = $blocks->where('scope', PropertyAvailabilityBlockScope::RoomType)->groupBy('property_room_type_id');
        $roomBlocks = $blocks->where('scope', PropertyAvailabilityBlockScope::Room)->groupBy('property_room_id');
        $rooms = PropertyRoom::query()->whereIn('property_room_type_id', $typeIds)
            ->where('operational_status', PropertyRoomStatus::Active)->get();
        foreach ($rooms as $room) {
            $room->setRelation('availabilityBlocks', $roomBlocks->get($room->id, collect()));
        }
        $roomsByType = $rooms->groupBy('property_room_type_id');
        $reservations = Reservation::query()->whereIn('property_room_type_id', $typeIds)
            ->consuming()->overlapping($checkIn, $checkout)
            ->get(['property_room_type_id', 'check_in_date', 'checkout_date', 'effective_checkout_date', 'quantity'])
            ->groupBy('property_room_type_id');
        $extensionHolds = ReservationExtension::query()
            ->whereIn('property_room_type_id', $typeIds)
            ->activeHold()
            ->overlapping($checkIn, $checkout)
            ->get(['property_room_type_id', 'previous_checkout_date', 'new_checkout_date', 'quantity'])
            ->groupBy('property_room_type_id');

        return $roomTypes->mapWithKeys(fn (PropertyRoomType $type): array => [
            $type->id => [
                $propertyBlocks->get($type->property_id, collect()),
                $typeBlocks->get($type->id, collect()),
                $roomsByType->get($type->id, collect()),
                $reservations->get($type->id, collect()),
                $extensionHolds->get($type->id, collect()),
            ],
        ])->all();
    }

    /**
     * Active awaiting-payment extension holds overlapping [$checkInDate, $checkoutDate).
     *
     * @return Builder<ReservationExtension>
     */
    public function activeExtensionHoldsOverlapping(
        PropertyRoomType $roomType,
        string $checkInDate,
        string $checkoutDate,
    ): Builder {
        return ReservationExtension::query()
            ->where('property_room_type_id', $roomType->id)
            ->activeHold()
            ->overlapping($checkInDate, $checkoutDate);
    }

    /**
     * Authoritative same-room continuity & capacity check for stay extensions over [$extensionStartDate, $extensionEndDate).
     *
     * @return array{
     *     available: bool,
     *     reason_code: string|null,
     *     reason: string|null,
     *     room_type_availability: array<string, mixed>|null,
     *     rooms_checked: int,
     * }
     */
    public function extensionSameRoomAvailability(
        Reservation $reservation,
        string $extensionStartDate,
        string $extensionEndDate,
        ?int $excludingExtensionId = null,
    ): array {
        $reservation->loadMissing(['property', 'roomType', 'allocations.room']);
        $roomType = $reservation->roomType;
        $property = $reservation->property;

        if (! $roomType instanceof PropertyRoomType || ! $property instanceof Property) {
            return [
                'available' => false,
                'reason_code' => 'missing_room_type',
                'reason' => 'Room category details could not be verified.',
                'room_type_availability' => null,
                'rooms_checked' => 0,
            ];
        }

        if ($reservation->allocations->isEmpty() || $reservation->allocatedQuantity() < (int) $reservation->quantity) {
            return [
                'available' => false,
                'reason_code' => 'missing_room_allocation',
                'reason' => 'Physical room allocation is incomplete and must be assigned before extending.',
                'room_type_availability' => null,
                'rooms_checked' => 0,
            ];
        }

        $roomTypeAvailability = $this->stayCapacity(
            $roomType,
            $extensionStartDate,
            $extensionEndDate,
            (int) $reservation->quantity,
            excludingReservationId: $reservation->id,
            excludingExtensionId: $excludingExtensionId,
        );

        if (! $roomTypeAvailability['available']) {
            return [
                'available' => false,
                'reason_code' => 'room_type_capacity_unavailable',
                'reason' => 'Your current accommodation is not available for the selected extension period. Your existing booking remains unchanged.',
                'room_type_availability' => $roomTypeAvailability,
                'rooms_checked' => $reservation->allocations->count(),
            ];
        }

        $start = CarbonImmutable::parse($extensionStartDate, $this->timing->timezone())->startOfDay();
        $end = CarbonImmutable::parse($extensionEndDate, $this->timing->timezone())->startOfDay();
        $roomCapacity = $this->placesPerRoom($roomType);
        $activeExtHolds = ReservationExtension::query()
            ->where('property_room_type_id', $roomType->id)
            ->activeHold()
            ->overlapping($extensionStartDate, $extensionEndDate)
            ->when($excludingExtensionId !== null, fn (Builder $q) => $q->whereKeyNot($excludingExtensionId))
            ->get(['id', 'previous_checkout_date', 'new_checkout_date', 'allocated_room_snapshot']);

        foreach ($reservation->allocations as $allocation) {
            $room = $allocation->room;
            if ($room->operational_status !== PropertyRoomStatus::Active) {
                return [
                    'available' => false,
                    'reason_code' => 'allocated_room_inactive',
                    'reason' => 'Your allocated room is no longer active for extension. Your existing booking remains unchanged.',
                    'room_type_availability' => $roomTypeAvailability,
                    'rooms_checked' => $reservation->allocations->count(),
                ];
            }

            $roomBlocked = $room->availabilityBlocks()
                ->where('scope', PropertyAvailabilityBlockScope::Room->value)
                ->where('status', PropertyAvailabilityBlockStatus::Active->value)
                ->whereDate('start_date', '<', $extensionEndDate)
                ->whereDate('end_date', '>=', $extensionStartDate)
                ->exists();

            if ($roomBlocked) {
                return [
                    'available' => false,
                    'reason_code' => 'allocated_room_blocked',
                    'reason' => 'Your current accommodation is blocked for maintenance or unavailability during the selected dates. Your existing booking remains unchanged.',
                    'room_type_availability' => $roomTypeAvailability,
                    'rooms_checked' => $reservation->allocations->count(),
                ];
            }

            $otherAllocations = DB::table('reservation_room_allocations')
                ->join('reservations', 'reservations.id', '=', 'reservation_room_allocations.reservation_id')
                ->where('reservation_room_allocations.property_room_id', $room->id)
                ->where('reservation_room_allocations.reservation_id', '!=', $reservation->id)
                ->whereIn('reservations.status', ReservationStatus::consumableValues())
                ->where(function ($q): void {
                    $q->where('reservations.status', ReservationStatus::Confirmed->value)
                        ->orWhere(function ($d): void {
                            $d->whereNull('reservations.payment_deadline_at')
                                ->orWhere('reservations.payment_deadline_at', '>=', now());
                        });
                })
                ->whereDate('reservations.check_in_date', '<', $extensionEndDate)
                ->whereRaw('DATE(COALESCE(reservations.effective_checkout_date, reservations.checkout_date)) > ?', [$extensionStartDate])
                ->get([
                    'reservation_room_allocations.allocated_quantity',
                    'reservations.check_in_date',
                    'reservations.checkout_date',
                    'reservations.effective_checkout_date',
                ]);

            $cursor = $start->copy();
            $neededQty = (int) $allocation->allocated_quantity;

            while ($cursor->lessThan($end)) {
                $occupied = 0;

                foreach ($otherAllocations as $other) {
                    $otherIn = CarbonImmutable::parse((string) $other->check_in_date, $this->timing->timezone())->startOfDay();
                    $otherOut = CarbonImmutable::parse((string) ($other->effective_checkout_date ?? $other->checkout_date), $this->timing->timezone())->startOfDay();
                    if ($otherIn->lte($cursor) && $otherOut->gt($cursor)) {
                        $occupied += (int) $other->allocated_quantity;
                    }
                }

                foreach ($activeExtHolds as $hold) {
                    $holdIn = $hold->previous_checkout_date->startOfDay();
                    $holdOut = $hold->new_checkout_date->startOfDay();
                    if (! ($holdIn->lte($cursor) && $holdOut->gt($cursor))) {
                        continue;
                    }
                    foreach ((array) $hold->allocated_room_snapshot as $snap) {
                        if ((int) ($snap['property_room_id'] ?? 0) === $room->id) {
                            $occupied += (int) ($snap['allocated_quantity'] ?? 0);
                        }
                    }
                }

                if ($occupied + $neededQty > $roomCapacity) {
                    return [
                        'available' => false,
                        'reason_code' => 'same_room_occupied',
                        'reason' => 'Your current accommodation is not available for the selected extension period. Your existing booking remains unchanged.',
                        'room_type_availability' => $roomTypeAvailability,
                        'rooms_checked' => $reservation->allocations->count(),
                    ];
                }

                $cursor = $cursor->addDay();
            }
        }

        return [
            'available' => true,
            'reason_code' => null,
            'reason' => null,
            'room_type_availability' => $roomTypeAvailability,
            'rooms_checked' => $reservation->allocations->count(),
        ];
    }

    /**
     * Consuming reservations for a room type overlapping a stay interval.
     *
     * @return Builder<Reservation>
     */
    public function consumingOverlapping(
        PropertyRoomType $roomType,
        string $checkInDate,
        string $checkoutDate,
    ): Builder {
        return Reservation::query()
            ->where('property_room_type_id', $roomType->id)
            ->consuming()
            ->overlapping($checkInDate, $checkoutDate);
    }

    /**
     * Whether a property-level or room-type-level block overlaps any consuming
     * reservation on the property (optionally scoped to one room type).
     */
    public function blockOverlapsConsumingReservations(
        Property $property,
        ?PropertyRoomType $roomType,
        string $startDate,
        string $endDate,
    ): bool {
        $checkoutExclusive = CarbonImmutable::parse($endDate, $this->timing->timezone())
            ->addDay()
            ->toDateString();
        $query = Reservation::query()
            ->where('property_id', $property->id)
            ->consuming()
            ->overlapping($startDate, $checkoutExclusive);

        if ($roomType instanceof PropertyRoomType) {
            $query->where('property_room_type_id', $roomType->id);
        }

        if ($query->exists()) {
            return true;
        }

        $extQuery = ReservationExtension::query()
            ->where('property_id', $property->id)
            ->activeHold()
            ->overlapping($startDate, $checkoutExclusive);

        if ($roomType instanceof PropertyRoomType) {
            $extQuery->where('property_room_type_id', $roomType->id);
        }

        return $extQuery->exists();
    }

    public function assertRoomCanBeRemovedFromInventory(PropertyRoom $room): void
    {
        $today = CarbonImmutable::now($this->timing->timezone())->startOfDay();
        $lastResCheckout = Reservation::query()
            ->where('property_room_type_id', $room->property_room_type_id)
            ->consuming()
            ->selectRaw('MAX(COALESCE(effective_checkout_date, checkout_date)) as max_checkout')
            ->value('max_checkout');
        $lastExtCheckout = ReservationExtension::query()
            ->where('property_room_type_id', $room->property_room_type_id)
            ->activeHold()
            ->max('new_checkout_date');

        $candidates = array_filter([$lastResCheckout, $lastExtCheckout]);
        if ($candidates === []) {
            return;
        }
        $lastCheckout = max($candidates);

        $lastOccupiedDate = CarbonImmutable::parse($lastCheckout, $this->timing->timezone())->subDay();

        if ($lastOccupiedDate->gte($today)
            && ! $this->roomExclusionCoversOccupancy($room, $today->toDateString(), $lastOccupiedDate->toDateString())) {
            throw ValidationException::withMessages([
                'room' => 'Cannot remove this room from inventory: remaining capacity or room allocations would not cover existing reservations.',
            ]);
        }
    }

    /**
     * Whether deactivating or blocking a single physical room still leaves
     * enough derived capacity for its room type across the block dates.
     */
    public function roomExclusionCoversOccupancy(
        PropertyRoom $room,
        string $startDate,
        string $endDate,
    ): bool {
        $roomType = $room->roomType;

        if (! $roomType instanceof PropertyRoomType) {
            return false;
        }

        $checkoutExclusive = CarbonImmutable::parse($endDate, $this->timing->timezone())
            ->addDay()
            ->toDateString();

        $hasOverlappingAllocation = ReservationRoomAllocation::query()
            ->join('reservations', 'reservations.id', '=', 'reservation_room_allocations.reservation_id')
            ->where('reservation_room_allocations.property_room_id', $room->id)
            ->where(function (Builder $sub): void {
                $sub->where('reservations.status', ReservationStatus::Confirmed)
                    ->orWhere(function (Builder $q): void {
                        $q->where('reservations.status', ReservationStatus::AwaitingPayment)
                            ->where(function (Builder $d): void {
                                $d->whereNull('reservations.payment_deadline_at')
                                    ->orWhere('reservations.payment_deadline_at', '>=', now());
                            });
                    });
            })
            ->whereDate('reservations.check_in_date', '<', $checkoutExclusive)
            ->whereRaw('DATE(COALESCE(reservations.effective_checkout_date, reservations.checkout_date)) > ?', [$startDate])
            ->exists();

        if ($hasOverlappingAllocation) {
            return false;
        }

        $activeExtensionHolds = ReservationExtension::query()
            ->where('property_room_type_id', $roomType->id)
            ->activeHold()
            ->overlapping($startDate, $checkoutExclusive)
            ->get(['allocated_room_snapshot']);

        foreach ($activeExtensionHolds as $hold) {
            foreach ((array) $hold->allocated_room_snapshot as $snap) {
                if ((int) ($snap['property_room_id'] ?? 0) === $room->id) {
                    return false;
                }
            }
        }

        $checkIn = CarbonImmutable::parse($startDate, $this->timing->timezone())->startOfDay();
        $end = CarbonImmutable::parse($endDate, $this->timing->timezone())->startOfDay();
        $date = $checkIn->copy();

        while ($date->lte($end)) {
            $dateString = $date->toDateString();

            $capacity = (int) $roomType->rooms()->where('operational_status', PropertyRoomStatus::Active->value)
                ->where('id', '!=', $room->id)
                ->whereDoesntHave('availabilityBlocks', function (Builder $q) use ($dateString): void {
                    $q->whereDate('start_date', '<=', $dateString)
                        ->whereDate('end_date', '>=', $dateString)
                        ->where('scope', PropertyAvailabilityBlockScope::Room->value)
                        ->where('status', PropertyAvailabilityBlockStatus::Active->value);
                })
                ->count() * $this->placesPerRoom($roomType);

            if ($capacity < $this->occupiedForDate($roomType, $dateString)) {
                return false;
            }

            $date = $date->addDay();
        }

        return true;
    }

    private function occupiedForDate(PropertyRoomType $roomType, string $date): int
    {
        $resQty = (int) Reservation::query()
            ->where('property_room_type_id', $roomType->id)
            ->consuming()
            ->whereDate('check_in_date', '<=', $date)
            ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) > ?', [$date])
            ->sum('quantity');

        $extQty = (int) ReservationExtension::query()
            ->where('property_room_type_id', $roomType->id)
            ->activeHold()
            ->whereDate('previous_checkout_date', '<=', $date)
            ->whereDate('new_checkout_date', '>', $date)
            ->sum('quantity');

        return $resQty + $extQty;
    }

    private function propertyBlockedOnDate(Property $property, string $date): bool
    {
        return (bool) $property->availabilityBlocks()
            ->where('scope', PropertyAvailabilityBlockScope::Property->value)
            ->where('status', PropertyAvailabilityBlockStatus::Active->value)
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->exists();
    }

    private function roomTypeBlockedOnDate(PropertyRoomType $roomType, string $date): bool
    {
        return (bool) $roomType->availabilityBlocks()
            ->where('scope', PropertyAvailabilityBlockScope::RoomType->value)
            ->where('status', PropertyAvailabilityBlockStatus::Active->value)
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->exists();
    }

    private function placesPerRoom(PropertyRoomType $roomType): int
    {
        return $roomType->accommodation_mode->value === 'shared'
            ? (int) $roomType->max_guests_per_room
            : 1;
    }

    private function blockCoversDate(mixed $startDate, mixed $endDate, CarbonImmutable $date): bool
    {
        return CarbonImmutable::parse($startDate, $this->timing->timezone())->startOfDay()->lte($date)
            && CarbonImmutable::parse($endDate, $this->timing->timezone())->startOfDay()->gte($date);
    }
}
