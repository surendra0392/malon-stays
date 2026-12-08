import { formatInrWhole as formatInr } from '@/lib/currency';
import { Head, Link, router } from '@inertiajs/react';
import {
    AlertCircle,
    Building2,
    CheckCircle2,
    Download,
    Filter,
    Search,
    ShieldAlert,
    ShieldCheck,
    Star,
    X,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { StatCard } from '@/components/shared/info-card';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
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
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { dashboard } from '@/routes/admin';

interface PropertyReliabilityRow {
    property_id: number;
    property_reference: string;
    property_name: string;
    slug: string;
    status: string;
    status_label: string;
    is_verified: boolean;
    booking_eligible: boolean;
    suspended_reason?: string | null;
    city: { id: number; name: string } | null;
    owner: { id: number; name: string; email: string; status: string } | null;
    published_review_count: number;
    average_rating: number | null;
    food_average: number | null;
    assessed_bookings: number;
    verified_honored_stays: number;
    legacy_unrecorded_stays: number;
    reliable_outcome_denominator: number;
    honored_rate_percent: number | null;
    honored_rate_display: string;
    partner_cancelled_count: number;
    customer_cancellations: number;
    confirmed_customer_no_shows: number;
    pending_no_show_reviews: number;
    pending_fulfillment_reviews: number;
    overturned_no_shows: number;
    total_relocations: number;
    partner_caused_relocations: number;
    relocation_subsidy_minor: number;
    confirmed_partner_failure_cases: number;
    confirmed_food_complaints: number;
    confirmed_accommodation_failures: number;
    unresolved_cases: number;
    confirmed_partner_failures: number;
}

interface OwnerReliabilityRow {
    owner_id: number;
    owner_name: string;
    owner_email: string;
    owner_status: string;
    property_count: number;
    assessed_bookings: number;
    verified_honored_stays: number;
    legacy_unrecorded_stays: number;
    reliable_outcome_denominator: number;
    honored_rate_percent: number | null;
    honored_rate_display: string;
    confirmed_partner_failures: number;
    unresolved_cases: number;
    partner_caused_relocations: number;
    customer_cancellations: number;
    confirmed_customer_no_shows: number;
}

interface PlatformTotals {
    properties_count: number;
    assessed_bookings: number;
    verified_honored_stays: number;
    legacy_unrecorded_stays: number;
    reliable_outcome_denominator: number;
    honored_rate_percent: number | null;
    honored_rate_display: string;
    confirmed_partner_failures: number;
    unresolved_cases: number;
    partner_caused_relocations: number;
    partner_cancelled_count: number;
    confirmed_customer_no_shows: number;
    customer_cancellations: number;
    relocation_subsidy_minor: number;
}

interface Props {
    filters: {
        range: string;
        label: string;
        from: string;
        to: string;
        city_id: number | null;
        search: string;
        incidents_only: boolean;
    };
    platformTotals: PlatformTotals;
    properties: PropertyReliabilityRow[];
    owners: OwnerReliabilityRow[];
    cities: Array<{ id: number; name: string; state: string }>;
}

const RANGE_OPTIONS = [
    { value: 'today', label: 'Today (IST)' },
    { value: 'last_7_days', label: 'Last 7 Days' },
    { value: 'last_30_days', label: 'Last 30 Days' },
    { value: 'this_month', label: 'This Month' },
    { value: 'last_month', label: 'Last Month' },
    { value: 'custom', label: 'Custom Range' },
];

export default function AdminPartnerReliability({
    filters,
    platformTotals,
    properties,
    owners,
    cities,
}: Props) {
    const [range, setRange] = useState(filters.range);
    const [fromDate, setFromDate] = useState(filters.from);
    const [toDate, setToDate] = useState(filters.to);
    const [cityId, setCityId] = useState(
        filters.city_id ? String(filters.city_id) : 'all',
    );
    const [search, setSearch] = useState(filters.search);
    const [incidentsOnly, setIncidentsOnly] = useState(filters.incidents_only);

    const applyFilters = (e?: FormEvent) => {
        e?.preventDefault();
        router.get(
            '/admin/reliability',
            {
                range,
                from: range === 'custom' ? fromDate : undefined,
                to: range === 'custom' ? toDate : undefined,
                city_id: cityId !== 'all' ? cityId : undefined,
                search: search.trim() !== '' ? search.trim() : undefined,
                incidents_only: incidentsOnly ? 1 : undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const resetFilters = () => {
        setRange('last_30_days');
        setCityId('all');
        setSearch('');
        setIncidentsOnly(false);
        router.get('/admin/reliability', {}, { preserveScroll: true });
    };

    const exportUrl = `/admin/reports/export?report=partner-reliability&range=${encodeURIComponent(filters.range)}&city_id=${filters.city_id ?? ''}&from=${encodeURIComponent(filters.from)}&to=${encodeURIComponent(filters.to)}`;

    return (
        <div className="space-y-6">
            <Head title="Admin — Partner Reliability Monitoring" />

            <PageHeader
                eyebrow="Administrative Operations Telemetry"
                title="Partner Reliability Monitoring"
                description="Evidence-based stay fulfillment, partner cancellation, relocation, and confirmed fault tracking across properties and partner portfolios."
                badges={
                    <Badge variant="outline" className="text-xs">
                        {filters.label} · {filters.from} to {filters.to} (IST)
                    </Badge>
                }
                actions={
                    <Button variant="outline" size="sm" asChild>
                        <a href={exportUrl}>
                            <Download className="size-4 text-brand-accent" />
                            <span>Export Reliability CSV</span>
                        </a>
                    </Button>
                }
            />

            <Alert className="border-brand-warm/70 bg-brand-canvas/55 dark:border-border dark:bg-card">
                <ShieldCheck className="size-4 text-brand-accent" />
                <AlertTitle className="font-heading text-xs font-bold text-brand-ink dark:text-foreground">
                    Evidence Separation &amp; Non-Punitive Operations Policy
                </AlertTitle>
                <AlertDescription className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                    Verified honored rates exclude unrecorded historical stays,
                    customer cancellations, and administratively confirmed
                    customer no-shows. Unresolved complaints and unconfirmed
                    no-show reports are displayed separately and never trigger
                    automatic suspensions or payout penalties.
                </AlertDescription>
            </Alert>

            <Card>
                <CardContent className="p-4">
                    <form
                        onSubmit={applyFilters}
                        className="flex flex-wrap items-end gap-3"
                    >
                        <div className="min-w-[155px] space-y-1">
                            <Label
                                htmlFor="rel-range"
                                className="text-[11px] font-semibold uppercase"
                            >
                                Date Window (IST)
                            </Label>
                            <Select value={range} onValueChange={setRange}>
                                <SelectTrigger
                                    id="rel-range"
                                    size="sm"
                                    className="text-xs"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {RANGE_OPTIONS.map((opt) => (
                                        <SelectItem
                                            key={opt.value}
                                            value={opt.value}
                                        >
                                            {opt.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        {range === 'custom' && (
                            <>
                                <div className="space-y-1">
                                    <Label
                                        htmlFor="rel-from"
                                        className="text-[11px] font-semibold uppercase"
                                    >
                                        From
                                    </Label>
                                    <Input
                                        id="rel-from"
                                        type="date"
                                        value={fromDate}
                                        onChange={(e) =>
                                            setFromDate(e.target.value)
                                        }
                                        className="h-8 text-xs"
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label
                                        htmlFor="rel-to"
                                        className="text-[11px] font-semibold uppercase"
                                    >
                                        To
                                    </Label>
                                    <Input
                                        id="rel-to"
                                        type="date"
                                        value={toDate}
                                        onChange={(e) =>
                                            setToDate(e.target.value)
                                        }
                                        className="h-8 text-xs"
                                    />
                                </div>
                            </>
                        )}

                        <div className="min-w-[150px] space-y-1">
                            <Label
                                htmlFor="rel-city"
                                className="text-[11px] font-semibold uppercase"
                            >
                                City
                            </Label>
                            <Select value={cityId} onValueChange={setCityId}>
                                <SelectTrigger
                                    id="rel-city"
                                    size="sm"
                                    className="text-xs"
                                >
                                    <SelectValue placeholder="All cities" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        All Cities
                                    </SelectItem>
                                    {cities.map((c) => (
                                        <SelectItem
                                            key={c.id}
                                            value={String(c.id)}
                                        >
                                            {c.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="min-w-[200px] flex-1 space-y-1">
                            <Label
                                htmlFor="rel-search"
                                className="text-[11px] font-semibold uppercase"
                            >
                                Property or Partner
                            </Label>
                            <div className="relative">
                                <Search className="pointer-events-none absolute top-2 left-2.5 size-3.5 text-muted-foreground" />
                                <Input
                                    id="rel-search"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Search property, reference, or owner..."
                                    className="h-8 pl-8 text-xs"
                                />
                            </div>
                        </div>

                        <label className="flex h-8 cursor-pointer items-center gap-2 rounded-md border border-border px-2.5 text-xs">
                            <Checkbox
                                checked={incidentsOnly}
                                onCheckedChange={(checked) =>
                                    setIncidentsOnly(checked === true)
                                }
                            />
                            <span>Incidents &amp; Open Cases Only</span>
                        </label>

                        <div className="flex items-center gap-2">
                            <Button type="submit" size="sm" variant="plum">
                                <Filter className="size-3.5" />
                                <span>Apply</span>
                            </Button>
                            {(filters.city_id !== null ||
                                filters.search !== '' ||
                                filters.incidents_only ||
                                filters.range !== 'last_30_days') && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={resetFilters}
                                >
                                    <X className="size-3.5" />
                                    <span>Reset</span>
                                </Button>
                            )}
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard
                    label="Verified Stay Honored Rate"
                    value={platformTotals.honored_rate_display}
                    helperText={`${platformTotals.legacy_unrecorded_stays} legacy unrecorded stays excluded`}
                    icon={CheckCircle2}
                />
                <StatCard
                    label="Confirmed Partner Failures"
                    value={platformTotals.confirmed_partner_failures}
                    helperText={`${platformTotals.partner_cancelled_count} partner cancellations in window`}
                    icon={AlertCircle}
                />
                <StatCard
                    label="Unresolved / Unverified Cases"
                    value={platformTotals.unresolved_cases}
                    helperText="Pending admin verification before attribution"
                    icon={ShieldAlert}
                />
                <StatCard
                    label="Partner-Caused Relocations"
                    value={platformTotals.partner_caused_relocations}
                    helperText={`Subsidy cost: ${formatInr(platformTotals.relocation_subsidy_minor)}`}
                    icon={Building2}
                />
            </div>

            <Tabs defaultValue="properties" className="w-full">
                <TabsList variant="pill" label="Reliability views">
                    <TabsTrigger value="properties" className="tabular-nums">
                        Properties ({properties.length})
                    </TabsTrigger>
                    <TabsTrigger value="owners" className="tabular-nums">
                        Partner Portfolio Rollup ({owners.length})
                    </TabsTrigger>
                </TabsList>

                <TabsContent value="properties" className="mt-4">
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="font-heading text-base font-bold text-brand-ink dark:text-foreground">
                                Property Reliability Breakdown
                            </CardTitle>
                            <CardDescription className="text-xs">
                                Ordered by confirmed partner failures,
                                unresolved cases, partner-caused relocations,
                                and stay volume.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            {properties.length === 0 ? (
                                <div className="p-10 text-center text-xs text-muted-foreground">
                                    No properties match the selected filter
                                    criteria in this period.
                                </div>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-y border-brand-surface bg-brand-canvas/40 font-heading text-[11px] font-semibold tracking-wider text-brand-ink uppercase dark:border-border dark:bg-muted/40 dark:text-foreground">
                                            <tr>
                                                <th className="px-4 py-3">
                                                    Property &amp; Partner
                                                </th>
                                                <th className="px-4 py-3">
                                                    Honored Stays
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Partner Cancels
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Confirmed Faults
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Unresolved Cases
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Relocations
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Excluded (Guest)
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Guest Rating
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-brand-surface/70 tabular-nums dark:divide-border">
                                            {properties.map((row) => (
                                                <tr
                                                    key={row.property_id}
                                                    className="hover:bg-brand-canvas/25 dark:hover:bg-muted/30"
                                                >
                                                    <td className="px-4 py-3">
                                                        <Link
                                                            href={`/admin/properties/${row.property_id}`}
                                                            className="font-heading font-semibold text-brand-ink hover:text-brand-accent hover:underline dark:text-foreground"
                                                        >
                                                            {row.property_name}
                                                        </Link>
                                                        <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-muted-foreground">
                                                            <span className="font-mono">
                                                                {
                                                                    row.property_reference
                                                                }
                                                            </span>
                                                            {row.city && (
                                                                <span>
                                                                    ·{' '}
                                                                    {
                                                                        row.city
                                                                            .name
                                                                    }
                                                                </span>
                                                            )}
                                                            {row.owner && (
                                                                <span>
                                                                    ·{' '}
                                                                    {
                                                                        row
                                                                            .owner
                                                                            .name
                                                                    }
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        {row.honored_rate_percent !==
                                                        null ? (
                                                            <span className="font-semibold text-brand-ink dark:text-foreground">
                                                                {
                                                                    row.honored_rate_display
                                                                }
                                                            </span>
                                                        ) : (
                                                            <Badge variant="outline">
                                                                Insufficient
                                                                data
                                                            </Badge>
                                                        )}
                                                        {row.legacy_unrecorded_stays >
                                                            0 && (
                                                            <div className="text-[10px] text-muted-foreground">
                                                                {
                                                                    row.legacy_unrecorded_stays
                                                                }{' '}
                                                                legacy
                                                                unrecorded
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right font-semibold">
                                                        {
                                                            row.partner_cancelled_count
                                                        }
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        <span
                                                            className={
                                                                row.confirmed_partner_failures >
                                                                0
                                                                    ? 'font-bold text-status-error-fg'
                                                                    : 'text-muted-foreground'
                                                            }
                                                        >
                                                            {
                                                                row.confirmed_partner_failures
                                                            }
                                                        </span>
                                                        {(row.confirmed_accommodation_failures >
                                                            0 ||
                                                            row.confirmed_food_complaints >
                                                                0) && (
                                                            <div className="text-[10px] text-muted-foreground">
                                                                {
                                                                    row.confirmed_accommodation_failures
                                                                }{' '}
                                                                stay ·{' '}
                                                                {
                                                                    row.confirmed_food_complaints
                                                                }{' '}
                                                                food
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        {row.unresolved_cases >
                                                        0 ? (
                                                            <StatusBadge
                                                                status="warning"
                                                                label={String(
                                                                    row.unresolved_cases,
                                                                )}
                                                            />
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                0
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        <span className="font-semibold">
                                                            {
                                                                row.partner_caused_relocations
                                                            }
                                                        </span>
                                                        {row.relocation_subsidy_minor >
                                                            0 && (
                                                            <div className="text-[10px] text-muted-foreground">
                                                                {formatInr(
                                                                    row.relocation_subsidy_minor,
                                                                )}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right text-muted-foreground">
                                                        <div>
                                                            {
                                                                row.customer_cancellations
                                                            }{' '}
                                                            cancels
                                                        </div>
                                                        <div className="text-[10px]">
                                                            {
                                                                row.confirmed_customer_no_shows
                                                            }{' '}
                                                            no-shows
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        {row.average_rating !==
                                                        null ? (
                                                            <span className="inline-flex items-center gap-1 font-semibold">
                                                                <Star className="size-3 fill-amber-400 text-amber-500" />
                                                                {row.average_rating.toFixed(
                                                                    1,
                                                                )}{' '}
                                                                (
                                                                {
                                                                    row.published_review_count
                                                                }
                                                                )
                                                            </span>
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                No reviews
                                                            </span>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="owners" className="mt-4">
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="font-heading text-base font-bold text-brand-ink dark:text-foreground">
                                Owner Portfolio Reliability (Weighted)
                            </CardTitle>
                            <CardDescription className="text-xs">
                                Aggregated using exact stay numerators and
                                denominators across all properties owned by each
                                partner.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            {owners.length === 0 ? (
                                <div className="p-10 text-center text-xs text-muted-foreground">
                                    No partner portfolios match the selected
                                    filter criteria.
                                </div>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-y border-brand-surface bg-brand-canvas/40 font-heading text-[11px] font-semibold tracking-wider text-brand-ink uppercase dark:border-border dark:bg-muted/40 dark:text-foreground">
                                            <tr>
                                                <th className="px-4 py-3">
                                                    Partner
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Properties
                                                </th>
                                                <th className="px-4 py-3">
                                                    Weighted Honored Stays
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Confirmed Failures
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Unresolved Cases
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Partner Relocations
                                                </th>
                                                <th className="px-4 py-3 text-right">
                                                    Excluded Guest Cancels
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-brand-surface/70 tabular-nums dark:divide-border">
                                            {owners.map((owner) => (
                                                <tr
                                                    key={owner.owner_id}
                                                    className="hover:bg-brand-canvas/25 dark:hover:bg-muted/30"
                                                >
                                                    <td className="px-4 py-3">
                                                        <div className="font-heading font-semibold text-brand-ink dark:text-foreground">
                                                            {owner.owner_name}
                                                        </div>
                                                        <div className="text-[11px] text-muted-foreground">
                                                            {owner.owner_email}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 text-right font-semibold">
                                                        {owner.property_count}
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        {owner.honored_rate_percent !==
                                                        null ? (
                                                            <span className="font-semibold text-brand-ink dark:text-foreground">
                                                                {
                                                                    owner.honored_rate_display
                                                                }
                                                            </span>
                                                        ) : (
                                                            <Badge variant="outline">
                                                                Insufficient
                                                                data
                                                            </Badge>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right font-semibold">
                                                        {
                                                            owner.confirmed_partner_failures
                                                        }
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        {owner.unresolved_cases}
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        {
                                                            owner.partner_caused_relocations
                                                        }
                                                    </td>
                                                    <td className="px-4 py-3 text-right text-muted-foreground">
                                                        {
                                                            owner.customer_cancellations
                                                        }{' '}
                                                        cancels ·{' '}
                                                        {
                                                            owner.confirmed_customer_no_shows
                                                        }{' '}
                                                        no-shows
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>
            </Tabs>
        </div>
    );
}

AdminPartnerReliability.layout = {
    breadcrumbs: [
        { title: 'Admin Dashboard', href: dashboard() },
        { title: 'Partner Reliability', href: '/admin/reliability' },
    ],
};
