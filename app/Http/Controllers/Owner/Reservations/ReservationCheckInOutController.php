<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner\Reservations;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\Reservation;
use App\Services\Reservations\ReservationFulfillmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReservationCheckInOutController extends Controller
{
    public function __construct(
        private readonly ReservationFulfillmentService $fulfillment,
    ) {}

    public function approveEarlyCheckIn(Request $request, string $reservation): RedirectResponse
    {
        $owner = $this->owner($request->user('owner'));
        $res = $this->ownedReservation($owner, $reservation);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->fulfillment->approveEarlyCheckIn(
            reservation: $res,
            actorType: 'owner',
            actorId: $owner->id,
            notes: $validated['notes'] ?? null,
        );

        return back()->with('status', "Early check-in approved for {$res->booking_reference}. Guest must still be checked in upon arrival.");
    }

    public function checkIn(Request $request, string $reservation): RedirectResponse
    {
        $owner = $this->owner($request->user('owner'));
        $res = $this->ownedReservation($owner, $reservation);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $result = $this->fulfillment->confirmCheckIn(
            reservation: $res,
            actorType: 'owner',
            actorId: $owner->id,
            notes: $validated['notes'] ?? null,
            idempotencyKey: $validated['idempotency_key'] ?? $request->header('Idempotency-Key'),
        );

        $message = $result['replayed']
            ? "Check-in for {$res->booking_reference} was already recorded."
            : "Guest for booking {$res->booking_reference} marked as checked in.";

        return back()->with('status', $message);
    }

    public function checkOut(Request $request, string $reservation): RedirectResponse
    {
        $owner = $this->owner($request->user('owner'));
        $res = $this->ownedReservation($owner, $reservation);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
            'departure_reason' => ['nullable', 'string', 'max:1000'],
            'is_early_departure' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $result = $this->fulfillment->confirmCheckOut(
            reservation: $res,
            actorType: 'owner',
            actorId: $owner->id,
            notes: $validated['notes'] ?? null,
            departureReason: $validated['departure_reason'] ?? null,
            isEarlyDepartureFlag: (bool) ($validated['is_early_departure'] ?? false),
            idempotencyKey: $validated['idempotency_key'] ?? $request->header('Idempotency-Key'),
        );

        $updated = $result['reservation'];
        $message = match (true) {
            $result['replayed'] => "Check-out for {$updated->booking_reference} was already recorded.",
            $updated->early_departure => "Early departure for booking {$updated->booking_reference} recorded cleanly.",
            default => "Guest for booking {$updated->booking_reference} marked as checked out.",
        };

        return back()->with('status', $message);
    }

    public function reportNoShow(Request $request, string $reservation): RedirectResponse
    {
        $owner = $this->owner($request->user('owner'));
        $res = $this->ownedReservation($owner, $reservation);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $result = $this->fulfillment->reportNoShow(
            reservation: $res,
            actorType: 'owner',
            actorId: $owner->id,
            reason: (string) $validated['reason'],
            idempotencyKey: $validated['idempotency_key'] ?? $request->header('Idempotency-Key'),
        );

        $message = $result['replayed']
            ? "No-show report for {$res->booking_reference} was already recorded."
            : "No-show reported for {$res->booking_reference} and queued for operations review.";

        return back()->with('status', $message);
    }

    private function owner(mixed $owner): Owner
    {
        abort_unless($owner instanceof Owner, 401);

        return $owner;
    }

    private function ownedReservation(Owner $owner, string $reference): Reservation
    {
        return Reservation::query()
            ->where('booking_reference', $reference)
            ->whereHas('property', static fn ($property) => $property->where('owner_id', $owner->id))
            ->firstOrFail();
    }
}
