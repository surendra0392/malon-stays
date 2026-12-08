import { formatInrWhole as formatInr } from '@/lib/currency';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    Building2,
    CalendarDays,
    CheckCircle2,
    ClipboardCheck,
    Clock,
    DoorClosed,
    DoorOpen,
    FileCheck2,
    Filter,
    MailCheck,
    MessageSquareWarning,
    PlusCircle,
    ShieldCheck,
    Star,
    TrendingUp,
    Users,
    Wallet,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { MascotIllustration } from '@/components/brand/mascot-illustration';
import { CorrectionRequestPanel } from '@/components/owner/onboarding/correction-request-panel';
import { VerificationStatusPanel } from '@/components/owner/onboarding/verification-status-panel';
import {
    BookingTrendChart,
    type BookingTrendPoint,
} from '@/components/shared/booking-trend-chart';
import { InfoPanel, StatCard } from '@/components/shared/info-card';
import {
    StatusBadge,
    type SemanticStatus,
} from '@/components/shared/status-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { dashboard } from '@/routes/owner';
import {
    index as onboardingIndex,
    status as onboardingStatus,
} from '@/routes/owner/onboarding';
import {
    create as propertyCreate,
    index as propertiesIndex,
} from '@/routes/owner/properties';
import type {
    CityOption,
    OwnerBusinessProfileData,
    OwnerStatus,
    OwnerVerificationApplicationData,
    PartnerOnboardingEvaluation,
} from '@/types';

type OnboardingStep = {
    key: string;
    label: string;
    completed: boolean;
};

type OwnerAnalyticsPayload = {
    filters: {
        range: string;
        label: string;
        timezone: string;
        from: string;
        to: string;
        days: number;
        granularity: 'daily' | 'weekly' | 'monthly';
        property_id: number | null;
    };
    properties: Array<{
        id: number;
        name: string;
        slug: string;
        status: string;
        is_verified: boolean;
    }>;
    operations: {
        confirmed_today_bookings: number;
        scheduled_arrivals_today: number;
        today_arrivals: number;
        upcoming_arrivals_future_7d: number;
        upcoming_checkins_7_days: number;
        today_departures: number;
        in_house_guests: number;
        active_reservations: number;
        overdue_arrivals: number;
        overdue_departures: number;
        no_shows: number;
        awaiting_payment: number;
        confirmed_stays_total: number;
        unallocated_rooms: number;
        pending_early_check_ins: number;
        pending_relocation_offers: number;
        fulfillment_review_required: number;
        pending_reviews: number;
        open_complaints: number;
        pending_commission_agreements: number;
    };
    booking_metrics: {
        confirmed_bookings: number;
        upcoming_bookings: number;
        completed_stays: number;
        legacy_unrecorded_stays: number;
        cancelled_after_confirmation: number;
        customer_cancelled_count: number;
        partner_cancelled_count: number;
        other_cancelled_count: number;
        abandoned_or_expired_attempts: number;
        confirmed_no_shows: number;
        duration_mix: {
            daily: number;
            weekly: number;
            monthly: number;
        };
        date_basis_note: string;
    };
    trend: {
        granularity: 'daily' | 'weekly' | 'monthly';
        points: BookingTrendPoint[];
    };
    financial: {
        period: {
            gross_booking_value_minor: number;
            captured_payments_minor: number;
            processed_refunds_minor: number;
            pending_refunds_minor: number;
            commission_minor: number;
            commission_gst_minor: number;
            total_marketplace_deductions_minor: number;
            net_earnings_minor: number;
        };
        settlements: {
            settled_gross_minor: number;
            reversed_transfers_minor: number;
            received_settled_minor: number;
            draft_minor: number;
            pending_approval_minor: number;
            approved_minor: number;
            transfer_in_progress_minor: number;
            on_hold_minor: number;
            failed_minor: number;
            unsettled_total_minor: number;
            pending_transfer_pipeline_minor: number;
            commission_minor: number;
            commission_gst_minor: number;
            tds_minor: number;
            total_statements_count: number;
        };
        monthly_settled_earnings_minor: number;
        reconciliation_note: string;
    };
    property_breakdown: Array<{
        property_id: number;
        property_name: string;
        status: string;
        is_verified: boolean;
        confirmed_bookings: number;
        completed_stays: number;
        in_house_guests: number;
        gross_booking_value_minor: number;
        commission_deductions_minor: number;
        estimated_net_earnings_minor: number;
        published_review_count: number;
        average_rating: number | null;
    }>;
    rating_summary: {
        published_review_count: number;
        average_rating: number | null;
    };
};

type OwnerDashboardProps = {
    status?: string;
    operationsSummary?: {
        todayArrivals: number;
        scheduledArrivalsToday?: number;
        confirmedTodayBookings?: number;
        todayDepartures: number;
        inHouseGuests: number;
        activeReservations: number;
        pendingReviews: number;
        openComplaints: number;
        unsettledPayoutMinor: number;
        overdueArrivals?: number;
        overdueDepartures?: number;
        noShowsCount?: number;
    };
    analytics?: OwnerAnalyticsPayload;
    propertySummary?: {
        propertiesTotal: number;
        verifiedProperties: number;
        roomTypesTotal: number;
        roomsTotal: number;
    };
    onboarding: {
        emailVerified: boolean;
        accountStatus: OwnerStatus;
        accountStatusLabel: string;
        canPublishProperties: boolean;
        propertyApprovalStatus: string;
        nextAction: {
            title: string;
            description: string;
            actionLabel: string;
            actionHref: string;
        };
        steps: OnboardingStep[];
    };
    application: OwnerVerificationApplicationData | null;
    evaluation: PartnerOnboardingEvaluation;
    businessProfile: OwnerBusinessProfileData | null;
    operatingCities: CityOption[];
};

const ownerStatusMap: Record<string, SemanticStatus> = {
    active: 'active',
    pending_verification: 'pending',
    pending_review: 'processing',
    rejected: 'rejected',
    suspended: 'suspended',
};

export default function OwnerDashboard({
    status,
    operationsSummary,
    analytics,
    propertySummary = {
        propertiesTotal: 0,
        verifiedProperties: 0,
        roomTypesTotal: 0,
        roomsTotal: 0,
    },
    onboarding,
    application,
    evaluation,
    businessProfile,
    operatingCities,
}: OwnerDashboardProps) {
    const owner = usePage().props.auth?.owner;
    const completedCount = evaluation.steps.filter(
        (step) => step.completed,
    ).length;

    const statusBadgeType =
        ownerStatusMap[onboarding.accountStatus] ?? 'neutral';

    const [range, setRange] = useState(
        analytics?.filters.range ?? 'last_30_days',
    );
    const [fromDate, setFromDate] = useState(analytics?.filters.from ?? '');
    const [toDate, setToDate] = useState(analytics?.filters.to ?? '');
    const [selectedPropertyId, setSelectedPropertyId] = useState(
        analytics?.filters.property_id
            ? String(analytics.filters.property_id)
            : 'all',
    );

    const applyAnalyticsFilter = (e?: FormEvent) => {
        e?.preventDefault();
        router.get(
            '/owner/dashboard',
            {
                range,
                from: range === 'custom' ? fromDate : undefined,
                to: range === 'custom' ? toDate : undefined,
                property_id:
                    selectedPropertyId !== 'all'
                        ? selectedPropertyId
                        : undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const isVerifiedPartner =
        onboarding.accountStatus === 'active' &&
        onboarding.canPublishProperties;
    const showOperationsOverview =
        Boolean(operationsSummary) &&
        (isVerifiedPartner || propertySummary.propertiesTotal > 0);

    return (
        <>
            <Head title="Partner Overview" />

            <div className="space-y-6">
                {status === 'email-verified' && (
                    <Alert variant="success">
                        <MailCheck aria-hidden="true" />
                        <AlertTitle>Partner email verified</AlertTitle>
                        <AlertDescription>
                            Your email address is verified. Complete your
                            business profile, intended cities, and verification
                            documents to submit your MalonStays partner
                            application.
                        </AlertDescription>
                    </Alert>
                )}

                {/* Partner Portal Hero */}
                <section className="relative overflow-hidden rounded-2xl border border-transparent bg-malon-charcoal p-6 text-malon-ivory shadow-malon-soft sm:p-8 dark:border-malon-charcoal-border dark:bg-malon-charcoal-elevated">
                    <div
                        className="pointer-events-none absolute -top-20 -right-16 size-64 rounded-full bg-malon-sage/15 blur-3xl"
                        aria-hidden="true"
                    />
                    <div className="relative flex flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
                        <div className="max-w-2xl space-y-2.5">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-heading text-xs font-semibold tracking-[0.16em] text-malon-sand uppercase">
                                    MalonStays Partner Portal
                                </span>
                                <StatusBadge
                                    status={statusBadgeType}
                                    label={onboarding.accountStatusLabel}
                                />
                                {!onboarding.emailVerified && (
                                    <StatusBadge
                                        status="pending"
                                        label="Email Unverified"
                                    />
                                )}
                            </div>
                            <h1 className="font-heading text-2xl font-bold tracking-tight text-malon-ivory sm:text-3xl">
                                Welcome back, {owner?.name ?? 'Partner'}
                            </h1>
                            <p className="text-sm leading-relaxed text-malon-ivory/80">
                                {isVerifiedPartner
                                    ? 'Manage daily check-ins, room inventory, meal plans, and settlements across your verified properties.'
                                    : 'Complete your partner verification steps below to start publishing properties and receiving guest bookings.'}
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center gap-2.5 lg:shrink-0">
                            {onboarding.canPublishProperties ? (
                                <>
                                    <Button
                                        variant="outline"
                                        asChild
                                        className="border-white/25 bg-white/10 text-malon-ivory hover:bg-white/20 hover:text-white"
                                    >
                                        <Link href="/owner/front-desk">
                                            <DoorOpen aria-hidden="true" />
                                            <span>Front Desk</span>
                                        </Link>
                                    </Button>
                                    <Button
                                        variant="outline"
                                        asChild
                                        className="border-white/25 bg-white/10 text-malon-ivory hover:bg-white/20 hover:text-white"
                                    >
                                        <Link href={propertiesIndex()}>
                                            <Building2 aria-hidden="true" />
                                            <span>My Properties</span>
                                        </Link>
                                    </Button>
                                    <Button asChild>
                                        <Link href={propertyCreate()}>
                                            <PlusCircle aria-hidden="true" />
                                            <span>Add Property</span>
                                        </Link>
                                    </Button>
                                </>
                            ) : (
                                <Button asChild>
                                    <Link href={onboardingIndex()}>
                                        <ClipboardCheck aria-hidden="true" />
                                        <span>Complete Verification</span>
                                    </Link>
                                </Button>
                            )}
                        </div>
                    </div>
                </section>

                {application && (
                    <CorrectionRequestPanel
                        application={application}
                        checklist={evaluation.checklist}
                    />
                )}

                {/* Stage 2: Active Partner Operations View */}
                {showOperationsOverview && operationsSummary && (
                    <div className="space-y-5">
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <Link
                                href="/owner/front-desk?tab=arrivals"
                                className="block transition-opacity hover:opacity-90"
                            >
                                <StatCard
                                    label="Today's Arrivals"
                                    value={String(
                                        operationsSummary.todayArrivals,
                                    )}
                                    helperText={
                                        (operationsSummary.overdueArrivals ??
                                            0) > 0
                                            ? `${operationsSummary.overdueArrivals} overdue arrival(s)`
                                            : operationsSummary.todayArrivals >
                                                0
                                              ? 'Scheduled check-ins today'
                                              : 'No pending arrivals today'
                                    }
                                    icon={DoorOpen}
                                    badge={
                                        <Badge
                                            variant={
                                                (operationsSummary.overdueArrivals ??
                                                    0) > 0
                                                    ? 'destructive'
                                                    : operationsSummary.todayArrivals >
                                                        0
                                                      ? 'default'
                                                      : 'outline'
                                            }
                                        >
                                            {(operationsSummary.overdueArrivals ??
                                                0) > 0
                                                ? `${operationsSummary.overdueArrivals} Overdue`
                                                : operationsSummary.todayArrivals >
                                                    0
                                                  ? 'Check-ins'
                                                  : 'Clear'}
                                        </Badge>
                                    }
                                />
                            </Link>

                            <Link
                                href="/owner/front-desk?tab=departures"
                                className="block transition-opacity hover:opacity-90"
                            >
                                <StatCard
                                    label="Today's Departures"
                                    value={String(
                                        operationsSummary.todayDepartures,
                                    )}
                                    helperText={
                                        (operationsSummary.overdueDepartures ??
                                            0) > 0
                                            ? `${operationsSummary.overdueDepartures} overdue checkout(s)`
                                            : operationsSummary.todayDepartures >
                                                0
                                              ? 'Guests checking out today'
                                              : 'No checkouts remaining'
                                    }
                                    icon={DoorClosed}
                                    badge={
                                        <Badge
                                            variant={
                                                (operationsSummary.overdueDepartures ??
                                                    0) > 0
                                                    ? 'destructive'
                                                    : operationsSummary.todayDepartures >
                                                        0
                                                      ? 'secondary'
                                                      : 'outline'
                                            }
                                        >
                                            {(operationsSummary.overdueDepartures ??
                                                0) > 0
                                                ? `${operationsSummary.overdueDepartures} Overdue`
                                                : operationsSummary.todayDepartures >
                                                    0
                                                  ? 'Check-outs'
                                                  : 'Done'}
                                        </Badge>
                                    }
                                />
                            </Link>

                            <Link
                                href="/owner/front-desk?tab=in_house"
                                className="block transition-opacity hover:opacity-90"
                            >
                                <StatCard
                                    label="In-House Guests"
                                    value={String(
                                        operationsSummary.inHouseGuests,
                                    )}
                                    helperText={
                                        (operationsSummary.noShowsCount ?? 0) >
                                        0
                                            ? `${operationsSummary.activeReservations} active · ${operationsSummary.noShowsCount} no-show(s)`
                                            : `${operationsSummary.activeReservations} active confirmed bookings`
                                    }
                                    icon={Users}
                                    badge={
                                        <Badge variant="plum">Occupied</Badge>
                                    }
                                />
                            </Link>

                            <Link
                                href="/owner/settlements"
                                className="block transition-opacity hover:opacity-90"
                            >
                                <StatCard
                                    label="Unsettled Payouts"
                                    value={formatInr(
                                        operationsSummary.unsettledPayoutMinor,
                                    )}
                                    helperText="Draft, review, approved, disbursing & held"
                                    icon={Wallet}
                                    badge={
                                        <Badge variant="outline">
                                            Settlements
                                        </Badge>
                                    }
                                />
                            </Link>
                        </div>

                        {analytics && (
                            <section className="space-y-5">
                                <Card>
                                    <CardContent className="p-4">
                                        <form
                                            onSubmit={applyAnalyticsFilter}
                                            className="flex flex-wrap items-end justify-between gap-3"
                                        >
                                            <div className="space-y-0.5">
                                                <div className="flex items-center gap-2 font-heading text-sm font-bold text-brand-ink dark:text-foreground">
                                                    <TrendingUp className="size-4 text-brand-accent" />
                                                    <span>
                                                        Booking &amp; Financial
                                                        Analytics
                                                    </span>
                                                    <Badge
                                                        variant="outline"
                                                        className="text-[11px]"
                                                    >
                                                        {
                                                            analytics.filters
                                                                .label
                                                        }{' '}
                                                        (
                                                        {analytics.filters.from}{' '}
                                                        to{' '}
                                                        {analytics.filters.to}{' '}
                                                        IST)
                                                    </Badge>
                                                </div>
                                                <p className="text-xs text-muted-foreground">
                                                    {
                                                        analytics
                                                            .booking_metrics
                                                            .date_basis_note
                                                    }
                                                </p>
                                            </div>

                                            <div className="flex flex-wrap items-end gap-2.5">
                                                <div className="min-w-[140px] space-y-1">
                                                    <Label
                                                        htmlFor="owner-range"
                                                        className="text-[11px] font-semibold uppercase"
                                                    >
                                                        Period (IST)
                                                    </Label>
                                                    <Select
                                                        value={range}
                                                        onValueChange={setRange}
                                                    >
                                                        <SelectTrigger
                                                            id="owner-range"
                                                            aria-label="Analytics period"
                                                            size="sm"
                                                            className="text-xs"
                                                        >
                                                            <SelectValue />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="today">
                                                                Today (IST)
                                                            </SelectItem>
                                                            <SelectItem value="last_7_days">
                                                                Last 7 Days
                                                            </SelectItem>
                                                            <SelectItem value="last_30_days">
                                                                Last 30 Days
                                                            </SelectItem>
                                                            <SelectItem value="this_month">
                                                                This Month
                                                            </SelectItem>
                                                            <SelectItem value="last_month">
                                                                Last Month
                                                            </SelectItem>
                                                            <SelectItem value="custom">
                                                                Custom Range
                                                            </SelectItem>
                                                        </SelectContent>
                                                    </Select>
                                                </div>

                                                {range === 'custom' && (
                                                    <>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor="owner-from"
                                                                className="text-[11px] font-semibold uppercase"
                                                            >
                                                                From
                                                            </Label>
                                                            <Input
                                                                id="owner-from"
                                                                type="date"
                                                                value={fromDate}
                                                                onChange={(e) =>
                                                                    setFromDate(
                                                                        e.target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-8 text-xs"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor="owner-to"
                                                                className="text-[11px] font-semibold uppercase"
                                                            >
                                                                To
                                                            </Label>
                                                            <Input
                                                                id="owner-to"
                                                                type="date"
                                                                value={toDate}
                                                                onChange={(e) =>
                                                                    setToDate(
                                                                        e.target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-8 text-xs"
                                                            />
                                                        </div>
                                                    </>
                                                )}

                                                {analytics.properties.length >
                                                    1 && (
                                                    <div className="min-w-[175px] space-y-1">
                                                        <Label
                                                            htmlFor="owner-property"
                                                            className="text-[11px] font-semibold uppercase"
                                                        >
                                                            Property Scope
                                                        </Label>
                                                        <Select
                                                            value={
                                                                selectedPropertyId
                                                            }
                                                            onValueChange={
                                                                setSelectedPropertyId
                                                            }
                                                        >
                                                            <SelectTrigger
                                                                id="owner-property"
                                                                aria-label="Analytics property scope"
                                                                size="sm"
                                                                className="text-xs"
                                                            >
                                                                <SelectValue />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="all">
                                                                    All
                                                                    Properties (
                                                                    {
                                                                        analytics
                                                                            .properties
                                                                            .length
                                                                    }
                                                                    )
                                                                </SelectItem>
                                                                {analytics.properties.map(
                                                                    (p) => (
                                                                        <SelectItem
                                                                            key={
                                                                                p.id
                                                                            }
                                                                            value={String(
                                                                                p.id,
                                                                            )}
                                                                        >
                                                                            {
                                                                                p.name
                                                                            }
                                                                        </SelectItem>
                                                                    ),
                                                                )}
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                )}

                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="plum"
                                                >
                                                    <Filter className="size-3.5" />
                                                    <span>Apply</span>
                                                </Button>
                                            </div>
                                        </form>
                                    </CardContent>
                                </Card>

                                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <StatCard
                                        label="Confirmed Bookings (Period)"
                                        value={String(
                                            analytics.booking_metrics
                                                .confirmed_bookings,
                                        )}
                                        helperText={`${analytics.operations.confirmed_today_bookings} confirmed today · ${analytics.booking_metrics.upcoming_bookings} upcoming`}
                                        icon={CalendarDays}
                                    />
                                    <StatCard
                                        label="Completed & Cancelled Stays"
                                        value={`${analytics.booking_metrics.completed_stays} completed`}
                                        helperText={`${analytics.booking_metrics.cancelled_after_confirmation} post-confirm cancels (${analytics.booking_metrics.abandoned_or_expired_attempts} unpaid expired)`}
                                        icon={ClipboardCheck}
                                    />
                                    <StatCard
                                        label="Period Partner Net Earnings"
                                        value={formatInr(
                                            analytics.financial.period
                                                .net_earnings_minor,
                                        )}
                                        helperText={`Gross ${formatInr(analytics.financial.period.gross_booking_value_minor)} · Fees ${formatInr(analytics.financial.period.total_marketplace_deductions_minor)}`}
                                        icon={Wallet}
                                    />
                                    <StatCard
                                        label="Monthly Settled Payout (IST)"
                                        value={formatInr(
                                            analytics.financial
                                                .monthly_settled_earnings_minor,
                                        )}
                                        helperText={
                                            analytics.rating_summary
                                                .average_rating !== null
                                                ? `Rating ${analytics.rating_summary.average_rating.toFixed(1)}★ (${analytics.rating_summary.published_review_count} reviews)`
                                                : 'No published reviews yet'
                                        }
                                        icon={Star}
                                    />
                                </div>

                                <div className="grid gap-4 lg:grid-cols-3">
                                    <Card className="lg:col-span-2">
                                        <CardHeader className="pb-2">
                                            <CardTitle className="font-heading text-base font-bold text-brand-ink dark:text-foreground">
                                                Booking &amp; Gross Value Trend
                                            </CardTitle>
                                            <CardDescription className="text-xs">
                                                Grouped{' '}
                                                {analytics.trend.granularity} by
                                                payment confirmation date in
                                                Asia/Kolkata (IST).
                                            </CardDescription>
                                        </CardHeader>
                                        <CardContent>
                                            <BookingTrendChart
                                                series={analytics.trend.points}
                                                granularity={
                                                    analytics.trend.granularity
                                                }
                                            />
                                        </CardContent>
                                    </Card>

                                    <Card>
                                        <CardHeader className="pb-2">
                                            <CardTitle className="font-heading text-base font-bold text-brand-ink dark:text-foreground">
                                                Stay Duration &amp; Outcomes
                                            </CardTitle>
                                            <CardDescription className="text-xs">
                                                Confirmed stay durations and
                                                fulfillment readiness.
                                            </CardDescription>
                                        </CardHeader>
                                        <CardContent className="space-y-3 text-xs tabular-nums">
                                            {(
                                                [
                                                    {
                                                        label: 'Daily (1–6 nights)',
                                                        count: analytics
                                                            .booking_metrics
                                                            .duration_mix.daily,
                                                    },
                                                    {
                                                        label: 'Weekly (7–27 nights)',
                                                        count: analytics
                                                            .booking_metrics
                                                            .duration_mix
                                                            .weekly,
                                                    },
                                                    {
                                                        label: 'Monthly (28+ nights)',
                                                        count: analytics
                                                            .booking_metrics
                                                            .duration_mix
                                                            .monthly,
                                                    },
                                                ] as const
                                            ).map((item) => {
                                                const total = Math.max(
                                                    1,
                                                    analytics.booking_metrics
                                                        .confirmed_bookings,
                                                );
                                                const pct = Math.round(
                                                    (item.count / total) * 100,
                                                );
                                                return (
                                                    <div
                                                        key={item.label}
                                                        className="space-y-1"
                                                    >
                                                        <div className="flex justify-between">
                                                            <span className="text-muted-foreground">
                                                                {item.label}
                                                            </span>
                                                            <span className="font-semibold text-brand-ink dark:text-foreground">
                                                                {item.count} (
                                                                {pct}%)
                                                            </span>
                                                        </div>
                                                        <div className="h-2 overflow-hidden rounded-full bg-brand-canvas dark:bg-muted">
                                                            <div
                                                                className="h-full rounded-full bg-brand-accent"
                                                                style={{
                                                                    width: `${Math.min(100, pct)}%`,
                                                                }}
                                                            />
                                                        </div>
                                                    </div>
                                                );
                                            })}

                                            <div className="space-y-1 border-t border-brand-surface/70 pt-3 text-[11px] text-muted-foreground dark:border-border">
                                                <div className="flex justify-between">
                                                    <span>
                                                        Unallocated Upcoming
                                                        Rooms
                                                    </span>
                                                    <strong className="text-foreground">
                                                        {
                                                            analytics.operations
                                                                .unallocated_rooms
                                                        }
                                                    </strong>
                                                </div>
                                                <div className="flex justify-between">
                                                    <span>
                                                        Early Check-in Requests
                                                    </span>
                                                    <strong className="text-foreground">
                                                        {
                                                            analytics.operations
                                                                .pending_early_check_ins
                                                        }
                                                    </strong>
                                                </div>
                                                <div className="flex justify-between">
                                                    <span>
                                                        Guest Cancelled /
                                                        Partner Cancelled
                                                    </span>
                                                    <strong className="text-foreground">
                                                        {
                                                            analytics
                                                                .booking_metrics
                                                                .customer_cancelled_count
                                                        }{' '}
                                                        /{' '}
                                                        {
                                                            analytics
                                                                .booking_metrics
                                                                .partner_cancelled_count
                                                        }
                                                    </strong>
                                                </div>
                                            </div>
                                        </CardContent>
                                    </Card>
                                </div>

                                <div className="grid gap-4 lg:grid-cols-2">
                                    <Card>
                                        <CardHeader className="pb-2">
                                            <div className="flex items-center justify-between">
                                                <CardTitle className="font-heading text-base font-bold text-brand-ink dark:text-foreground">
                                                    Financial &amp; Settlement
                                                    Reconciliation
                                                </CardTitle>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <Link href="/owner/settlements">
                                                        View Statements
                                                    </Link>
                                                </Button>
                                            </div>
                                            <CardDescription className="text-xs">
                                                {
                                                    analytics.financial
                                                        .reconciliation_note
                                                }
                                            </CardDescription>
                                        </CardHeader>
                                        <CardContent className="grid grid-cols-2 gap-3 text-xs tabular-nums sm:grid-cols-3">
                                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/30 p-3 dark:border-border dark:bg-muted/35">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Captured Payments
                                                </p>
                                                <p className="mt-0.5 font-heading font-bold text-brand-ink dark:text-foreground">
                                                    {formatInr(
                                                        analytics.financial
                                                            .period
                                                            .captured_payments_minor,
                                                    )}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/30 p-3 dark:border-border dark:bg-muted/35">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Commission + GST
                                                </p>
                                                <p className="mt-0.5 font-heading font-bold text-amber-800 dark:text-amber-300">
                                                    {formatInr(
                                                        analytics.financial
                                                            .period
                                                            .total_marketplace_deductions_minor,
                                                    )}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/30 p-3 dark:border-border dark:bg-muted/35">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Refunds (Done / Pending)
                                                </p>
                                                <p className="mt-0.5 font-heading font-bold text-red-700 dark:text-red-400">
                                                    {formatInr(
                                                        analytics.financial
                                                            .period
                                                            .processed_refunds_minor,
                                                    )}{' '}
                                                    /{' '}
                                                    {formatInr(
                                                        analytics.financial
                                                            .period
                                                            .pending_refunds_minor,
                                                    )}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/30 p-3 dark:border-border dark:bg-muted/35">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Settled Received (Net)
                                                </p>
                                                <p className="mt-0.5 font-heading font-bold text-emerald-800 dark:text-emerald-300">
                                                    {formatInr(
                                                        analytics.financial
                                                            .settlements
                                                            .received_settled_minor,
                                                    )}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/30 p-3 dark:border-border dark:bg-muted/35">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Transfer Pending
                                                </p>
                                                <p className="mt-0.5 font-heading font-bold text-brand-accent">
                                                    {formatInr(
                                                        analytics.financial
                                                            .settlements
                                                            .transfer_in_progress_minor,
                                                    )}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/30 p-3 dark:border-border dark:bg-muted/35">
                                                <p className="text-[11px] text-muted-foreground">
                                                    On Hold / Reversed
                                                </p>
                                                <p className="mt-0.5 font-heading font-bold text-brand-ink dark:text-foreground">
                                                    {formatInr(
                                                        analytics.financial
                                                            .settlements
                                                            .on_hold_minor,
                                                    )}{' '}
                                                    /{' '}
                                                    {formatInr(
                                                        analytics.financial
                                                            .settlements
                                                            .reversed_transfers_minor,
                                                    )}
                                                </p>
                                            </div>
                                        </CardContent>
                                    </Card>

                                    <Card>
                                        <CardHeader className="pb-2">
                                            <div className="flex items-center justify-between">
                                                <CardTitle className="font-heading text-base font-bold text-brand-ink dark:text-foreground">
                                                    Property Performance
                                                    Breakdown
                                                </CardTitle>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <Link href="/owner/reviews">
                                                        Reviews (
                                                        {
                                                            operationsSummary.pendingReviews
                                                        }{' '}
                                                        to reply)
                                                    </Link>
                                                </Button>
                                            </div>
                                            <CardDescription className="text-xs">
                                                Confirmed volume and verified
                                                net earnings per property in
                                                this period.
                                            </CardDescription>
                                        </CardHeader>
                                        <CardContent className="p-0">
                                            {analytics.property_breakdown
                                                .length === 0 ? (
                                                <div className="p-6 text-center text-xs text-muted-foreground">
                                                    No properties registered
                                                    yet.
                                                </div>
                                            ) : (
                                                <div className="overflow-x-auto">
                                                    <table className="w-full text-left text-xs tabular-nums">
                                                        <thead className="border-y border-brand-surface bg-brand-canvas/35 text-[11px] font-semibold uppercase dark:border-border dark:bg-muted/35">
                                                            <tr>
                                                                <th className="px-4 py-2.5">
                                                                    Property
                                                                </th>
                                                                <th className="px-3 py-2.5 text-right">
                                                                    Bookings
                                                                </th>
                                                                <th className="px-3 py-2.5 text-right">
                                                                    Net Earnings
                                                                </th>
                                                                <th className="px-4 py-2.5 text-right">
                                                                    Rating
                                                                </th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="divide-y divide-brand-surface/70 dark:divide-border">
                                                            {analytics.property_breakdown.map(
                                                                (row) => (
                                                                    <tr
                                                                        key={
                                                                            row.property_id
                                                                        }
                                                                    >
                                                                        <td className="px-4 py-2.5 font-medium text-brand-ink dark:text-foreground">
                                                                            {
                                                                                row.property_name
                                                                            }
                                                                        </td>
                                                                        <td className="px-3 py-2.5 text-right">
                                                                            {
                                                                                row.confirmed_bookings
                                                                            }
                                                                        </td>
                                                                        <td className="px-3 py-2.5 text-right font-semibold text-emerald-800 dark:text-emerald-300">
                                                                            {formatInr(
                                                                                row.estimated_net_earnings_minor,
                                                                            )}
                                                                        </td>
                                                                        <td className="px-4 py-2.5 text-right text-muted-foreground">
                                                                            {row.average_rating !==
                                                                            null
                                                                                ? `${row.average_rating.toFixed(1)}★ (${row.published_review_count})`
                                                                                : '—'}
                                                                        </td>
                                                                    </tr>
                                                                ),
                                                            )}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            )}
                                        </CardContent>
                                    </Card>
                                </div>
                            </section>
                        )}

                        {(operationsSummary.pendingReviews > 0 ||
                            operationsSummary.openComplaints > 0) && (
                            <div className="grid gap-3 sm:grid-cols-2">
                                {operationsSummary.pendingReviews > 0 && (
                                    <Alert
                                        variant="warning"
                                        className="flex items-center justify-between"
                                    >
                                        <div className="flex items-center gap-2">
                                            <Star className="size-4 text-amber-500" />
                                            <div>
                                                <AlertTitle className="text-xs font-bold">
                                                    {
                                                        operationsSummary.pendingReviews
                                                    }{' '}
                                                    Guest{' '}
                                                    {operationsSummary.pendingReviews ===
                                                    1
                                                        ? 'Review'
                                                        : 'Reviews'}{' '}
                                                    Awaiting Reply
                                                </AlertTitle>
                                                <AlertDescription className="text-xs">
                                                    Prompt responses improve
                                                    guest trust.
                                                </AlertDescription>
                                            </div>
                                        </div>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            asChild
                                            className="shrink-0 text-xs"
                                        >
                                            <Link href="/owner/reviews">
                                                Reply
                                            </Link>
                                        </Button>
                                    </Alert>
                                )}

                                {operationsSummary.openComplaints > 0 && (
                                    <Alert
                                        variant="destructive"
                                        className="flex items-center justify-between"
                                    >
                                        <div className="flex items-center gap-2">
                                            <MessageSquareWarning className="size-4" />
                                            <div>
                                                <AlertTitle className="text-xs font-bold">
                                                    {
                                                        operationsSummary.openComplaints
                                                    }{' '}
                                                    Open Guest{' '}
                                                    {operationsSummary.openComplaints ===
                                                    1
                                                        ? 'Issue'
                                                        : 'Issues'}
                                                </AlertTitle>
                                                <AlertDescription className="text-xs">
                                                    Respond promptly to resolve
                                                    stay issues.
                                                </AlertDescription>
                                            </div>
                                        </div>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            asChild
                                            className="shrink-0 text-xs"
                                        >
                                            <Link href="/owner/complaints">
                                                Resolve
                                            </Link>
                                        </Button>
                                    </Alert>
                                )}
                            </div>
                        )}

                        {/* Compact Property & Quick Actions Summary for Verified Partners */}
                        <div className="grid gap-4 lg:grid-cols-3">
                            <StatCard
                                label="Properties & Inventory"
                                value={`${propertySummary.propertiesTotal} Properties (${propertySummary.verifiedProperties} Verified)`}
                                helperText={`${propertySummary.roomTypesTotal} room types · ${propertySummary.roomsTotal} physical rooms`}
                                icon={Building2}
                                badge={
                                    <Button variant="outline" size="sm" asChild>
                                        <Link href={propertiesIndex()}>
                                            Manage
                                        </Link>
                                    </Button>
                                }
                            />

                            <StatCard
                                label="Rates, Meals & Blocks"
                                value="Daily · Weekly · Monthly"
                                helperText="Update room rates, meal flags, or maintenance blocks"
                                icon={CalendarDays}
                                badge={
                                    <Button variant="outline" size="sm" asChild>
                                        <Link href="/owner/availability">
                                            Open
                                        </Link>
                                    </Button>
                                }
                            />

                            <StatCard
                                label="Partner Verification"
                                value={onboarding.accountStatusLabel}
                                helperText={
                                    businessProfile
                                        ? `${businessProfile.display_business_name} · ${businessProfile.entity_type_label}`
                                        : 'Operator profile verified'
                                }
                                icon={ShieldCheck}
                                badge={
                                    <Button variant="ghost" size="sm" asChild>
                                        <Link href={onboardingStatus()}>
                                            <FileCheck2 className="mr-1 size-3.5" />
                                            <span>View Record</span>
                                        </Link>
                                    </Button>
                                }
                            />
                        </div>
                    </div>
                )}

                {/* Stage 1: Partner Verification & Onboarding View (shown only until verified) */}
                {!isVerifiedPartner && (
                    <>
                        <VerificationStatusPanel
                            application={application}
                            evaluation={evaluation}
                            canPublishProperties={
                                onboarding.canPublishProperties
                            }
                        />

                        <div className="grid gap-6 lg:grid-cols-5">
                            <Card className="lg:col-span-3">
                                <CardHeader>
                                    <div className="flex flex-wrap items-center justify-between gap-3">
                                        <div>
                                            <CardTitle>
                                                5-Step Partner Verification
                                                Checklist
                                            </CardTitle>
                                            <CardDescription>
                                                Complete each step below to
                                                unlock property publishing
                                            </CardDescription>
                                        </div>
                                        <StatusBadge
                                            status={
                                                completedCount ===
                                                evaluation.steps.length
                                                    ? 'completed'
                                                    : 'info'
                                            }
                                            label={`${completedCount} of ${evaluation.steps.length} complete`}
                                        />
                                    </div>
                                </CardHeader>
                                <CardContent>
                                    <ol className="space-y-3">
                                        {evaluation.steps.map((step) => (
                                            <li
                                                key={step.key}
                                                className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-brand-surface/80 bg-brand-canvas/50 px-4 py-3 dark:border-border dark:bg-muted/45"
                                            >
                                                <div className="flex min-w-0 items-center gap-3">
                                                    {step.completed ? (
                                                        <CheckCircle2
                                                            className="size-5 shrink-0 text-status-success-fg"
                                                            aria-hidden="true"
                                                        />
                                                    ) : (
                                                        <Clock
                                                            className="size-5 shrink-0 text-status-warning-fg"
                                                            aria-hidden="true"
                                                        />
                                                    )}
                                                    <div className="min-w-0">
                                                        <p className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                                            Step {step.number}:{' '}
                                                            {step.title}
                                                        </p>
                                                        <p className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                                                            {step.description}
                                                        </p>
                                                    </div>
                                                </div>
                                                <StatusBadge
                                                    status={
                                                        step.completed
                                                            ? 'completed'
                                                            : 'pending'
                                                    }
                                                    label={
                                                        step.completed
                                                            ? 'Complete'
                                                            : 'Pending'
                                                    }
                                                />
                                            </li>
                                        ))}
                                    </ol>
                                </CardContent>
                            </Card>

                            <div className="space-y-6 lg:col-span-2">
                                <InfoPanel
                                    title={onboarding.nextAction.title}
                                    description={
                                        onboarding.nextAction.description
                                    }
                                    action={
                                        <Button className="w-full" asChild>
                                            <Link
                                                href={
                                                    onboarding.nextAction
                                                        .actionHref
                                                }
                                            >
                                                <span>
                                                    {
                                                        onboarding.nextAction
                                                            .actionLabel
                                                    }
                                                </span>
                                                <ArrowRight aria-hidden="true" />
                                            </Link>
                                        </Button>
                                    }
                                >
                                    <div className="space-y-4 text-sm text-brand-ink-muted dark:text-muted-foreground">
                                        <div className="flex items-center justify-center rounded-xl bg-[var(--surface-elevated)] py-3">
                                            <MascotIllustration
                                                variant="partner-onboarding"
                                                size="sm"
                                                decorative
                                            />
                                        </div>
                                        <p>
                                            Operating cities selected:{' '}
                                            <strong className="text-brand-ink dark:text-foreground">
                                                {operatingCities.length > 0
                                                    ? operatingCities
                                                          .map((c) => c.name)
                                                          .join(', ')
                                                    : 'None selected yet'}
                                            </strong>
                                        </p>
                                        <div className="flex flex-wrap gap-1.5">
                                            <Badge variant="outline">
                                                Hostels/PG
                                            </Badge>
                                            <Badge variant="outline">
                                                Homestays
                                            </Badge>
                                            <Badge variant="outline">
                                                Co-Living
                                            </Badge>
                                        </div>
                                    </div>
                                </InfoPanel>
                            </div>
                        </div>
                    </>
                )}
            </div>
        </>
    );
}

OwnerDashboard.layout = {
    breadcrumbs: [{ title: 'Partner Overview', href: dashboard() }],
};
