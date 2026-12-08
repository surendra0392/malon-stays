<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner\Operations;

use App\Enums\CaseStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\Property;
use App\Models\Reservation;
use App\Services\Reservations\ReservationFulfillmentService;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OwnerFrontDeskController extends Controller
{
    public function __construct(
        private readonly ReservationFulfillmentService $fulfillment,
        private readonly StayTimingPolicy $timing,
    ) {}

    public function index(Request $request): Response
    {
        $owner = $this->resolveOwner($request);
        $tz = $this->timing->timezone();

        $properties = Property::query()
            ->where('owner_id', $owner->id)
            ->orderBy('name')
            ->get(['id', 'name', 'property_reference', 'address_line_1']);

        $rawDate = $request->input('date');
        $selectedDate = CarbonImmutable::now($tz)->toDateString();
        if (is_string($rawDate) && trim($rawDate) !== '') {
            try {
                $selectedDate = CarbonImmutable::parse($rawDate, $tz)->toDateString();
            } catch (\Throwable) {
                // Fall back to today's IST date on malformed query input.
            }
        }

        $selectedPropertyId = $request->integer('property_id') ?: null;
        if ($selectedPropertyId !== null && ! $properties->contains('id', $selectedPropertyId)) {
            abort(403, 'You are not authorized to access the selected property.');
        }
        $activeTab = (string) $request->input('tab', 'arrivals');
        $search = trim((string) $request->input('search', ''));

        $baseQuery = Reservation::query()
            ->whereHas('property', fn ($p) => $p->where('owner_id', $owner->id))
            ->with([
                'user',
                'property',
                'roomType',
                'allocations.room',
                'payments',
                'refunds',
                'originalReservation.payments',
                'cases' => fn ($q) => $q->latest('id'),
            ]);

        if ($selectedPropertyId) {
            $baseQuery->where('property_id', $selectedPropertyId);
        }

        if ($search !== '') {
            $baseQuery->where(function ($q) use ($search): void {
                $q->where('booking_reference', 'like', "%{$search}%")
                    ->orWhere('contact_name', 'like', "%{$search}%")
                    ->orWhere('contact_phone', 'like', "%{$search}%")
                    ->orWhere('contact_email', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search): void {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        // 1. Arrivals (Confirmed on or before selected date, not checked in & not reported no-show)
        $arrivals = (clone $baseQuery)
            ->where('status', ReservationStatus::Confirmed)
            ->whereDate('check_in_date', '<=', $selectedDate)
            ->whereNull('checked_in_at')
            ->whereNull('no_show_reported_at')
            ->orderBy('early_check_in_requested', 'desc')
            ->orderBy('requested_arrival_time', 'asc')
            ->orderBy('check_in_date', 'asc')
            ->get()
            ->map(fn (Reservation $res): array => $this->formatReservation($res));

        // 2. Departures (In-house due on or before selected date)
        $departures = (clone $baseQuery)
            ->where('status', ReservationStatus::Confirmed)
            ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) <= ?', [$selectedDate])
            ->whereNotNull('checked_in_at')
            ->whereNull('checked_out_at')
            ->orderByRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) asc')
            ->get()
            ->map(fn (Reservation $res): array => $this->formatReservation($res));

        // 3. Currently In-House (Checked in, not checked out)
        $inHouse = (clone $baseQuery)
            ->where('status', ReservationStatus::Confirmed)
            ->whereNotNull('checked_in_at')
            ->whereNull('checked_out_at')
            ->orderByRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) asc')
            ->get()
            ->map(fn (Reservation $res): array => $this->formatReservation($res));

        // 4. Upcoming Arrivals (Next 7 days after selected date)
        $upcoming = (clone $baseQuery)
            ->where('status', ReservationStatus::Confirmed)
            ->whereDate('check_in_date', '>', $selectedDate)
            ->whereDate('check_in_date', '<=', CarbonImmutable::parse($selectedDate, $tz)->addDays(7)->toDateString())
            ->whereNull('checked_in_at')
            ->whereNull('no_show_reported_at')
            ->orderBy('check_in_date', 'asc')
            ->get()
            ->map(fn (Reservation $res): array => $this->formatReservation($res));

        // 5. Checked-Out Guests / Recent Departures History
        $history = (clone $baseQuery)
            ->whereNotNull('checked_out_at')
            ->latest('checked_out_at')
            ->limit(50)
            ->get()
            ->map(fn (Reservation $res): array => $this->formatReservation($res));

        // 6. No-Show Reports
        $noShows = (clone $baseQuery)
            ->where(function ($q): void {
                $q->where('fulfillment_status', ReservationFulfillmentStatus::NoShow->value)
                    ->orWhereNotNull('no_show_reported_at');
            })
            ->latest('no_show_reported_at')
            ->limit(50)
            ->get()
            ->map(fn (Reservation $res): array => $this->formatReservation($res));

        $unallocatedCount = (clone $baseQuery)
            ->where('status', ReservationStatus::Confirmed)
            ->whereNull('checked_out_at')
            ->whereNull('no_show_reported_at')
            ->doesntHave('allocations')
            ->count();

        $overdueArrivalsCount = $arrivals->where('is_overdue_arrival', true)->count();
        $overdueDeparturesCount = $inHouse->where('is_overdue_checkout', true)->count();

        $stats = [
            'arrivals_count' => $arrivals->count(),
            'departures_count' => $departures->count(),
            'in_house_count' => $inHouse->count(),
            'upcoming_count' => $upcoming->count(),
            'checked_out_count' => $history->count(),
            'no_shows_count' => $noShows->count(),
            'overdue_arrivals_count' => $overdueArrivalsCount,
            'overdue_departures_count' => $overdueDeparturesCount,
            'unallocated_count' => $unallocatedCount,
        ];

        return Inertia::render('owner/front-desk/index', [
            'properties' => $properties->map(fn (Property $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'property_reference' => $p->property_reference,
            ])->values()->all(),
            'filters' => [
                'date' => $selectedDate,
                'property_id' => $selectedPropertyId,
                'tab' => $activeTab,
                'search' => $search,
            ],
            'stats' => $stats,
            'arrivals' => $arrivals->values()->all(),
            'departures' => $departures->values()->all(),
            'inHouse' => $inHouse->values()->all(),
            'upcoming' => $upcoming->values()->all(),
            'history' => $history->values()->all(),
            'noShows' => $noShows->values()->all(),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatReservation(Reservation $res): array
    {
        $tz = $this->timing->timezone();
        $checkIn = CarbonImmutable::parse($res->check_in_date->toDateString(), $tz)->startOfDay();
        $effectiveCheckout = $res->effectiveCheckoutDate();
        $checkOut = CarbonImmutable::parse($effectiveCheckout->toDateString(), $tz)->startOfDay();
        $snapshot = $this->fulfillment->evaluateSnapshot($res);
        $openCase = $res->cases->first(static fn ($c): bool => ! in_array($c->status, [CaseStatus::Resolved, CaseStatus::Closed], true))
            ?? $res->cases->first();

        return [
            'id' => $res->id,
            'booking_reference' => $res->booking_reference,
            'property_id' => $res->property_id,
            'property_name' => $res->property?->name,
            'room_type_name' => $res->snapshot_room_type_name ?? $res->roomType?->name,
            'guest_name' => $res->contact_name ?: $res->user?->name ?: 'Guest',
            'guest_phone' => $res->contact_phone ?: $res->user?->phone,
            'guest_email' => $res->contact_email ?: $res->user?->email,
            'guest_gender' => $res->guest_gender,
            'guest_composition' => $res->guest_composition,
            'guests_count' => $res->guest_count ?: $res->quantity,
            'check_in_date' => $res->check_in_date->toDateString(),
            'checkout_date' => $effectiveCheckout->toDateString(),
            'original_checkout_date' => $res->checkout_date->toDateString(),
            'effective_checkout_date' => $effectiveCheckout->toDateString(),
            'is_extended' => $res->hasConfirmedExtensions(),
            'confirmed_extension_days' => (int) $res->confirmed_extension_days,
            'confirmed_extensions_count' => (int) $res->confirmed_extensions_count,
            'stay_nights' => max(1, (int) $checkIn->diffInDays($checkOut)),
            'status' => $res->status->value,
            'status_label' => $res->statusLabel(),
            'early_check_in_requested' => (bool) $res->early_check_in_requested,
            'requested_arrival_time' => $res->requested_arrival_time ? substr((string) $res->requested_arrival_time, 0, 5) : null,
            'checked_in_at' => $res->checked_in_at?->toISOString(),
            'checked_out_at' => $res->checked_out_at?->toISOString(),
            'check_in_notes' => $res->check_in_notes,
            'checkout_notes' => $res->checkout_notes,
            'total_amount_rupees' => number_format($res->total_amount_minor / 100, 2),
            'allocated_rooms' => $res->allocations->map(fn ($a) => [
                'room_id' => $a->property_room_id,
                'room_number' => $a->room->room_number ?: 'Unassigned',
                'floor_number' => $a->room->floor_number,
                'allocated_quantity' => $a->allocated_quantity,
            ])->values()->all(),
            'room_history' => $res->resolvedRoomStayHistory(),
            'allocated_quantity' => $res->allocatedQuantity(),
            'required_quantity' => (int) $res->quantity,
            'is_allocated' => $res->allocatedQuantity() >= (int) $res->quantity && $res->allocations->isNotEmpty(),
            'is_overdue_arrival' => $snapshot['is_overdue_arrival'],
            'is_overdue_departure' => $snapshot['is_overdue_checkout'],
            'is_overdue_checkout' => $snapshot['is_overdue_checkout'],
            'fulfillment' => $snapshot,
            'case_reference' => $openCase?->case_reference,
        ];
    }

    private function resolveOwner(Request $request): Owner
    {
        $owner = $request->user('owner');
        if (! $owner instanceof Owner) {
            abort(401);
        }

        return $owner;
    }
}
