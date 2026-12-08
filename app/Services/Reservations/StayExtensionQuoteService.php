<?php

declare(strict_types=1);

namespace App\Services\Reservations;

use App\Enums\ReservationQuantityBasis;
use App\Models\Property;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Protection\CancellationPolicyService;
use App\Services\ReservationAvailabilityService;
use App\Services\ReservationPricingService;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

class StayExtensionQuoteService
{
    /** @var list<string> */
    public const SUPPORTED_PACKAGES = ['daily', 'weekly', 'monthly'];

    public function __construct(
        private readonly StayExtensionEligibilityService $eligibility,
        private readonly StayTimingPolicy $timing,
        private readonly ReservationPricingService $pricing,
        private readonly ReservationAvailabilityService $availability,
        private readonly CancellationPolicyService $policyService,
    ) {}

    /**
     * Return eligibility, active hold, and all supported extension packages with authoritative prices & availability.
     *
     * @return array<string, mixed>
     */
    public function getOptions(Reservation $reservation, ?User $actingUser = null): array
    {
        $eval = $this->eligibility->evaluate($reservation, $actingUser);
        $currentCheckout = $reservation->effectiveCheckoutDate();
        $checkoutTime = $this->timing->getStandardCheckOutTime();
        $tz = $this->timing->timezone();

        $packages = [];
        $canQuotePackages = $eval['eligible'] || $eval['reason_code'] === 'pending_extension_exists';

        if ($canQuotePackages) {
            $excludingExtensionId = $eval['reason_code'] === 'pending_extension_exists'
                ? $eval['active_extension']?->id
                : null;
            foreach (self::SUPPORTED_PACKAGES as $durationType) {
                $packages[] = $this->buildPackageOption($reservation, $durationType, $excludingExtensionId);
            }
        }

        return [
            'eligible' => $eval['eligible'],
            'reason_code' => $eval['reason_code'],
            'reason' => $eval['reason'],
            'has_reconciliation_issue' => $eval['has_reconciliation_issue'],
            'active_extension' => $eval['active_extension'],
            'reservation_reference' => $reservation->booking_reference,
            'current_effective_checkout_date' => $currentCheckout->toDateString(),
            'current_effective_checkout_at' => CarbonImmutable::parse($currentCheckout->toDateString().' '.$checkoutTime, $tz)->toIso8601String(),
            'standard_check_out_time' => $checkoutTime,
            'timezone' => $tz,
            'quote_expires_at' => now()->addMinutes(10)->toIso8601String(),
            'packages' => $packages,
            'cancellation_policy' => $this->policyService->snapshotForReservation(),
        ];
    }

    /**
     * Authoritative quote for a single duration package ('daily', 'weekly', 'monthly').
     *
     * @return array<string, mixed>
     */
    public function quotePackage(
        Reservation $reservation,
        string $durationType,
        ?User $actingUser = null,
        ?int $excludingExtensionId = null,
    ): array {
        if (! in_array($durationType, self::SUPPORTED_PACKAGES, true)) {
            throw new InvalidArgumentException('Unsupported extension duration package. Choose daily, weekly, or monthly.');
        }

        $eval = $this->eligibility->evaluate($reservation, $actingUser);
        if (! $eval['eligible']) {
            throw new InvalidArgumentException((string) ($eval['reason'] ?? 'This reservation is not eligible for stay extension.'));
        }

        $option = $this->buildPackageOption($reservation, $durationType, $excludingExtensionId);
        if (! $option['available']) {
            throw new InvalidArgumentException((string) ($option['unavailable_reason'] ?? 'Your current accommodation is not available for the selected extension period. Your existing booking remains unchanged.'));
        }

        return $option;
    }

    public function buildQuoteHash(
        int $reservationId,
        string $previousCheckoutDate,
        string $durationType,
        string $newCheckoutDate,
        int $unitRateMinor,
        int $totalAmountMinor,
        bool $foodProvided,
        bool $breakfast,
        bool $lunch,
        bool $dinner,
    ): string {
        $payload = implode('|', [
            $reservationId,
            $previousCheckoutDate,
            $durationType,
            $newCheckoutDate,
            $unitRateMinor,
            $totalAmountMinor,
            $foodProvided ? '1' : '0',
            $breakfast ? '1' : '0',
            $lunch ? '1' : '0',
            $dinner ? '1' : '0',
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPackageOption(
        Reservation $reservation,
        string $durationType,
        ?int $excludingExtensionId = null,
    ): array {
        $reservation->loadMissing(['property', 'roomType', 'allocations.room']);
        /** @var PropertyRoomType $roomType */
        $roomType = $reservation->roomType;
        $property = $reservation->property;
        $previousCheckout = $reservation->effectiveCheckoutDate()->toDateString();

        $days = $this->timing->durationDays($durationType);
        $durationLabel = match ($durationType) {
            'weekly' => 'Weekly (+'.$days.' days)',
            'monthly' => 'Monthly (+'.$days.' days)',
            default => 'Daily (+'.$days.' day)',
        };

        try {
            $priced = $this->pricing->quote(
                $roomType,
                $previousCheckout,
                $durationType,
                1,
                (int) $reservation->quantity,
            );
        } catch (InvalidArgumentException $e) {
            return [
                'duration_type' => $durationType,
                'duration_label' => $durationLabel,
                'additional_days' => $days,
                'previous_checkout_date' => $previousCheckout,
                'new_checkout_date' => null,
                'new_checkout_at' => null,
                'unit_rate_minor' => null,
                'total_amount_minor' => null,
                'currency_code' => $reservation->currency_code,
                'available' => false,
                'unavailable_reason_code' => 'rate_not_configured',
                'unavailable_reason' => $e->getMessage(),
                'quote_hash' => null,
                'food_inclusions' => $this->foodSnapshot($reservation, $property),
            ];
        }

        $newCheckoutDate = (string) $priced['check_out_date'];
        $avail = $this->availability->extensionSameRoomAvailability(
            $reservation,
            $previousCheckout,
            $newCheckoutDate,
            excludingExtensionId: $excludingExtensionId,
        );

        $food = $this->foodSnapshot($reservation, $property);

        $quoteHash = $this->buildQuoteHash(
            $reservation->id,
            $previousCheckout,
            $durationType,
            $newCheckoutDate,
            (int) $priced['unit_rate_minor'],
            (int) $priced['total_amount_minor'],
            $food['food_provided'],
            $food['breakfast_included'],
            $food['lunch_included'],
            $food['dinner_included'],
        );

        return [
            'duration_type' => $durationType,
            'duration_label' => $durationLabel,
            'additional_days' => (int) $priced['total_stay_days'],
            'previous_checkout_date' => $previousCheckout,
            'new_checkout_date' => $newCheckoutDate,
            'new_checkout_at' => $priced['check_out_at'],
            'quantity' => (int) $priced['quantity'],
            'guest_count' => (int) $priced['guest_count'],
            'quantity_basis' => $priced['quantity_basis'],
            'quantity_basis_label' => ReservationQuantityBasis::from((string) $priced['quantity_basis'])->label(),
            'rate_unit' => $priced['rate_unit'],
            'unit_rate_minor' => (int) $priced['unit_rate_minor'],
            'total_amount_minor' => (int) $priced['total_amount_minor'],
            'currency_code' => (string) $priced['currency_code'],
            'available' => (bool) $avail['available'],
            'unavailable_reason_code' => $avail['reason_code'],
            'unavailable_reason' => $avail['reason'],
            'quote_hash' => $quoteHash,
            'food_inclusions' => $food,
        ];
    }

    /**
     * @return array{
     *     food_provided: bool,
     *     breakfast_included: bool,
     *     lunch_included: bool,
     *     dinner_included: bool,
     *     differs_from_original: bool,
     * }
     */
    private function foodSnapshot(Reservation $reservation, Property $property): array
    {
        $provided = (bool) $property->food_provided;
        $breakfast = $provided && (bool) $property->breakfast_included;
        $lunch = $provided && (bool) $property->lunch_included;
        $dinner = $provided && (bool) $property->dinner_included;

        $differs = $provided !== (bool) $reservation->snapshot_food_provided
            || $breakfast !== (bool) $reservation->snapshot_breakfast_included
            || $lunch !== (bool) $reservation->snapshot_lunch_included
            || $dinner !== (bool) $reservation->snapshot_dinner_included;

        return [
            'food_provided' => $provided,
            'breakfast_included' => $breakfast,
            'lunch_included' => $lunch,
            'dinner_included' => $dinner,
            'differs_from_original' => $differs,
        ];
    }
}
