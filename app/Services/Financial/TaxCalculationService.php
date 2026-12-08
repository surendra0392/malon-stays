<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\Enums\PaymentPurpose;
use App\Enums\RefundStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationStatus;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationRefund;
use App\Models\TaxConfiguration;
use Carbon\CarbonImmutable;

class TaxCalculationService
{
    /**
     * @return array{
     *     tds_rate_bps: int,
     *     tds_amount_minor: int,
     *     tcs_rate_bps: int,
     *     tcs_amount_minor: int,
     *     is_section_9_5_applicable: bool,
     *     is_tax_review_required: bool,
     *     tax_review_reason: string|null,
     * }
     */
    public function evaluateTaxes(
        Owner $owner,
        ?OwnerFinancialProfile $profile,
        int $grossAmountMinor,
        CarbonImmutable $date,
        ?int $excludeReservationId = null,
        ?int $excludeExtensionId = null,
    ): array {
        $reviewRequired = $this->isTaxReviewRequired($owner, $profile);
        $reviewReason = null;

        if ($reviewRequired) {
            $reviewReason = 'Partner tax profile is incomplete, unverified, or pending accountant classification.';
        }

        $dateStr = $date->toDateString();

        // 1. Check approved Income-tax Act, 2025 Section 393(1) withholding rule (0.10% / 10 bps default)
        $tdsConfig = TaxConfiguration::query()
            ->where('code', 'ITA_2025_SEC_393')
            ->where('is_approved', true)
            ->where('effective_from', '<=', $dateStr)
            ->where(function ($query) use ($dateStr): void {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>=', $dateStr);
            })
            ->first();

        $tdsRateBps = 0;
        $tdsAmountMinor = 0;

        $hasVerifiedPan = $profile?->pan_verified_at !== null && ! blank($profile?->pan_number);

        $constitution = strtolower(trim((string) $profile?->business_constitution));
        $isIndividualOrHuf = in_array(
            $constitution,
            ['individual', 'proprietorship', 'sole proprietorship', 'huf'],
            true,
        );

        // Order-level exemption requires explicit CA approval reference, approved order, and verified PAN.
        // Blanket bypass without PAN verification or for non-individual entities is strictly disallowed.
        $isOrderExempt = $tdsConfig instanceof TaxConfiguration
            && $tdsConfig->is_exempt
            && $tdsConfig->is_approved
            && ! blank($tdsConfig->ca_approval_reference)
            && $hasVerifiedPan;

        $threshold = (int) config('malon.settlements.tds_individual_huf_threshold_minor', 50000000); // INR 5,00,000 threshold
        $cumulativeFySales = $this->getCumulativeFinancialYearSales($owner, $date, $excludeReservationId, $excludeExtensionId);
        $projectedFySales = $cumulativeFySales + $grossAmountMinor;

        // Individual/HUF statutory exemption applies only if PAN is verified and cumulative FY turnover <= threshold
        $isStatutoryExempt = $isIndividualOrHuf
            && $hasVerifiedPan
            && $projectedFySales <= $threshold;

        $exempt = $isOrderExempt || $isStatutoryExempt;

        if (! $exempt) {
            $tdsRateBps = $tdsConfig instanceof TaxConfiguration
                ? $tdsConfig->rate_bps
                : (int) config('malon.settlements.default_tds_rate_bps', 10); // 10 bps = 0.10%
            $tdsAmountMinor = (int) round(($grossAmountMinor * $tdsRateBps) / 10000);
        }

        // 2. Section 9(5) CGST Act classification
        $isSection95 = $profile?->supplier_legal_classification === 'unregistered'
            && ! ($profile?->gst_registered ?? false);

        // 3. GST TCS Section 52
        $tcsRateBps = 0;
        $tcsAmountMinor = 0;
        if (! $isSection95 && ($profile?->gst_registered ?? false)) {
            $tcsConfig = TaxConfiguration::query()
                ->where('code', 'GST_TCS_SEC_52')
                ->where('is_approved', true)
                ->where('effective_from', '<=', $dateStr)
                ->where(function ($query) use ($dateStr): void {
                    $query->whereNull('effective_until')
                        ->orWhere('effective_until', '>=', $dateStr);
                })
                ->first();

            if ($tcsConfig instanceof TaxConfiguration && ! $tcsConfig->is_exempt) {
                $tcsRateBps = $tcsConfig->rate_bps;
                $tcsAmountMinor = (int) round(($grossAmountMinor * $tcsRateBps) / 10000);
            }
        }

        return [
            'tds_rate_bps' => $tdsRateBps,
            'tds_amount_minor' => $tdsAmountMinor,
            'tcs_rate_bps' => $tcsRateBps,
            'tcs_amount_minor' => $tcsAmountMinor,
            'is_section_9_5_applicable' => $isSection95,
            'is_tax_review_required' => $reviewRequired,
            'tax_review_reason' => $reviewReason,
        ];
    }

    public function isTaxReviewRequired(Owner $owner, ?OwnerFinancialProfile $profile): bool
    {
        if ($profile === null) {
            return true;
        }

        if (blank($profile->pan_number) || $profile->pan_verified_at === null) {
            return true;
        }

        if (blank($profile->supplier_legal_classification)) {
            return true;
        }

        if ($profile->gst_registered && blank($profile->gstin)) {
            return true;
        }

        return false;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function getFinancialYearBounds(CarbonImmutable $date): array
    {
        $year = $date->year;
        if ($date->month < 4) {
            $fyStart = CarbonImmutable::create($year - 1, 4, 1, 0, 0, 0, $date->getTimezone());
            $fyEnd = CarbonImmutable::create($year, 3, 31, 23, 59, 59, $date->getTimezone());
        } else {
            $fyStart = CarbonImmutable::create($year, 4, 1, 0, 0, 0, $date->getTimezone());
            $fyEnd = CarbonImmutable::create($year + 1, 3, 31, 23, 59, 59, $date->getTimezone());
        }

        return [$fyStart, $fyEnd];
    }

    public function getCumulativeFinancialYearSales(
        Owner $owner,
        CarbonImmutable $date,
        ?int $excludeReservationId = null,
        ?int $excludeExtensionId = null,
    ): int {
        [$fyStart, $fyEnd] = $this->getFinancialYearBounds($date);
        $fyStartUtc = $fyStart->utc()->toDateTimeString();
        $fyEndUtc = $fyEnd->utc()->toDateTimeString();

        $propertyIds = $owner->properties()->pluck('id');
        if ($propertyIds->isEmpty()) {
            return 0;
        }

        // Section 393(1) withholding applies at time of credit or payment.
        // For reservations, payment is captured/credited at confirmed_at (with created_at fallback for legacy records).
        // Cancelled bookings are excluded, and processed refunds are subtracted to prevent turnover inflation.
        $reservationQuery = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed)
            ->when($excludeReservationId !== null, fn ($q) => $q->where('id', '!=', $excludeReservationId))
            ->where(function ($query) use ($fyStartUtc, $fyEndUtc): void {
                $query->whereBetween('confirmed_at', [$fyStartUtc, $fyEndUtc])
                    ->orWhere(function ($q) use ($fyStartUtc, $fyEndUtc): void {
                        $q->whereNull('confirmed_at')
                            ->whereBetween('created_at', [$fyStartUtc, $fyEndUtc]);
                    });
            });

        $grossResSales = (int) $reservationQuery->sum('total_amount_minor');
        $reservationIds = (clone $reservationQuery)->pluck('id');

        $extensionQuery = ReservationExtension::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationExtensionStatus::Confirmed->value)
            ->when($excludeExtensionId !== null, fn ($q) => $q->where('id', '!=', $excludeExtensionId))
            ->whereBetween('confirmed_at', [$fyStartUtc, $fyEndUtc]);

        $grossExtSales = (int) $extensionQuery->sum('total_amount_minor');
        $extensionIds = (clone $extensionQuery)->pluck('id');

        $processedResRefunds = 0;
        if ($reservationIds->isNotEmpty()) {
            $processedResRefunds = (int) ReservationRefund::query()
                ->whereIn('reservation_id', $reservationIds)
                ->where('status', RefundStatus::Processed)
                ->whereHas('payment', static fn ($q) => $q->where('payment_purpose', PaymentPurpose::InitialBooking->value))
                ->sum('amount_minor');
        }

        $processedExtRefunds = 0;
        if ($extensionIds->isNotEmpty()) {
            $processedExtRefunds = (int) ReservationRefund::query()
                ->where('status', RefundStatus::Processed)
                ->whereHas('payment', static fn ($q) => $q->whereIn('reservation_extension_id', $extensionIds))
                ->sum('amount_minor');
        }

        return max(0, ($grossResSales + $grossExtSales) - ($processedResRefunds + $processedExtRefunds));
    }
}
