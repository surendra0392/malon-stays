import { formatInr } from '@/lib/currency';
import { Head, Link, router } from '@inertiajs/react';
import {
    Download,
    Eye,
    FileSpreadsheet,
    Filter,
    Info,
    Wallet,
    X,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    OWNER_FINANCE_TABS,
    OwnerSectionTabs,
} from '@/components/owner/owner-section-tabs';
import { Pagination } from '@/components/shared/pagination';
import {
    StatusBadge,
    type SemanticStatus,
} from '@/components/shared/status-badge';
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
import type { PartnerSettlement } from '@/types';

interface Props {
    settlements: {
        data: PartnerSettlement[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
    metrics: {
        settled_total_minor: number;
        received_settled_minor?: number;
        reversed_transfers_minor?: number;
        approved_total_minor: number;
        transfer_pending_total_minor?: number;
        pending_total_minor: number;
        on_hold_total_minor: number;
        failed_total_minor?: number;
        unsettled_total_minor?: number;
        commission_paid_minor: number;
        commission_gst_minor?: number;
        tax_deducted_minor: number;
    };
    properties?: Array<{ id: number; name: string }>;
    filters: {
        status?: string | null;
        from?: string | null;
        to?: string | null;
        property_id?: number | null;
    };
}

function getStatusSemantic(status: string): SemanticStatus {
    switch (status) {
        case 'settled':
            return 'active';
        case 'approved':
            return 'verified';
        case 'transfer_pending':
        case 'pending_approval':
            return 'processing';
        case 'failed':
            return 'rejected';
        case 'on_hold':
            return 'suspended';
        case 'cancelled':
            return 'neutral';
        default:
            return 'pending';
    }
}

export default function OwnerSettlementsIndex({
    settlements,
    metrics,
    properties = [],
    filters,
}: Props) {
    const [fromDate, setFromDate] = useState(filters.from ?? '');
    const [toDate, setToDate] = useState(filters.to ?? '');
    const [selectedPropertyId, setSelectedPropertyId] = useState(
        filters.property_id ? String(filters.property_id) : 'all',
    );

    const navigateWithFilters = (overrides: {
        status?: string | null;
        from?: string | null;
        to?: string | null;
        property_id?: string | null;
    }) => {
        const nextStatus =
            overrides.status !== undefined ? overrides.status : filters.status;
        const nextFrom =
            overrides.from !== undefined ? overrides.from : fromDate;
        const nextTo = overrides.to !== undefined ? overrides.to : toDate;
        const nextProp =
            overrides.property_id !== undefined
                ? overrides.property_id
                : selectedPropertyId;

        const params: Record<string, string> = {};
        if (nextStatus) {
            params.status = nextStatus;
        }
        if (nextFrom) {
            params.from = nextFrom;
        }
        if (nextTo) {
            params.to = nextTo;
        }
        if (nextProp && nextProp !== 'all') {
            params.property_id = nextProp;
        }

        router.get('/owner/settlements', params, {
            preserveState: true,
            replace: true,
        });
    };

    const handleFilterChange = (status: string) => {
        navigateWithFilters({ status: status || null });
    };

    const handlePeriodSubmit = (e: FormEvent) => {
        e.preventDefault();
        navigateWithFilters({});
    };

    const resetPeriodFilters = () => {
        setFromDate('');
        setToDate('');
        setSelectedPropertyId('all');
        router.get(
            '/owner/settlements',
            filters.status ? { status: filters.status } : {},
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Partner Settlements & Earnings" />

            <div className="space-y-6">
                <OwnerSectionTabs
                    items={OWNER_FINANCE_TABS}
                    ariaLabel="Earnings and payouts navigation"
                />

                {/* Header */}
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div className="flex items-center gap-2">
                            <span className="inline-flex size-9 items-center justify-center rounded-xl bg-brand-accent/12 text-brand-accent">
                                <Wallet className="size-5" />
                            </span>
                            <h1 className="font-heading text-2xl font-bold tracking-tight text-brand-ink sm:text-3xl dark:text-foreground">
                                Settlements &amp; Earnings
                            </h1>
                        </div>
                        <p className="mt-1 font-body text-sm text-brand-ink-muted dark:text-muted-foreground">
                            Transparent booking-level settlement statements,
                            contractual commission deductions, and provider
                            transfers.
                        </p>
                    </div>
                </div>

                {/* Regulatory Disclosure Banner */}
                <div className="rounded-2xl border border-brand-surface bg-card p-4 shadow-malon-card dark:border-border">
                    <div className="flex items-start gap-3">
                        <Info className="mt-0.5 size-4.5 shrink-0 text-brand-accent" />
                        <div className="text-xs leading-relaxed text-brand-ink-muted dark:text-muted-foreground">
                            <strong className="font-semibold text-brand-ink dark:text-foreground">
                                RBI Payment Provider Settlement:
                            </strong>{' '}
                            MalonStays facilitates bookings and calculates
                            contractual commissions under your agreed terms.
                            Fund transfers are disbursed directly through
                            authorized payment aggregator infrastructure
                            (Cashfree Easy Split) to your verified settlement
                            bank account. MalonStays does not operate
                            stored-value wallets or hold escrow funds.
                        </div>
                    </div>
                </div>

                {/* Metrics Overview Cards */}
                <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription className="text-xs font-medium text-brand-ink-muted dark:text-muted-foreground">
                                Total Settled (Paid)
                            </CardDescription>
                            <CardTitle className="font-heading text-xl font-bold text-brand-ink tabular-nums sm:text-2xl dark:text-foreground">
                                {formatInr(
                                    metrics.received_settled_minor ??
                                        metrics.settled_total_minor,
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="pt-0 text-[11px] text-status-success-fg">
                            {(metrics.reversed_transfers_minor ?? 0) > 0
                                ? `Gross ${formatInr(metrics.settled_total_minor)} less ${formatInr(metrics.reversed_transfers_minor ?? 0)} reversed`
                                : 'Disbursed to verified bank account'}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription className="text-xs font-medium text-brand-ink-muted dark:text-muted-foreground">
                                Transfer Pipeline
                            </CardDescription>
                            <CardTitle className="font-heading text-xl font-bold text-brand-accent tabular-nums sm:text-2xl">
                                {formatInr(
                                    metrics.approved_total_minor +
                                        (metrics.transfer_pending_total_minor ??
                                            0),
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="pt-0 text-[11px] text-brand-ink-muted dark:text-muted-foreground">
                            Approved {formatInr(metrics.approved_total_minor)} ·{' '}
                            Disbursing{' '}
                            {formatInr(
                                metrics.transfer_pending_total_minor ?? 0,
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription className="text-xs font-medium text-brand-ink-muted dark:text-muted-foreground">
                                Draft, Review &amp; Held
                            </CardDescription>
                            <CardTitle className="font-heading text-xl font-bold text-brand-ink tabular-nums sm:text-2xl dark:text-foreground">
                                {formatInr(
                                    metrics.pending_total_minor +
                                        metrics.on_hold_total_minor,
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="pt-0 text-[11px] text-brand-ink-muted dark:text-muted-foreground">
                            Review {formatInr(metrics.pending_total_minor)} ·
                            Hold {formatInr(metrics.on_hold_total_minor)}
                            {(metrics.failed_total_minor ?? 0) > 0
                                ? ` · Failed ${formatInr(metrics.failed_total_minor ?? 0)}`
                                : ''}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription className="text-xs font-medium text-brand-ink-muted dark:text-muted-foreground">
                                Commission &amp; Statutory Tax
                            </CardDescription>
                            <CardTitle className="font-heading text-xl font-bold text-brand-ink tabular-nums sm:text-2xl dark:text-foreground">
                                {formatInr(metrics.commission_paid_minor)}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="pt-0 text-[11px] text-brand-ink-muted dark:text-muted-foreground">
                            GST {formatInr(metrics.commission_gst_minor ?? 0)} ·{' '}
                            TDS {formatInr(metrics.tax_deducted_minor)}
                        </CardContent>
                    </Card>
                </div>

                {/* Filter Tabs + Period/Property Filters */}
                <div className="flex flex-col gap-3 rounded-2xl border border-brand-surface/80 bg-card p-3 shadow-malon-card dark:border-border">
                    <div className="inline-flex flex-wrap items-center gap-1.5">
                        {[
                            { key: 'all', label: 'All Statements' },
                            { key: 'draft', label: 'Draft' },
                            {
                                key: 'pending_approval',
                                label: 'Pending Approval',
                            },
                            { key: 'approved', label: 'Approved' },
                            {
                                key: 'transfer_pending',
                                label: 'Transfer Pending',
                            },
                            { key: 'settled', label: 'Settled' },
                            { key: 'on_hold', label: 'On Hold' },
                            { key: 'failed', label: 'Failed' },
                        ].map((st) => {
                            const active =
                                (!filters.status && st.key === 'all') ||
                                filters.status === st.key;
                            return (
                                <button
                                    key={st.key}
                                    type="button"
                                    onClick={() =>
                                        handleFilterChange(
                                            st.key === 'all' ? '' : st.key,
                                        )
                                    }
                                    className={`rounded-xl px-3.5 py-2 text-xs font-semibold transition-all ${
                                        active
                                            ? 'bg-brand-ink text-brand-canvas shadow-xs dark:bg-malon-sand dark:text-malon-charcoal'
                                            : 'text-brand-ink-muted hover:bg-brand-canvas/80 hover:text-brand-ink dark:text-muted-foreground dark:hover:bg-muted dark:hover:text-foreground'
                                    }`}
                                >
                                    {st.label}
                                </button>
                            );
                        })}
                    </div>

                    <form
                        onSubmit={handlePeriodSubmit}
                        className="flex flex-wrap items-end gap-3 border-t border-brand-surface/70 pt-3 dark:border-border"
                    >
                        <div className="space-y-1">
                            <Label
                                htmlFor="settlement-from"
                                className="text-[11px] font-semibold uppercase"
                            >
                                Period End From
                            </Label>
                            <Input
                                id="settlement-from"
                                type="date"
                                value={fromDate}
                                onChange={(e) => setFromDate(e.target.value)}
                                className="h-8 text-xs"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label
                                htmlFor="settlement-to"
                                className="text-[11px] font-semibold uppercase"
                            >
                                Period End To
                            </Label>
                            <Input
                                id="settlement-to"
                                type="date"
                                value={toDate}
                                onChange={(e) => setToDate(e.target.value)}
                                className="h-8 text-xs"
                            />
                        </div>
                        {properties.length > 0 && (
                            <div className="min-w-[190px] space-y-1">
                                <Label
                                    htmlFor="settlement-property"
                                    className="text-[11px] font-semibold uppercase"
                                >
                                    Property
                                </Label>
                                <Select
                                    value={selectedPropertyId}
                                    onValueChange={setSelectedPropertyId}
                                >
                                    <SelectTrigger
                                        id="settlement-property"
                                        aria-label="Filter settlements by property"
                                        size="sm"
                                        className="text-xs"
                                    >
                                        <SelectValue placeholder="All properties" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">
                                            All Properties
                                        </SelectItem>
                                        {properties.map((p) => (
                                            <SelectItem
                                                key={p.id}
                                                value={String(p.id)}
                                            >
                                                {p.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}
                        <div className="flex items-center gap-2">
                            <Button type="submit" size="sm" variant="plum">
                                <Filter className="size-3.5" />
                                <span>Filter Batches</span>
                            </Button>
                            {(filters.from ||
                                filters.to ||
                                filters.property_id) && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={resetPeriodFilters}
                                >
                                    <X className="size-3.5" />
                                    <span>Clear</span>
                                </Button>
                            )}
                        </div>
                    </form>
                </div>

                {/* Settlements Table */}
                <div className="overflow-hidden rounded-2xl border border-brand-surface/90 bg-card shadow-malon-card dark:border-border">
                    {settlements.data.length === 0 ? (
                        <div className="p-12 text-center">
                            <FileSpreadsheet className="mx-auto size-12 text-brand-ink-muted/40 dark:text-muted-foreground/50" />
                            <h3 className="mt-4 font-heading text-lg font-semibold text-brand-ink dark:text-foreground">
                                No Settlement Statements Found
                            </h3>
                            <p className="mt-1 text-sm text-brand-ink-muted dark:text-muted-foreground">
                                Once customer bookings pass the scheduled
                                checkout date and settlement review, statements
                                will appear here.
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left font-body text-sm">
                                <thead className="border-b border-brand-surface bg-brand-canvas/40 text-xs font-semibold text-brand-ink dark:border-border dark:bg-muted/45 dark:text-foreground">
                                    <tr>
                                        <th className="px-6 py-4">Reference</th>
                                        <th className="px-6 py-4">
                                            Stay Period
                                        </th>
                                        <th className="px-6 py-4 text-right">
                                            Gross Bookings
                                        </th>
                                        <th className="px-6 py-4 text-right">
                                            Commission
                                        </th>
                                        <th className="px-6 py-4 text-right">
                                            Net Payable
                                        </th>
                                        <th className="px-6 py-4">Status</th>
                                        <th className="px-6 py-4 text-right">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-brand-surface/70 dark:divide-border">
                                    {settlements.data.map((settlement) => (
                                        <tr
                                            key={settlement.id}
                                            className="transition-colors hover:bg-brand-canvas/25 dark:hover:bg-muted/35"
                                        >
                                            <td className="px-6 py-4 font-medium text-brand-ink dark:text-foreground">
                                                <div className="font-mono text-xs font-semibold text-brand-ink dark:text-foreground">
                                                    {
                                                        settlement.settlement_reference
                                                    }
                                                </div>
                                                <div className="text-[11px] text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                                    {settlement.items_count}{' '}
                                                    booking(s)
                                                </div>
                                            </td>
                                            <td className="px-6 py-4 text-xs text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                                {settlement.period_start} to{' '}
                                                {settlement.period_end}
                                            </td>
                                            <td className="px-6 py-4 text-right font-medium text-brand-ink tabular-nums dark:text-foreground">
                                                {formatInr(
                                                    settlement.gross_booking_value_minor,
                                                )}
                                            </td>
                                            <td className="px-6 py-4 text-right text-xs text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                                -
                                                {formatInr(
                                                    settlement.commission_amount_minor,
                                                )}
                                            </td>
                                            <td className="px-6 py-4 text-right font-semibold text-brand-ink tabular-nums dark:text-foreground">
                                                {formatInr(
                                                    settlement.net_settlement_amount_minor,
                                                )}
                                            </td>
                                            <td className="px-6 py-4">
                                                <StatusBadge
                                                    status={getStatusSemantic(
                                                        settlement.status,
                                                    )}
                                                    label={
                                                        settlement.status_label
                                                    }
                                                />
                                            </td>
                                            <td className="px-6 py-4 text-right">
                                                <div className="flex items-center justify-end gap-2">
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <Link
                                                            href={`/owner/settlements/${settlement.settlement_reference}`}
                                                        >
                                                            <Eye className="mr-1 size-4" />
                                                            View
                                                        </Link>
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                        title="Download Settlement CSV / Excel"
                                                    >
                                                        <a
                                                            href={`/owner/settlements/${settlement.settlement_reference}/export-csv`}
                                                            download={`settlement-${settlement.settlement_reference}.csv`}
                                                        >
                                                            <Download className="mr-1 size-4 text-brand-accent" />
                                                            CSV
                                                        </a>
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <Link
                                                            href={`/owner/settlements/${settlement.settlement_reference}/statement`}
                                                        >
                                                            Statement
                                                        </Link>
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-brand-surface/80 bg-brand-canvas/25 px-6 py-3.5 dark:border-border dark:bg-muted/20">
                                <p className="text-xs text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                    Showing{' '}
                                    <span className="font-semibold text-brand-ink dark:text-foreground">
                                        {settlements.data.length}
                                    </span>{' '}
                                    of{' '}
                                    <span className="font-semibold text-brand-ink dark:text-foreground">
                                        {settlements.total}
                                    </span>{' '}
                                    settlement
                                    {settlements.total === 1 ? '' : 's'}
                                </p>
                                <Pagination
                                    currentPage={settlements.current_page}
                                    totalPages={settlements.last_page}
                                    onPageChange={(page) =>
                                        router.get(
                                            '/owner/settlements',
                                            {
                                                ...(filters.status
                                                    ? { status: filters.status }
                                                    : {}),
                                                page,
                                            },
                                            {
                                                preserveState: true,
                                                preserveScroll: true,
                                            },
                                        )
                                    }
                                />
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </>
    );
}
