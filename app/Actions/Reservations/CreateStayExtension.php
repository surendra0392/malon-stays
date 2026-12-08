<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Enums\ReservationExtensionStatus;
use App\Models\PlatformSetting;
use App\Models\Property;
use App\Models\PropertyRoom;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\User;
use App\Services\Financial\CommissionCalculationService;
use App\Services\Protection\CancellationPolicyService;
use App\Services\Reservations\StayExtensionEligibilityService;
use App\Services\Reservations\StayExtensionQuoteService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CreateStayExtension
{
    public function __construct(
        private readonly StayExtensionEligibilityService $eligibility,
        private readonly StayExtensionQuoteService $quoteService,
        private readonly CancellationPolicyService $policyService,
        private readonly CommissionCalculationService $commissionService,
    ) {}

    /**
     * Create an authoritative awaiting-payment stay extension hold under Property -> Reservation locking.
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(Reservation $reservation, User $user, array $data): ReservationExtension
    {
        $token = (string) ($data['submission_token'] ?? '');
        if ($token === '') {
            $token = (string) Str::uuid();
        }

        $existing = ReservationExtension::query()
            ->where('user_id', $user->id)
            ->where('submission_token', $token)
            ->first();

        if ($existing instanceof ReservationExtension) {
            return $existing;
        }

        $durationType = (string) ($data['duration_type'] ?? '');
        $expectedTotalMinor = isset($data['expected_total_amount_minor'])
            ? (int) $data['expected_total_amount_minor']
            : null;
        $quoteHash = isset($data['quote_hash']) && is_string($data['quote_hash']) && trim($data['quote_hash']) !== ''
            ? trim($data['quote_hash'])
            : null;

        try {
            return DB::transaction(function () use (
                $reservation,
                $user,
                $token,
                $durationType,
                $expectedTotalMinor,
                $quoteHash,
            ): ReservationExtension {
                $existingInTx = ReservationExtension::query()
                    ->where('user_id', $user->id)
                    ->where('submission_token', $token)
                    ->lockForUpdate()
                    ->first();

                if ($existingInTx instanceof ReservationExtension) {
                    return $existingInTx;
                }

                // Canonical lock order: Property -> RoomType -> Reservation -> Rooms (id ASC)
                Property::query()->whereKey($reservation->property_id)->lockForUpdate()->firstOrFail();
                PropertyRoomType::query()->where('property_id', $reservation->property_id)
                    ->whereKey($reservation->property_room_type_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedReservation = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                $lockedReservation->load(['allocations.room', 'property', 'roomType', 'successfulPayment']);

                $allocatedRoomIds = $lockedReservation->allocations
                    ->pluck('property_room_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
                sort($allocatedRoomIds);

                if ($allocatedRoomIds !== []) {
                    PropertyRoom::query()
                        ->where('property_id', $lockedReservation->property_id)
                        ->whereIn('id', $allocatedRoomIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                }

                $eval = $this->eligibility->evaluate($lockedReservation, $user);
                if (! $eval['eligible']) {
                    throw ValidationException::withMessages([
                        'extension' => (string) ($eval['reason'] ?? 'This reservation is not eligible for stay extension.'),
                    ]);
                }

                try {
                    $quote = $this->quoteService->quotePackage($lockedReservation, $durationType, $user);
                } catch (InvalidArgumentException $e) {
                    throw ValidationException::withMessages([
                        'duration_type' => $e->getMessage(),
                    ]);
                }

                $totalMinor = (int) $quote['total_amount_minor'];
                if ($totalMinor < 100) {
                    throw ValidationException::withMessages([
                        'total_amount_minor' => 'Extension amount must be at least ₹1.00 for online payment processing.',
                    ]);
                }

                if ($expectedTotalMinor !== null && $expectedTotalMinor !== $totalMinor) {
                    throw ValidationException::withMessages([
                        'expected_total_amount_minor' => 'The extension price has changed since your quote was generated. Please review the refreshed quote and try again.',
                    ]);
                }

                if ($quoteHash !== null && ! hash_equals((string) $quote['quote_hash'], $quoteHash)) {
                    throw ValidationException::withMessages([
                        'quote_hash' => 'Your quote details have changed or expired. Please review the updated pricing and dates before continuing.',
                    ]);
                }

                $nextSeq = ((int) ReservationExtension::query()
                    ->where('reservation_id', $lockedReservation->id)
                    ->max('sequence_number')) + 1;

                $now = CarbonImmutable::now();
                $expiryMinutes = (int) (PlatformSetting::get('timings.checkout_expiry_minutes') ?? config('malon.payments.checkout_expiry_minutes', 15));
                $reference = 'EXT-'.$now->setTimezone('Asia/Kolkata')->format('Ymd').'-'.substr(strtoupper(Str::ulid()->toBase32()), -8);

                $roomSnapshot = $lockedReservation->allocations->map(static fn ($alloc): array => [
                    'property_room_id' => (int) $alloc->property_room_id,
                    'room_number' => (string) $alloc->room->room_number,
                    'allocated_quantity' => (int) $alloc->allocated_quantity,
                ])->values()->all();

                $policySnapshot = $this->policyService->snapshotForReservation();
                $food = $quote['food_inclusions'];

                $extension = new ReservationExtension;
                $extension->forceFill([
                    'extension_reference' => $reference,
                    'reservation_id' => $lockedReservation->id,
                    'user_id' => $user->id,
                    'property_id' => $lockedReservation->property_id,
                    'property_room_type_id' => $lockedReservation->property_room_type_id,
                    'sequence_number' => $nextSeq,
                    'submission_token' => $token,
                    'status' => ReservationExtensionStatus::AwaitingPayment->value,
                    'previous_checkout_date' => $quote['previous_checkout_date'],
                    'new_checkout_date' => $quote['new_checkout_date'],
                    'duration_type' => $quote['duration_type'],
                    'duration_quantity' => 1,
                    'additional_days' => (int) $quote['additional_days'],
                    'quantity' => (int) $quote['quantity'],
                    'guest_count' => (int) $quote['guest_count'],
                    'quantity_basis' => $quote['quantity_basis'],
                    'rate_unit' => $quote['rate_unit'],
                    'currency_code' => $quote['currency_code'],
                    'unit_rate_minor' => (int) $quote['unit_rate_minor'],
                    'total_amount_minor' => $totalMinor,
                    'snapshot_food_provided' => (bool) $food['food_provided'],
                    'snapshot_breakfast_included' => (bool) $food['breakfast_included'],
                    'snapshot_lunch_included' => (bool) $food['lunch_included'],
                    'snapshot_dinner_included' => (bool) $food['dinner_included'],
                    'food_differs_from_original' => (bool) $food['differs_from_original'],
                    'cancellation_policy_version' => $policySnapshot['version'] ?? null,
                    'cancellation_policy_snapshot' => $policySnapshot,
                    'allocated_room_snapshot' => $roomSnapshot,
                    'payment_deadline_at' => $now->addMinutes($expiryMinutes),
                    'metadata' => [
                        'quote_hash' => $quote['quote_hash'],
                        'original_reservation_checkout_date' => $lockedReservation->checkout_date->toDateString(),
                    ],
                ])->save();

                $extension->setRelation('property', $lockedReservation->property);
                $this->commissionService->snapshotCommissionOnExtension($extension);

                return $extension->fresh() ?? $extension;
            }, 3);
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                $raced = ReservationExtension::query()
                    ->where('user_id', $user->id)
                    ->where('submission_token', $token)
                    ->first();

                if ($raced instanceof ReservationExtension) {
                    return $raced;
                }
            }

            throw $e;
        }
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return $e->getCode() === '23000'
            || str_contains($e->getMessage(), 'unique')
            || str_contains($e->getMessage(), 'UNIQUE');
    }
}
