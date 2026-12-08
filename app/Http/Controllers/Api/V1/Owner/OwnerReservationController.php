<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\ReservationResource;
use App\Models\Owner;
use App\Models\Property;
use App\Models\Reservation;
use App\Services\Reservations\ReservationFulfillmentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OwnerReservationController extends ApiController
{
    public function __construct(
        private readonly ReservationFulfillmentService $fulfillment,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $propertyIds = Property::query()->where('owner_id', $owner->id)->pluck('id');
        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();

        $query = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->with(['property.city', 'property.media', 'roomType', 'user.identityVerification', 'allocations.room', 'refunds'])
            ->latest('created_at');

        $validated = $request->validate([
            'stage' => ['nullable', Rule::in(['arrivals', 'in_house', 'departures', 'overdue', 'no_show', 'upcoming', 'past', 'cancelled'])],
            'property_id' => ['nullable', 'integer'],
        ]);

        if (! empty($validated['property_id'])) {
            $requestedPropertyId = (int) $validated['property_id'];
            if (! $propertyIds->contains($requestedPropertyId)) {
                return $this->error('You are not authorized to access reservations for the selected property.', 'FORBIDDEN', 403);
            }
            $query->where('property_id', $requestedPropertyId);
        }

        match ($validated['stage'] ?? null) {
            'arrivals' => $query
                ->where('status', ReservationStatus::Confirmed)
                ->whereNull('checked_in_at')
                ->whereNull('checked_out_at')
                ->where(function ($sub): void {
                    $sub->whereNull('fulfillment_status')
                        ->orWhere('fulfillment_status', '!=', ReservationFulfillmentStatus::NoShow->value);
                })
                ->whereDate('check_in_date', '<=', $today),
            'in_house' => $query
                ->where('status', ReservationStatus::Confirmed)
                ->whereNotNull('checked_in_at')
                ->whereNull('checked_out_at'),
            'departures' => $query
                ->where('status', ReservationStatus::Confirmed)
                ->whereNotNull('checked_in_at')
                ->whereNull('checked_out_at')
                ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) <= ?', [$today]),
            'overdue' => $query
                ->where('status', ReservationStatus::Confirmed)
                ->whereNull('checked_out_at')
                ->where(function ($sub) use ($today): void {
                    $sub->where(function ($arrival) use ($today): void {
                        $arrival->whereNull('checked_in_at')
                            ->where(function ($ns): void {
                                $ns->whereNull('fulfillment_status')
                                    ->orWhere('fulfillment_status', '!=', ReservationFulfillmentStatus::NoShow->value);
                            })
                            ->whereDate('check_in_date', '<', $today);
                    })->orWhere(function ($dep) use ($today): void {
                        $dep->whereNotNull('checked_in_at')
                            ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) < ?', [$today]);
                    });
                }),
            'no_show' => $query
                ->where('status', ReservationStatus::Confirmed)
                ->where('fulfillment_status', ReservationFulfillmentStatus::NoShow->value),
            'upcoming' => $query
                ->where('status', ReservationStatus::Confirmed)
                ->where(function ($sub): void {
                    $sub->whereNull('fulfillment_status')
                        ->orWhere('fulfillment_status', '!=', ReservationFulfillmentStatus::NoShow->value);
                })
                ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) >= ?', [$today]),
            'past' => $query
                ->where('status', ReservationStatus::Confirmed)
                ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) < ?', [$today]),
            'cancelled' => $query->whereIn('status', [ReservationStatus::Cancelled, ReservationStatus::Expired]),
            default => null,
        };

        if ($request->filled('status') && ! $request->filled('stage')) {
            $query->where('status', (string) $request->query('status'));
        }

        $perPage = max(1, min((int) ($request->query('per_page', 15)), 50));
        $paginated = $query->paginate($perPage);

        return $this->success(
            ReservationResource::collection($paginated->items()),
            'Partner reservations retrieved',
            200,
            [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'total' => $paginated->total(),
            ]
        );
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $reservation = Reservation::query()
            ->where('booking_reference', $reference)
            ->whereHas('property', fn ($p) => $p->where('owner_id', $owner->id))
            ->with(['property.city', 'property.media', 'roomType', 'user.identityVerification', 'payments.extension', 'refunds', 'allocations.room', 'extensions.payments'])
            ->first();

        if ($reservation === null) {
            return $this->error("Reservation '{$reference}' not found or unauthorized.", 'NOT_FOUND', 404);
        }

        return $this->success(new ReservationResource($reservation));
    }

    public function approveEarlyCheckIn(Request $request, string $reference): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $reservation = $this->findOwnerReservation($owner, $reference);
        if ($reservation === null) {
            return $this->error("Reservation '{$reference}' not found or unauthorized.", 'NOT_FOUND', 404);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->fulfillment->approveEarlyCheckIn(
                $reservation,
                'owner',
                $owner->id,
                $validated['notes'] ?? null,
            );
        } catch (ValidationException $e) {
            return $this->error($e->validator->errors()->first() ?: 'Unable to approve early check-in.', 'FULFILLMENT_VALIDATION_ERROR', 422);
        }

        return $this->success(
            new ReservationResource($this->reloadForResource($updated)),
            "Early check-in approved for booking {$updated->booking_reference}."
        );
    }

    public function checkIn(Request $request, string $reference): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $reservation = $this->findOwnerReservation($owner, $reference);
        if ($reservation === null) {
            return $this->error("Reservation '{$reference}' not found or unauthorized.", 'NOT_FOUND', 404);
        }

        if ($reservation->status !== ReservationStatus::Confirmed) {
            return $this->error('Only confirmed reservations can be checked in.', 'INVALID_STATUS', 422);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $idempotencyKey = $request->header('Idempotency-Key');

        try {
            $result = $this->fulfillment->confirmCheckIn(
                $reservation,
                'owner',
                $owner->id,
                $validated['notes'] ?? null,
                is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : null,
            );
        } catch (ValidationException $e) {
            return $this->error($e->validator->errors()->first() ?: 'Check-in rejected.', 'FULFILLMENT_VALIDATION_ERROR', 422);
        }

        $updated = $result['reservation'];

        return $this->success(
            new ReservationResource($this->reloadForResource($updated)),
            "Guest for booking {$updated->booking_reference} marked as checked in."
        );
    }

    public function checkOut(Request $request, string $reference): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $reservation = $this->findOwnerReservation($owner, $reference);
        if ($reservation === null) {
            return $this->error("Reservation '{$reference}' not found or unauthorized.", 'NOT_FOUND', 404);
        }

        if ($reservation->status !== ReservationStatus::Confirmed) {
            return $this->error('Only confirmed reservations can be checked out.', 'INVALID_STATUS', 422);
        }

        if ($reservation->checked_in_at === null) {
            return $this->error('Guest must be checked in before marking check-out.', 'NOT_CHECKED_IN', 422);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
            'departure_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $idempotencyKey = $request->header('Idempotency-Key');

        try {
            $result = $this->fulfillment->confirmCheckOut(
                $reservation,
                'owner',
                $owner->id,
                $validated['notes'] ?? null,
                $validated['departure_reason'] ?? null,
                false,
                is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : null,
            );
        } catch (ValidationException $e) {
            return $this->error($e->validator->errors()->first() ?: 'Check-out rejected.', 'FULFILLMENT_VALIDATION_ERROR', 422);
        }

        $updated = $result['reservation'];

        return $this->success(
            new ReservationResource($this->reloadForResource($updated)),
            "Guest for booking {$updated->booking_reference} marked as checked out."
        );
    }

    public function noShow(Request $request, string $reference): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $reservation = $this->findOwnerReservation($owner, $reference);
        if ($reservation === null) {
            return $this->error("Reservation '{$reference}' not found or unauthorized.", 'NOT_FOUND', 404);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $idempotencyKey = $request->header('Idempotency-Key');

        try {
            $result = $this->fulfillment->reportNoShow(
                $reservation,
                'owner',
                $owner->id,
                $validated['reason'],
                is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : null,
            );
        } catch (ValidationException $e) {
            return $this->error($e->validator->errors()->first() ?: 'No-show report rejected.', 'FULFILLMENT_VALIDATION_ERROR', 422);
        }

        $updated = $result['reservation'];

        return $this->success(
            new ReservationResource($this->reloadForResource($updated)),
            "Booking {$updated->booking_reference} no-show report submitted for operations review."
        );
    }

    private function findOwnerReservation(Owner $owner, string $reference): ?Reservation
    {
        return Reservation::query()
            ->where('booking_reference', $reference)
            ->whereHas('property', fn ($p) => $p->where('owner_id', $owner->id))
            ->with(['property.city', 'property.media', 'roomType', 'user.identityVerification', 'payments.extension', 'refunds', 'allocations.room', 'extensions.payments'])
            ->first();
    }

    private function reloadForResource(Reservation $reservation): Reservation
    {
        return $reservation->fresh(['property.city', 'property.media', 'roomType', 'user.identityVerification', 'payments.extension', 'refunds', 'allocations.room', 'extensions.payments']) ?? $reservation;
    }
}
