<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Enums\CaseStatus;
use App\Enums\CommissionAgreementStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\RelocationStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReviewResponseStatus;
use App\Enums\ReviewStatus;
use App\Enums\SettlementStatus;
use App\Models\CustomerProtectionCase;
use App\Models\Owner;
use App\Models\PartnerCommissionAgreement;
use App\Models\PartnerSettlementItem;
use App\Models\Property;
use App\Models\PropertyReview;
use App\Models\ProviderTransferReversal;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Models\ReservationRelocation;
use App\Services\Reservations\ReservationFulfillmentService;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PartnerAnalyticsService
{
    public const MAX_CUSTOM_DAYS = 366;

    /** @var list<string> */
    public const SUPPORTED_RANGES = [
        'today',
        'last_7_days',
        'last_30_days',
        'this_month',
        'last_month',
        'custom',
    ];

    public function __construct(
        private readonly StayTimingPolicy $timing,
        private readonly ReservationFulfillmentService $fulfillment,
    ) {}

    /**
     * Resolve business reporting date boundaries strictly in Asia/Kolkata (IST) and convert to UTC for timestamp queries.
     *
     * @return array{
     *     range: string,
     *     label: string,
     *     timezone: string,
     *     from: string,
     *     to: string,
     *     start_ist: CarbonImmutable,
     *     end_ist: CarbonImmutable,
     *     start_utc: CarbonImmutable,
     *     end_utc: CarbonImmutable,
     *     days: int,
     *     granularity: 'daily'|'weekly'|'monthly',
     * }
     */
    public function resolveDateRange(
        string $range = 'last_30_days',
        ?string $customFrom = null,
        ?string $customTo = null,
    ): array {
        $tz = $this->timing->timezone();
        $nowIst = CarbonImmutable::now($tz);
        $cleanRange = in_array($range, self::SUPPORTED_RANGES, true) ? $range : 'last_30_days';

        if ($cleanRange === 'custom') {
            $fromTrimmed = trim((string) $customFrom);
            $toTrimmed = trim((string) $customTo);

            $startParsed = $fromTrimmed !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $fromTrimmed, $tz) : false;
            $endParsed = $toTrimmed !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $toTrimmed, $tz) : false;

            if (! $startParsed instanceof CarbonImmutable || ! $endParsed instanceof CarbonImmutable) {
                throw ValidationException::withMessages([
                    'from' => 'Enter both valid start and end dates in YYYY-MM-DD format for a custom range.',
                ]);
            }

            $startIst = $startParsed->startOfDay();
            $endIst = $endParsed->endOfDay();

            if ($startIst->greaterThan($endIst)) {
                throw ValidationException::withMessages([
                    'to' => 'Select an end date on or after the start date.',
                ]);
            }

            $days = (int) $startIst->startOfDay()->diffInDays($endIst->startOfDay()) + 1;
            if ($days > self::MAX_CUSTOM_DAYS) {
                throw ValidationException::withMessages([
                    'to' => sprintf('Custom date ranges cannot exceed %d days.', self::MAX_CUSTOM_DAYS),
                ]);
            }

            $label = $startIst->format('d M Y').' – '.$endIst->format('d M Y');
        } else {
            [$startIst, $endIst, $label] = match ($cleanRange) {
                'today' => [$nowIst->startOfDay(), $nowIst->endOfDay(), 'Today (IST)'],
                'last_7_days' => [$nowIst->subDays(6)->startOfDay(), $nowIst->endOfDay(), 'Last 7 days'],
                'this_month' => [$nowIst->startOfMonth()->startOfDay(), $nowIst->endOfDay(), 'This month'],
                'last_month' => [
                    $nowIst->subMonthNoOverflow()->startOfMonth()->startOfDay(),
                    $nowIst->subMonthNoOverflow()->endOfMonth()->endOfDay(),
                    'Last month',
                ],
                default => [$nowIst->subDays(29)->startOfDay(), $nowIst->endOfDay(), 'Last 30 days'],
            };
            $days = (int) $startIst->startOfDay()->diffInDays($endIst->startOfDay()) + 1;
        }

        $granularity = match (true) {
            $days <= 31 => 'daily',
            $days <= 92 => 'weekly',
            default => 'monthly',
        };

        return [
            'range' => $cleanRange,
            'label' => $label,
            'timezone' => $tz,
            'from' => $startIst->toDateString(),
            'to' => $endIst->toDateString(),
            'start_ist' => $startIst,
            'end_ist' => $endIst,
            'start_utc' => $startIst->utc(),
            'end_utc' => $endIst->utc(),
            'days' => $days,
            'granularity' => $granularity,
        ];
    }

    /**
     * Validate and resolve property scope strictly owned by the authenticated partner.
     *
     * @return array{
     *     properties: Collection<int, Property>,
     *     scoped_ids: list<int>,
     *     selected_property_id: int|null,
     * }
     *
     * @throws AuthorizationException
     */
    public function resolveAuthorizedPropertyScope(Owner $owner, ?int $propertyId = null): array
    {
        $properties = $owner->properties()
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'status', 'is_verified']);

        $ownedIds = array_values($properties->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());

        if ($propertyId !== null) {
            if (! in_array($propertyId, $ownedIds, true)) {
                throw new AuthorizationException('You are not authorized to access analytics for the selected property.');
            }

            return [
                'properties' => $properties->toBase(),
                'scoped_ids' => [$propertyId],
                'selected_property_id' => $propertyId,
            ];
        }

        return [
            'properties' => $properties->toBase(),
            'scoped_ids' => $ownedIds,
            'selected_property_id' => null,
        ];
    }

    /**
     * Build complete partner operational, booking, trend, financial, and review analytics.
     *
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     */
    public function buildDashboardAnalytics(
        Owner $owner,
        string $range = 'last_30_days',
        ?int $propertyId = null,
        ?string $customFrom = null,
        ?string $customTo = null,
    ): array {
        $period = $this->resolveDateRange($range, $customFrom, $customTo);
        $scope = $this->resolveAuthorizedPropertyScope($owner, $propertyId);
        $propertyIds = $scope['scoped_ids'];

        $operations = $this->buildOperationsSnapshot($owner, $propertyIds, $scope['selected_property_id']);
        $bookingMetrics = $this->buildPeriodBookingMetrics($propertyIds, $period);
        $trend = $this->buildBookingTrend($propertyIds, $period);
        $financial = $this->buildFinancialSummary($owner, $propertyIds, $scope['selected_property_id'], $period);
        $propertyBreakdown = $this->buildPropertyBreakdown($scope['properties'], $propertyIds, $period);
        $ratingSummary = $this->buildWeightedRatingSummary($propertyIds);

        return [
            'filters' => [
                'range' => $period['range'],
                'label' => $period['label'],
                'timezone' => $period['timezone'],
                'from' => $period['from'],
                'to' => $period['to'],
                'days' => $period['days'],
                'granularity' => $period['granularity'],
                'property_id' => $scope['selected_property_id'],
            ],
            'properties' => $scope['properties']->map(static fn (Property $property): array => [
                'id' => $property->id,
                'name' => $property->name,
                'slug' => $property->slug,
                'status' => $property->status->value,
                'is_verified' => (bool) $property->is_verified,
            ])->values()->all(),
            'operations' => $operations,
            'booking_metrics' => $bookingMetrics,
            'trend' => $trend,
            'financial' => $financial,
            'property_breakdown' => $propertyBreakdown,
            'rating_summary' => $ratingSummary,
        ];
    }

    /**
     * Point-in-time operational summary aligned identically across Web and Mobile REST API v1.
     *
     * @param  list<int>  $propertyIds
     * @return array<string, int>
     */
    public function buildOperationsSnapshot(Owner $owner, array $propertyIds, ?int $selectedPropertyId = null): array
    {
        $tz = $this->timing->timezone();
        $nowIst = CarbonImmutable::now($tz);
        $today = $nowIst->toDateString();
        $todayStartUtc = $nowIst->startOfDay()->utc();
        $todayEndUtc = $nowIst->endOfDay()->utc();
        $upcomingEndDate = $nowIst->addDays(7)->toDateString();

        if ($propertyIds === []) {
            return $this->emptyOperationsSnapshot($owner);
        }

        $confirmedTodayBookings = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereRaw('COALESCE(confirmed_at, created_at) BETWEEN ? AND ?', [$todayStartUtc, $todayEndUtc])
            ->count();

        $awaitingPaymentCount = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::AwaitingPayment->value)
            ->count();

        $allConfirmedCount = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->count();

        // Single bounded query for currently open/active confirmed stays (not yet checked out)
        $openStays = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereNull('checked_out_at')
            ->withCount('allocations')
            ->get([
                'id',
                'property_id',
                'status',
                'fulfillment_status',
                'check_in_date',
                'checkout_date',
                'effective_checkout_date',
                'early_check_in_requested',
                'early_check_in_approved_at',
                'requested_arrival_time',
                'checked_in_at',
                'checked_out_at',
                'no_show_reported_at',
                'no_show_confirmed_at',
                'requires_refund_review',
            ]);

        $scheduledArrivalsToday = 0;
        $upcomingArrivalsFuture7d = 0;
        $upcomingCheckinsTotal = 0;
        $todayDepartures = 0;
        $inHouseGuests = 0;
        $activeReservations = 0;
        $overdueArrivals = 0;
        $overdueDepartures = 0;
        $unallocatedRooms = 0;
        $pendingEarlyCheckIns = 0;
        $fulfillmentReviewRequired = 0;

        foreach ($openStays as $stay) {
            $checkInStr = $stay->check_in_date->toDateString();
            $checkOutStr = $stay->effectiveCheckoutDate()->toDateString();
            $isReviewRequired = $stay->isFulfillmentReviewRequired();
            $hasNoShowReportOrConfirmed = $stay->no_show_reported_at !== null
                || $stay->fulfillment_status === ReservationFulfillmentStatus::NoShow;

            if ($isReviewRequired || ($stay->no_show_reported_at !== null && $stay->no_show_confirmed_at === null)) {
                $fulfillmentReviewRequired++;
            }

            if ($stay->checked_in_at !== null) {
                $inHouseGuests++;
                $scheduledCheckOutAt = $this->fulfillment->scheduledCheckOutAt($stay);
                if ($scheduledCheckOutAt->toDateString() <= $today) {
                    $todayDepartures++;
                }
                if ($nowIst->greaterThan($scheduledCheckOutAt)) {
                    $overdueDepartures++;
                }
                if (! $hasNoShowReportOrConfirmed && $checkOutStr >= $today) {
                    $activeReservations++;
                }

                continue;
            }

            // Not yet checked in and not checked out
            if ($hasNoShowReportOrConfirmed) {
                continue;
            }

            if (! $isReviewRequired && $checkOutStr >= $today) {
                $activeReservations++;
                if ((int) ($stay->allocations_count ?? 0) === 0 && $checkInStr >= $today) {
                    $unallocatedRooms++;
                }
                if ($stay->early_check_in_requested && $stay->early_check_in_approved_at === null && $checkInStr >= $today) {
                    $pendingEarlyCheckIns++;
                }
            }

            if (! $isReviewRequired) {
                $scheduledCheckInAt = $this->fulfillment->scheduledCheckInAt($stay);
                $scheduledCheckOutAt = $this->fulfillment->scheduledCheckOutAt($stay);

                if ($checkInStr === $today) {
                    $scheduledArrivalsToday++;
                    $upcomingCheckinsTotal++;
                    if ($nowIst->greaterThan($scheduledCheckInAt) && $nowIst->lessThan($scheduledCheckOutAt)) {
                        $overdueArrivals++;
                    }
                } elseif ($nowIst->greaterThan($scheduledCheckInAt) && $nowIst->lessThan($scheduledCheckOutAt)) {
                    $overdueArrivals++;
                } elseif ($checkInStr > $today && $checkInStr <= $upcomingEndDate) {
                    $upcomingArrivalsFuture7d++;
                    $upcomingCheckinsTotal++;
                }
            }
        }

        // Preserve Today's Arrivals = scheduled today (not checked in) + currently overdue active stays (excludes legacy past stays!)
        $todayArrivals = $scheduledArrivalsToday + $overdueArrivals;

        $noShowsCount = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->where(static function (Builder $q): void {
                $q->where('fulfillment_status', ReservationFulfillmentStatus::NoShow->value)
                    ->orWhereNotNull('no_show_reported_at');
            })
            ->count();

        $pendingReviews = PropertyReview::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReviewStatus::Published->value)
            ->whereDoesntHave('response', static function (Builder $q): void {
                $q->whereIn('status', [
                    ReviewResponseStatus::Published->value,
                    ReviewResponseStatus::PendingModeration->value,
                ]);
            })
            ->count();

        $openComplaints = CustomerProtectionCase::query()
            ->where('owner_id', $owner->id)
            ->when($selectedPropertyId !== null, static fn (Builder $q) => $q->where('property_id', $selectedPropertyId))
            ->whereNotIn('status', [CaseStatus::Resolved->value, CaseStatus::Closed->value])
            ->count();

        $pendingRelocationOffers = ReservationRelocation::query()
            ->where('destination_owner_id', $owner->id)
            ->when($selectedPropertyId !== null, static fn (Builder $q) => $q->where('destination_property_id', $selectedPropertyId))
            ->where('status', RelocationStatus::Draft->value)
            ->where('offer_expires_at', '>', now())
            ->count();

        $pendingCommissionAgreements = PartnerCommissionAgreement::query()
            ->where('owner_id', $owner->id)
            ->when($selectedPropertyId !== null, static fn (Builder $q) => $q->where(static function (Builder $inner) use ($selectedPropertyId): void {
                $inner->whereNull('property_id')->orWhere('property_id', $selectedPropertyId);
            }))
            ->where('status', CommissionAgreementStatus::PendingAcceptance->value)
            ->count();

        return [
            'confirmed_today_bookings' => $confirmedTodayBookings,
            'scheduled_arrivals_today' => $scheduledArrivalsToday,
            'today_arrivals' => $todayArrivals,
            'upcoming_arrivals_future_7d' => $upcomingArrivalsFuture7d,
            'upcoming_checkins_7_days' => $upcomingCheckinsTotal,
            'today_departures' => $todayDepartures,
            'in_house_guests' => $inHouseGuests,
            'active_reservations' => $activeReservations,
            'overdue_arrivals' => $overdueArrivals,
            'overdue_departures' => $overdueDepartures,
            'no_shows' => $noShowsCount,
            'awaiting_payment' => $awaitingPaymentCount,
            'confirmed_stays_total' => $allConfirmedCount,
            'unallocated_rooms' => $unallocatedRooms,
            'pending_early_check_ins' => $pendingEarlyCheckIns,
            'pending_relocation_offers' => $pendingRelocationOffers,
            'fulfillment_review_required' => $fulfillmentReviewRequired,
            'pending_reviews' => $pendingReviews,
            'open_complaints' => $openComplaints,
            'pending_commission_agreements' => $pendingCommissionAgreements,
        ];
    }

    /**
     * Authoritative booking performance metrics scoped cleanly to the requested IST period.
     *
     * @param  list<int>  $propertyIds
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    public function buildPeriodBookingMetrics(array $propertyIds, array $period): array
    {
        if ($propertyIds === []) {
            return [
                'confirmed_bookings' => 0,
                'confirmed_extensions_count' => 0,
                'upcoming_bookings' => 0,
                'completed_stays' => 0,
                'legacy_unrecorded_stays' => 0,
                'cancelled_after_confirmation' => 0,
                'customer_cancelled_count' => 0,
                'partner_cancelled_count' => 0,
                'other_cancelled_count' => 0,
                'abandoned_or_expired_attempts' => 0,
                'confirmed_no_shows' => 0,
                'duration_mix' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0],
                'date_basis_note' => 'Confirmed bookings use payment confirmation date (Asia/Kolkata); completed stays reflect checkouts scheduled within the selected period.',
            ];
        }

        $tz = $period['timezone'];
        $today = CarbonImmutable::now($tz)->toDateString();
        $startUtc = $period['start_utc'];
        $endUtc = $period['end_utc'];
        $from = $period['from'];
        $to = $period['to'];

        // Confirmed bookings + duration mix (confirmed within reporting range)
        $confirmedAgg = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereRaw('COALESCE(confirmed_at, created_at) BETWEEN ? AND ?', [$startUtc, $endUtc])
            ->selectRaw(
                'COUNT(*) as confirmed_bookings, '.
                "COALESCE(SUM(CASE WHEN duration_type = 'daily' THEN 1 ELSE 0 END), 0) as daily_count, ".
                "COALESCE(SUM(CASE WHEN duration_type = 'weekly' THEN 1 ELSE 0 END), 0) as weekly_count, ".
                "COALESCE(SUM(CASE WHEN duration_type = 'monthly' THEN 1 ELSE 0 END), 0) as monthly_count"
            )
            ->first();

        // Currently upcoming confirmed bookings (future arrival after today, not yet checked in/out/no-show)
        $upcomingBookings = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereDate('check_in_date', '>', $today)
            ->whereNull('checked_in_at')
            ->whereNull('checked_out_at')
            ->whereNull('no_show_reported_at')
            ->where(static function (Builder $q): void {
                $q->whereNull('fulfillment_status')
                    ->orWhereNotIn('fulfillment_status', [
                        ReservationFulfillmentStatus::NoShow->value,
                        ReservationFulfillmentStatus::ReviewRequired->value,
                    ]);
            })
            ->count();

        // Stays concluding in selected period: distinguish verified completed stays from legacy unrecorded outcomes
        $concludedStaysAgg = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) >= ?', [$from])
            ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) <= ?', [$to])
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN fulfillment_status = ? AND checked_out_at IS NOT NULL THEN 1 ELSE 0 END), 0) as completed_stays, '.
                'COALESCE(SUM(CASE WHEN fulfillment_status IS NULL AND checked_in_at IS NULL AND checked_out_at IS NULL AND no_show_reported_at IS NULL AND COALESCE(effective_checkout_date, checkout_date) < ? THEN 1 ELSE 0 END), 0) as legacy_unrecorded_stays, '.
                'COALESCE(SUM(CASE WHEN fulfillment_status = ? AND no_show_confirmed_at IS NOT NULL THEN 1 ELSE 0 END), 0) as confirmed_no_shows',
                [
                    ReservationFulfillmentStatus::CheckedOut->value,
                    $today,
                    ReservationFulfillmentStatus::NoShow->value,
                ]
            )
            ->first();

        $confirmedExtensionsCount = ReservationExtension::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationExtensionStatus::Confirmed->value)
            ->whereBetween('confirmed_at', [$startUtc, $endUtc])
            ->count();

        // Confirmed stays subsequently cancelled in period (distinct from unpaid/expired attempts!)
        $cancelledAgg = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReservationStatus::Cancelled->value)
            ->whereNotNull('confirmed_at')
            ->whereRaw('COALESCE(cancelled_at, updated_at) BETWEEN ? AND ?', [$startUtc, $endUtc])
            ->selectRaw(
                'COUNT(*) as total_cancelled, '.
                'COALESCE(SUM(CASE WHEN cancelled_by_user_id IS NOT NULL AND cancelled_by_owner_id IS NULL THEN 1 ELSE 0 END), 0) as customer_cancelled, '.
                'COALESCE(SUM(CASE WHEN cancelled_by_owner_id IS NOT NULL AND cancelled_by_user_id IS NULL THEN 1 ELSE 0 END), 0) as partner_cancelled'
            )
            ->first();

        $abandonedOrExpired = Reservation::query()
            ->whereIn('property_id', $propertyIds)
            ->whereIn('status', [ReservationStatus::AwaitingPayment->value, ReservationStatus::Expired->value])
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->count();

        $totalCancelled = (int) ($cancelledAgg->total_cancelled ?? 0);
        $custCancelled = (int) ($cancelledAgg->customer_cancelled ?? 0);
        $partnerCancelled = (int) ($cancelledAgg->partner_cancelled ?? 0);

        return [
            'confirmed_bookings' => (int) ($confirmedAgg->confirmed_bookings ?? 0),
            'confirmed_extensions_count' => $confirmedExtensionsCount,
            'upcoming_bookings' => $upcomingBookings,
            'completed_stays' => (int) ($concludedStaysAgg->completed_stays ?? 0),
            'legacy_unrecorded_stays' => (int) ($concludedStaysAgg->legacy_unrecorded_stays ?? 0),
            'cancelled_after_confirmation' => $totalCancelled,
            'customer_cancelled_count' => $custCancelled,
            'partner_cancelled_count' => $partnerCancelled,
            'other_cancelled_count' => max(0, $totalCancelled - $custCancelled - $partnerCancelled),
            'abandoned_or_expired_attempts' => $abandonedOrExpired,
            'confirmed_no_shows' => (int) ($concludedStaysAgg->confirmed_no_shows ?? 0),
            'duration_mix' => [
                'daily' => (int) ($confirmedAgg->daily_count ?? 0),
                'weekly' => (int) ($confirmedAgg->weekly_count ?? 0),
                'monthly' => (int) ($confirmedAgg->monthly_count ?? 0),
            ],
            'date_basis_note' => 'Confirmed bookings use payment confirmation date (Asia/Kolkata); completed stays count verified checkouts scheduled in the selected period.',
        ];
    }

    /**
     * Build zero-filled IST booking & gross value trend across daily/weekly/monthly buckets.
     *
     * @param  list<int>  $propertyIds
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    public function buildBookingTrend(array $propertyIds, array $period): array
    {
        $tz = is_string($period['timezone'] ?? null) ? $period['timezone'] : 'Asia/Kolkata';
        /** @var CarbonImmutable $startIst */
        $startIst = $period['start_ist'];
        /** @var CarbonImmutable $endIst */
        $endIst = $period['end_ist'];
        $granularity = match ($period['granularity'] ?? 'daily') {
            'weekly' => 'weekly',
            'monthly' => 'monthly',
            default => 'daily',
        };

        $buckets = [];
        $cursor = match ($granularity) {
            'daily' => $startIst->startOfDay(),
            'weekly' => $startIst->startOfWeek()->startOfDay(),
            'monthly' => $startIst->startOfMonth()->startOfDay(),
        };

        while (! $cursor->greaterThan($endIst)) {
            $key = match ($granularity) {
                'daily' => $cursor->format('Y-m-d'),
                'weekly' => $cursor->format('o-\WW'),
                'monthly' => $cursor->format('Y-m'),
            };
            $label = match ($granularity) {
                'daily' => $cursor->format('d M'),
                'weekly' => $cursor->format('d M'),
                'monthly' => $cursor->format('M Y'),
            };
            $buckets[$key] = [
                'key' => $key,
                'label' => $label,
                'confirmed_bookings' => 0,
                'gross_booking_value_minor' => 0,
            ];

            $cursor = match ($granularity) {
                'daily' => $cursor->addDay(),
                'weekly' => $cursor->addWeek(),
                'monthly' => $cursor->addMonthNoOverflow(),
            };
        }

        if ($propertyIds !== []) {
            $rows = Reservation::query()
                ->whereIn('property_id', $propertyIds)
                ->where('status', ReservationStatus::Confirmed->value)
                ->whereRaw('COALESCE(confirmed_at, created_at) BETWEEN ? AND ?', [$period['start_utc'], $period['end_utc']])
                ->get(['confirmed_at', 'created_at', 'original_amount_minor', 'coupon_property_share_minor', 'total_amount_minor']);

            foreach ($rows as $row) {
                $timestamp = ($row->confirmed_at ?? $row->created_at)->setTimezone($tz);
                $key = match ($granularity) {
                    'daily' => $timestamp->format('Y-m-d'),
                    'weekly' => $timestamp->format('o-\WW'),
                    'monthly' => $timestamp->format('Y-m'),
                };

                if (! isset($buckets[$key])) {
                    continue;
                }

                $buckets[$key]['confirmed_bookings']++;
                $buckets[$key]['gross_booking_value_minor'] += $this->partnerGrossMinor($row);
            }

            $extRows = ReservationExtension::query()
                ->whereIn('property_id', $propertyIds)
                ->where('status', ReservationExtensionStatus::Confirmed->value)
                ->whereBetween('confirmed_at', [$period['start_utc'], $period['end_utc']])
                ->get(['confirmed_at', 'total_amount_minor']);

            foreach ($extRows as $extRow) {
                $extTs = ($extRow->confirmed_at ?? now())->setTimezone($tz);
                $extKey = match ($granularity) {
                    'daily' => $extTs->format('Y-m-d'),
                    'weekly' => $extTs->format('o-\WW'),
                    'monthly' => $extTs->format('Y-m'),
                };

                if (! isset($buckets[$extKey])) {
                    continue;
                }

                $buckets[$extKey]['gross_booking_value_minor'] += (int) $extRow->total_amount_minor;
            }
        }

        return [
            'granularity' => $granularity,
            'points' => array_values($buckets),
        ];
    }

    /**
     * Authoritative financial & settlement reconciliation summary without cross-table join double-counting.
     *
     * @param  list<int>  $propertyIds
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    public function buildFinancialSummary(
        Owner $owner,
        array $propertyIds,
        ?int $selectedPropertyId,
        array $period,
    ): array {
        $startUtc = $period['start_utc'];
        $endUtc = $period['end_utc'];

        // 1. Period booking & commission snapshot aggregation (single table query -> zero join inflation)
        $grossBookingMinor = 0;
        $commissionMinor = 0;
        $commissionGstMinor = 0;
        $netBeforeRefundsMinor = 0;
        $capturedPaymentsMinor = 0;
        $processedRefundsMinor = 0;
        $pendingRefundsMinor = 0;
        $confirmedStayRefundsMinor = 0;

        if ($propertyIds !== []) {
            $bookingAgg = Reservation::query()
                ->whereIn('property_id', $propertyIds)
                ->where('status', ReservationStatus::Confirmed->value)
                ->whereRaw('COALESCE(confirmed_at, created_at) BETWEEN ? AND ?', [$startUtc, $endUtc])
                ->selectRaw(
                    'COALESCE(SUM(CASE WHEN original_amount_minor > 0 THEN CASE WHEN original_amount_minor > COALESCE(coupon_property_share_minor, 0) THEN original_amount_minor - COALESCE(coupon_property_share_minor, 0) ELSE 0 END ELSE total_amount_minor END), 0) as gross_minor, '.
                    'COALESCE(SUM(COALESCE(commission_amount_minor, 0)), 0) as commission_minor, '.
                    'COALESCE(SUM(COALESCE(commission_tax_amount_minor, 0)), 0) as commission_gst_minor, '.
                    'COALESCE(SUM(COALESCE(net_partner_payable_minor, CASE WHEN original_amount_minor > 0 THEN CASE WHEN original_amount_minor > COALESCE(coupon_property_share_minor, 0) THEN original_amount_minor - COALESCE(coupon_property_share_minor, 0) ELSE 0 END ELSE total_amount_minor END)), 0) as net_before_refunds_minor'
                )
                ->first();

            $extensionAgg = ReservationExtension::query()
                ->whereIn('property_id', $propertyIds)
                ->where('status', ReservationExtensionStatus::Confirmed->value)
                ->whereBetween('confirmed_at', [$startUtc, $endUtc])
                ->selectRaw(
                    'COALESCE(SUM(total_amount_minor), 0) as gross_minor, '.
                    'COALESCE(SUM(COALESCE(commission_amount_minor, 0)), 0) as commission_minor, '.
                    'COALESCE(SUM(COALESCE(commission_tax_amount_minor, 0)), 0) as commission_gst_minor, '.
                    'COALESCE(SUM(COALESCE(net_partner_payable_minor, total_amount_minor)), 0) as net_before_refunds_minor'
                )
                ->first();

            $grossBookingMinor = (int) ($bookingAgg->gross_minor ?? 0) + (int) ($extensionAgg->gross_minor ?? 0);
            $commissionMinor = (int) ($bookingAgg->commission_minor ?? 0) + (int) ($extensionAgg->commission_minor ?? 0);
            $commissionGstMinor = (int) ($bookingAgg->commission_gst_minor ?? 0) + (int) ($extensionAgg->commission_gst_minor ?? 0);
            $netBeforeRefundsMinor = (int) ($bookingAgg->net_before_refunds_minor ?? 0) + (int) ($extensionAgg->net_before_refunds_minor ?? 0);

            // 2. Independent payment aggregate (includes Captured, RefundPending, PartiallyRefunded, Refunded; excludes Failed/Created/Pending)
            $capturedPaymentsMinor = (int) ReservationPayment::query()
                ->whereHas('reservation', static fn (Builder $q) => $q->whereIn('property_id', $propertyIds))
                ->whereIn('status', [
                    PaymentStatus::Captured->value,
                    PaymentStatus::RefundPending->value,
                    PaymentStatus::PartiallyRefunded->value,
                    PaymentStatus::Refunded->value,
                ])
                ->whereRaw('COALESCE(captured_at, created_at) BETWEEN ? AND ?', [$startUtc, $endUtc])
                ->sum('amount_minor');

            // 3. Independent refund aggregates (processed vs in-flight)
            $refundAgg = ReservationRefund::query()
                ->whereHas('reservation', static fn (Builder $q) => $q->whereIn('property_id', $propertyIds))
                ->whereRaw('COALESCE(gateway_processed_at, created_at) BETWEEN ? AND ?', [$startUtc, $endUtc])
                ->selectRaw(
                    'COALESCE(SUM(CASE WHEN status = ? THEN amount_minor ELSE 0 END), 0) as processed_minor, '.
                    'COALESCE(SUM(CASE WHEN status IN (?, ?, ?, ?, ?) THEN amount_minor ELSE 0 END), 0) as pending_minor',
                    [
                        RefundStatus::Processed->value,
                        RefundStatus::Requested->value,
                        RefundStatus::Approved->value,
                        RefundStatus::Pending->value,
                        RefundStatus::Processing->value,
                        RefundStatus::Uncertain->value,
                    ]
                )
                ->first();

            $processedRefundsMinor = (int) ($refundAgg->processed_minor ?? 0);
            $pendingRefundsMinor = (int) ($refundAgg->pending_minor ?? 0);

            // Partial refunds applied against currently Confirmed stays in period (cancelled bookings are already excluded from gross_minor)
            $confirmedStayRefundsMinor = (int) ReservationRefund::query()
                ->whereHas('reservation', static function (Builder $q) use ($propertyIds, $startUtc, $endUtc): void {
                    $q->whereIn('property_id', $propertyIds)
                        ->where('status', ReservationStatus::Confirmed->value)
                        ->whereRaw('COALESCE(confirmed_at, created_at) BETWEEN ? AND ?', [$startUtc, $endUtc]);
                })
                ->where('status', RefundStatus::Processed->value)
                ->sum('amount_minor');
        }

        $estimatedPartnerNetEarningsMinor = max(0, $netBeforeRefundsMinor - $confirmedStayRefundsMinor);

        // 4. Authoritative settlement buckets & statutory deductions (filtered against active/settled statuses—never double-counts cancelled/failed retries)
        $settlements = $this->buildAuthoritativeSettlementBuckets($owner, $selectedPropertyId);
        $monthlyEarningsIst = $this->computeSettledInMonthIst($owner);

        return [
            'period' => [
                'gross_booking_value_minor' => $grossBookingMinor,
                'captured_payments_minor' => $capturedPaymentsMinor,
                'processed_refunds_minor' => $processedRefundsMinor,
                'pending_refunds_minor' => $pendingRefundsMinor,
                'commission_minor' => $commissionMinor,
                'commission_gst_minor' => $commissionGstMinor,
                'total_marketplace_deductions_minor' => $commissionMinor + $commissionGstMinor,
                'net_earnings_minor' => $estimatedPartnerNetEarningsMinor,
            ],
            'settlements' => $settlements,
            'monthly_settled_earnings_minor' => $monthlyEarningsIst,
            'reconciliation_note' => 'Period booking earnings count reservations confirmed in the selected IST window less contractual commission/GST and confirmed-stay refunds. Settlements are batched separately per completed stay eligibility, statutory TDS u/s 393(1), adjustments, and verified Cashfree Easy Split transfers (plus historical Razorpay Route records, net of any reversals).',
        ];
    }

    /**
     * Authoritative settlement bucket totals with reversal netting & optional property-item scoping.
     *
     * @return array<string, int|string>
     */
    public function buildAuthoritativeSettlementBuckets(Owner $owner, ?int $selectedPropertyId = null): array
    {
        if ($selectedPropertyId === null) {
            $agg = $owner->settlements()
                ->selectRaw(
                    'COALESCE(SUM(CASE WHEN status = ? THEN net_settlement_amount_minor ELSE 0 END), 0) as settled_gross_minor, '.
                    'COALESCE(SUM(CASE WHEN status = ? THEN net_settlement_amount_minor ELSE 0 END), 0) as draft_minor, '.
                    'COALESCE(SUM(CASE WHEN status = ? THEN net_settlement_amount_minor ELSE 0 END), 0) as pending_approval_minor, '.
                    'COALESCE(SUM(CASE WHEN status = ? THEN net_settlement_amount_minor ELSE 0 END), 0) as approved_minor, '.
                    'COALESCE(SUM(CASE WHEN status = ? THEN net_settlement_amount_minor ELSE 0 END), 0) as transfer_pending_minor, '.
                    'COALESCE(SUM(CASE WHEN status = ? THEN net_settlement_amount_minor ELSE 0 END), 0) as on_hold_minor, '.
                    'COALESCE(SUM(CASE WHEN status = ? THEN net_settlement_amount_minor ELSE 0 END), 0) as failed_minor, '.
                    'COALESCE(SUM(CASE WHEN status IN (?, ?, ?, ?, ?, ?) THEN commission_amount_minor ELSE 0 END), 0) as commission_minor, '.
                    'COALESCE(SUM(CASE WHEN status IN (?, ?, ?, ?, ?, ?) THEN commission_tax_amount_minor ELSE 0 END), 0) as commission_gst_minor, '.
                    'COALESCE(SUM(CASE WHEN status IN (?, ?, ?, ?, ?, ?) THEN statutory_deductions_minor ELSE 0 END), 0) as tds_minor, '.
                    'COALESCE(SUM(CASE WHEN status IN (?, ?, ?, ?, ?, ?) THEN refund_adjustments_minor ELSE 0 END), 0) as refund_adjustments_minor, '.
                    'COALESCE(SUM(CASE WHEN status IN (?, ?, ?, ?, ?, ?) THEN relocation_adjustments_minor ELSE 0 END), 0) as relocation_adjustments_minor, '.
                    'COUNT(*) as total_statements_count',
                    [
                        SettlementStatus::Settled->value,
                        SettlementStatus::Draft->value,
                        SettlementStatus::PendingApproval->value,
                        SettlementStatus::Approved->value,
                        SettlementStatus::TransferPending->value,
                        SettlementStatus::OnHold->value,
                        SettlementStatus::Failed->value,
                        // Active non-cancelled/non-failed/non-reversed batch statuses for commission & statutory deductions
                        SettlementStatus::Draft->value,
                        SettlementStatus::PendingApproval->value,
                        SettlementStatus::Approved->value,
                        SettlementStatus::TransferPending->value,
                        SettlementStatus::OnHold->value,
                        SettlementStatus::Settled->value,
                        SettlementStatus::Draft->value,
                        SettlementStatus::PendingApproval->value,
                        SettlementStatus::Approved->value,
                        SettlementStatus::TransferPending->value,
                        SettlementStatus::OnHold->value,
                        SettlementStatus::Settled->value,
                        SettlementStatus::Draft->value,
                        SettlementStatus::PendingApproval->value,
                        SettlementStatus::Approved->value,
                        SettlementStatus::TransferPending->value,
                        SettlementStatus::OnHold->value,
                        SettlementStatus::Settled->value,
                        SettlementStatus::Draft->value,
                        SettlementStatus::PendingApproval->value,
                        SettlementStatus::Approved->value,
                        SettlementStatus::TransferPending->value,
                        SettlementStatus::OnHold->value,
                        SettlementStatus::Settled->value,
                        SettlementStatus::Draft->value,
                        SettlementStatus::PendingApproval->value,
                        SettlementStatus::Approved->value,
                        SettlementStatus::TransferPending->value,
                        SettlementStatus::OnHold->value,
                        SettlementStatus::Settled->value,
                    ]
                )
                ->first();

            // Net any completed provider transfer reversals against settled batches so reversed payouts are not shown as received!
            $reversedMinor = (int) ProviderTransferReversal::query()
                ->where('status', 'processed')
                ->whereHas('transfer.settlement', static fn (Builder $q) => $q->where('owner_id', $owner->id))
                ->sum('amount_minor');

            $settledGross = (int) ($agg->settled_gross_minor ?? 0);
            $receivedSettled = max(0, $settledGross - $reversedMinor);
            $draftMinor = (int) ($agg->draft_minor ?? 0);
            $pendingApprovalMinor = (int) ($agg->pending_approval_minor ?? 0);
            $approvedMinor = (int) ($agg->approved_minor ?? 0);
            $transferPendingMinor = (int) ($agg->transfer_pending_minor ?? 0);
            $onHoldMinor = (int) ($agg->on_hold_minor ?? 0);
            $failedMinor = (int) ($agg->failed_minor ?? 0);

            return [
                'scope' => 'owner_batches',
                'settled_gross_minor' => $settledGross,
                'reversed_transfers_minor' => $reversedMinor,
                'received_settled_minor' => $receivedSettled,
                'draft_minor' => $draftMinor,
                'pending_approval_minor' => $pendingApprovalMinor,
                'approved_minor' => $approvedMinor,
                'transfer_in_progress_minor' => $transferPendingMinor,
                'on_hold_minor' => $onHoldMinor,
                'failed_minor' => $failedMinor,
                // Unified pending total across Web & Mobile API: Draft + PendingApproval + Approved + TransferPending + OnHold
                'unsettled_total_minor' => $draftMinor + $pendingApprovalMinor + $approvedMinor + $transferPendingMinor + $onHoldMinor,
                // Pending settlement excluding Draft & OnHold (preserves MobileProductionParityApiTest expectation)
                'pending_transfer_pipeline_minor' => $pendingApprovalMinor + $approvedMinor + $transferPendingMinor,
                'commission_minor' => (int) ($agg->commission_minor ?? 0),
                'commission_gst_minor' => (int) ($agg->commission_gst_minor ?? 0),
                'tds_minor' => (int) ($agg->tds_minor ?? 0),
                'refund_adjustments_minor' => (int) ($agg->refund_adjustments_minor ?? 0),
                'relocation_adjustments_minor' => (int) ($agg->relocation_adjustments_minor ?? 0),
                'total_statements_count' => (int) ($agg->total_statements_count ?? 0),
            ];
        }

        // Property-scoped settlement item aggregation when owner filters dashboard to a specific property
        $itemAgg = PartnerSettlementItem::query()
            ->join('partner_settlements as ps', 'ps.id', '=', 'partner_settlement_items.partner_settlement_id')
            ->join('reservations as res', 'res.id', '=', 'partner_settlement_items.reservation_id')
            ->where('ps.owner_id', $owner->id)
            ->where('res.property_id', $selectedPropertyId)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN ps.status = ? THEN partner_settlement_items.net_payable_minor ELSE 0 END), 0) as settled_gross_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status = ? THEN partner_settlement_items.net_payable_minor ELSE 0 END), 0) as draft_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status = ? THEN partner_settlement_items.net_payable_minor ELSE 0 END), 0) as pending_approval_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status = ? THEN partner_settlement_items.net_payable_minor ELSE 0 END), 0) as approved_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status = ? THEN partner_settlement_items.net_payable_minor ELSE 0 END), 0) as transfer_pending_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status = ? THEN partner_settlement_items.net_payable_minor ELSE 0 END), 0) as on_hold_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status = ? THEN partner_settlement_items.net_payable_minor ELSE 0 END), 0) as failed_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status IN (?, ?, ?, ?, ?, ?) THEN partner_settlement_items.commission_amount_minor ELSE 0 END), 0) as commission_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status IN (?, ?, ?, ?, ?, ?) THEN partner_settlement_items.commission_tax_amount_minor ELSE 0 END), 0) as commission_gst_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status IN (?, ?, ?, ?, ?, ?) THEN partner_settlement_items.tax_deduction_minor ELSE 0 END), 0) as tds_minor, '.
                'COALESCE(SUM(CASE WHEN ps.status IN (?, ?, ?, ?, ?, ?) THEN partner_settlement_items.refund_deduction_minor ELSE 0 END), 0) as refund_adjustments_minor, '.
                'COUNT(DISTINCT ps.id) as total_statements_count',
                [
                    SettlementStatus::Settled->value,
                    SettlementStatus::Draft->value,
                    SettlementStatus::PendingApproval->value,
                    SettlementStatus::Approved->value,
                    SettlementStatus::TransferPending->value,
                    SettlementStatus::OnHold->value,
                    SettlementStatus::Failed->value,
                    SettlementStatus::Draft->value,
                    SettlementStatus::PendingApproval->value,
                    SettlementStatus::Approved->value,
                    SettlementStatus::TransferPending->value,
                    SettlementStatus::OnHold->value,
                    SettlementStatus::Settled->value,
                    SettlementStatus::Draft->value,
                    SettlementStatus::PendingApproval->value,
                    SettlementStatus::Approved->value,
                    SettlementStatus::TransferPending->value,
                    SettlementStatus::OnHold->value,
                    SettlementStatus::Settled->value,
                    SettlementStatus::Draft->value,
                    SettlementStatus::PendingApproval->value,
                    SettlementStatus::Approved->value,
                    SettlementStatus::TransferPending->value,
                    SettlementStatus::OnHold->value,
                    SettlementStatus::Settled->value,
                    SettlementStatus::Draft->value,
                    SettlementStatus::PendingApproval->value,
                    SettlementStatus::Approved->value,
                    SettlementStatus::TransferPending->value,
                    SettlementStatus::OnHold->value,
                    SettlementStatus::Settled->value,
                ]
            )
            ->first();

        $settledGross = (int) ($itemAgg->settled_gross_minor ?? 0);
        $draftMinor = (int) ($itemAgg->draft_minor ?? 0);
        $pendingApprovalMinor = (int) ($itemAgg->pending_approval_minor ?? 0);
        $approvedMinor = (int) ($itemAgg->approved_minor ?? 0);
        $transferPendingMinor = (int) ($itemAgg->transfer_pending_minor ?? 0);
        $onHoldMinor = (int) ($itemAgg->on_hold_minor ?? 0);
        $failedMinor = (int) ($itemAgg->failed_minor ?? 0);

        return [
            'scope' => 'property_items',
            'settled_gross_minor' => $settledGross,
            'reversed_transfers_minor' => 0,
            'received_settled_minor' => $settledGross,
            'draft_minor' => $draftMinor,
            'pending_approval_minor' => $pendingApprovalMinor,
            'approved_minor' => $approvedMinor,
            'transfer_in_progress_minor' => $transferPendingMinor,
            'on_hold_minor' => $onHoldMinor,
            'failed_minor' => $failedMinor,
            'unsettled_total_minor' => $draftMinor + $pendingApprovalMinor + $approvedMinor + $transferPendingMinor + $onHoldMinor,
            'pending_transfer_pipeline_minor' => $pendingApprovalMinor + $approvedMinor + $transferPendingMinor,
            'commission_minor' => (int) ($itemAgg->commission_minor ?? 0),
            'commission_gst_minor' => (int) ($itemAgg->commission_gst_minor ?? 0),
            'tds_minor' => (int) ($itemAgg->tds_minor ?? 0),
            'refund_adjustments_minor' => (int) ($itemAgg->refund_adjustments_minor ?? 0),
            'relocation_adjustments_minor' => 0,
            'total_statements_count' => (int) ($itemAgg->total_statements_count ?? 0),
        ];
    }

    /**
     * Property-level breakdown for multi-property owners (sorted by gross value descending).
     *
     * @param  Collection<int, Property>  $properties
     * @param  list<int>  $scopedIds
     * @param  array<string, mixed>  $period
     * @return list<array<string, mixed>>
     */
    public function buildPropertyBreakdown(Collection $properties, array $scopedIds, array $period): array
    {
        if ($scopedIds === []) {
            return [];
        }

        $startUtc = $period['start_utc'];
        $endUtc = $period['end_utc'];

        $bookingAggs = Reservation::query()
            ->whereIn('property_id', $scopedIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereRaw('COALESCE(confirmed_at, created_at) BETWEEN ? AND ?', [$startUtc, $endUtc])
            ->groupBy('property_id')
            ->selectRaw(
                'property_id, '.
                'COUNT(*) as confirmed_bookings, '.
                'COALESCE(SUM(CASE WHEN original_amount_minor > 0 THEN CASE WHEN original_amount_minor > COALESCE(coupon_property_share_minor, 0) THEN original_amount_minor - COALESCE(coupon_property_share_minor, 0) ELSE 0 END ELSE total_amount_minor END), 0) as gross_minor, '.
                'COALESCE(SUM(COALESCE(commission_amount_minor, 0) + COALESCE(commission_tax_amount_minor, 0)), 0) as deductions_minor, '.
                'COALESCE(SUM(COALESCE(net_partner_payable_minor, CASE WHEN original_amount_minor > 0 THEN CASE WHEN original_amount_minor > COALESCE(coupon_property_share_minor, 0) THEN original_amount_minor - COALESCE(coupon_property_share_minor, 0) ELSE 0 END ELSE total_amount_minor END)), 0) as net_minor'
            )
            ->get()
            ->keyBy('property_id');

        $extAggs = ReservationExtension::query()
            ->whereIn('property_id', $scopedIds)
            ->where('status', ReservationExtensionStatus::Confirmed->value)
            ->whereBetween('confirmed_at', [$startUtc, $endUtc])
            ->groupBy('property_id')
            ->selectRaw(
                'property_id, '.
                'COUNT(*) as confirmed_extensions, '.
                'COALESCE(SUM(total_amount_minor), 0) as gross_minor, '.
                'COALESCE(SUM(COALESCE(commission_amount_minor, 0) + COALESCE(commission_tax_amount_minor, 0)), 0) as deductions_minor, '.
                'COALESCE(SUM(COALESCE(net_partner_payable_minor, total_amount_minor)), 0) as net_minor'
            )
            ->get()
            ->keyBy('property_id');

        $completedAggs = Reservation::query()
            ->whereIn('property_id', $scopedIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->where('fulfillment_status', ReservationFulfillmentStatus::CheckedOut->value)
            ->whereNotNull('checked_out_at')
            ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) >= ?', [$period['from']])
            ->whereRaw('DATE(COALESCE(effective_checkout_date, checkout_date)) <= ?', [$period['to']])
            ->groupBy('property_id')
            ->selectRaw('property_id, COUNT(*) as completed_stays')
            ->pluck('completed_stays', 'property_id');

        $inHouseAggs = Reservation::query()
            ->whereIn('property_id', $scopedIds)
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereNotNull('checked_in_at')
            ->whereNull('checked_out_at')
            ->groupBy('property_id')
            ->selectRaw('property_id, COUNT(*) as in_house_guests')
            ->pluck('in_house_guests', 'property_id');

        $ratingAggs = PropertyReview::query()
            ->whereIn('property_id', $scopedIds)
            ->where('status', ReviewStatus::Published->value)
            ->toBase()
            ->groupBy('property_id')
            ->selectRaw('property_id, COUNT(*) as review_count, AVG(overall_rating) as avg_rating')
            ->get()
            ->keyBy('property_id');

        $rows = [];
        foreach ($properties as $property) {
            if (! in_array($property->id, $scopedIds, true)) {
                continue;
            }
            $agg = $bookingAggs->get($property->id);
            $extAgg = $extAggs->get($property->id);
            $rating = $ratingAggs->get($property->id);
            $reviewCount = (int) ($rating->review_count ?? 0);

            $rows[] = [
                'property_id' => $property->id,
                'property_name' => $property->name,
                'slug' => $property->slug,
                'status' => $property->status->value,
                'is_verified' => (bool) $property->is_verified,
                'confirmed_bookings' => (int) ($agg->confirmed_bookings ?? 0),
                'confirmed_extensions_count' => (int) ($extAgg->confirmed_extensions ?? 0),
                'completed_stays' => (int) ($completedAggs->get($property->id) ?? 0),
                'in_house_guests' => (int) ($inHouseAggs->get($property->id) ?? 0),
                'gross_booking_value_minor' => (int) ($agg->gross_minor ?? 0) + (int) ($extAgg->gross_minor ?? 0),
                'commission_deductions_minor' => (int) ($agg->deductions_minor ?? 0) + (int) ($extAgg->deductions_minor ?? 0),
                'estimated_net_earnings_minor' => (int) ($agg->net_minor ?? 0) + (int) ($extAgg->net_minor ?? 0),
                'published_review_count' => $reviewCount,
                'average_rating' => $reviewCount > 0 ? round((float) $rating->avg_rating, 2) : null,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['gross_booking_value_minor'] <=> $a['gross_booking_value_minor']);

        return $rows;
    }

    /**
     * Weighted owner-level customer rating summary directly from published reviews (never unweighted average of property averages).
     *
     * @param  list<int>  $propertyIds
     * @return array{published_review_count: int, average_rating: float|null}
     */
    public function buildWeightedRatingSummary(array $propertyIds): array
    {
        if ($propertyIds === []) {
            return ['published_review_count' => 0, 'average_rating' => null];
        }

        $agg = PropertyReview::query()
            ->whereIn('property_id', $propertyIds)
            ->where('status', ReviewStatus::Published->value)
            ->toBase()
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(overall_rating), 0) as rating_sum')
            ->first();

        $count = (int) ($agg->total_count ?? 0);

        return [
            'published_review_count' => $count,
            'average_rating' => $count > 0 ? round(((float) $agg->rating_sum) / $count, 2) : null,
        ];
    }

    /**
     * Current calendar month (Asia/Kolkata) settled payout total net of reversals.
     */
    private function computeSettledInMonthIst(Owner $owner): int
    {
        $nowIst = CarbonImmutable::now($this->timing->timezone());
        $monthStartUtc = $nowIst->startOfMonth()->startOfDay()->utc();
        $monthEndUtc = $nowIst->endOfMonth()->endOfDay()->utc();

        $settled = (int) $owner->settlements()
            ->where('status', SettlementStatus::Settled->value)
            ->whereBetween('settled_at', [$monthStartUtc, $monthEndUtc])
            ->sum('net_settlement_amount_minor');

        $reversed = (int) ProviderTransferReversal::query()
            ->where('status', 'processed')
            ->whereHas('transfer.settlement', static function (Builder $q) use ($owner, $monthStartUtc, $monthEndUtc): void {
                $q->where('owner_id', $owner->id)
                    ->where('status', SettlementStatus::Settled->value)
                    ->whereBetween('settled_at', [$monthStartUtc, $monthEndUtc]);
            })
            ->sum('amount_minor');

        return max(0, $settled - $reversed);
    }

    private function partnerGrossMinor(Reservation $reservation): int
    {
        if ($reservation->original_amount_minor !== null && $reservation->original_amount_minor > 0) {
            return max(0, (int) $reservation->original_amount_minor - (int) ($reservation->coupon_property_share_minor ?? 0));
        }

        return (int) $reservation->total_amount_minor;
    }

    /**
     * @return array<string, int>
     */
    private function emptyOperationsSnapshot(Owner $owner): array
    {
        $openComplaints = CustomerProtectionCase::query()
            ->where('owner_id', $owner->id)
            ->whereNotIn('status', [CaseStatus::Resolved->value, CaseStatus::Closed->value])
            ->count();

        $pendingCommissionAgreements = PartnerCommissionAgreement::query()
            ->where('owner_id', $owner->id)
            ->where('status', CommissionAgreementStatus::PendingAcceptance->value)
            ->count();

        return [
            'confirmed_today_bookings' => 0,
            'scheduled_arrivals_today' => 0,
            'today_arrivals' => 0,
            'upcoming_arrivals_future_7d' => 0,
            'upcoming_checkins_7_days' => 0,
            'today_departures' => 0,
            'in_house_guests' => 0,
            'active_reservations' => 0,
            'overdue_arrivals' => 0,
            'overdue_departures' => 0,
            'no_shows' => 0,
            'awaiting_payment' => 0,
            'confirmed_stays_total' => 0,
            'unallocated_rooms' => 0,
            'pending_early_check_ins' => 0,
            'pending_relocation_offers' => 0,
            'fulfillment_review_required' => 0,
            'pending_reviews' => 0,
            'open_complaints' => $openComplaints,
            'pending_commission_agreements' => $pendingCommissionAgreements,
        ];
    }
}
