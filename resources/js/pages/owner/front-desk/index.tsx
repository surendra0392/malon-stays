import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowDownLeft,
    ArrowRightLeft,
    ArrowUpRight,
    Building2,
    Calendar,
    CalendarCheck,
    CheckCircle2,
    Clock,
    DoorClosed,
    DoorOpen,
    Eye,
    Home,
    KeyRound,
    LogIn,
    LogOut,
    Mail,
    Phone,
    Search,
} from 'lucide-react';
import { useState } from 'react';
import { MascotIllustration } from '@/components/brand/mascot-illustration';
import {
    OWNER_BOOKINGS_TABS,
    OwnerSectionTabs,
} from '@/components/owner/owner-section-tabs';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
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
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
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
import { Textarea } from '@/components/ui/textarea';
import { formatReservationDateTimeShort } from '@/lib/reservation-format';
import { dashboard } from '@/routes/owner';
import type { ReservationFulfillmentSnapshot } from '@/types';

type FrontDeskReservation = {
    id: number;
    booking_reference: string;
    property_id: number;
    property_name: string;
    room_type_name: string;
    guest_name: string;
    guest_phone?: string | null;
    guest_email?: string | null;
    guest_gender?: string | null;
    guest_composition?: string | null;
    guests_count: number;
    check_in_date: string;
    checkout_date: string;
    original_checkout_date?: string;
    is_extended?: boolean;
    confirmed_extension_days?: number;
    stay_nights: number;
    status: string;
    status_label: string;
    early_check_in_requested: boolean;
    requested_arrival_time?: string | null;
    checked_in_at?: string | null;
    checked_out_at?: string | null;
    check_in_notes?: string | null;
    checkout_notes?: string | null;
    total_amount_rupees: string;
    allocated_rooms: Array<{
        room_id: number;
        room_number: string;
        floor_number?: string | null;
        allocated_quantity?: number;
    }>;
    room_history?: Array<{
        property_room_id: number;
        room_number: string;
        floor_number?: string | null;
        allocated_quantity: number;
        status: string;
        status_label: string;
        action: string;
        previous_rooms: string[];
        replaced_by_rooms: string[];
        allocated_at?: string | null;
        released_at?: string | null;
    }>;
    allocated_quantity?: number;
    required_quantity?: number;
    is_allocated: boolean;
    is_overdue_arrival: boolean;
    is_overdue_departure: boolean;
    is_overdue_checkout?: boolean;
    fulfillment?: ReservationFulfillmentSnapshot;
    case_reference?: string | null;
};

type Props = {
    properties: Array<{
        id: number;
        name: string;
        property_reference: string;
    }>;
    filters: {
        date: string;
        property_id: number | null;
        tab: string;
        search: string;
    };
    stats: {
        arrivals_count: number;
        departures_count: number;
        in_house_count: number;
        upcoming_count: number;
        checked_out_count?: number;
        no_shows_count?: number;
        overdue_arrivals_count?: number;
        overdue_departures_count?: number;
        unallocated_count: number;
    };
    arrivals: FrontDeskReservation[];
    departures: FrontDeskReservation[];
    inHouse: FrontDeskReservation[];
    upcoming: FrontDeskReservation[];
    history: FrontDeskReservation[];
    noShows?: FrontDeskReservation[];
    status?: string;
};

export default function OwnerFrontDeskIndex({
    properties,
    filters,
    stats,
    arrivals,
    departures,
    inHouse,
    upcoming,
    history,
    noShows = [],
    status,
}: Props) {
    const [selectedTab, setSelectedTab] = useState(filters.tab || 'arrivals');
    const [tabPages, setTabPages] = useState<Record<string, number>>({});
    const frontDeskPageSize = 10;

    const renderPaginatedList = (
        items: FrontDeskReservation[],
        type:
            | 'arrival'
            | 'departure'
            | 'in_house'
            | 'upcoming'
            | 'history'
            | 'no_show',
        label: string,
    ) => {
        const totalPages = Math.max(
            1,
            Math.ceil(items.length / frontDeskPageSize),
        );
        const currentPage = Math.min(tabPages[type] ?? 1, totalPages);
        const paged = items.slice(
            (currentPage - 1) * frontDeskPageSize,
            currentPage * frontDeskPageSize,
        );

        return (
            <div className="space-y-3">
                {paged.map((res) => renderReservationCard(res, type))}
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-brand-surface/80 pt-3 dark:border-border">
                    <p className="text-xs text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                        Showing {(currentPage - 1) * frontDeskPageSize + 1}–
                        {Math.min(
                            currentPage * frontDeskPageSize,
                            items.length,
                        )}{' '}
                        of {items.length} {label}
                    </p>
                    <Pagination
                        currentPage={currentPage}
                        totalPages={totalPages}
                        onPageChange={(page) =>
                            setTabPages((prev) => ({ ...prev, [type]: page }))
                        }
                    />
                </div>
            </div>
        );
    };
    const [checkInModalRes, setCheckInModalRes] =
        useState<FrontDeskReservation | null>(null);
    const [checkOutModalRes, setCheckOutModalRes] =
        useState<FrontDeskReservation | null>(null);
    const [noShowModalRes, setNoShowModalRes] =
        useState<FrontDeskReservation | null>(null);
    const [approvingEarlyRef, setApprovingEarlyRef] = useState<string | null>(
        null,
    );

    // Check-in form
    const checkInForm = useForm({
        id_verified: false,
        key_issued: false,
        notes: '',
    });

    // Check-out form
    const checkOutForm = useForm({
        key_returned: false,
        room_inspected: false,
        notes: '',
        departure_reason: '',
    });

    // No-show form
    const noShowForm = useForm({
        reason: '',
    });

    const updateFilter = (key: string, value: string | number | null) => {
        router.get(
            '/owner/front-desk',
            {
                ...filters,
                tab: selectedTab,
                [key]: value === 'all' ? null : value,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const handleSearch = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        const form = e.currentTarget;
        const input = form.elements.namedItem('search') as HTMLInputElement;
        updateFilter('search', input.value.trim() || null);
    };

    const submitCheckIn = (e: React.FormEvent) => {
        e.preventDefault();
        if (!checkInModalRes) return;

        checkInForm.post(
            `/owner/front-desk/${checkInModalRes.booking_reference}/check-in`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    setCheckInModalRes(null);
                    checkInForm.reset();
                },
            },
        );
    };

    const submitCheckOut = (e: React.FormEvent) => {
        e.preventDefault();
        if (!checkOutModalRes) return;

        checkOutForm.post(
            `/owner/front-desk/${checkOutModalRes.booking_reference}/check-out`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    setCheckOutModalRes(null);
                    checkOutForm.reset();
                },
            },
        );
    };

    const submitNoShow = (e: React.FormEvent) => {
        e.preventDefault();
        if (!noShowModalRes) return;

        noShowForm.post(
            `/owner/front-desk/${noShowModalRes.booking_reference}/no-show`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    setNoShowModalRes(null);
                    noShowForm.reset();
                },
            },
        );
    };

    const handleApproveEarlyCheckIn = (res: FrontDeskReservation) => {
        setApprovingEarlyRef(res.booking_reference);
        router.post(
            `/owner/front-desk/${res.booking_reference}/approve-early-check-in`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setApprovingEarlyRef(null),
            },
        );
    };

    const renderReservationCard = (
        res: FrontDeskReservation,
        type:
            | 'arrival'
            | 'departure'
            | 'in_house'
            | 'upcoming'
            | 'history'
            | 'no_show',
    ) => (
        <Card
            key={res.id}
            className={`border-brand-surface/80 transition-all hover:border-brand-accent/40 hover:shadow-md dark:border-border ${
                res.is_overdue_arrival || res.is_overdue_departure
                    ? 'border-status-warning-border bg-status-warning-bg/35'
                    : ''
            }`}
        >
            <CardContent className="p-5">
                <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    {/* Guest info & reservation details */}
                    <div className="space-y-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="font-heading text-base font-bold text-brand-ink dark:text-foreground">
                                {res.guest_name}
                            </span>
                            <Badge
                                variant="outline"
                                className="font-mono text-xs font-semibold text-brand-ink dark:text-foreground"
                            >
                                #{res.booking_reference}
                            </Badge>
                            <Badge
                                variant="secondary"
                                className="text-xs tabular-nums"
                            >
                                {res.guests_count} Guest
                                {res.guests_count === 1 ? '' : 's'}
                            </Badge>
                            {res.is_extended && (
                                <Badge className="border-emerald-300 bg-emerald-100 text-emerald-900 dark:border-emerald-500/40 dark:bg-emerald-950/70 dark:text-emerald-200">
                                    Extended (+
                                    {res.confirmed_extension_days ?? 0}d)
                                </Badge>
                            )}
                            {res.fulfillment?.is_no_show ? (
                                <Badge className="border-amber-400 bg-amber-100 text-amber-950 dark:border-amber-500/40 dark:bg-amber-950/70 dark:text-amber-200">
                                    <AlertTriangle className="mr-1 size-3" />
                                    {res.fulfillment?.no_show_confirmed_at
                                        ? 'No-Show Confirmed'
                                        : 'No-Show Reported'}
                                </Badge>
                            ) : res.fulfillment?.fulfillment_status ===
                              'review_required' ? (
                                <Badge className="border-orange-300 bg-orange-100 text-orange-950 dark:border-orange-400/40 dark:bg-orange-950/70 dark:text-orange-200">
                                    <AlertTriangle className="mr-1 size-3" />
                                    Under Review
                                </Badge>
                            ) : res.checked_out_at ? (
                                <Badge className="border-slate-300 bg-slate-100 text-slate-900 dark:border-slate-500/40 dark:bg-slate-900/60 dark:text-slate-200">
                                    <DoorClosed className="mr-1 size-3" />
                                    {res.fulfillment?.early_departure
                                        ? 'Checked Out (Early)'
                                        : 'Checked Out'}
                                </Badge>
                            ) : res.checked_in_at ? (
                                <Badge className="border-emerald-300 bg-emerald-100 text-emerald-900 dark:border-emerald-500/40 dark:bg-emerald-950/70 dark:text-emerald-200">
                                    <DoorOpen className="mr-1 size-3" />
                                    Checked In · In-House
                                </Badge>
                            ) : (
                                <Badge className="border-sky-300 bg-sky-100 text-sky-900 dark:border-sky-400/40 dark:bg-sky-950/70 dark:text-sky-200">
                                    <CalendarCheck className="mr-1 size-3" />
                                    Awaiting Check-In
                                </Badge>
                            )}
                            {res.early_check_in_requested && (
                                <Badge
                                    className={
                                        res.fulfillment?.early_check_in_approved
                                            ? 'border-emerald-300 bg-emerald-100 text-emerald-900 dark:border-emerald-500/40 dark:bg-emerald-950/60 dark:text-emerald-200'
                                            : 'border-amber-300 bg-amber-100 text-amber-900 dark:border-amber-500/40 dark:bg-amber-950/60 dark:text-amber-200'
                                    }
                                >
                                    <Clock className="mr-1 size-3" /> Early
                                    Arrival (
                                    {res.requested_arrival_time || 'Morning'})
                                    {res.fulfillment?.early_check_in_approved
                                        ? ' · Approved'
                                        : ''}
                                </Badge>
                            )}
                            {res.is_overdue_arrival && (
                                <Badge
                                    variant="destructive"
                                    className="text-xs"
                                >
                                    Overdue Arrival
                                </Badge>
                            )}
                            {res.is_overdue_departure && (
                                <Badge
                                    variant="destructive"
                                    className="text-xs"
                                >
                                    Overdue Checkout
                                </Badge>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-brand-ink-muted dark:text-muted-foreground">
                            <span className="flex items-center gap-1 font-medium text-brand-ink dark:text-foreground">
                                <Building2 className="size-3.5 text-brand-accent" />
                                {res.property_name}
                            </span>
                            <span className="flex items-center gap-1">
                                <DoorClosed className="size-3.5" />
                                {res.room_type_name}
                            </span>
                            {res.allocated_rooms.length > 0 ? (
                                <span className="flex flex-wrap items-center gap-1.5 font-semibold text-brand-ink dark:text-foreground">
                                    <KeyRound className="size-3.5 text-brand-accent" />
                                    <span>
                                        {res.checked_out_at
                                            ? 'Stayed in Room '
                                            : 'Room '}
                                        {res.allocated_rooms
                                            .map((r) => r.room_number)
                                            .join(', ')}
                                    </span>
                                    {res.room_history &&
                                        res.room_history.length >
                                            res.allocated_rooms.length && (
                                            <span className="inline-flex items-center gap-1 rounded-md border border-amber-300 bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-900 dark:border-amber-500/40 dark:bg-amber-950/60 dark:text-amber-200">
                                                <ArrowRightLeft className="size-2.5" />
                                                Room{' '}
                                                {res.room_history
                                                    .map((h) => h.room_number)
                                                    .join(' → ')}
                                            </span>
                                        )}
                                </span>
                            ) : (
                                <span className="flex items-center gap-1 font-medium text-orange-700 dark:text-orange-300">
                                    <AlertTriangle className="size-3.5" />
                                    No room allocated yet
                                </span>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                            <span className="flex items-center gap-1">
                                <Calendar className="size-3.5" />
                                <strong className="text-brand-ink dark:text-foreground">
                                    {res.check_in_date}
                                </strong>{' '}
                                to{' '}
                                <strong className="text-brand-ink dark:text-foreground">
                                    {res.checkout_date}
                                </strong>
                                {res.is_extended && res.original_checkout_date
                                    ? ` (Orig. ${res.original_checkout_date})`
                                    : ''}{' '}
                                ({res.stay_nights} night
                                {res.stay_nights === 1 ? '' : 's'})
                            </span>
                            {res.guest_phone && (
                                <a
                                    href={`tel:${res.guest_phone}`}
                                    className="flex items-center gap-1 font-medium text-brand-ink hover:text-brand-accent dark:text-foreground"
                                >
                                    <Phone className="size-3.5 text-brand-accent" />
                                    <span>{res.guest_phone}</span>
                                </a>
                            )}
                            {res.guest_email && (
                                <a
                                    href={`mailto:${res.guest_email}`}
                                    className="flex items-center gap-1 text-brand-ink-muted hover:text-brand-ink dark:text-muted-foreground dark:hover:text-foreground"
                                >
                                    <Mail className="size-3.5 text-brand-accent" />
                                    <span>{res.guest_email}</span>
                                </a>
                            )}
                            <span>Total: ₹{res.total_amount_rupees}</span>
                        </div>

                        {res.checked_in_at && (
                            <p className="text-[11px] text-status-success-fg">
                                Checked in on{' '}
                                {formatReservationDateTimeShort(
                                    res.checked_in_at,
                                )}{' '}
                                {res.check_in_notes &&
                                    `— "${res.check_in_notes}"`}
                            </p>
                        )}

                        {res.checked_out_at && (
                            <p className="text-[11px] font-medium text-slate-700 dark:text-slate-300">
                                Checked out on{' '}
                                {formatReservationDateTimeShort(
                                    res.checked_out_at,
                                )}{' '}
                                {res.fulfillment?.departure_reason &&
                                    `(${res.fulfillment.departure_reason}) `}
                                {res.checkout_notes &&
                                    `— "${res.checkout_notes}"`}
                            </p>
                        )}

                        {res.fulfillment?.no_show_reason && (
                            <p className="text-[11px] font-medium text-amber-800 dark:text-amber-300">
                                No-show reason: {res.fulfillment.no_show_reason}
                            </p>
                        )}
                    </div>

                    {/* Operational action buttons */}
                    <div className="flex flex-wrap items-center gap-2 pt-2 lg:pt-0">
                        {type === 'arrival' &&
                            res.fulfillment?.can_approve_early_check_in && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={
                                        approvingEarlyRef ===
                                        res.booking_reference
                                    }
                                    onClick={() =>
                                        handleApproveEarlyCheckIn(res)
                                    }
                                    className="border-amber-300 text-amber-900 hover:bg-amber-50 dark:border-amber-500/40 dark:text-amber-200"
                                >
                                    <Clock className="mr-1.5 size-4" />
                                    {approvingEarlyRef === res.booking_reference
                                        ? 'Approving...'
                                        : 'Approve Early Check-In'}
                                </Button>
                            )}

                        {type === 'arrival' && res.is_allocated && (
                            <Button
                                size="sm"
                                disabled={
                                    res.fulfillment?.can_check_in === false
                                }
                                title={
                                    res.fulfillment?.check_in_block_reason ??
                                    undefined
                                }
                                onClick={() => {
                                    setCheckInModalRes(res);
                                    checkInForm.reset();
                                }}
                                className="bg-emerald-600 font-medium text-white hover:bg-emerald-700"
                            >
                                <LogIn className="mr-1.5 size-4" /> Check In
                                Guest
                            </Button>
                        )}

                        {res.fulfillment?.can_report_no_show && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    setNoShowModalRes(res);
                                    noShowForm.reset();
                                }}
                                className="border-amber-400 text-amber-900 hover:bg-amber-50 dark:border-amber-500/50 dark:text-amber-200"
                            >
                                <AlertTriangle className="mr-1.5 size-4" />
                                Report No-Show
                            </Button>
                        )}

                        {(type === 'departure' || type === 'in_house') && (
                            <Button
                                size="sm"
                                variant={
                                    type === 'departure' ? 'default' : 'outline'
                                }
                                onClick={() => {
                                    setCheckOutModalRes(res);
                                    checkOutForm.reset();
                                }}
                                className={
                                    type === 'departure'
                                        ? 'bg-slate-700 font-medium text-white hover:bg-slate-800'
                                        : 'border-slate-300 text-slate-700 hover:bg-slate-700 hover:text-white dark:border-slate-500/60 dark:text-slate-300 dark:hover:bg-slate-700 dark:hover:text-white'
                                }
                            >
                                <LogOut className="mr-1.5 size-4" /> Check Out
                                Guest
                            </Button>
                        )}

                        {!res.is_allocated &&
                            type !== 'history' &&
                            type !== 'no_show' && (
                                <Button
                                    size="sm"
                                    asChild
                                    className="bg-malon-charcoal font-medium text-malon-ivory hover:bg-malon-charcoal/90 dark:bg-malon-sand dark:text-malon-charcoal"
                                >
                                    <Link
                                        href={`/owner/reservations/${res.booking_reference}#room-allocation-card`}
                                    >
                                        <KeyRound className="mr-1.5 size-4" />{' '}
                                        Assign Room First
                                    </Link>
                                </Button>
                            )}

                        {res.case_reference && (
                            <Button size="sm" variant="outline" asChild>
                                <Link
                                    href={`/owner/complaints/${res.case_reference}`}
                                >
                                    Case #{res.case_reference}
                                </Link>
                            </Button>
                        )}

                        <Button size="sm" variant="outline" asChild>
                            <Link
                                href={`/owner/reservations/${res.booking_reference}`}
                            >
                                <Eye className="mr-1.5 size-4" /> Details
                            </Link>
                        </Button>
                    </div>
                </div>
            </CardContent>
        </Card>
    );

    return (
        <div className="space-y-6">
            <Head title="Check-ins & Check-outs · Front Desk" />

            <OwnerSectionTabs
                items={OWNER_BOOKINGS_TABS}
                ariaLabel="Bookings and front desk navigation"
            />

            {/* Header */}
            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <PageHeader
                    eyebrow="Front Desk Operations"
                    title="Check-ins & Check-outs"
                    description="Daily guest arrivals, scheduled departures, room key handover, and in-house stay management."
                />

                {/* Filters toolbar */}
                <div className="flex flex-wrap items-center gap-2">
                    {/* Date filter */}
                    <div className="flex items-center gap-1.5">
                        <Label
                            htmlFor="date-filter"
                            className="text-xs text-brand-ink-muted dark:text-muted-foreground"
                        >
                            Date:
                        </Label>
                        <Input
                            id="date-filter"
                            type="date"
                            value={filters.date}
                            onChange={(e) =>
                                updateFilter('date', e.target.value)
                            }
                            className="h-10 w-[150px] text-xs dark:[color-scheme:dark]"
                        />
                    </div>

                    {/* Property filter */}
                    <Select
                        value={
                            filters.property_id
                                ? String(filters.property_id)
                                : 'all'
                        }
                        onValueChange={(v) => updateFilter('property_id', v)}
                    >
                        <SelectTrigger size="sm" className="w-[180px] text-xs">
                            <SelectValue placeholder="All Properties" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">All Properties</SelectItem>
                            {properties.map((p) => (
                                <SelectItem key={p.id} value={String(p.id)}>
                                    {p.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
            </div>

            {status && (
                <Alert variant="success">
                    <CheckCircle2 className="size-4" />
                    <AlertTitle>Operation updated</AlertTitle>
                    <AlertDescription>{status}</AlertDescription>
                </Alert>
            )}

            {/* KPI Summary Cards */}
            <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
                <Card
                    onClick={() => setSelectedTab('arrivals')}
                    className={`cursor-pointer border-brand-surface/80 transition-all hover:border-brand-accent hover:shadow-md dark:border-border ${
                        selectedTab === 'arrivals'
                            ? 'border-brand-accent ring-2 ring-brand-accent/25 dark:border-brand-accent'
                            : ''
                    }`}
                >
                    <CardHeader className="p-4 pb-1">
                        <div className="flex items-center justify-between">
                            <CardDescription className="text-xs font-medium">
                                Today&apos;s Arrivals
                            </CardDescription>
                            <ArrowDownLeft className="size-4 text-brand-accent" />
                        </div>
                        <CardTitle className="font-heading text-2xl font-bold text-brand-accent tabular-nums">
                            {stats.arrivals_count}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-4 pt-1">
                        <span className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                            Expected check-ins
                        </span>
                    </CardContent>
                </Card>

                <Card
                    onClick={() => setSelectedTab('departures')}
                    className={`cursor-pointer border-brand-surface/80 transition-all hover:border-brand-accent hover:shadow-md dark:border-border ${
                        selectedTab === 'departures'
                            ? 'border-brand-accent ring-2 ring-brand-accent/25 dark:border-brand-accent'
                            : ''
                    }`}
                >
                    <CardHeader className="p-4 pb-1">
                        <div className="flex items-center justify-between">
                            <CardDescription className="text-xs font-medium">
                                Today&apos;s Departures
                            </CardDescription>
                            <ArrowUpRight className="size-4 text-brand-accent" />
                        </div>
                        <CardTitle className="font-heading text-2xl font-bold text-brand-accent tabular-nums">
                            {stats.departures_count}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-4 pt-1">
                        <span className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                            Expected check-outs
                        </span>
                    </CardContent>
                </Card>

                <Card
                    onClick={() => setSelectedTab('in_house')}
                    className={`cursor-pointer border-brand-surface/80 transition-all hover:border-brand-ink hover:shadow-md dark:border-border dark:hover:border-brand-warm ${
                        selectedTab === 'in_house'
                            ? 'border-brand-ink ring-2 ring-brand-ink/20 dark:border-brand-warm dark:ring-brand-warm/25'
                            : ''
                    }`}
                >
                    <CardHeader className="p-4 pb-1">
                        <div className="flex items-center justify-between">
                            <CardDescription className="text-xs font-medium">
                                Currently In-House
                            </CardDescription>
                            <Home className="size-4 text-brand-accent" />
                        </div>
                        <CardTitle className="font-heading text-2xl font-bold text-brand-ink tabular-nums dark:text-foreground">
                            {stats.in_house_count}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-4 pt-1">
                        <span className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                            Active staying guests
                        </span>
                    </CardContent>
                </Card>

                <Card
                    onClick={() => setSelectedTab('upcoming')}
                    className={`cursor-pointer border-brand-surface/80 transition-all hover:border-brand-accent hover:shadow-md dark:border-border ${
                        selectedTab === 'upcoming'
                            ? 'border-brand-accent ring-2 ring-brand-accent/25 dark:border-brand-accent'
                            : ''
                    }`}
                >
                    <CardHeader className="p-4 pb-1">
                        <div className="flex items-center justify-between">
                            <CardDescription className="text-xs font-medium">
                                Upcoming (7 Days)
                            </CardDescription>
                            <CalendarCheck className="size-4 text-brand-accent" />
                        </div>
                        <CardTitle className="font-heading text-2xl font-bold text-brand-ink tabular-nums dark:text-foreground">
                            {stats.upcoming_count}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-4 pt-1">
                        <span className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                            Next 7 days arrivals
                        </span>
                    </CardContent>
                </Card>

                <Card
                    onClick={() => setSelectedTab('history')}
                    className={`cursor-pointer border-brand-surface/80 transition-all hover:border-brand-accent hover:shadow-md dark:border-border ${
                        selectedTab === 'history'
                            ? 'border-brand-accent ring-2 ring-brand-accent/25 dark:border-brand-accent'
                            : ''
                    }`}
                >
                    <CardHeader className="p-4 pb-1">
                        <div className="flex items-center justify-between">
                            <CardDescription className="text-xs font-medium">
                                Checked-Out Guests
                            </CardDescription>
                            <DoorClosed className="size-4 text-brand-accent" />
                        </div>
                        <CardTitle className="font-heading text-2xl font-bold text-brand-ink tabular-nums dark:text-foreground">
                            {stats.checked_out_count ?? history.length}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-4 pt-1">
                        <span className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                            Completed stays &amp; records
                        </span>
                    </CardContent>
                </Card>
            </div>

            {/* Unallocated alert banner if any */}
            {stats.unallocated_count > 0 && (
                <Alert className="border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/20 dark:text-amber-200">
                    <AlertTriangle className="size-4 text-amber-600 dark:text-amber-400" />
                    <AlertTitle>
                        {stats.unallocated_count} Reservation
                        {stats.unallocated_count === 1 ? '' : 's'} without
                        Assigned Rooms
                    </AlertTitle>
                    <AlertDescription className="flex items-center justify-between">
                        <span>
                            Assign physical room numbers prior to guest arrival
                            to ensure a smooth check-in experience.
                        </span>
                        <Button
                            size="sm"
                            variant="outline"
                            asChild
                            className="ml-4"
                        >
                            <Link href="/owner/reservations">
                                View Reservations
                            </Link>
                        </Button>
                    </AlertDescription>
                </Alert>
            )}

            {/* Main Tabs */}
            <Tabs
                value={selectedTab}
                onValueChange={setSelectedTab}
                className="space-y-4"
            >
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <TabsList variant="pill">
                        <TabsTrigger value="arrivals" className="gap-2">
                            <LogIn className="size-4" />
                            <span>Arrivals ({stats.arrivals_count})</span>
                        </TabsTrigger>
                        <TabsTrigger value="departures" className="gap-2">
                            <LogOut className="size-4" />
                            <span>Departures ({stats.departures_count})</span>
                        </TabsTrigger>
                        <TabsTrigger value="in_house" className="gap-2">
                            <Home className="size-4" />
                            <span>In-House ({stats.in_house_count})</span>
                        </TabsTrigger>
                        <TabsTrigger value="upcoming" className="gap-2">
                            <Calendar className="size-4" />
                            <span>Upcoming ({stats.upcoming_count})</span>
                        </TabsTrigger>
                        <TabsTrigger value="history" className="gap-2">
                            <DoorClosed className="size-4" />
                            <span>
                                Checked-Out Guests (
                                {stats.checked_out_count ?? history.length})
                            </span>
                        </TabsTrigger>
                        <TabsTrigger value="no_shows" className="gap-2">
                            <AlertTriangle className="size-4" />
                            <span>
                                No-Shows (
                                {stats.no_shows_count ?? noShows.length})
                            </span>
                        </TabsTrigger>
                    </TabsList>

                    {/* Search bar */}
                    <form
                        onSubmit={handleSearch}
                        className="relative flex items-center"
                    >
                        <Search className="pointer-events-none absolute left-3 size-3.5 text-brand-ink-muted dark:text-muted-foreground" />
                        <Input
                            name="search"
                            defaultValue={filters.search}
                            placeholder="Guest name, mobile, booking #..."
                            className="h-10 w-64 pl-8 text-xs"
                        />
                    </form>
                </div>

                <TabsContent value="arrivals" className="space-y-3">
                    {arrivals.length === 0 ? (
                        <Card className="border-dashed py-10 text-center">
                            <CardContent className="space-y-2">
                                <MascotIllustration
                                    variant="partner-checkin"
                                    size="sm"
                                    decorative
                                    className="mx-auto mb-1"
                                />
                                <h4 className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                    No pending arrivals for {filters.date}
                                </h4>
                                <p className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                                    All guests scheduled for today have checked
                                    in or no bookings are scheduled.
                                </p>
                            </CardContent>
                        </Card>
                    ) : (
                        renderPaginatedList(arrivals, 'arrival', 'arrival(s)')
                    )}
                </TabsContent>

                <TabsContent value="departures" className="space-y-3">
                    {departures.length === 0 ? (
                        <Card className="border-dashed py-10 text-center">
                            <CardContent className="space-y-2">
                                <MascotIllustration
                                    variant="stay-completed"
                                    size="sm"
                                    decorative
                                    className="mx-auto mb-1"
                                />
                                <h4 className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                    No pending departures for {filters.date}
                                </h4>
                                <p className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                                    No in-house guests are scheduled to check
                                    out on this date.
                                </p>
                            </CardContent>
                        </Card>
                    ) : (
                        renderPaginatedList(
                            departures,
                            'departure',
                            'departure(s)',
                        )
                    )}
                </TabsContent>

                <TabsContent value="in_house" className="space-y-3">
                    {inHouse.length === 0 ? (
                        <Card className="border-dashed py-10 text-center">
                            <CardContent className="space-y-2">
                                <MascotIllustration
                                    variant="stay-checked-in"
                                    size="sm"
                                    decorative
                                    className="mx-auto mb-1"
                                />
                                <h4 className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                    No in-house guests currently
                                </h4>
                                <p className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                                    Guests will appear here as soon as they are
                                    marked as checked in.
                                </p>
                            </CardContent>
                        </Card>
                    ) : (
                        renderPaginatedList(
                            inHouse,
                            'in_house',
                            'in-house stay(s)',
                        )
                    )}
                </TabsContent>

                <TabsContent value="upcoming" className="space-y-3">
                    {upcoming.length === 0 ? (
                        <Card className="border-dashed py-10 text-center">
                            <CardContent className="space-y-2">
                                <MascotIllustration
                                    variant="booking-upcoming"
                                    size="sm"
                                    decorative
                                    className="mx-auto mb-1"
                                />
                                <h4 className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                    No upcoming arrivals in the next 7 days
                                </h4>
                                <p className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                                    New confirmed bookings will automatically
                                    populate here.
                                </p>
                            </CardContent>
                        </Card>
                    ) : (
                        renderPaginatedList(
                            upcoming,
                            'upcoming',
                            'upcoming stay(s)',
                        )
                    )}
                </TabsContent>

                <TabsContent value="history" className="space-y-3">
                    {history.length === 0 ? (
                        <Card className="border-dashed py-10 text-center">
                            <CardContent className="space-y-2">
                                <MascotIllustration
                                    variant="bookings-empty"
                                    size="sm"
                                    decorative
                                    className="mx-auto mb-1"
                                />
                                <h4 className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                    No check-out logs yet
                                </h4>
                                <p className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                                    Departed guests and timestamps will appear
                                    here.
                                </p>
                            </CardContent>
                        </Card>
                    ) : (
                        renderPaginatedList(history, 'history', 'log(s)')
                    )}
                </TabsContent>

                <TabsContent value="no_shows" className="space-y-3">
                    {noShows.length === 0 ? (
                        <Card className="border-dashed py-10 text-center">
                            <CardContent className="space-y-2">
                                <CheckCircle2 className="mx-auto size-8 text-emerald-600 dark:text-emerald-400" />
                                <h4 className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                    No no-show records
                                </h4>
                                <p className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                                    Reported or confirmed no-show bookings will
                                    appear here for tracking and dispute
                                    resolution.
                                </p>
                            </CardContent>
                        </Card>
                    ) : (
                        renderPaginatedList(noShows, 'no_show', 'no-show(s)')
                    )}
                </TabsContent>
            </Tabs>

            {/* Check-in Modal Dialog */}
            <Dialog
                open={Boolean(checkInModalRes)}
                onOpenChange={(open) => !open && setCheckInModalRes(null)}
            >
                <DialogContent className="max-w-md">
                    {checkInModalRes && (
                        <form onSubmit={submitCheckIn}>
                            <DialogHeader>
                                <DialogTitle className="flex items-center gap-2">
                                    <LogIn className="size-5 text-emerald-600" />
                                    Check In: {checkInModalRes.guest_name}
                                </DialogTitle>
                                <DialogDescription>
                                    Verify guest identification and hand over
                                    keys for booking #
                                    {checkInModalRes.booking_reference}.
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-4 py-4">
                                <div className="space-y-1 rounded-xl border border-brand-surface bg-brand-canvas/35 p-3 text-xs dark:border-border dark:bg-muted/45">
                                    <p>
                                        <strong>Property:</strong>{' '}
                                        {checkInModalRes.property_name}
                                    </p>
                                    <p>
                                        <strong>Room:</strong>{' '}
                                        {checkInModalRes.room_type_name}{' '}
                                        {checkInModalRes.allocated_rooms
                                            .length > 0 &&
                                            `(${checkInModalRes.allocated_rooms.map((r) => r.room_number).join(', ')})`}
                                    </p>
                                    <p>
                                        <strong>Dates:</strong>{' '}
                                        {checkInModalRes.check_in_date} to{' '}
                                        {checkInModalRes.checkout_date} (
                                        {checkInModalRes.stay_nights} nights)
                                    </p>
                                </div>

                                <div className="space-y-3">
                                    <div className="flex items-center space-x-2">
                                        <Checkbox
                                            id="id_check"
                                            checked={
                                                checkInForm.data.id_verified
                                            }
                                            onCheckedChange={(c) =>
                                                checkInForm.setData(
                                                    'id_verified',
                                                    Boolean(c),
                                                )
                                            }
                                        />
                                        <Label
                                            htmlFor="id_check"
                                            className="cursor-pointer text-xs font-medium"
                                        >
                                            Government photo ID verified
                                            (Aadhaar / Passport / DL)
                                        </Label>
                                    </div>

                                    <div className="flex items-center space-x-2">
                                        <Checkbox
                                            id="key_check"
                                            checked={
                                                checkInForm.data.key_issued
                                            }
                                            onCheckedChange={(c) =>
                                                checkInForm.setData(
                                                    'key_issued',
                                                    Boolean(c),
                                                )
                                            }
                                        />
                                        <Label
                                            htmlFor="key_check"
                                            className="cursor-pointer text-xs font-medium"
                                        >
                                            Room key / access card handed to
                                            guest
                                        </Label>
                                    </div>

                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="checkin_notes"
                                            className="text-xs"
                                        >
                                            Check-in Notes (Optional)
                                        </Label>
                                        <Textarea
                                            id="checkin_notes"
                                            rows={2}
                                            placeholder="e.g. Guest vehicle DL01AB1234, early arrival baggage placed in Room 102"
                                            value={checkInForm.data.notes}
                                            onChange={(e) =>
                                                checkInForm.setData(
                                                    'notes',
                                                    e.target.value,
                                                )
                                            }
                                            className="text-xs"
                                        />
                                    </div>
                                </div>
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setCheckInModalRes(null)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={checkInForm.processing}
                                    className="bg-emerald-600 font-semibold text-white hover:bg-emerald-700"
                                >
                                    {checkInForm.processing
                                        ? 'Processing...'
                                        : 'Confirm Guest Check-In'}
                                </Button>
                            </DialogFooter>
                        </form>
                    )}
                </DialogContent>
            </Dialog>

            {/* Check-out Modal Dialog */}
            <Dialog
                open={Boolean(checkOutModalRes)}
                onOpenChange={(open) => !open && setCheckOutModalRes(null)}
            >
                <DialogContent className="max-w-md">
                    {checkOutModalRes && (
                        <form onSubmit={submitCheckOut}>
                            <DialogHeader>
                                <DialogTitle className="flex items-center gap-2">
                                    <LogOut className="size-5 text-brand-accent" />
                                    Check Out: {checkOutModalRes.guest_name}
                                </DialogTitle>
                                <DialogDescription>
                                    Confirm room inspection and key return for
                                    booking #
                                    {checkOutModalRes.booking_reference}.
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-4 py-4">
                                <div className="space-y-1 rounded-xl border border-brand-surface bg-brand-canvas/35 p-3 text-xs dark:border-border dark:bg-muted/45">
                                    <p>
                                        <strong>Property:</strong>{' '}
                                        {checkOutModalRes.property_name}
                                    </p>
                                    <p>
                                        <strong>Room:</strong>{' '}
                                        {checkOutModalRes.room_type_name}{' '}
                                        {checkOutModalRes.allocated_rooms
                                            .length > 0 &&
                                            `(${checkOutModalRes.allocated_rooms.map((r) => r.room_number).join(', ')})`}
                                    </p>
                                    <p>
                                        <strong>Total Stay:</strong>{' '}
                                        {checkOutModalRes.stay_nights} night
                                        {checkOutModalRes.stay_nights === 1
                                            ? ''
                                            : 's'}
                                    </p>
                                </div>

                                <div className="space-y-3">
                                    <div className="flex items-center space-x-2">
                                        <Checkbox
                                            id="key_return_check"
                                            checked={
                                                checkOutForm.data.key_returned
                                            }
                                            onCheckedChange={(c) =>
                                                checkOutForm.setData(
                                                    'key_returned',
                                                    Boolean(c),
                                                )
                                            }
                                        />
                                        <Label
                                            htmlFor="key_return_check"
                                            className="cursor-pointer text-xs font-medium"
                                        >
                                            Room key returned by guest
                                        </Label>
                                    </div>

                                    <div className="flex items-center space-x-2">
                                        <Checkbox
                                            id="room_inspect_check"
                                            checked={
                                                checkOutForm.data.room_inspected
                                            }
                                            onCheckedChange={(c) =>
                                                checkOutForm.setData(
                                                    'room_inspected',
                                                    Boolean(c),
                                                )
                                            }
                                        />
                                        <Label
                                            htmlFor="room_inspect_check"
                                            className="cursor-pointer text-xs font-medium"
                                        >
                                            Room inspected (no missing amenities
                                            or damage)
                                        </Label>
                                    </div>

                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="departure_reason"
                                            className="text-xs"
                                        >
                                            {checkOutModalRes.fulfillment
                                                ?.is_early_departure_now
                                                ? 'Early Departure Reason (Recommended)'
                                                : 'Departure Type Reason (Optional)'}
                                        </Label>
                                        <Input
                                            id="departure_reason"
                                            placeholder={
                                                checkOutModalRes.fulfillment
                                                    ?.is_early_departure_now
                                                    ? 'e.g. Guest completed work early and checked out ahead of schedule'
                                                    : 'Optional note if guest departed early'
                                            }
                                            value={
                                                checkOutForm.data
                                                    .departure_reason
                                            }
                                            onChange={(e) =>
                                                checkOutForm.setData(
                                                    'departure_reason',
                                                    e.target.value,
                                                )
                                            }
                                            className="text-xs"
                                        />
                                    </div>

                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="checkout_notes"
                                            className="text-xs"
                                        >
                                            Departure Notes (Optional)
                                        </Label>
                                        <Textarea
                                            id="checkout_notes"
                                            rows={2}
                                            placeholder="e.g. Excellent guest, room left clean, keys placed in reception drop"
                                            value={checkOutForm.data.notes}
                                            onChange={(e) =>
                                                checkOutForm.setData(
                                                    'notes',
                                                    e.target.value,
                                                )
                                            }
                                            className="text-xs"
                                        />
                                    </div>
                                </div>
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setCheckOutModalRes(null)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={checkOutForm.processing}
                                    className="bg-slate-700 font-semibold text-white hover:bg-slate-800"
                                >
                                    {checkOutForm.processing
                                        ? 'Processing...'
                                        : 'Complete Check-Out'}
                                </Button>
                            </DialogFooter>
                        </form>
                    )}
                </DialogContent>
            </Dialog>

            {/* Report No-Show Modal Dialog */}
            <Dialog
                open={Boolean(noShowModalRes)}
                onOpenChange={(open) => !open && setNoShowModalRes(null)}
            >
                <DialogContent className="max-w-md">
                    {noShowModalRes && (
                        <form onSubmit={submitNoShow}>
                            <DialogHeader>
                                <DialogTitle className="flex items-center gap-2">
                                    <AlertTriangle className="size-5 text-amber-600" />
                                    Report No-Show: {noShowModalRes.guest_name}
                                </DialogTitle>
                                <DialogDescription>
                                    Record that guest #
                                    {noShowModalRes.booking_reference} did not
                                    arrive. This queues an administrative
                                    review; allocated rooms remain protected
                                    until MalonStays operations confirms the
                                    report.
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-3 py-4">
                                <div className="space-y-1.5">
                                    <Label
                                        htmlFor="noshow_reason"
                                        className="text-xs"
                                    >
                                        Detailed reason (min. 10 characters)
                                    </Label>
                                    <Textarea
                                        id="noshow_reason"
                                        rows={3}
                                        required
                                        minLength={10}
                                        placeholder="e.g. Guest did not arrive after scheduled check-in time and did not answer calls."
                                        value={noShowForm.data.reason}
                                        onChange={(e) =>
                                            noShowForm.setData(
                                                'reason',
                                                e.target.value,
                                            )
                                        }
                                        className="text-xs"
                                    />
                                    {noShowForm.errors.reason && (
                                        <p className="text-xs text-destructive">
                                            {noShowForm.errors.reason}
                                        </p>
                                    )}
                                </div>
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setNoShowModalRes(null)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={
                                        noShowForm.processing ||
                                        noShowForm.data.reason.trim().length <
                                            10
                                    }
                                    className="bg-amber-600 font-semibold text-white hover:bg-amber-700"
                                >
                                    {noShowForm.processing
                                        ? 'Submitting...'
                                        : 'Submit No-Show Report'}
                                </Button>
                            </DialogFooter>
                        </form>
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
}

OwnerFrontDeskIndex.layout = {
    breadcrumbs: [
        { title: 'Partner Overview', href: dashboard() },
        { title: 'Front Desk Operations', href: '/owner/front-desk' },
    ],
};
