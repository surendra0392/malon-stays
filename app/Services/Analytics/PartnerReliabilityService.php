<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Enums\CaseCategory;
use App\Enums\CaseFaultAttribution;
use App\Enums\RelocationStatus;
use App\Enums\RelocationSubsidyStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReviewStatus;
use App\Models\City;
use App\Models\CustomerProtectionCase;
use App\Models\PlatformRelocationSubsidy;
use App\Models\Property;
use App\Models\PropertyRatingSummary;
use App\Models\PropertyReview;
use App\Models\Reservation;
use App\Models\ReservationFulfillmentEvent;
use App\Models\ReservationRelocation;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PartnerReliabilityService
{
    public function __construct(
        private readonly StayTimingPolicy $timing,
        private readonly PartnerAnalyticsService $analytics,
    ) {}

    /**
     * Platform-wide administrative reliability index per property and owner rollup.
     * Uses factual counts and verified fulfillment evidence only (no arbitrary scores or automated penalties).
     *
     * @return array{
     *     filters: array<string, mixed>,
     *     platform_totals: array<string, int|float|string|null>,
     *     properties: list<array<string, mixed>>,
     *     owners: list<array<string, mixed>>,
     *     cities: Collection<int, City>,
     * }
     */
    public function buildAdminOverview(
        string $range = 'last_30_days',
        ?string $customFrom = null,
        ?string $customTo = null,
        ?int $cityId = null,
        ?string $search = null,
        bool $incidentsOnly = false,
    ): array {
        $period = $this->analytics->resolveDateRange($range, $customFrom, $customTo);

        $propertyQuery = Property::query()
            ->with([
                'owner:id,name,email,status',
                'city:id,name,slug,state',
                'ratingSummary:property_id,published_review_count,average_rating,cleanliness_average,food_average',
            ])
            ->when($cityId !== null, static fn (Builder $q) => $q->where('city_id', $cityId))
            ->when($search !== null && trim($search) !== '', function (Builder $q) use ($search): void {
                $like = '%'.addcslashes(trim($search), '\\%_').'%';
                $q->where(static function (Builder $inner) use ($like): void {
                    $inner->where('name', 'like', $like)
                        ->orWhere('property_reference', 'like', $like)
                        ->orWhereHas('owner', static fn (Builder $oq) => $oq->where('name', 'like', $like)->orWhere('email', 'like', $like));
                });
            });

        $properties = $propertyQuery->orderBy('name')->get([
            'id',
            'owner_id',
            'city_id',
            'property_reference',
            'name',
            'slug',
            'status',
            'is_verified',
            'booking_eligible',
            'suspended_reason',
        ]);

        /** @var list<int> $propertyIds */
        $propertyIds = array_values(array_map('intval', $properties->pluck('id')->all()));

        $metricsByProperty = $this->aggregatePropertyMetrics($propertyIds, $period);
        $ratingSummariesByProperty = PropertyRatingSummary::query()
            ->whereIn('property_id', $propertyIds)
            ->get(['property_id', 'published_review_count', 'average_rating', 'food_average'])
            ->keyBy('property_id');

        $propertyRows = [];
        $ownerBuckets = [];

        foreach ($properties as $property) {
            $m = $metricsByProperty[$property->id] ?? $this->zeroMetrics();

            $hasSignal = $m['confirmed_partner_failures'] > 0
                || $m['unresolved_cases'] > 0
                || $m['partner_caused_relocations'] > 0
                || $m['pending_fulfillment_reviews'] > 0
                || $m['assessed_bookings'] > 0;

            if ($incidentsOnly && ! ($m['confirmed_partner_failures'] > 0 || $m['unresolved_cases'] > 0 || $m['partner_caused_relocations'] > 0 || $m['pending_fulfillment_reviews'] > 0)) {
                continue;
            }

            if (! $incidentsOnly && ! $hasSignal && ! $property->is_verified && $search === null) {
                continue;
            }

            $ratingSummary = $ratingSummariesByProperty->get($property->id);
            $reviewCount = $ratingSummary instanceof PropertyRatingSummary ? (int) $ratingSummary->published_review_count : 0;

            $row = [
                'property_id' => $property->id,
                'property_reference' => $property->property_reference,
                'property_name' => $property->name,
                'slug' => $property->slug,
                'status' => $property->status->value,
                'status_label' => $property->status->label(),
                'is_verified' => (bool) $property->is_verified,
                'booking_eligible' => (bool) $property->booking_eligible,
                'suspended_reason' => $property->suspended_reason,
                'city' => ['id' => $property->city->id, 'name' => $property->city->name],
                'owner' => [
                    'id' => $property->owner->id,
                    'name' => $property->owner->name,
                    'email' => $property->owner->email,
                    'status' => $property->owner->status->value,
                ],
                'published_review_count' => $reviewCount,
                'average_rating' => $ratingSummary instanceof PropertyRatingSummary && $reviewCount > 0 ? (float) $ratingSummary->average_rating : null,
                'food_average' => $ratingSummary instanceof PropertyRatingSummary && $reviewCount > 0 ? (float) $ratingSummary->food_average : null,
                ...$m,
            ];

            $propertyRows[] = $row;

            $oid = $property->owner->id;
            if (! isset($ownerBuckets[$oid])) {
                $ownerBuckets[$oid] = [
                    'owner_id' => $oid,
                    'owner_name' => $property->owner->name,
                    'owner_email' => $property->owner->email,
                    'owner_status' => $property->owner->status->value,
                    'property_count' => 0,
                    'assessed_bookings' => 0,
                    'verified_honored_stays' => 0,
                    'legacy_unrecorded_stays' => 0,
                    'confirmed_partner_failures' => 0,
                    'unresolved_cases' => 0,
                    'partner_caused_relocations' => 0,
                    'customer_cancellations' => 0,
                    'confirmed_customer_no_shows' => 0,
                ];
            }
            $ownerBuckets[$oid]['property_count']++;
            $ownerBuckets[$oid]['assessed_bookings'] += $m['assessed_bookings'];
            $ownerBuckets[$oid]['verified_honored_stays'] += $m['verified_honored_stays'];
            $ownerBuckets[$oid]['legacy_unrecorded_stays'] += $m['legacy_unrecorded_stays'];
            $ownerBuckets[$oid]['confirmed_partner_failures'] += $m['confirmed_partner_failures'];
            $ownerBuckets[$oid]['unresolved_cases'] += $m['unresolved_cases'];
            $ownerBuckets[$oid]['partner_caused_relocations'] += $m['partner_caused_relocations'];
            $ownerBuckets[$oid]['customer_cancellations'] += $m['customer_cancellations'];
            $ownerBuckets[$oid]['confirmed_customer_no_shows'] += $m['confirmed_customer_no_shows'];
        }

        // Prioritize properties requiring operational attention: confirmed failures, unresolved cases, relocations, then assessed volume
        usort($propertyRows, static function (array $a, array $b): int {
            return [$b['confirmed_partner_failures'], $b['unresolved_cases'], $b['partner_caused_relocations'], $b['assessed_bookings']]
                <=> [$a['confirmed_partner_failures'], $a['unresolved_cases'], $a['partner_caused_relocations'], $a['assessed_bookings']];
        });

        // Owner rollups use numerator/denominator totals (NEVER unweighted averaging of property percentages)
        $ownerRows = [];
        foreach ($ownerBuckets as $bucket) {
            $assessed = (int) $bucket['assessed_bookings'];
            $legacy = (int) $bucket['legacy_unrecorded_stays'];
            $honored = (int) $bucket['verified_honored_stays'];
            $denominator = max(0, $assessed - $legacy);
            $rate = $denominator > 0 ? round(($honored / $denominator) * 100, 1) : null;

            $ownerRows[] = [
                'owner_id' => (int) $bucket['owner_id'],
                'owner_name' => (string) $bucket['owner_name'],
                'owner_email' => (string) $bucket['owner_email'],
                'owner_status' => (string) $bucket['owner_status'],
                'property_count' => (int) $bucket['property_count'],
                'assessed_bookings' => $assessed,
                'verified_honored_stays' => $honored,
                'legacy_unrecorded_stays' => $legacy,
                'confirmed_partner_failures' => (int) $bucket['confirmed_partner_failures'],
                'unresolved_cases' => (int) $bucket['unresolved_cases'],
                'partner_caused_relocations' => (int) $bucket['partner_caused_relocations'],
                'customer_cancellations' => (int) $bucket['customer_cancellations'],
                'confirmed_customer_no_shows' => (int) $bucket['confirmed_customer_no_shows'],
                'reliable_outcome_denominator' => $denominator,
                'honored_rate_percent' => $rate,
                'honored_rate_display' => $rate !== null
                    ? sprintf('%.1f%% (%d/%d)', $rate, $honored, $denominator)
                    : 'Insufficient data',
            ];
        }

        usort($ownerRows, static fn (array $a, array $b): int => [
            $b['confirmed_partner_failures'],
            $b['unresolved_cases'],
            $b['assessed_bookings'],
        ] <=> [
            $a['confirmed_partner_failures'],
            $a['unresolved_cases'],
            $a['assessed_bookings'],
        ]);

        $totals = $this->computePlatformTotals($propertyRows);

        return [
            'filters' => [
                'range' => $period['range'],
                'label' => $period['label'],
                'from' => $period['from'],
                'to' => $period['to'],
                'city_id' => $cityId,
                'search' => $search,
                'incidents_only' => $incidentsOnly,
            ],
            'platform_totals' => $totals,
            'properties' => $propertyRows,
            'owners' => $ownerRows,
            'cities' => City::query()->orderBy('name')->get(['id', 'name', 'state']),
        ];
    }

    /**
     * Detailed property reliability evidence panel for Admin Property Detail (`admin/properties/show.tsx`).
     *
     * @return array<string, mixed>
     */
    public function buildPropertyDetailReport(Property $property, string $range = 'last_30_days', ?string $customFrom = null, ?string $customTo = null): array
    {
        $period = $this->analytics->resolveDateRange($range, $customFrom, $customTo);
        $metrics = $this->aggregatePropertyMetrics([$property->id], $period)[$property->id] ?? $this->zeroMetrics();

        $ratingSummary = PropertyRatingSummary::query()
            ->where('property_id', $property->id)
            ->first();
        $publishedCount = $ratingSummary instanceof PropertyRatingSummary ? (int) $ratingSummary->published_review_count : 0;

        $recentCases = CustomerProtectionCase::query()
            ->where('property_id', $property->id)
            ->with(['reservation:id,booking_reference,check_in_date,checkout_date,effective_checkout_date', 'faultVerifiedByAdmin:id,name'])
            ->latest('created_at')
            ->take(10)
            ->get()
            ->map(static fn (CustomerProtectionCase $case): array => [
                'id' => $case->id,
                'case_reference' => $case->case_reference,
                'booking_reference' => $case->reservation->booking_reference,
                'category' => $case->category->value,
                'category_label' => $case->category->label(),
                'status' => $case->status->value,
                'status_label' => $case->status->label(),
                'priority' => $case->priority->value,
                'priority_label' => $case->priority->label(),
                'fault_attribution' => $case->fault_attribution->value,
                'fault_attribution_label' => $case->fault_attribution->label(),
                'fault_verified_by' => $case->faultVerifiedByAdmin?->name,
                'fault_verified_at' => $case->fault_verified_at?->setTimezone('Asia/Kolkata')->format('d M Y, H:i'),
                'created_at' => $case->created_at->setTimezone('Asia/Kolkata')->format('d M Y, H:i'),
            ])
            ->values()
            ->all();

        $recentPartnerCancellations = Reservation::query()
            ->where('property_id', $property->id)
            ->where('status', ReservationStatus::Cancelled->value)
            ->whereNotNull('cancelled_by_owner_id')
            ->whereNull('cancelled_by_user_id')
            ->latest('cancelled_at')
            ->take(10)
            ->get(['id', 'booking_reference', 'check_in_date', 'checkout_date', 'effective_checkout_date', 'confirmed_at', 'cancelled_at', 'cancellation_reason'])
            ->map(static fn (Reservation $r): array => [
                'id' => $r->id,
                'booking_reference' => $r->booking_reference,
                'stay_dates' => $r->check_in_date->format('d M Y').' – '.$r->effectiveCheckoutDate()->format('d M Y'),
                'was_confirmed' => $r->confirmed_at !== null,
                'cancelled_at' => $r->cancelled_at?->setTimezone('Asia/Kolkata')->format('d M Y, H:i'),
                'reason' => $r->cancellation_reason,
            ])
            ->values()
            ->all();

        $recentRelocations = ReservationRelocation::query()
            ->whereHas('sourceReservation', static fn (Builder $q) => $q->where('property_id', $property->id))
            ->with([
                'sourceReservation:id,booking_reference,cancelled_by_owner_id,cancelled_by_user_id',
                'destinationProperty:id,name',
                'case:id,case_reference,category,fault_attribution',
            ])
            ->latest('created_at')
            ->take(10)
            ->get()
            ->map(function (ReservationRelocation $reloc): array {
                $isPartnerCaused = $this->isRelocationPartnerCaused($reloc);

                return [
                    'id' => $reloc->id,
                    'status' => $reloc->status->value,
                    'status_label' => $reloc->status->label(),
                    'source_booking_reference' => $reloc->sourceReservation->booking_reference,
                    'destination_property_name' => $reloc->destinationProperty->name,
                    'case_reference' => $reloc->case?->case_reference,
                    'is_partner_caused' => $isPartnerCaused,
                    'attribution_label' => $this->relocationAttributionLabel($reloc),
                    'created_at' => $reloc->created_at->setTimezone('Asia/Kolkata')->format('d M Y, H:i'),
                ];
            })
            ->values()
            ->all();

        $recentReviews = PropertyReview::query()
            ->where('property_id', $property->id)
            ->where('status', ReviewStatus::Published->value)
            ->with(['reservation:id,booking_reference'])
            ->latest('published_at')
            ->take(5)
            ->get(['id', 'reservation_id', 'customer_display_name', 'overall_rating', 'food_quality_rating', 'cleanliness_rating', 'title', 'published_at'])
            ->map(static fn (PropertyReview $rev): array => [
                'id' => $rev->id,
                'booking_reference' => $rev->reservation->booking_reference,
                'customer_display_name' => $rev->customer_display_name,
                'overall_rating' => (int) $rev->overall_rating,
                'food_quality_rating' => $rev->food_quality_rating,
                'cleanliness_rating' => $rev->cleanliness_rating,
                'title' => $rev->title,
                'published_at' => $rev->published_at?->setTimezone('Asia/Kolkata')->format('d M Y'),
            ])
            ->values()
            ->all();

        return [
            'period' => [
                'range' => $period['range'],
                'label' => $period['label'],
                'from' => $period['from'],
                'to' => $period['to'],
            ],
            'metrics' => $metrics,
            'rating_summary' => [
                'published_review_count' => $publishedCount,
                'average_rating' => $publishedCount > 0 ? (float) $ratingSummary->average_rating : null,
                'cleanliness_average' => $publishedCount > 0 ? (float) $ratingSummary->cleanliness_average : null,
                'food_average' => $publishedCount > 0 ? (float) $ratingSummary->food_average : null,
                'communication_average' => $publishedCount > 0 ? (float) $ratingSummary->communication_average : null,
                'value_average' => $publishedCount > 0 ? (float) $ratingSummary->value_average : null,
            ],
            'recent_cases' => $recentCases,
            'recent_partner_cancellations' => $recentPartnerCancellations,
            'recent_relocations' => $recentRelocations,
            'recent_reviews' => $recentReviews,
        ];
    }

    /**
     * Compact factual reliability summary for the main Admin Dashboard.
     *
     * @param  array<string, mixed>  $period
     * @return array<string, int>
     */
    public function buildAdminDashboardSummary(array $period, ?int $cityId = null): array
    {
        /** @var list<int> $propertyIds */
        $propertyIds = array_values(array_map('intval', Property::query()
            ->when($cityId !== null, static fn (Builder $q) => $q->where('city_id', $cityId))
            ->pluck('id')
            ->all()));

        if ($propertyIds === []) {
            return [
                'partner_cancelled_confirmed_stays' => 0,
                'confirmed_partner_failure_cases' => 0,
                'unresolved_or_unverified_cases' => 0,
                'pending_no_show_reviews' => 0,
                'partner_caused_relocations' => 0,
                'properties_with_confirmed_incidents' => 0,
            ];
        }

        $metrics = $this->aggregatePropertyMetrics($propertyIds, $period);

        $partnerCancelled = 0;
        $confirmedCases = 0;
        $unresolvedCases = 0;
        $pendingNoShow = 0;
        $partnerRelocs = 0;
        $propsWithIncidents = 0;

        foreach ($metrics as $m) {
            $partnerCancelled += $m['partner_cancelled_count'];
            $confirmedCases += $m['confirmed_partner_failure_cases'];
            $unresolvedCases += $m['unresolved_cases'];
            $pendingNoShow += $m['pending_no_show_reviews'];
            $partnerRelocs += $m['partner_caused_relocations'];
            if ($m['confirmed_partner_failures'] > 0) {
                $propsWithIncidents++;
            }
        }

        return [
            'partner_cancelled_confirmed_stays' => $partnerCancelled,
            'confirmed_partner_failure_cases' => $confirmedCases,
            'unresolved_or_unverified_cases' => $unresolvedCases,
            'pending_no_show_reviews' => $pendingNoShow,
            'partner_caused_relocations' => $partnerRelocs,
            'properties_with_confirmed_incidents' => $propsWithIncidents,
        ];
    }

    /**
     * Aggregate factual reliability cohorts cleanly across multiple properties without fan-out joins.
     *
     * @param  list<int>  $propertyIds
     * @param  array<string, mixed>  $period
     * @return array<int, array<string, int|float|string|null>>
     */
    public function aggregatePropertyMetrics(array $propertyIds, array $period): array
    {
        if ($propertyIds === []) {
            return [];
        }

        $tz = $this->timing->timezone();
        $today = CarbonImmutable::now($tz)->toDateString();
        $from = $period['from'];
        $to = $period['to'];
        $startUtc = $period['start_utc'];
        $endUtc = $period['end_utc'];

        $result = [];
        foreach ($propertyIds as $pid) {
            $result[(int) $pid] = $this->zeroMetrics();
        }

        // 1. Reservations in assessment window (based on stay checkout window or confirmation/cancellation in period)
        // Assessed bookings = Confirmed stays past checkout OR with recorded terminal attendance/no-show, PLUS partner-cancelled confirmed stays, PLUS accepted relocations on source.
        // Customer cancellations & confirmed customer no-shows are isolated explicitly and NEVER counted as partner failures.
        $reservations = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where(static function (Builder $q) use ($from, $to, $startUtc, $endUtc): void {
                $q->where(static function (Builder $sq) use ($from, $to): void {
                    $sq->where('status', ReservationStatus::Confirmed->value)
                        ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) >= ?', [$from])
                        ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) <= ?', [$to]);
                })->orWhere(static function (Builder $sq) use ($startUtc, $endUtc): void {
                    $sq->where('status', ReservationStatus::Cancelled->value)
                        ->whereNotNull('confirmed_at')
                        ->whereRaw('COALESCE(cancelled_at, updated_at) BETWEEN ? AND ?', [$startUtc, $endUtc]);
                });
            })
            ->get([
                'id',
                'property_id',
                'status',
                'fulfillment_status',
                'check_in_date',
                'checkout_date',
                'effective_checkout_date',
                'confirmed_at',
                'cancelled_at',
                'cancelled_by_user_id',
                'cancelled_by_owner_id',
                'checked_in_at',
                'checked_out_at',
                'no_show_reported_at',
                'no_show_confirmed_at',
            ]);

        $partnerFailedReservationIds = [];

        // Also include accepted relocations on source properties so source relocation failure is captured cleanly
        $relocations = ReservationRelocation::query()
            ->whereHas('sourceReservation', static fn (Builder $q) => $q->whereIn('property_id', $propertyIds))
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->with([
                'sourceReservation:id,property_id,cancelled_by_owner_id,cancelled_by_user_id',
                'case:id,fault_attribution,category',
            ])
            ->get();

        $subsidiesByRelocSource = PlatformRelocationSubsidy::query()
            ->whereHas('sourceReservation', static fn (Builder $q) => $q->whereIn('property_id', $propertyIds))
            ->where('status', RelocationSubsidyStatus::Funded->value)
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->get(['source_reservation_id', 'subsidy_amount_minor'])
            ->groupBy('source_reservation_id');

        $acceptedRelocSourceIds = [];
        foreach ($relocations as $reloc) {
            $srcPropId = (int) $reloc->sourceReservation->property_id;
            if (! isset($result[$srcPropId])) {
                continue;
            }
            if ($reloc->status === RelocationStatus::Accepted) {
                $result[$srcPropId]['total_relocations']++;
                $acceptedRelocSourceIds[(int) $reloc->source_reservation_id] = true;
            }
            if ($this->isRelocationPartnerCaused($reloc) && $reloc->status === RelocationStatus::Accepted) {
                $result[$srcPropId]['partner_caused_relocations']++;
                $partnerFailedReservationIds[$srcPropId][(int) $reloc->source_reservation_id] = true;
            }
            $subsidies = $subsidiesByRelocSource->get($reloc->source_reservation_id);
            if ($subsidies !== null && $reloc->status === RelocationStatus::Accepted) {
                $result[$srcPropId]['relocation_subsidy_minor'] += (int) $subsidies->sum('subsidy_amount_minor');
            }
        }

        foreach ($reservations as $res) {
            $pid = (int) $res->property_id;
            if (! isset($result[$pid])) {
                continue;
            }

            if ($res->status === ReservationStatus::Cancelled) {
                if ($res->cancelled_by_user_id !== null && $res->cancelled_by_owner_id === null) {
                    $result[$pid]['customer_cancellations']++;
                } elseif ($res->cancelled_by_owner_id !== null && $res->cancelled_by_user_id === null) {
                    $result[$pid]['partner_cancelled_count']++;
                    $result[$pid]['assessed_bookings']++;
                    $partnerFailedReservationIds[$pid][$res->id] = true;
                } elseif (isset($acceptedRelocSourceIds[$res->id])) {
                    $result[$pid]['assessed_bookings']++;
                }

                continue;
            }

            // Confirmed stays
            $hasTerminalOutcome = $res->checked_in_at !== null
                || $res->checked_out_at !== null
                || ($res->fulfillment_status === ReservationFulfillmentStatus::NoShow && $res->no_show_confirmed_at !== null);
            $hasConcluded = $res->effectiveCheckoutDate()->toDateString() < $today;

            if (! $hasTerminalOutcome && ! $hasConcluded) {
                continue;
            }

            if ($res->no_show_reported_at !== null && $res->no_show_confirmed_at === null) {
                $result[$pid]['pending_no_show_reviews']++;
                $result[$pid]['pending_fulfillment_reviews']++;

                continue;
            }

            if ($res->fulfillment_status === ReservationFulfillmentStatus::ReviewRequired) {
                $result[$pid]['pending_fulfillment_reviews']++;

                continue;
            }

            // Confirmed customer no-show is NEVER a partner failure and excluded from honored vs failed numerator
            if ($res->fulfillment_status === ReservationFulfillmentStatus::NoShow && $res->no_show_confirmed_at !== null) {
                $result[$pid]['confirmed_customer_no_shows']++;

                continue;
            }

            $result[$pid]['assessed_bookings']++;

            if ($res->checked_in_at !== null || $res->checked_out_at !== null || in_array($res->fulfillment_status, [ReservationFulfillmentStatus::CheckedIn, ReservationFulfillmentStatus::CheckedOut], true)) {
                $result[$pid]['verified_honored_stays']++;
            } elseif ($res->fulfillment_status === null && $res->no_show_reported_at === null && $hasConcluded) {
                $result[$pid]['legacy_unrecorded_stays']++;
            }
        }

        // 2. Customer protection cases in period — strictly distinguish PartnerConfirmed vs Unresolved/Unverified!
        $cases = CustomerProtectionCase::query()
            ->whereIn('property_id', $propertyIds)
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->get(['id', 'property_id', 'reservation_id', 'category', 'status', 'fault_attribution']);

        foreach ($cases as $case) {
            $pid = (int) $case->property_id;
            if (! isset($result[$pid])) {
                continue;
            }

            $attr = $case->fault_attribution ?? CaseFaultAttribution::Unassessed;

            if (! $case->status->isTerminal()) {
                $result[$pid]['unresolved_cases']++;
            }

            if ($attr === CaseFaultAttribution::PartnerConfirmed) {
                $result[$pid]['confirmed_partner_failure_cases']++;
                $partnerFailedReservationIds[$pid][(int) $case->reservation_id] = true;

                if ($case->category === CaseCategory::FoodNotProvided) {
                    $result[$pid]['confirmed_food_complaints']++;
                }
                if (in_array($case->category, [CaseCategory::PropertyUnavailable, CaseCategory::PropertyMismatch, CaseCategory::RoomMismatch, CaseCategory::FulfillmentDispute], true)) {
                    $result[$pid]['confirmed_accommodation_failures']++;
                }
            }
        }

        // 3. Overturned no-show audit signals (context metric only, does NOT auto-count as confirmed failure)
        $overturnedEvents = ReservationFulfillmentEvent::query()
            ->where('event_type', 'admin_overturn_no_show')
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->whereHas('reservation', static fn (Builder $q) => $q->whereIn('property_id', $propertyIds))
            ->with('reservation:id,property_id')
            ->get(['id', 'reservation_id']);

        foreach ($overturnedEvents as $ev) {
            $pid = (int) $ev->reservation->property_id;
            if (isset($result[$pid])) {
                $result[$pid]['overturned_no_shows']++;
            }
        }

        // 4. Finalize deduplicated confirmed_partner_failures & honored rate denominator
        foreach ($result as $pid => &$m) {
            $m['confirmed_partner_failures'] = isset($partnerFailedReservationIds[$pid])
                ? count($partnerFailedReservationIds[$pid])
                : 0;

            $denominator = max(0, $m['assessed_bookings'] - $m['legacy_unrecorded_stays']);
            $m['reliable_outcome_denominator'] = $denominator;
            $rate = $denominator > 0 ? round(($m['verified_honored_stays'] / $denominator) * 100, 1) : null;
            $m['honored_rate_percent'] = $rate;
            $m['honored_rate_display'] = $rate !== null
                ? sprintf('%.1f%% (%d/%d)', $rate, $m['verified_honored_stays'], $denominator)
                : 'Insufficient data';
        }
        unset($m);

        return $result;
    }

    private function isRelocationPartnerCaused(ReservationRelocation $reloc): bool
    {
        if ($reloc->fault_attribution === CaseFaultAttribution::PartnerConfirmed) {
            return true;
        }
        if ($reloc->fault_attribution !== null && $reloc->fault_attribution !== CaseFaultAttribution::Unassessed) {
            return false;
        }
        if ($reloc->case?->fault_attribution === CaseFaultAttribution::PartnerConfirmed) {
            return true;
        }
        $src = $reloc->sourceReservation;

        return $src->cancelled_by_owner_id !== null && $src->cancelled_by_user_id === null;
    }

    private function relocationAttributionLabel(ReservationRelocation $reloc): string
    {
        if ($reloc->fault_attribution !== null) {
            return $reloc->fault_attribution->label();
        }
        if ($reloc->case?->fault_attribution !== null) {
            return $reloc->case->fault_attribution->label();
        }
        if ($reloc->sourceReservation->cancelled_by_owner_id !== null && $reloc->sourceReservation->cancelled_by_user_id === null) {
            return 'Confirmed Partner Cancellation';
        }

        return 'Unassessed / Historical Relocation';
    }

    /**
     * @param  list<array<string, mixed>>  $propertyRows
     * @return array<string, int|float|string|null>
     */
    private function computePlatformTotals(array $propertyRows): array
    {
        $totals = [
            'properties_monitored' => count($propertyRows),
            'assessed_bookings' => 0,
            'verified_honored_stays' => 0,
            'legacy_unrecorded_stays' => 0,
            'reliable_outcome_denominator' => 0,
            'honored_rate_percent' => null,
            'honored_rate_display' => 'Insufficient data',
            'confirmed_partner_failures' => 0,
            'partner_cancelled_count' => 0,
            'unresolved_cases' => 0,
            'partner_caused_relocations' => 0,
            'relocation_subsidy_minor' => 0,
            'pending_fulfillment_reviews' => 0,
            'properties_with_confirmed_incidents' => 0,
        ];

        foreach ($propertyRows as $row) {
            $totals['assessed_bookings'] += (int) $row['assessed_bookings'];
            $totals['verified_honored_stays'] += (int) $row['verified_honored_stays'];
            $totals['legacy_unrecorded_stays'] += (int) $row['legacy_unrecorded_stays'];
            $totals['confirmed_partner_failures'] += (int) $row['confirmed_partner_failures'];
            $totals['partner_cancelled_count'] += (int) $row['partner_cancelled_count'];
            $totals['unresolved_cases'] += (int) $row['unresolved_cases'];
            $totals['partner_caused_relocations'] += (int) $row['partner_caused_relocations'];
            $totals['relocation_subsidy_minor'] += (int) $row['relocation_subsidy_minor'];
            $totals['pending_fulfillment_reviews'] += (int) $row['pending_fulfillment_reviews'];
            if ((int) $row['confirmed_partner_failures'] > 0) {
                $totals['properties_with_confirmed_incidents']++;
            }
        }

        $denominator = max(0, $totals['assessed_bookings'] - $totals['legacy_unrecorded_stays']);
        $rate = $denominator > 0 ? round(($totals['verified_honored_stays'] / $denominator) * 100, 1) : null;
        $totals['reliable_outcome_denominator'] = $denominator;
        $totals['honored_rate_percent'] = $rate;
        $totals['honored_rate_display'] = $rate !== null
            ? sprintf('%.1f%% (%d/%d)', $rate, $totals['verified_honored_stays'], $denominator)
            : 'Insufficient data';

        return $totals;
    }

    /**
     * @return array<string, int|float|string|null>
     */
    private function zeroMetrics(): array
    {
        return [
            'assessed_bookings' => 0,
            'verified_honored_stays' => 0,
            'legacy_unrecorded_stays' => 0,
            'reliable_outcome_denominator' => 0,
            'honored_rate_percent' => null,
            'honored_rate_display' => 'Insufficient data',
            'confirmed_partner_failures' => 0,
            'partner_cancelled_count' => 0,
            'confirmed_partner_failure_cases' => 0,
            'confirmed_accommodation_failures' => 0,
            'confirmed_food_complaints' => 0,
            'unresolved_cases' => 0,
            'total_relocations' => 0,
            'partner_caused_relocations' => 0,
            'relocation_subsidy_minor' => 0,
            'pending_no_show_reviews' => 0,
            'pending_fulfillment_reviews' => 0,
            'overturned_no_shows' => 0,
            'customer_cancellations' => 0,
            'confirmed_customer_no_shows' => 0,
        ];
    }
}
