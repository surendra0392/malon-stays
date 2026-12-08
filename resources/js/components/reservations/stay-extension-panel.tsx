import { formatMoney } from '@/lib/currency';
import { router } from '@inertiajs/react';
import {
    AlertCircle,
    CalendarPlus,
    CheckCircle2,
    Clock,
    CreditCard,
    RefreshCw,
    ShieldCheck,
    Utensils,
    XCircle,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { launchCashfreeCheckout } from '@/lib/cashfree';
import { formatReservationDate } from '@/lib/reservation-format';
import {
    cancel as cancelExtensionRoute,
    options as extensionOptionsRoute,
    pay as payExtensionRoute,
    store as storeExtensionRoute,
    verifyPayment as verifyExtensionPaymentRoute,
} from '@/routes/reservations/extensions';
import type {
    PaymentOrderResponse,
    ReservationDetail,
    ReservationExtensionSummary,
    StayExtensionOptionsResponse,
    StayExtensionPackageOption,
} from '@/types';

function getXsrfToken(): string | null {
    if (typeof document === 'undefined') {
        return null;
    }
    const match = document.cookie.match(
        new RegExp('(^|;\\s*)(XSRF-TOKEN)=([^;]*)'),
    );
    return match ? decodeURIComponent(match[3]) : null;
}

function formatMealsSummary(
    food: StayExtensionPackageOption['food_inclusions'],
): string {
    if (!food.food_provided) {
        return 'Room only (no meals currently active)';
    }

    const meals = [
        food.breakfast_included && 'Breakfast',
        food.lunch_included && 'Lunch',
        food.dinner_included && 'Dinner',
    ].filter(Boolean);

    return meals.length > 0 ? `${meals.join(', ')} included` : 'Meals included';
}

export function StayExtensionPanel({
    reservation,
}: {
    reservation: ReservationDetail;
}) {
    const [options, setOptions] = useState<StayExtensionOptionsResponse | null>(
        null,
    );
    const [loadingOptions, setLoadingOptions] = useState(false);
    const [selectedPackage, setSelectedPackage] = useState<
        'daily' | 'weekly' | 'monthly'
    >('daily');
    const [submitting, setSubmitting] = useState(false);
    const [cancellingRef, setCancellingRef] = useState<string | null>(null);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [successMessage, setSuccessMessage] = useState<string | null>(null);
    const submissionTokenRef = useRef<string>(
        typeof crypto !== 'undefined' && crypto.randomUUID
            ? crypto.randomUUID()
            : `ext_${Date.now()}_${Math.random().toString(36).slice(2)}`,
    );

    const extensions = useMemo(
        () => reservation.extensions ?? [],
        [reservation.extensions],
    );

    const pendingExtension = useMemo(
        () =>
            options?.active_extension ??
            extensions.find((ext) => ext.is_awaiting_payment) ??
            null,
        [extensions, options?.active_extension],
    );

    const reconciliationExtensions = useMemo(
        () => extensions.filter((ext) => ext.requires_reconciliation),
        [extensions],
    );

    const confirmedExtensions = useMemo(
        () => extensions.filter((ext) => ext.is_confirmed),
        [extensions],
    );

    const [secondsLeft, setSecondsLeft] = useState<number | null>(null);

    useEffect(() => {
        if (!pendingExtension?.payment_deadline_at) {
            setSecondsLeft(null);
            return;
        }

        const updateTimer = () => {
            const diff = Math.floor(
                (new Date(pendingExtension.payment_deadline_at!).getTime() -
                    Date.now()) /
                    1000,
            );
            setSecondsLeft(diff > 0 ? diff : 0);
        };

        updateTimer();
        const interval = setInterval(updateTimer, 1000);
        return () => clearInterval(interval);
    }, [pendingExtension?.payment_deadline_at]);

    const fetchOptions = useCallback(async () => {
        if (reservation.status !== 'confirmed') {
            return;
        }

        setLoadingOptions(true);
        try {
            const res = await fetch(
                extensionOptionsRoute.url(reservation.booking_reference),
                {
                    headers: {
                        Accept: 'application/json',
                    },
                    credentials: 'same-origin',
                },
            );
            if (!res.ok) {
                return;
            }
            const payload = (await res.json()) as StayExtensionOptionsResponse;
            setOptions(payload);

            const firstAvailable = payload.packages.find(
                (pkg) => pkg.available,
            );
            if (firstAvailable) {
                setSelectedPackage((prev) =>
                    payload.packages.some(
                        (pkg) => pkg.duration_type === prev && pkg.available,
                    )
                        ? prev
                        : firstAvailable.duration_type,
                );
            }
        } catch {
            // Silently preserve UI; reload or manual refresh still works.
        } finally {
            setLoadingOptions(false);
        }
    }, [reservation.booking_reference, reservation.status]);

    useEffect(() => {
        if (
            reservation.status === 'confirmed' &&
            reservation.extension_eligibility?.eligible
        ) {
            void fetchOptions();
        }
    }, [
        fetchOptions,
        reservation.extension_eligibility?.eligible,
        reservation.status,
    ]);

    const startExtensionPayment = async (
        extensionRef: string,
    ): Promise<void> => {
        setErrorMessage(null);
        setSuccessMessage(null);

        const xsrfToken = getXsrfToken();
        const payRes = await fetch(
            payExtensionRoute.url([
                reservation.booking_reference,
                extensionRef,
            ]),
            {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'Idempotency-Key': `ext_pay_${extensionRef}`,
                    ...(xsrfToken ? { 'X-XSRF-TOKEN': xsrfToken } : {}),
                },
                credentials: 'same-origin',
            },
        );

        const orderData = (await payRes.json().catch(() => ({}))) as Partial<
            PaymentOrderResponse & { message?: string }
        >;

        if (
            !payRes.ok ||
            !orderData.gateway_order_id ||
            !orderData.payment_session_id
        ) {
            setSubmitting(false);
            setErrorMessage(
                orderData.message ||
                    'Could not initiate Cashfree payment for this stay extension.',
            );
            router.reload({ only: ['reservation'] });
            return;
        }

        const outcome = await launchCashfreeCheckout({
            paymentSessionId: orderData.payment_session_id,
            mode: orderData.mode,
            returnUrl: orderData.return_url,
            redirectTarget: '_modal',
        });

        if (outcome.status === 'redirecting') {
            return;
        }

        if (outcome.status === 'cancelled' || outcome.status === 'failed') {
            setSubmitting(false);
            setErrorMessage(outcome.message);
            void fetchOptions();
            router.reload({ only: ['reservation'] });
            return;
        }

        router.post(
            verifyExtensionPaymentRoute.url([
                reservation.booking_reference,
                extensionRef,
            ]),
            {
                order_id: orderData.gateway_order_id,
            },
            {
                onSuccess: () => {
                    setSubmitting(false);
                    submissionTokenRef.current =
                        typeof crypto !== 'undefined' && crypto.randomUUID
                            ? crypto.randomUUID()
                            : `ext_${Date.now()}_${Math.random().toString(36).slice(2)}`;
                    void fetchOptions();
                },
                onError: () => {
                    setSubmitting(false);
                    setErrorMessage(
                        'Payment confirmation with Cashfree is pending. Please refresh your booking to verify status.',
                    );
                },
            },
        );
    };

    const handleCreateAndPay = async (pkg: StayExtensionPackageOption) => {
        if (submitting || !pkg.available || pkg.total_amount_minor === null) {
            return;
        }

        setSubmitting(true);
        setErrorMessage(null);
        setSuccessMessage(null);

        try {
            const xsrfToken = getXsrfToken();
            const res = await fetch(
                storeExtensionRoute.url(reservation.booking_reference),
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        ...(xsrfToken ? { 'X-XSRF-TOKEN': xsrfToken } : {}),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        duration_type: pkg.duration_type,
                        submission_token: submissionTokenRef.current,
                        expected_total_amount_minor: pkg.total_amount_minor,
                        quote_hash: pkg.quote_hash,
                    }),
                },
            );

            const body = (await res.json().catch(() => ({}))) as {
                message?: string;
                extension?: ReservationExtensionSummary;
            };

            if (!res.ok || !body.extension) {
                setSubmitting(false);
                setErrorMessage(
                    body.message ||
                        'Unable to create stay extension hold. Your existing booking remains unchanged.',
                );
                void fetchOptions();
                return;
            }

            await startExtensionPayment(body.extension.extension_reference);
        } catch {
            setSubmitting(false);
            setErrorMessage(
                'Network error while requesting stay extension. Please try again.',
            );
        }
    };

    const handleCancelPending = async (extensionRef: string) => {
        if (cancellingRef !== null) {
            return;
        }

        setCancellingRef(extensionRef);
        setErrorMessage(null);
        setSuccessMessage(null);

        router.post(
            cancelExtensionRoute.url([
                reservation.booking_reference,
                extensionRef,
            ]),
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    submissionTokenRef.current =
                        typeof crypto !== 'undefined' && crypto.randomUUID
                            ? crypto.randomUUID()
                            : `ext_${Date.now()}_${Math.random().toString(36).slice(2)}`;
                    setSuccessMessage(
                        'Pending extension hold cancelled. Your original stay dates remain active.',
                    );
                    void fetchOptions();
                },
                onError: () => {
                    setErrorMessage('Could not cancel pending extension hold.');
                },
                onFinish: () => setCancellingRef(null),
            },
        );
    };

    const shouldRender =
        reservation.status === 'confirmed' &&
        (reservation.can_extend === true ||
            Boolean(reservation.extension_eligibility?.eligible) ||
            extensions.length > 0);

    if (!shouldRender) {
        return null;
    }

    const activeOption =
        options?.packages.find(
            (pkg) => pkg.duration_type === selectedPackage,
        ) ??
        options?.packages[0] ??
        null;

    const currentEffectiveCheckout = formatReservationDate(
        options?.current_effective_checkout_date ??
            reservation.effective_checkout_date ??
            reservation.checkout_date,
    );

    const eligibility = options ?? reservation.extension_eligibility;

    return (
        <Card
            id="stay-extension-panel"
            className="border-brand-accent/35 bg-white shadow-malon-card dark:border-brand-accent/40 dark:bg-card"
        >
            <CardHeader className="border-b border-brand-surface/75 pb-4 dark:border-border">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="flex items-start gap-3">
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-malon-charcoal text-malon-ivory dark:bg-malon-sand dark:text-malon-charcoal">
                            <CalendarPlus
                                className="size-5"
                                aria-hidden="true"
                            />
                        </span>
                        <div>
                            <CardTitle className="font-heading text-base font-bold text-brand-ink dark:text-foreground">
                                Extend Your Stay Instantly
                            </CardTitle>
                            <p className="mt-0.5 text-xs text-brand-ink-muted dark:text-muted-foreground">
                                Keep your current accommodation seamlessly.
                                Instant confirmation after payment — no partner
                                approval required.
                            </p>
                        </div>
                    </div>
                    {reservation.is_extended && (
                        <span className="inline-flex items-center gap-1 rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-800 dark:border-emerald-700/60 dark:bg-emerald-950/50 dark:text-emerald-300">
                            <CheckCircle2
                                className="size-3.5"
                                aria-hidden="true"
                            />
                            Extended (+
                            {reservation.confirmed_extension_days ?? 0} day
                            {(reservation.confirmed_extension_days ?? 0) === 1
                                ? ''
                                : 's'}
                            )
                        </span>
                    )}
                </div>
            </CardHeader>

            <CardContent className="space-y-5 pt-5">
                {errorMessage && (
                    <div
                        role="alert"
                        className="flex items-start gap-2 rounded-xl border border-destructive/25 bg-destructive/10 p-3 text-xs text-destructive"
                    >
                        <AlertCircle
                            className="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>{errorMessage}</span>
                    </div>
                )}

                {successMessage && (
                    <div
                        role="status"
                        className="flex items-start gap-2 rounded-xl border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-900 dark:border-emerald-700/60 dark:bg-emerald-950/40 dark:text-emerald-200"
                    >
                        <CheckCircle2
                            className="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>{successMessage}</span>
                    </div>
                )}

                {reconciliationExtensions.map((ext) => (
                    <div
                        key={ext.extension_reference}
                        role="alert"
                        className="rounded-xl border border-amber-300 bg-amber-50/75 p-4 text-xs text-amber-950 dark:border-amber-600/50 dark:bg-amber-950/30 dark:text-amber-100"
                    >
                        <p className="font-heading text-sm font-bold">
                            Extension Payment Under Operations Review (
                            {ext.extension_reference})
                        </p>
                        <p className="mt-1 leading-relaxed">
                            {ext.reconciliation_reason ||
                                'Your extension payment was received while stay dates conflicted. Our operations team will fulfill your extension or issue a full refund.'}{' '}
                            Your existing booking checkout (
                            {currentEffectiveCheckout}) remains protected.
                        </p>
                    </div>
                ))}

                {pendingExtension && (
                    <div className="space-y-3 rounded-2xl border-2 border-brand-accent/60 bg-brand-canvas/55 p-4 dark:border-brand-accent/45 dark:bg-muted/40">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <p className="font-mono text-xs font-semibold text-brand-ink-muted dark:text-muted-foreground">
                                    {pendingExtension.extension_reference}
                                </p>
                                <p className="font-heading text-sm font-bold text-brand-ink dark:text-foreground">
                                    Pending Hold:{' '}
                                    {pendingExtension.duration_label}
                                </p>
                            </div>
                            <StatusBadge
                                status={pendingExtension.status_semantic}
                                label={pendingExtension.status_label}
                            />
                        </div>

                        <div className="grid gap-2 text-xs sm:grid-cols-3">
                            <div>
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Updated Checkout
                                </span>
                                <p className="font-semibold text-brand-ink dark:text-foreground">
                                    {formatReservationDate(
                                        pendingExtension.new_checkout_date,
                                    )}{' '}
                                    (08:00 IST)
                                </p>
                            </div>
                            <div>
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Extension Total
                                </span>
                                <p className="font-heading font-bold text-brand-ink tabular-nums dark:text-foreground">
                                    {formatMoney(
                                        pendingExtension.total_amount_minor,
                                        pendingExtension.currency_code,
                                    )}
                                </p>
                            </div>
                            <div>
                                <span className="text-brand-ink-muted dark:text-muted-foreground">
                                    Hold Window
                                </span>
                                <p className="flex items-center gap-1 font-semibold text-brand-accent tabular-nums">
                                    <Clock
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {secondsLeft !== null
                                        ? `${Math.floor(secondsLeft / 60)}m ${String(secondsLeft % 60).padStart(2, '0')}s left`
                                        : '15m hold window'}
                                </p>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2.5 pt-1">
                            <Button
                                type="button"
                                size="sm"
                                disabled={
                                    submitting ||
                                    !pendingExtension.can_pay ||
                                    secondsLeft === 0
                                }
                                onClick={() => {
                                    setSubmitting(true);
                                    void startExtensionPayment(
                                        pendingExtension.extension_reference,
                                    );
                                }}
                                className="bg-malon-charcoal text-malon-ivory hover:bg-malon-charcoal/90 dark:bg-malon-sand dark:text-malon-charcoal dark:hover:bg-malon-sand/90"
                            >
                                <CreditCard
                                    className="mr-1.5 size-4"
                                    aria-hidden="true"
                                />
                                {submitting
                                    ? 'Processing Payment…'
                                    : 'Complete Extension Payment'}
                            </Button>
                            {pendingExtension.can_cancel && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={
                                        cancellingRef ===
                                        pendingExtension.extension_reference
                                    }
                                    onClick={() =>
                                        handleCancelPending(
                                            pendingExtension.extension_reference,
                                        )
                                    }
                                >
                                    <XCircle
                                        className="mr-1.5 size-3.5"
                                        aria-hidden="true"
                                    />
                                    {cancellingRef ===
                                    pendingExtension.extension_reference
                                        ? 'Cancelling…'
                                        : 'Cancel Pending Extension'}
                                </Button>
                            )}
                        </div>
                    </div>
                )}

                {!pendingExtension && eligibility?.eligible && (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-brand-ink-muted dark:text-muted-foreground">
                            <span>
                                Extension starts seamlessly from current
                                checkout:{' '}
                                <strong className="text-brand-ink dark:text-foreground">
                                    {currentEffectiveCheckout} (08:00 IST)
                                </strong>
                            </span>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() => void fetchOptions()}
                                disabled={loadingOptions}
                                className="h-7 px-2 text-xs"
                            >
                                <RefreshCw
                                    className={`mr-1 size-3 ${loadingOptions ? 'animate-spin' : ''}`}
                                    aria-hidden="true"
                                />
                                Refresh Quotes
                            </Button>
                        </div>

                        {loadingOptions && !options ? (
                            <div className="grid gap-3 sm:grid-cols-3">
                                {[0, 1, 2].map((idx) => (
                                    <div
                                        key={idx}
                                        className="h-28 animate-pulse rounded-xl border border-brand-surface bg-brand-canvas/50 dark:border-border dark:bg-muted/40"
                                    />
                                ))}
                            </div>
                        ) : options && options.packages.length > 0 ? (
                            <>
                                <div className="grid gap-3 sm:grid-cols-3">
                                    {options.packages.map((pkg) => {
                                        const isSelected =
                                            pkg.duration_type ===
                                            selectedPackage;

                                        return (
                                            <button
                                                key={pkg.duration_type}
                                                type="button"
                                                disabled={!pkg.available}
                                                onClick={() =>
                                                    setSelectedPackage(
                                                        pkg.duration_type,
                                                    )
                                                }
                                                className={`flex flex-col justify-between rounded-xl border p-3.5 text-left transition ${
                                                    !pkg.available
                                                        ? 'cursor-not-allowed border-border/70 bg-muted/35 opacity-70'
                                                        : isSelected
                                                          ? 'border-brand-accent bg-brand-canvas/80 ring-2 ring-brand-accent/35 dark:bg-brand-accent/15'
                                                          : 'border-brand-surface bg-white hover:border-brand-warm dark:border-border dark:bg-card'
                                                }`}
                                            >
                                                <div>
                                                    <div className="flex items-center justify-between gap-2">
                                                        <span className="font-heading text-sm font-bold text-brand-ink dark:text-foreground">
                                                            {pkg.duration_label}
                                                        </span>
                                                        {!pkg.available && (
                                                            <span className="rounded bg-destructive/15 px-1.5 py-0.5 text-[10px] font-semibold text-destructive">
                                                                Unavailable
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="mt-1 text-xs text-brand-ink-muted dark:text-muted-foreground">
                                                        {pkg.new_checkout_date
                                                            ? `Checkout: ${formatReservationDate(pkg.new_checkout_date)}`
                                                            : 'Rate unavailable'}
                                                    </p>
                                                </div>
                                                <p className="mt-3 font-heading text-base font-bold text-brand-ink tabular-nums dark:text-foreground">
                                                    {pkg.total_amount_minor !==
                                                    null
                                                        ? formatMoney(
                                                              pkg.total_amount_minor,
                                                              pkg.currency_code,
                                                          )
                                                        : 'Not offered'}
                                                </p>
                                            </button>
                                        );
                                    })}
                                </div>

                                {activeOption && (
                                    <div className="rounded-xl border border-brand-surface/90 bg-brand-canvas/40 p-4 text-xs dark:border-border dark:bg-muted/30">
                                        {activeOption.available &&
                                        activeOption.total_amount_minor !==
                                            null ? (
                                            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                                <div className="space-y-1">
                                                    <p className="font-heading text-sm font-bold text-brand-ink dark:text-foreground">
                                                        {
                                                            activeOption.duration_label
                                                        }{' '}
                                                        · Checkout{' '}
                                                        {formatReservationDate(
                                                            activeOption.new_checkout_date!,
                                                        )}{' '}
                                                        by 08:00 IST
                                                    </p>
                                                    <p className="flex items-center gap-1.5 text-brand-ink-muted dark:text-muted-foreground">
                                                        <Utensils
                                                            className="size-3.5 text-brand-accent"
                                                            aria-hidden="true"
                                                        />
                                                        {formatMealsSummary(
                                                            activeOption.food_inclusions,
                                                        )}
                                                        {activeOption
                                                            .food_inclusions
                                                            .differs_from_original &&
                                                            ' (updated property meal plan applies to extension period)'}
                                                    </p>
                                                    <p className="flex items-center gap-1.5 text-emerald-700 dark:text-emerald-400">
                                                        <ShieldCheck
                                                            className="size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Same accommodation
                                                        continuity preserved ·
                                                        Confirms automatically
                                                        on payment
                                                    </p>
                                                </div>
                                                <Button
                                                    type="button"
                                                    disabled={submitting}
                                                    onClick={() =>
                                                        void handleCreateAndPay(
                                                            activeOption,
                                                        )
                                                    }
                                                    className="shrink-0 bg-malon-charcoal text-malon-ivory hover:bg-malon-charcoal/90 dark:bg-malon-sand dark:text-malon-charcoal dark:hover:bg-malon-sand/90"
                                                >
                                                    <CreditCard
                                                        className="mr-1.5 size-4"
                                                        aria-hidden="true"
                                                    />
                                                    {submitting
                                                        ? 'Opening Checkout…'
                                                        : `Pay ${formatMoney(activeOption.total_amount_minor, activeOption.currency_code)} & Extend`}
                                                </Button>
                                            </div>
                                        ) : (
                                            <p className="font-medium text-destructive">
                                                {activeOption.unavailable_reason ||
                                                    'Your current accommodation is not available for the selected extension period. Your existing booking remains unchanged.'}
                                            </p>
                                        )}
                                    </div>
                                )}
                            </>
                        ) : null}
                    </div>
                )}

                {!pendingExtension &&
                    eligibility &&
                    !eligibility.eligible &&
                    eligibility.reason && (
                        <div className="rounded-xl border border-brand-surface bg-brand-canvas/35 p-3 text-xs text-brand-ink-muted dark:border-border dark:bg-muted/25 dark:text-muted-foreground">
                            {eligibility.reason}
                        </div>
                    )}

                {confirmedExtensions.length > 0 && (
                    <div className="space-y-2 border-t border-brand-surface/75 pt-4 dark:border-border">
                        <p className="font-heading text-xs font-semibold tracking-wider text-brand-ink-muted uppercase dark:text-muted-foreground">
                            Confirmed Stay Extensions (
                            {confirmedExtensions.length})
                        </p>
                        <div className="space-y-2">
                            {confirmedExtensions.map((ext) => (
                                <div
                                    key={ext.extension_reference}
                                    className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200/80 bg-emerald-50/40 px-3.5 py-2.5 text-xs dark:border-emerald-800/50 dark:bg-emerald-950/20"
                                >
                                    <div className="space-y-0.5">
                                        <p className="font-semibold text-brand-ink dark:text-foreground">
                                            {ext.extension_reference} ·{' '}
                                            {ext.duration_label}
                                        </p>
                                        <p className="text-brand-ink-muted dark:text-muted-foreground">
                                            {formatReservationDate(
                                                ext.previous_checkout_date,
                                            )}{' '}
                                            →{' '}
                                            <strong className="text-brand-ink dark:text-foreground">
                                                {formatReservationDate(
                                                    ext.new_checkout_date,
                                                )}
                                            </strong>{' '}
                                            (08:00 IST)
                                        </p>
                                    </div>
                                    <div className="text-right">
                                        <p className="font-heading font-bold text-brand-ink tabular-nums dark:text-foreground">
                                            {formatMoney(
                                                ext.total_amount_minor,
                                                ext.currency_code,
                                            )}
                                        </p>
                                        {ext.payment_summary
                                            ?.gateway_payment_id && (
                                            <p className="font-mono text-[10px] text-brand-ink-muted dark:text-muted-foreground">
                                                {
                                                    ext.payment_summary
                                                        .gateway_payment_id
                                                }
                                            </p>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
