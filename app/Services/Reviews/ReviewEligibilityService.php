<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\RelocationStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\ReservationRelocation;
use App\Models\User;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;

class ReviewEligibilityService
{
    public function __construct(
        private readonly StayTimingPolicy $stayTiming,
    ) {}

    public function checkEligibility(Reservation $reservation, ?User $user = null): ReviewEligibilityResult
    {
        // 1. Authenticated customer ownership check
        if ($user !== null && (int) $reservation->user_id !== (int) $user->id) {
            return ReviewEligibilityResult::ineligible('Reservation does not belong to the authenticated customer.');
        }

        // 2. Already reviewed check (1 review per reservation)
        if ($reservation->review()->exists()) {
            return ReviewEligibilityResult::ineligible('A review has already been submitted for this reservation.');
        }

        // 3. Terminal or non-confirmed status check
        if (in_array($reservation->status, [ReservationStatus::Cancelled, ReservationStatus::Expired], true)) {
            return ReviewEligibilityResult::ineligible("Reservation is {$reservation->status->label()} and cannot be reviewed.");
        }

        // 4. Payment verification: verified non-fully-refunded captured payment is mandatory
        $hasActiveCapturedPayment = $reservation->payments()
            ->whereIn('status', [PaymentStatus::Captured, PaymentStatus::PartiallyRefunded])
            ->exists();

        $totalCapturedMinor = (int) $reservation->payments()
            ->whereIn('status', [
                PaymentStatus::Captured,
                PaymentStatus::RefundPending,
                PaymentStatus::PartiallyRefunded,
                PaymentStatus::Refunded,
            ])
            ->sum('amount_minor');

        if ($totalCapturedMinor <= 0 && ! $hasActiveCapturedPayment) {
            return ReviewEligibilityResult::ineligible('A verified captured payment is required to submit a review.');
        }

        $processedRefundMinor = (int) $reservation->refunds()
            ->where('status', RefundStatus::Processed)
            ->sum('amount_minor');

        if ($processedRefundMinor >= max($totalCapturedMinor, $reservation->combinedTotalAmountMinor()) || ! $hasActiveCapturedPayment) {
            return ReviewEligibilityResult::ineligible('Fully refunded or refunded reservations are not eligible for stay reviews.');
        }

        if ($reservation->status !== ReservationStatus::Confirmed) {
            return ReviewEligibilityResult::ineligible('Only confirmed reservations are eligible for a stay review.');
        }

        if ($reservation->fulfillment_status === ReservationFulfillmentStatus::NoShow && $reservation->no_show_confirmed_at !== null) {
            return ReviewEligibilityResult::ineligible('Confirmed no-show reservations are not eligible for a stay review.');
        }

        // 5. Relocation source check: original reservation cancelled via accepted relocation is ineligible
        $isSourceRelocation = ReservationRelocation::query()
            ->where('source_reservation_id', $reservation->id)
            ->where('status', RelocationStatus::Accepted)
            ->exists();

        if ($isSourceRelocation) {
            return ReviewEligibilityResult::ineligible('Original booking cancelled due to accepted alternative relocation is not eligible for accommodation review.');
        }

        // 6. Effective checkout time evaluation using canonical StayTimingPolicy (08:00 AM Asia/Kolkata)
        $tz = $this->stayTiming->timezone();
        $now = CarbonImmutable::now($tz);
        $checkoutTime = $this->stayTiming->getStandardCheckOutTime();
        $effectiveCheckout = $reservation->effectiveCheckoutDate();
        $checkoutDateTime = CarbonImmutable::parse(
            $effectiveCheckout->toDateString().' '.$checkoutTime,
            $tz
        );

        if ($now->lt($checkoutDateTime)) {
            return ReviewEligibilityResult::ineligible(
                "Review is available after scheduled checkout at {$checkoutTime} on {$effectiveCheckout->format('d M Y')}.",
                $checkoutDateTime
            );
        }

        // 7. Submission window check (default 30 days post-checkout)
        $windowDays = (int) config('malon.reviews.submission_window_days', 30);
        $windowDeadline = $checkoutDateTime->addDays($windowDays);

        if ($now->gt($windowDeadline)) {
            return ReviewEligibilityResult::ineligible(
                "The {$windowDays}-day review submission window has expired for this reservation.",
                $checkoutDateTime
            );
        }

        $daysRemaining = (int) max(0, $now->diffInDays($windowDeadline, false));

        return ReviewEligibilityResult::eligible(
            checkoutDateTime: $checkoutDateTime,
            windowDeadline: $windowDeadline,
            daysRemaining: $daysRemaining,
        );
    }
}
