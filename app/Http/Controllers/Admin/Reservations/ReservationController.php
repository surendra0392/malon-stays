<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reservations;

use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reservations\ReservationFilterRequest;
use App\Models\Admin;
use App\Models\Property;
use App\Models\Reservation;
use App\Policies\ReservationPolicy;
use App\Services\ReservationData;
use App\Services\Reservations\ReservationFulfillmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ReservationController extends Controller
{
    public function __construct(
        private readonly ReservationData $data,
        private readonly ReservationPolicy $policy,
        private readonly ReservationFulfillmentService $fulfillment,
    ) {}

    public function index(ReservationFilterRequest $request): Response
    {
        $admin = $this->admin($request->user('admin'));
        abort_unless($this->policy->viewAnyByAdmin($admin), 403);
        $filters = $request->validated();
        $query = Reservation::query()
            ->with(['property.owner', 'roomType', 'user.identityVerification', 'allocations.room', 'payments', 'refunds', 'originalReservation.payments', 'successfulPayment', 'review'])
            ->latest('created_at')
            ->latest('id');

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['fulfillment_status'])) {
            $query->where('fulfillment_status', $filters['fulfillment_status']);
        }
        if (isset($filters['property_id'])) {
            $query->where('property_id', $filters['property_id']);
        }
        if (isset($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(static function ($q) use ($search): void {
                $q->where('booking_reference', 'like', $search)
                    ->orWhere('contact_name', 'like', $search)
                    ->orWhere('contact_email', 'like', $search)
                    ->orWhere('contact_phone', 'like', $search);
            });
        }
        if (isset($filters['from'])) {
            $query->whereDate('check_in_date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->whereDate('check_in_date', '<=', $filters['to']);
        }

        $reservations = $query->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();

        return Inertia::render('admin/reservations/index', [
            'reservations' => $this->pagination($reservations),
            'filters' => [
                'status' => $filters['status'] ?? null,
                'fulfillment_status' => $filters['fulfillment_status'] ?? null,
                'property_id' => $filters['property_id'] ?? null,
                'search' => $filters['search'] ?? '',
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ],
            'statusOptions' => $this->statusOptions(),
            'fulfillmentStatusOptions' => $this->fulfillmentStatusOptions(),
            'properties' => Property::query()
                ->whereHas('reservations')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (Property $property): array => [
                    'id' => $property->id,
                    'name' => $property->name,
                ])->all(),
        ]);
    }

    public function show(Request $request, mixed $reservation): Response
    {
        $admin = $this->admin($request->user('admin'));
        $model = Reservation::query()
            ->where('booking_reference', (string) $reservation)
            ->firstOrFail();
        abort_unless($this->policy->viewByAdmin($admin, $model), 403);

        return Inertia::render('admin/reservations/show', [
            'reservation' => $this->data->detail($model, 'admin'),
            'canManageFulfillment' => $admin->hasPermission('operations.manage') || $admin->hasPermission('bookings.manage'),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function correctFulfillment(Request $request, Reservation $reservation): RedirectResponse
    {
        $admin = $this->admin($request->user('admin'));
        abort_unless($admin->hasPermission('operations.manage') || $admin->hasPermission('bookings.manage'), 403);

        $validated = $request->validate([
            'action' => [
                'required',
                'string',
                Rule::in([
                    'confirm_no_show',
                    'overturn_no_show',
                    'flag_review_required',
                    'clear_review_required',
                    'reverse_check_in',
                    'reverse_check_out',
                    'override_check_in',
                    'override_check_out',
                ]),
            ],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->fulfillment->adminCorrectFulfillment(
            reservation: $reservation,
            admin: $admin,
            action: (string) $validated['action'],
            reason: (string) $validated['reason'],
            notes: $validated['notes'] ?? null,
        );

        return back()->with('status', "Fulfillment correction ({$validated['action']}) recorded for {$reservation->booking_reference}.");
    }

    /**
     * @param  LengthAwarePaginator<int, Reservation>  $paginator
     * @return array<string, mixed>
     */
    private function pagination(LengthAwarePaginator $paginator): array
    {
        return [
            'data' => collect($paginator->items())
                ->map(fn (Reservation $reservation): array => $this->data->summary($reservation, 'admin'))
                ->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    /** @return list<array{value: string, label: string}> */
    private function fulfillmentStatusOptions(): array
    {
        return array_map(
            static fn (ReservationFulfillmentStatus $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
            ],
            ReservationFulfillmentStatus::cases(),
        );
    }

    /** @return list<array{value: string, label: string}> */
    private function statusOptions(): array
    {
        return array_map(
            static fn (ReservationStatus $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
            ],
            ReservationStatus::cases(),
        );
    }

    private function admin(mixed $admin): Admin
    {
        abort_unless($admin instanceof Admin, 401);

        return $admin;
    }
}
