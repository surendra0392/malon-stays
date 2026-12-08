import { refund as refundPayment } from '@/routes/admin/payments';
import { reconcile as reconcileRefund } from '@/routes/admin/payments/refunds';
import { show as showReservation } from '@/routes/admin/reservations';
import { Form, Head, Link } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    Building2,
    CalendarCheck,
    CreditCard,
    IndianRupee,
    RotateCcw,
    ShieldAlert,
    User,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { EmptyState } from '@/components/shared/empty-state';
import { StatCard } from '@/components/shared/info-card';
import { PageHeader } from '@/components/shared/page-header';
import {
    StatusBadge,
    type SemanticStatus,
} from '@/components/shared/status-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { Textarea } from '@/components/ui/textarea';

function formatPrice(minor: number, currency = 'INR'): string {
    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency,
        maximumFractionDigits: 0,
    }).format(minor / 100);
}

type PaymentDetailProps = {
    refund_request_key: string;
    can_view_reservation: boolean;
    payment: {
        id: number;
        payment_purpose?: 'initial_booking' | 'stay_extension' | (string & {});
        extension_reference?: string | null;
        extension_status?: string | null;
        extension_status_label?: string | null;
        extension_requires_reconciliation?: boolean;
        extension_failure_reason?: string | null;
        gateway: string;
        gateway_order_id: string;
        gateway_payment_id: string | null;
        amount_minor: number;
        refunded_amount_minor: number;
        refundable_balance_minor: number;
        currency_code: string;
        status: string;
        status_label: string;
        payment_method: string | null;
        failure_reason: string | null;
        captured_at: string | null;
        failed_at: string | null;
        created_at: string;
        has_unresolved_refund: boolean;
        can_reconcile_refunds?: boolean;
        can_refund: boolean;
    };
    reservation: {
        id: number;
        booking_reference: string;
        status: string;
        status_label: string;
        property_name: string | null;
        room_type_name: string | null;
        check_in_date: string;
        checkout_date: string;
        original_checkout_date?: string;
        is_extended?: boolean;
        requires_refund_review?: boolean;
        total_amount_minor: number;
    };
    customer: {
        id: number | null;
        name: string | null;
        email: string | null;
        phone: string | null;
    };
    refunds: Array<{
        id: number;
        gateway_refund_id: string | null;
        amount_minor: number;
        currency_code: string;
        status: string;
        status_label: string;
        reason: string | null;
        failure_reason?: string | null;
        can_reconcile?: boolean;
        admin_name: string | null;
        processed_at: string | null;
        created_at: string;
    }>;
    status?: string;
};

function getPaymentSemantic(st: string): SemanticStatus {
    switch (st) {
        case 'captured':
            return 'verified';
        case 'authorized':
            return 'info';
        case 'refund_pending':
            return 'warning';
        case 'refunded':
        case 'partially_refunded':
            return 'neutral';
        case 'failed':
            return 'rejected';
        case 'cancelled':
            return 'cancelled';
        default:
            return 'pending';
    }
}

export default function AdminPaymentShow({
    payment,
    reservation,
    customer,
    refunds,
    refund_request_key,
    can_view_reservation,
    status,
}: PaymentDetailProps) {
    const [refundRupees, setRefundRupees] = useState<string>(
        String(payment.refundable_balance_minor / 100),
    );
    const [refundRequestKey, setRefundRequestKey] =
        useState(refund_request_key);

    return (
        <div className="space-y-6">
            <Head title={`Payment #${payment.id} · Admin`} />

            <PageHeader
                eyebrow="Payment Detail"
                title={`Transaction #${payment.id}`}
                description={`Gateway Reference: ${payment.gateway_payment_id || payment.gateway_order_id}`}
                badges={
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge
                            status={getPaymentSemantic(payment.status)}
                            label={payment.status_label}
                        />
                        {payment.payment_purpose === 'stay_extension' ? (
                            <span className="inline-flex items-center rounded-full border border-sky-200 bg-sky-50 px-2.5 py-0.5 text-xs font-semibold text-sky-900 dark:border-sky-700/60 dark:bg-sky-950/60 dark:text-sky-200">
                                Stay Extension
                            </span>
                        ) : (
                            <span className="inline-flex items-center rounded-full border border-border bg-muted px-2.5 py-0.5 text-xs font-medium text-muted-foreground">
                                Initial Booking
                            </span>
                        )}
                    </div>
                }
                actions={
                    <Button asChild variant="outline">
                        <Link href="/admin/payments">
                            <ArrowLeft className="size-4" aria-hidden="true" />
                            <span>All payments</span>
                        </Link>
                    </Button>
                }
            />

            {status && (
                <Alert
                    variant="success"
                    role="status"
                    className="border-l-4 border-l-emerald-500"
                >
                    <AlertTitle>Gateway Update</AlertTitle>
                    <AlertDescription>{status}</AlertDescription>
                </Alert>
            )}

            {payment.extension_requires_reconciliation && (
                <Alert className="border-l-4 border-l-amber-500 bg-amber-50/75 text-amber-950 dark:bg-amber-950/35 dark:text-amber-100">
                    <ShieldAlert className="size-4 text-amber-700 dark:text-amber-300" />
                    <AlertTitle>
                        Extension Payment Under Reconciliation Review (
                        {payment.extension_reference})
                    </AlertTitle>
                    <AlertDescription>
                        {payment.extension_failure_reason ||
                            'This stay extension payment could not be confirmed automatically.'}{' '}
                        {payment.refundable_balance_minor > 0
                            ? 'Issuing a full refund below will mark this reconciliation hold resolved once processed.'
                            : 'Refund processing has been recorded for reconciliation.'}
                    </AlertDescription>
                </Alert>
            )}

            {/* Top Grid: Transaction KPIs */}
            <section
                aria-label="Transaction financial metrics"
                className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4"
            >
                <StatCard
                    label="Captured Amount"
                    value={formatPrice(
                        payment.amount_minor,
                        payment.currency_code,
                    )}
                    helperText={`Via ${payment.gateway} (${payment.payment_method || 'online'})`}
                    icon={IndianRupee}
                    className="border-l-4 border-l-emerald-500"
                />

                <StatCard
                    label="Refundable Balance"
                    value={formatPrice(
                        payment.refundable_balance_minor,
                        payment.currency_code,
                    )}
                    helperText={
                        payment.refunded_amount_minor > 0
                            ? `Refunded so far: ${formatPrice(payment.refunded_amount_minor, payment.currency_code)}`
                            : 'No refunds recorded'
                    }
                    icon={RotateCcw}
                    className={
                        payment.refunded_amount_minor > 0
                            ? 'border-l-4 border-l-amber-500'
                            : undefined
                    }
                />

                <StatCard
                    label="Payment Status"
                    value={payment.status_label}
                    badge={
                        <StatusBadge
                            status={getPaymentSemantic(payment.status)}
                            label={payment.status_label}
                        />
                    }
                    helperText={
                        payment.captured_at
                            ? `Captured on ${new Date(payment.captured_at).toLocaleString('en-IN')}`
                            : 'Not captured'
                    }
                    icon={CreditCard}
                />

                <Card className="min-w-0 gap-4 py-5">
                    <CardHeader className="flex-row items-start justify-between gap-3">
                        <div className="min-w-0 flex-1 space-y-1">
                            <CardDescription>
                                Linked Reservation
                            </CardDescription>
                            <CardTitle className="text-lg">
                                {can_view_reservation ? (
                                    <Link
                                        href={showReservation(
                                            reservation.booking_reference,
                                        )}
                                        className="inline-flex items-center gap-1.5 font-mono text-base font-bold text-brand-accent tabular-nums hover:underline"
                                    >
                                        <span>
                                            {reservation.booking_reference}
                                        </span>
                                        <ArrowRight
                                            className="size-3.5 shrink-0"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                ) : (
                                    <span>{reservation.booking_reference}</span>
                                )}
                            </CardTitle>
                        </div>
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-xl border border-brand-warm/80 bg-brand-canvas text-brand-accent dark:border-brand-accent/35 dark:bg-brand-accent/15 dark:text-brand-accent">
                            <CalendarCheck
                                className="size-5"
                                aria-hidden="true"
                            />
                        </span>
                    </CardHeader>
                    <CardContent className="text-xs text-muted-foreground capitalize">
                        Status: {reservation.status_label}
                        {reservation.is_extended && (
                            <span className="ml-2 inline-block rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">
                                Extended Stay
                            </span>
                        )}
                        {payment.extension_reference && (
                            <span className="mt-1 block font-mono text-[11px] text-brand-ink dark:text-foreground">
                                Extension: {payment.extension_reference}
                            </span>
                        )}
                    </CardContent>
                </Card>
            </section>

            {/* Main Content: Split Columns */}
            <div className="grid gap-6 lg:grid-cols-12 lg:items-start">
                {/* Left 7 cols: Details & Linked Entities */}
                <div className="space-y-6 lg:col-span-7">
                    {/* Gateway Audit Card */}
                    <Card>
                        <CardHeader className="border-b border-brand-surface/80 pb-4 dark:border-border">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <CreditCard
                                    className="size-4 text-brand-accent"
                                    aria-hidden="true"
                                />
                                <span>Gateway Transaction Audit</span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3 text-xs">
                            <div className="flex items-center justify-between gap-4 border-b border-brand-surface/60 pb-2.5 dark:border-border">
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Payment Purpose
                                </span>
                                <span className="font-heading font-semibold text-brand-ink dark:text-foreground">
                                    {payment.payment_purpose ===
                                    'stay_extension'
                                        ? 'Stay Extension'
                                        : 'Initial Booking'}
                                </span>
                            </div>
                            {payment.extension_reference && (
                                <div className="flex items-center justify-between gap-4 border-b border-brand-surface/60 pb-2.5 dark:border-border">
                                    <span className="text-brand-ink-muted dark:text-muted-foreground">
                                        Extension Reference
                                    </span>
                                    <span className="font-mono font-semibold text-brand-ink tabular-nums dark:text-foreground">
                                        {payment.extension_reference}
                                    </span>
                                </div>
                            )}
                            <div className="flex items-center justify-between gap-4 border-b border-brand-surface/60 pb-2.5 dark:border-border">
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Gateway Provider
                                </span>
                                <span className="font-heading font-semibold text-brand-ink uppercase dark:text-foreground">
                                    {payment.gateway}
                                </span>
                            </div>
                            <div className="flex items-center justify-between gap-4 border-b border-brand-surface/60 pb-2.5 dark:border-border">
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Gateway Order ID
                                </span>
                                <span className="font-mono font-medium text-brand-ink tabular-nums dark:text-foreground">
                                    {payment.gateway_order_id}
                                </span>
                            </div>
                            <div className="flex items-center justify-between gap-4 border-b border-brand-surface/60 pb-2.5 dark:border-border">
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Gateway Payment ID
                                </span>
                                <span className="font-mono font-medium text-brand-ink tabular-nums dark:text-foreground">
                                    {payment.gateway_payment_id || '—'}
                                </span>
                            </div>
                            <div className="flex items-center justify-between gap-4 border-b border-brand-surface/60 pb-2.5 dark:border-border">
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Currency
                                </span>
                                <span className="font-mono font-semibold text-brand-ink dark:text-foreground">
                                    {payment.currency_code}
                                </span>
                            </div>
                            <div className="flex items-center justify-between gap-4 pb-1">
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Payment Method
                                </span>
                                <span className="font-medium text-brand-ink capitalize dark:text-foreground">
                                    {payment.payment_method || 'Online'}
                                </span>
                            </div>
                            {payment.failure_reason && (
                                <Alert variant="destructive" className="mt-2">
                                    <AlertTitle>
                                        Failure / Cancellation Reason
                                    </AlertTitle>
                                    <AlertDescription>
                                        {payment.failure_reason}
                                    </AlertDescription>
                                </Alert>
                            )}
                        </CardContent>
                    </Card>

                    {/* Linked Parties Card */}
                    <Card>
                        <CardHeader className="border-b border-brand-surface/80 pb-4 dark:border-border">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Building2
                                    className="size-4 text-brand-accent"
                                    aria-hidden="true"
                                />
                                <span>Linked Parties &amp; Property</span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4 text-xs sm:grid-cols-2">
                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/40 p-4 dark:border-border dark:bg-muted/45">
                                <div className="flex items-center gap-2 font-heading font-semibold text-brand-ink dark:text-foreground">
                                    <User
                                        className="size-3.5 text-brand-accent"
                                        aria-hidden="true"
                                    />
                                    <span>Customer Account</span>
                                </div>
                                <p className="mt-1.5 text-sm font-semibold text-brand-ink dark:text-foreground">
                                    {customer.name || 'Guest'}
                                </p>
                                <p className="mt-0.5 text-brand-ink-muted dark:text-muted-foreground">
                                    {customer.email || '—'} ·{' '}
                                    {customer.phone || '—'}
                                </p>
                            </div>

                            <div className="rounded-xl border border-brand-surface/80 bg-brand-canvas/40 p-4 dark:border-border dark:bg-muted/45">
                                <div className="flex items-center gap-2 font-heading font-semibold text-brand-ink dark:text-foreground">
                                    <CalendarCheck
                                        className="size-3.5 text-brand-accent"
                                        aria-hidden="true"
                                    />
                                    <span>Accommodation Stay</span>
                                </div>
                                <p className="mt-1.5 text-sm font-semibold text-brand-ink dark:text-foreground">
                                    {reservation.property_name || 'Property'}
                                </p>
                                <p className="mt-0.5 text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                    {reservation.room_type_name} ·{' '}
                                    {reservation.check_in_date} to{' '}
                                    {reservation.checkout_date}
                                    {reservation.is_extended &&
                                    reservation.original_checkout_date
                                        ? ` (Orig. ${reservation.original_checkout_date})`
                                        : ''}
                                </p>
                            </div>
                        </CardContent>
                    </Card>

                    {/* Refund History Card */}
                    <Card>
                        <CardHeader className="border-b border-brand-surface/80 pb-4 dark:border-border">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <RotateCcw
                                    className="size-4 text-brand-accent"
                                    aria-hidden="true"
                                />
                                <span>Refund History ({refunds.length})</span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            {refunds.length === 0 ? (
                                <EmptyState
                                    icon={RotateCcw}
                                    title="No refunds recorded"
                                    description="No refunds have been initiated for this payment transaction."
                                    className="border-0 py-6 shadow-none"
                                />
                            ) : (
                                <div className="space-y-3">
                                    {refunds.map((r) => (
                                        <div
                                            key={r.id}
                                            className="rounded-xl border border-brand-surface/80 bg-brand-canvas/40 p-4 text-xs dark:border-border dark:bg-muted/45"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-heading text-sm font-bold text-brand-ink tabular-nums dark:text-foreground">
                                                    {formatPrice(
                                                        r.amount_minor,
                                                        r.currency_code,
                                                    )}
                                                </span>
                                                <StatusBadge
                                                    status={
                                                        r.status === 'processed'
                                                            ? 'completed'
                                                            : r.status ===
                                                                'failed'
                                                              ? 'rejected'
                                                              : 'processing'
                                                    }
                                                    label={r.status_label}
                                                />
                                            </div>
                                            <p className="mt-1.5 text-brand-ink-muted dark:text-muted-foreground">
                                                Reason:{' '}
                                                {r.reason || 'Not specified'}
                                            </p>
                                            {r.failure_reason && (
                                                <p className="mt-1 text-[11px] font-medium text-amber-700 dark:text-amber-300">
                                                    {r.failure_reason}
                                                </p>
                                            )}
                                            <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 border-t border-brand-surface/70 pt-2 text-[11px] text-brand-ink-muted tabular-nums dark:border-border dark:text-muted-foreground">
                                                <span>
                                                    Admin:{' '}
                                                    {r.admin_name || 'System'}
                                                </span>
                                                <span className="font-mono">
                                                    Ref:{' '}
                                                    {r.gateway_refund_id ||
                                                        'Pending'}
                                                </span>
                                                <span>
                                                    {new Date(
                                                        r.created_at,
                                                    ).toLocaleString('en-IN')}
                                                </span>
                                            </div>
                                            {payment.can_reconcile_refunds &&
                                                r.can_reconcile && (
                                                    <div className="mt-3 border-t border-brand-surface/70 pt-2.5 dark:border-border">
                                                        <Form
                                                            {...reconcileRefund.form(
                                                                [
                                                                    payment.id,
                                                                    r.id,
                                                                ],
                                                            )}
                                                        >
                                                            <Button
                                                                type="submit"
                                                                variant="outline"
                                                                size="sm"
                                                                className="h-7 text-xs"
                                                            >
                                                                Reconcile /
                                                                Retry with
                                                                Gateway
                                                            </Button>
                                                        </Form>
                                                    </div>
                                                )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>

                {/* Right 5 cols: Admin Refund Action */}
                <div className="space-y-6 lg:col-span-5">
                    {payment.can_refund ? (
                        <Card className="border-l-4 border-l-brand-accent">
                            <CardHeader className="border-b border-brand-surface/80 pb-4 dark:border-border">
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <ShieldAlert
                                        className="size-4 text-brand-accent"
                                        aria-hidden="true"
                                    />
                                    <span>Initiate Gateway Refund</span>
                                </CardTitle>
                                <CardDescription>
                                    Explicit administrator refund. Triggers the
                                    Cashfree Refund API and credits the
                                    customer&apos;s original payment method.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <Form
                                    {...refundPayment.form(payment.id)}
                                    className="space-y-4"
                                    resetOnSuccess={['reason']}
                                    onSuccess={(page) => {
                                        const updatedPayment = page.props
                                            .payment as
                                            | PaymentDetailProps['payment']
                                            | undefined;
                                        const key =
                                            page.props.refund_request_key;
                                        if (
                                            typeof key === 'string' &&
                                            !updatedPayment?.has_unresolved_refund
                                        ) {
                                            setRefundRequestKey(key);
                                        }
                                        if (
                                            updatedPayment &&
                                            typeof updatedPayment.refundable_balance_minor ===
                                                'number'
                                        ) {
                                            setRefundRupees(
                                                String(
                                                    updatedPayment.refundable_balance_minor /
                                                        100,
                                                ),
                                            );
                                        }
                                    }}
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="idempotency_key"
                                                value={refundRequestKey}
                                            />
                                            <div className="space-y-2">
                                                <Label htmlFor="refund_amount">
                                                    Refund Amount (₹ INR)
                                                </Label>
                                                <div className="relative">
                                                    <IndianRupee
                                                        className="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-brand-ink-muted dark:text-muted-foreground"
                                                        aria-hidden="true"
                                                    />
                                                    <Input
                                                        id="refund_amount"
                                                        type="number"
                                                        step="1"
                                                        min="1"
                                                        max={
                                                            payment.refundable_balance_minor /
                                                            100
                                                        }
                                                        value={refundRupees}
                                                        onChange={(e) =>
                                                            setRefundRupees(
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="pl-10 font-semibold tabular-nums"
                                                        required
                                                    />
                                                </div>
                                                <input
                                                    type="hidden"
                                                    name="amount_minor"
                                                    value={Math.round(
                                                        Number(
                                                            refundRupees || 0,
                                                        ) * 100,
                                                    )}
                                                />
                                                <p className="text-xs text-brand-ink-muted tabular-nums dark:text-muted-foreground">
                                                    Max refundable:{' '}
                                                    {formatPrice(
                                                        payment.refundable_balance_minor,
                                                        payment.currency_code,
                                                    )}
                                                </p>
                                                <InputError
                                                    message={
                                                        errors.amount_minor ||
                                                        errors.amount ||
                                                        errors.payment ||
                                                        errors.idempotency_key
                                                    }
                                                />
                                            </div>

                                            <div className="space-y-2">
                                                <Label htmlFor="reason">
                                                    Refund Reason
                                                </Label>
                                                <Textarea
                                                    id="reason"
                                                    name="reason"
                                                    rows={3}
                                                    placeholder="Explain the operational or customer support reason for this refund…"
                                                    required
                                                />
                                                <InputError
                                                    message={errors.reason}
                                                />
                                            </div>

                                            <Button
                                                type="submit"
                                                variant="destructive"
                                                loading={processing}
                                                className="w-full"
                                                disabled={
                                                    processing ||
                                                    Number(refundRupees) <= 0
                                                }
                                            >
                                                {processing
                                                    ? 'Processing Gateway Refund…'
                                                    : `Process Refund of ₹${Number(refundRupees || 0).toLocaleString('en-IN')}`}
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </CardContent>
                        </Card>
                    ) : (
                        <Card className="border-l-4 border-l-brand-surface dark:border-l-border">
                            <CardHeader>
                                <CardTitle className="text-base">
                                    Refund Unavailable
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="text-sm text-brand-ink-muted dark:text-muted-foreground">
                                {payment.has_unresolved_refund
                                    ? 'An earlier refund attempt requires gateway reconciliation before another refund can be initiated.'
                                    : payment.status !== 'captured' &&
                                        payment.status !== 'partially_refunded'
                                      ? `This transaction is in '${payment.status_label}' state and cannot be refunded.`
                                      : 'The remaining refundable balance for this transaction is zero or reserved by settlements and pending refunds.'}
                            </CardContent>
                        </Card>
                    )}
                </div>
            </div>
        </div>
    );
}
