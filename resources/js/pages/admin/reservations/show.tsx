import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowRight,
    Building2,
    Clock,
    CreditCard,
    DoorOpen,
    Layers,
    ShieldAlert,
    UserRound,
} from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { ReservationDetailGrid } from '@/components/reservations/reservation-detail-grid';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import {
    formatReservationDateTimeShort,
    formatReservationMoney,
} from '@/lib/reservation-format';
import { show as caseShow } from '@/routes/admin/customer-cases';
import { show as paymentShow } from '@/routes/admin/payments';
import { show as propertyShow } from '@/routes/admin/properties';
import { index as relocationsIndex } from '@/routes/admin/relocations';
import { index } from '@/routes/admin/reservations';
import type { ReservationDetail } from '@/types';

export default function AdminReservationShow({
    reservation,
    canManageFulfillment = false,
    status,
}: {
    reservation: ReservationDetail;
    canManageFulfillment?: boolean;
    status?: string;
}) {
    const page = usePage();
    const pageErrors = (page.props.errors ?? {}) as Record<string, string>;
    const correctionError =
        pageErrors.settlement ||
        pageErrors.reservation ||
        pageErrors.reason ||
        pageErrors.action ||
        pageErrors.authorization ||
        null;
    const allocations = reservation.allocations ?? [];
    const fulfillment = reservation.fulfillment;
    const [correctionAction, setCorrectionAction] = useState(
        fulfillment?.is_no_show
            ? 'confirm_no_show'
            : fulfillment?.fulfillment_status === 'checked_out'
              ? 'reverse_check_out'
              : fulfillment?.fulfillment_status === 'checked_in'
                ? 'reverse_check_in'
                : 'override_check_in',
    );
    const [correctionReason, setCorrectionReason] = useState('');
    const [correctionNotes, setCorrectionNotes] = useState('');
    const [submittingCorrection, setSubmittingCorrection] = useState(false);

    const handleCorrectionSubmit = (event: FormEvent) => {
        event.preventDefault();
        if (correctionReason.trim().length < 10) return;
        setSubmittingCorrection(true);
        router.post(
            `/admin/reservations/${reservation.booking_reference}/fulfillment-correction`,
            {
                action: correctionAction,
                reason: correctionReason.trim(),
                notes: correctionNotes.trim() || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setCorrectionReason('');
                    setCorrectionNotes('');
                },
                onFinish: () => setSubmittingCorrection(false),
            },
        );
    };

    return (
        <div className="space-y-6">
            <Head title={`${reservation.booking_reference} · Admin`} />
            <PageHeader
                eyebrow="Read-only reservation oversight"
                title={reservation.booking_reference}
                description="Inspect the submitted booking snapshot, owner, customer, status, and operational room allocation."
                badges={
                    <>
                        <StatusBadge
                            status={reservation.status_semantic}
                            label={reservation.status_label}
                        />
                        {fulfillment && (
                            <StatusBadge
                                status={fulfillment.fulfillment_semantic}
                                label={fulfillment.fulfillment_status_label}
                            />
                        )}
                        {reservation.is_relocated_replacement && (
                            <Badge variant="peach">Relocated Replacement</Badge>
                        )}
                        {reservation.is_extended && (
                            <Badge variant="outline">
                                Extended (+
                                {reservation.confirmed_extension_days ?? 0}d)
                            </Badge>
                        )}
                    </>
                }
                actions={
                    <Button asChild variant="outline">
                        <Link href={index().url}>
                            <ArrowLeft className="size-4" aria-hidden="true" />
                            <span>Reservations</span>
                        </Link>
                    </Button>
                }
            />

            {status && (
                <div
                    role="status"
                    className="rounded-xl border border-status-success-border bg-status-success-bg px-4 py-3 text-sm font-medium text-status-success-fg"
                >
                    {status}
                </div>
            )}

            <div className="grid gap-5 sm:grid-cols-2">
                <OversightCard
                    icon={UserRound}
                    title="Customer"
                    lines={[
                        reservation.customer_name ?? reservation.contact_name,
                        reservation.customer_email ?? reservation.contact_email,
                        reservation.customer_phone ?? reservation.contact_phone,
                    ]}
                />
                <OversightCard
                    icon={Building2}
                    title="Property owner"
                    lines={[reservation.owner_name ?? 'Owner unavailable']}
                    action={
                        reservation.property_id ? (
                            <Button asChild size="sm" variant="outline">
                                <Link
                                    href={propertyShow.url(
                                        reservation.property_id,
                                    )}
                                >
                                    <span>Inspect Property Details</span>
                                    <ArrowRight
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />
            </div>

            {reservation.cases && reservation.cases.length > 0 && (
                <Card className="border-l-4 border-l-destructive">
                    <CardHeader className="flex-row flex-wrap items-center justify-between gap-3">
                        <div className="flex items-start gap-3">
                            <span className="flex size-10 shrink-0 items-center justify-center rounded-xl border border-status-error-border bg-status-error-bg text-status-error-fg">
                                <ShieldAlert
                                    className="size-5"
                                    aria-hidden="true"
                                />
                            </span>
                            <div className="space-y-0.5">
                                <CardTitle className="text-base sm:text-lg">
                                    Stay Grievances &amp; Protection Claims
                                </CardTitle>
                                <CardDescription>
                                    Customer protection cases linked to this
                                    reservation.
                                </CardDescription>
                            </div>
                        </div>
                        <Badge variant="destructive" className="tabular-nums">
                            {reservation.cases.length}{' '}
                            {reservation.cases.length === 1 ? 'case' : 'cases'}
                        </Badge>
                    </CardHeader>
                    <CardContent className="grid gap-3 sm:grid-cols-2">
                        {reservation.cases.map((c) => (
                            <div
                                key={c.id}
                                className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-status-error-border bg-status-error-bg/50 p-4"
                            >
                                <div className="min-w-0 space-y-1">
                                    <div className="flex items-center gap-2">
                                        <ShieldAlert
                                            className="size-4 shrink-0 text-status-error-fg"
                                            aria-hidden="true"
                                        />
                                        <span className="font-mono text-xs font-bold text-brand-ink tabular-nums dark:text-foreground">
                                            {c.case_reference}
                                        </span>
                                    </div>
                                    <p className="text-xs font-medium text-status-error-fg">
                                        {c.category_label} · {c.status_label}
                                    </p>
                                </div>
                                <Button asChild size="sm" variant="outline">
                                    <Link href={caseShow.url(c.case_reference)}>
                                        <span>Inspect Case</span>
                                        <ArrowRight
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                </Button>
                            </div>
                        ))}
                    </CardContent>
                </Card>
            )}

            {reservation.active_relocation && (
                <Card className="border-l-4 border-l-amber-500 py-5">
                    <CardContent className="flex flex-wrap items-center justify-between gap-4">
                        <div className="flex items-start gap-3">
                            <span className="flex size-10 shrink-0 items-center justify-center rounded-xl border border-status-warning-border bg-status-warning-bg text-status-warning-fg">
                                <Layers className="size-5" aria-hidden="true" />
                            </span>
                            <div className="space-y-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                        Active Alternative Accommodation
                                        Dispatch
                                    </p>
                                    <StatusBadge
                                        status="warning"
                                        label={
                                            reservation.active_relocation.status
                                        }
                                    />
                                </div>
                                <p className="text-xs text-brand-ink-muted dark:text-muted-foreground">
                                    Replacement:{' '}
                                    <span className="font-medium text-brand-ink dark:text-foreground">
                                        {
                                            reservation.active_relocation
                                                .destination_property_name
                                        }
                                    </span>{' '}
                                    (
                                    {
                                        reservation.active_relocation
                                            .destination_room_type_name
                                    }
                                    )
                                </p>
                            </div>
                        </div>
                        <Button asChild size="sm" variant="outline">
                            <Link href={relocationsIndex().url}>
                                <span>View Relocations Desk</span>
                                <ArrowRight
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                            </Link>
                        </Button>
                    </CardContent>
                </Card>
            )}

            {reservation.requires_refund_review && (
                <Card className="border-l-4 border-l-amber-500 bg-amber-50/70 py-4 dark:bg-amber-950/25">
                    <CardContent className="flex flex-wrap items-center justify-between gap-3 text-xs text-amber-950 dark:text-amber-100">
                        <div className="space-y-0.5">
                            <p className="font-heading text-sm font-semibold">
                                Financial / Refund Reconciliation Review Active
                            </p>
                            <p className="text-amber-900/90 dark:text-amber-200/90">
                                Stay extension or payment review holds must be
                                resolved via payment refund reconciliation
                                before settlement payout or further stay
                                extensions can proceed.
                            </p>
                        </div>
                    </CardContent>
                </Card>
            )}

            {reservation.payment_summary && (
                <Card className="border-l-4 border-l-brand-accent py-5">
                    <CardContent className="flex flex-wrap items-center justify-between gap-4">
                        <div className="flex items-start gap-3">
                            <span className="flex size-10 shrink-0 items-center justify-center rounded-xl border border-brand-warm/80 bg-brand-canvas text-brand-accent dark:border-brand-accent/35 dark:bg-brand-accent/15">
                                <CreditCard
                                    className="size-5"
                                    aria-hidden="true"
                                />
                            </span>
                            <div className="space-y-1">
                                <p className="font-heading text-sm font-semibold text-brand-ink tabular-nums dark:text-foreground">
                                    Payment:{' '}
                                    {reservation.payment_summary.status_label} (
                                    {formatReservationMoney(
                                        reservation.payment_summary
                                            .amount_minor,
                                        reservation.payment_summary
                                            .currency_code ??
                                            reservation.currency_code,
                                    )}
                                    )
                                </p>
                                <p className="text-xs text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                    Gateway:{' '}
                                    {reservation.payment_summary.gateway} · Ref:{' '}
                                    <span className="font-mono">
                                        {reservation.payment_summary
                                            .gateway_payment_id ||
                                            reservation.payment_summary
                                                .gateway_order_id}
                                    </span>
                                    {(reservation.payments?.length ?? 0) > 1 &&
                                        ` · Combined Paid: ${formatReservationMoney(reservation.combined_total_amount_minor ?? reservation.total_amount_minor, reservation.currency_code)}`}
                                </p>
                            </div>
                        </div>
                        <Button asChild size="sm" variant="outline">
                            <Link
                                href={paymentShow.url(
                                    reservation.payment_summary.id,
                                )}
                            >
                                <span>View Payment Details</span>
                                <ArrowRight
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                            </Link>
                        </Button>
                    </CardContent>
                </Card>
            )}

            <ReservationDetailGrid reservation={reservation} />

            {(reservation.extensions ?? []).length > 0 && (
                <Card>
                    <CardHeader className="flex-row flex-wrap items-center justify-between gap-3">
                        <div className="space-y-0.5">
                            <CardTitle className="text-base sm:text-lg">
                                Stay Extensions &amp; Reconciliation Audit
                            </CardTitle>
                            <CardDescription>
                                Self-service extension records and split payment
                                links for continuous accommodation.
                            </CardDescription>
                        </div>
                        <Badge variant="outline" className="tabular-nums">
                            {reservation.extensions?.length ?? 0} extension(s)
                        </Badge>
                    </CardHeader>
                    <CardContent className="space-y-3 text-xs">
                        {(reservation.extensions ?? []).map((ext) => (
                            <div
                                key={ext.extension_reference}
                                className={`flex flex-col gap-2 rounded-xl border p-3.5 sm:flex-row sm:items-center sm:justify-between ${
                                    ext.requires_reconciliation
                                        ? 'border-amber-400 bg-amber-50/75 dark:border-amber-600/50 dark:bg-amber-950/30'
                                        : 'border-brand-surface/80 bg-brand-canvas/35 dark:border-border dark:bg-muted/30'
                                }`}
                            >
                                <div className="space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-mono font-bold text-brand-ink dark:text-foreground">
                                            {ext.extension_reference}
                                        </span>
                                        <StatusBadge
                                            status={ext.status_semantic}
                                            label={ext.status_label}
                                        />
                                        <span className="font-medium text-brand-ink-muted dark:text-muted-foreground">
                                            {ext.duration_label}
                                        </span>
                                    </div>
                                    <p className="text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                        {ext.previous_checkout_date} →{' '}
                                        <strong className="text-brand-ink dark:text-foreground">
                                            {ext.new_checkout_date}
                                        </strong>{' '}
                                        · Amount:{' '}
                                        <strong className="text-brand-ink dark:text-foreground">
                                            {formatReservationMoney(
                                                ext.total_amount_minor,
                                                ext.currency_code,
                                            )}
                                        </strong>
                                    </p>
                                    {ext.requires_reconciliation &&
                                        ext.reconciliation_reason && (
                                            <p className="font-medium text-amber-900 dark:text-amber-200">
                                                Reconciliation Required:{' '}
                                                {ext.reconciliation_reason}
                                            </p>
                                        )}
                                </div>
                                {ext.payment_summary && (
                                    <Button asChild size="sm" variant="outline">
                                        <Link
                                            href={paymentShow.url(
                                                ext.payment_summary.id,
                                            )}
                                        >
                                            <span>Extension Payment</span>
                                            <ArrowRight
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        ))}
                    </CardContent>
                </Card>
            )}

            <Card>
                <CardHeader className="flex-row flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <span className="flex size-9 shrink-0 items-center justify-center rounded-xl border border-brand-warm/80 bg-brand-canvas text-brand-accent dark:border-brand-accent/35 dark:bg-brand-accent/15">
                            <DoorOpen className="size-4" aria-hidden="true" />
                        </span>
                        <CardTitle className="text-base sm:text-lg">
                            Owner room allocation
                        </CardTitle>
                    </div>
                    <Badge variant="outline" className="tabular-nums">
                        {allocations.length}{' '}
                        {allocations.length === 1 ? 'room' : 'rooms'}
                    </Badge>
                </CardHeader>
                <CardContent>
                    {allocations.length === 0 ? (
                        <EmptyState
                            icon={DoorOpen}
                            title="No physical room allocation recorded"
                            description="No physical room allocation has been recorded for this reservation yet."
                            className="border-0 bg-brand-canvas/35 py-8 shadow-none dark:bg-muted/35"
                        />
                    ) : (
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            {allocations.map((allocation) => (
                                <div
                                    key={allocation.property_room_id}
                                    className="rounded-xl border border-brand-surface/80 bg-brand-canvas/40 p-4 dark:border-border dark:bg-muted/45"
                                >
                                    <p className="font-heading font-semibold text-brand-ink tabular-nums dark:text-foreground">
                                        Room {allocation.room_number}
                                    </p>
                                    <p className="mt-1 text-sm text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                        {allocation.allocated_quantity}{' '}
                                        allocated unit
                                        {allocation.allocated_quantity === 1
                                            ? ''
                                            : 's'}
                                    </p>
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>

            {reservation.status === 'confirmed' && (
                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-lg">
                            <Clock
                                className="size-4 text-brand-accent"
                                aria-hidden="true"
                            />
                            <span>
                                Stay Fulfillment Oversight &amp; Audited
                                Correction
                            </span>
                        </CardTitle>
                        <CardDescription>
                            Inspect verified stay fulfillment state and apply
                            audited corrections when dispute or partner
                            intervention is required.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        {fulfillment && (
                            <div className="grid gap-3 text-xs sm:grid-cols-2 lg:grid-cols-4">
                                <div className="rounded-xl border bg-muted/35 p-3">
                                    <p className="text-muted-foreground">
                                        Fulfillment Status
                                    </p>
                                    <p className="mt-1 font-semibold text-brand-ink dark:text-foreground">
                                        {fulfillment.fulfillment_status_label}
                                    </p>
                                    <p className="mt-0.5 text-[11px] text-muted-foreground">
                                        {fulfillment.stay_condition_label}
                                    </p>
                                </div>
                                <div className="rounded-xl border bg-muted/35 p-3">
                                    <p className="text-muted-foreground">
                                        Actual Check-In (IST)
                                    </p>
                                    <p className="mt-1 font-semibold tabular-nums">
                                        {formatReservationDateTimeShort(
                                            reservation.checked_in_at,
                                        ) ?? 'Not recorded'}
                                    </p>
                                    {fulfillment.early_check_in_approved && (
                                        <p className="mt-0.5 text-[11px] text-emerald-700 dark:text-emerald-300">
                                            Early check-in approved
                                        </p>
                                    )}
                                </div>
                                <div className="rounded-xl border bg-muted/35 p-3">
                                    <p className="text-muted-foreground">
                                        Actual Check-Out (IST)
                                    </p>
                                    <p className="mt-1 font-semibold tabular-nums">
                                        {formatReservationDateTimeShort(
                                            reservation.checked_out_at,
                                        ) ?? 'Not recorded'}
                                    </p>
                                    {fulfillment.early_departure && (
                                        <p className="mt-0.5 text-[11px] text-amber-800 dark:text-amber-300">
                                            Early departure
                                            {fulfillment.departure_reason
                                                ? `: ${fulfillment.departure_reason}`
                                                : ''}
                                        </p>
                                    )}
                                </div>
                                <div className="rounded-xl border bg-muted/35 p-3">
                                    <p className="text-muted-foreground">
                                        No-Show / Review Flags
                                    </p>
                                    <p className="mt-1 font-semibold">
                                        {fulfillment.is_no_show
                                            ? fulfillment.no_show_confirmed_at
                                                ? 'No-Show Confirmed'
                                                : 'No-Show Reported (Pending Review)'
                                            : fulfillment.fulfillment_status ===
                                                'review_required'
                                              ? 'Review Required'
                                              : 'Clear'}
                                    </p>
                                    {(fulfillment.no_show_reason ||
                                        fulfillment.fulfillment_review_reason) && (
                                        <p className="mt-0.5 text-[11px] text-muted-foreground">
                                            {fulfillment.no_show_reason ??
                                                fulfillment.fulfillment_review_reason}
                                        </p>
                                    )}
                                </div>
                            </div>
                        )}

                        {correctionError && (
                            <div
                                role="alert"
                                className="rounded-xl border border-status-error-border bg-status-error-bg px-4 py-3 text-sm font-medium text-status-error-fg"
                            >
                                {correctionError}
                            </div>
                        )}

                        {canManageFulfillment ? (
                            <form
                                onSubmit={handleCorrectionSubmit}
                                className="space-y-4 rounded-xl border border-brand-surface/80 bg-brand-canvas/30 p-4 dark:border-border dark:bg-muted/25"
                            >
                                <div className="flex items-center gap-2">
                                    <AlertTriangle
                                        className="size-4 text-brand-accent"
                                        aria-hidden="true"
                                    />
                                    <p className="text-sm font-semibold text-brand-ink dark:text-foreground">
                                        Audited Fulfillment Correction
                                    </p>
                                </div>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="admin_correction_action">
                                            Correction Action
                                        </Label>
                                        <Select
                                            value={correctionAction}
                                            onValueChange={setCorrectionAction}
                                        >
                                            <SelectTrigger id="admin_correction_action">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="reverse_check_in">
                                                    Reverse Check-In
                                                </SelectItem>
                                                <SelectItem value="reverse_check_out">
                                                    Reverse Check-Out
                                                </SelectItem>
                                                <SelectItem value="confirm_no_show">
                                                    Confirm No-Show
                                                </SelectItem>
                                                <SelectItem value="overturn_no_show">
                                                    Overturn No-Show
                                                </SelectItem>
                                                <SelectItem value="flag_review_required">
                                                    Flag Fulfillment Review
                                                </SelectItem>
                                                <SelectItem value="clear_review_required">
                                                    Clear Fulfillment Review
                                                </SelectItem>
                                                <SelectItem value="override_check_in">
                                                    Admin Override Check-In
                                                </SelectItem>
                                                <SelectItem value="override_check_out">
                                                    Admin Override Check-Out
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="admin_correction_notes">
                                            Operational Notes (Optional)
                                        </Label>
                                        <Textarea
                                            id="admin_correction_notes"
                                            rows={2}
                                            value={correctionNotes}
                                            onChange={(e) =>
                                                setCorrectionNotes(
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Optional operational note..."
                                        />
                                    </div>
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="admin_correction_reason">
                                        Mandatory Audit Reason (min. 10
                                        characters)
                                    </Label>
                                    <Textarea
                                        id="admin_correction_reason"
                                        rows={2}
                                        required
                                        minLength={10}
                                        value={correctionReason}
                                        onChange={(e) =>
                                            setCorrectionReason(e.target.value)
                                        }
                                        placeholder="Document verified evidence and dispute reference..."
                                    />
                                </div>

                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={
                                        submittingCorrection ||
                                        correctionReason.trim().length < 10
                                    }
                                >
                                    {submittingCorrection
                                        ? 'Applying Correction…'
                                        : 'Apply Audited Correction'}
                                </Button>
                            </form>
                        ) : (
                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/30 px-4 py-3 text-xs text-brand-ink-muted dark:border-border dark:bg-muted/25 dark:text-muted-foreground">
                                Read-only view: administrator{' '}
                                <code>operations.manage</code> or{' '}
                                <code>bookings.manage</code> permission is
                                required to apply audited fulfillment
                                corrections.
                            </div>
                        )}

                        {reservation.fulfillment_events &&
                            reservation.fulfillment_events.length > 0 && (
                                <div className="space-y-2">
                                    <p className="text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                                        Immutable Fulfillment Event Timeline
                                    </p>
                                    <div className="space-y-2">
                                        {reservation.fulfillment_events.map(
                                            (ev) => (
                                                <div
                                                    key={ev.id}
                                                    className="flex flex-wrap items-start justify-between gap-2 rounded-lg border bg-background px-3.5 py-2.5 text-xs"
                                                >
                                                    <div className="space-y-0.5">
                                                        <p className="font-semibold text-brand-ink dark:text-foreground">
                                                            {ev.event_type.replace(
                                                                /_/g,
                                                                ' ',
                                                            )}{' '}
                                                            <span className="font-normal text-muted-foreground">
                                                                ({ev.actor_type}
                                                                )
                                                            </span>
                                                        </p>
                                                        {ev.previous_status && (
                                                            <p className="text-[11px] text-muted-foreground">
                                                                {
                                                                    ev.previous_status
                                                                }{' '}
                                                                →{' '}
                                                                {ev.new_status}
                                                            </p>
                                                        )}
                                                        {ev.reason && (
                                                            <p className="text-[11px] text-brand-ink-muted dark:text-muted-foreground">
                                                                Reason:{' '}
                                                                {ev.reason}
                                                            </p>
                                                        )}
                                                        {ev.notes && (
                                                            <p className="text-[11px] text-muted-foreground italic">
                                                                {ev.notes}
                                                            </p>
                                                        )}
                                                    </div>
                                                    <span className="text-[11px] text-muted-foreground tabular-nums">
                                                        {formatReservationDateTimeShort(
                                                            ev.occurred_at,
                                                        )}
                                                    </span>
                                                </div>
                                            ),
                                        )}
                                    </div>
                                </div>
                            )}
                    </CardContent>
                </Card>
            )}
        </div>
    );
}

function OversightCard({
    icon: Icon,
    title,
    lines,
    action,
}: {
    icon: typeof UserRound;
    title: string;
    lines: Array<string | undefined>;
    action?: ReactNode;
}) {
    const filteredLines = lines.filter(Boolean) as string[];

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-3 text-base sm:text-lg">
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-xl border border-brand-warm/80 bg-brand-canvas text-brand-accent dark:border-brand-accent/35 dark:bg-brand-accent/15">
                        <Icon className="size-4" aria-hidden="true" />
                    </span>
                    <span>{title}</span>
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-1.5 text-sm">
                {filteredLines.map((line, idx) => (
                    <p
                        key={`${idx}-${line}`}
                        className={
                            idx === 0
                                ? 'font-semibold text-brand-ink dark:text-foreground'
                                : 'text-brand-ink-muted dark:text-muted-foreground'
                        }
                    >
                        {line}
                    </p>
                ))}
                {action && <div className="pt-2">{action}</div>}
            </CardContent>
        </Card>
    );
}
