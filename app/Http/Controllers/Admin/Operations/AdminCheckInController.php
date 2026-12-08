<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Operations;

use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\City;
use App\Models\Property;
use App\Models\Reservation;
use App\Services\Reservations\ReservationFulfillmentService;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminCheckInController extends Controller
{
    public function __construct(
        private readonly ReservationFulfillmentService $fulfillment,
        private readonly StayTimingPolicy $timing,
    ) {}

    public function index(Request $request): Response
    {
        $tz = $this->timing->timezone();
        $nowIst = CarbonImmutable::now($tz);
        $today = $nowIst->toDateString();

        $rawDate = $request->query('date');
        $date = $today;
        if (is_string($rawDate) && trim($rawDate) !== '') {
            try {
                $date = CarbonImmutable::parse($rawDate, $tz)->toDateString();
            } catch (\Throwable) {
                // Keep IST today fallback on malformed date query.
            }
        }

        $propertyId = $request->query('property_id') ? (int) $request->query('property_id') : null;
        $cityId = $request->query('city_id') ? (int) $request->query('city_id') : null;
        $status = (string) $request->query('status', 'all');
        $search = $request->query('search');

        $scopedFilter = function (Builder $q) use ($propertyId, $cityId, $search): void {
            if ($propertyId !== null) {
                $q->where('property_id', $propertyId);
            }

            if ($cityId !== null) {
                $q->whereHas('property', static fn (Builder $p) => $p->where('city_id', $cityId));
            }

            if (is_string($search) && trim($search) !== '') {
                $term = '%'.trim($search).'%';
                $q->where(static function (Builder $sq) use ($term): void {
                    $sq->where('booking_reference', 'like', $term)
                        ->orWhere('contact_name', 'like', $term)
                        ->orWhere('contact_email', 'like', $term)
                        ->orWhere('contact_phone', 'like', $term);
                });
            }
        };

        $dateBase = Reservation::query()
            ->where('status', ReservationStatus::Confirmed)
            ->whereDate('check_in_date', $date);
        $scopedFilter($dateBase);

        $overdueBase = $this->overdueArrivalQuery($nowIst, $today);
        $scopedFilter($overdueBase);

        $noShowBase = Reservation::query()
            ->where('status', ReservationStatus::Confirmed)
            ->where(static function (Builder $q): void {
                $q->where('fulfillment_status', ReservationFulfillmentStatus::NoShow->value)
                    ->orWhereNotNull('no_show_reported_at');
            });
        $scopedFilter($noShowBase);

        $stats = [
            'total_expected' => (clone $dateBase)->count(),
            'checked_in' => (clone $dateBase)->whereNotNull('checked_in_at')->count(),
            'pending' => (clone $dateBase)->whereNull('checked_in_at')->whereNull('no_show_reported_at')->count(),
            'early_requests' => (clone $dateBase)->where('early_check_in_requested', true)->count(),
            'overdue' => (clone $overdueBase)->count(),
            'no_show' => (clone $noShowBase)->count(),
        ];

        $query = match ($status) {
            'overdue' => clone $overdueBase,
            'no_show' => clone $noShowBase,
            'pending' => (clone $dateBase)->whereNull('checked_in_at')->whereNull('no_show_reported_at'),
            'checked_in' => (clone $dateBase)->whereNotNull('checked_in_at'),
            default => clone $dateBase,
        };

        $paginator = $query
            ->with([
                'property.city',
                'property.owner',
                'roomType',
                'allocations.room',
                'payments',
                'refunds',
                'originalReservation.payments',
                'user',
            ])
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $reservations = [
            'data' => collect($paginator->items())->map(function (Reservation $res) use ($nowIst): array {
                $snapshot = $this->fulfillment->evaluateSnapshot($res, $nowIst);

                return [
                    'id' => $res->id,
                    'booking_reference' => $res->booking_reference,
                    'guest_name' => $res->contact_name,
                    'guest_email' => $res->contact_email,
                    'guest_phone' => $res->contact_phone,
                    'guest_gender' => $res->guest_gender,
                    'guest_count' => $res->guest_count,
                    'property_id' => $res->property_id,
                    'property_name' => $res->snapshot_property_name ?? $res->property?->name,
                    'property_locality' => $res->property?->locality,
                    'city_name' => $res->property?->city?->name,
                    'room_type_name' => $res->snapshot_room_type_name ?? $res->roomType?->name,
                    'allocations' => $res->allocations->map(static fn ($a) => [
                        'id' => $a->id,
                        'room_number' => $a->room?->room_number ?? 'Assigned',
                    ])->all(),
                    'check_in_date' => $res->check_in_date->toDateString(),
                    'checkout_date' => $res->effectiveCheckoutDate()->toDateString(),
                    'original_checkout_date' => $res->checkout_date->toDateString(),
                    'is_extended' => $res->hasConfirmedExtensions(),
                    'duration_label' => $res->durationLabel(),
                    'early_check_in_requested' => (bool) $res->early_check_in_requested,
                    'early_check_in_approved' => $snapshot['early_check_in_approved'],
                    'requested_arrival_time' => $res->requested_arrival_time ? substr((string) $res->requested_arrival_time, 0, 5) : null,
                    'total_amount_minor' => $res->total_amount_minor,
                    'currency_code' => $res->currency_code,
                    'is_checked_in' => $res->isCheckedIn(),
                    'checked_in_at' => $res->checked_in_at?->toISOString(),
                    'checked_in_by_type' => $res->checked_in_by_type,
                    'check_in_notes' => $res->check_in_notes,
                    'is_no_show' => $snapshot['is_no_show'],
                    'no_show_reason' => $res->no_show_reason,
                    'is_overdue_arrival' => $snapshot['is_overdue_arrival'],
                    'fulfillment' => $snapshot,
                ];
            })->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];

        return Inertia::render('admin/operations/check-ins/index', [
            'reservations' => $reservations,
            'stats' => $stats,
            'filters' => [
                'date' => $date,
                'property_id' => $propertyId,
                'city_id' => $cityId,
                'status' => $status,
                'search' => $search ?? '',
            ],
            'properties' => Property::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (Property $p) => ['id' => $p->id, 'name' => $p->name])
                ->all(),
            'cities' => City::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (City $c) => ['id' => $c->id, 'name' => $c->name])
                ->all(),
        ]);
    }

    public function markCheckIn(Request $request, Reservation $reservation): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && ($admin->hasPermission('operations.manage') || $admin->hasPermission('bookings.manage')), 403);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
            'override' => ['nullable', 'boolean'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $override = (bool) ($validated['override'] ?? false);
        $result = $this->fulfillment->confirmCheckIn(
            reservation: $reservation,
            actorType: 'admin',
            actorId: $admin->id,
            notes: $validated['notes'] ?? null,
            idempotencyKey: $request->header('Idempotency-Key'),
            adminOverride: $override,
            overrideReason: $validated['override_reason'] ?? $validated['notes'] ?? null,
        );

        $msg = $result['replayed']
            ? "Check-in for {$reservation->booking_reference} was already recorded."
            : "Guest for {$reservation->booking_reference} marked as checked in.";

        return back()->with('status', $msg);
    }

    public function undoCheckIn(Request $request, Reservation $reservation): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && ($admin->hasPermission('operations.manage') || $admin->hasPermission('bookings.manage')), 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $this->fulfillment->adminCorrectFulfillment(
            reservation: $reservation,
            admin: $admin,
            action: 'reverse_check_in',
            reason: (string) $validated['reason'],
        );

        return back()->with('status', "Check-in for {$reservation->booking_reference} reversed with audit record.");
    }

    /**
     * @return Builder<Reservation>
     */
    private function overdueArrivalQuery(CarbonImmutable $nowIst, string $today): Builder
    {
        [$checkInHour, $checkInMinute] = array_map('intval', explode(':', $this->timing->getStandardCheckInTime()));
        [$checkOutHour, $checkOutMinute] = array_map('intval', explode(':', $this->timing->getStandardCheckOutTime()));

        $pastStandardCheckInToday = $nowIst->greaterThan($nowIst->setTime($checkInHour, $checkInMinute, 0));
        $pastStandardCheckOutToday = $nowIst->greaterThanOrEqualTo($nowIst->setTime($checkOutHour, $checkOutMinute, 0));

        return Reservation::query()
            ->where('status', ReservationStatus::Confirmed)
            ->whereNull('checked_in_at')
            ->whereNull('checked_out_at')
            ->whereNull('no_show_reported_at')
            ->where(static function (Builder $q) use ($today, $pastStandardCheckInToday): void {
                $q->whereDate('check_in_date', '<', $today);
                if ($pastStandardCheckInToday) {
                    $q->orWhereDate('check_in_date', $today);
                }
            })
            ->where(static function (Builder $q) use ($today, $pastStandardCheckOutToday): void {
                if ($pastStandardCheckOutToday) {
                    $q->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) > ?', [$today]);
                } else {
                    $q->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) >= ?', [$today]);
                }
            });
    }
}
