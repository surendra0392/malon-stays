import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowRight,
    CheckCircle2,
    Clock,
    ExternalLink,
    FileCheck2,
    Info,
    LifeBuoy,
    Lock,
    RefreshCw,
    ShieldAlert,
    ShieldCheck,
    XCircle,
} from 'lucide-react';
import type React from 'react';
import { useEffect, useMemo, useState } from 'react';
import { MascotIllustration } from '@/components/brand/mascot-illustration';
import InputError from '@/components/input-error';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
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
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type {
    CustomerKycAttempt,
    CustomerKycCatalogMethod,
    CustomerKycSummary,
} from '@/types/kyc';

interface CustomerKycPageProps {
    summary: CustomerKycSummary;
    catalog: CustomerKycCatalogMethod[];
    attempts: CustomerKycAttempt[];
    returnUrl?: string | null;
    status?: string | null;
    errors?: Record<string, string>;
}

const ACTIVE_ATTEMPT_STATUSES = new Set([
    'initiated',
    'in_progress',
    'pending_verification',
]);

function formatIso(iso?: string | null): string {
    if (!iso) {
        return '—';
    }
    return new Date(iso).toLocaleString('en-IN', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export default function CustomerKycIndex({
    summary,
    catalog,
    attempts,
    returnUrl,
    status,
    errors = {},
}: CustomerKycPageProps) {
    const [selectedMethod, setSelectedMethod] = useState<string>(
        catalog[0]?.method ?? '',
    );
    const activeCatalogEntry = useMemo(
        () => catalog.find((c) => c.method === selectedMethod) ?? catalog[0],
        [catalog, selectedMethod],
    );
    const [selectedDocument, setSelectedDocument] = useState<string>(
        activeCatalogEntry?.documents[0]?.value ?? '',
    );
    const [consentAccepted, setConsentAccepted] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [withdrawOpen, setWithdrawOpen] = useState(false);

    const withdrawForm = useForm({
        reason: '',
    });

    const activeAttempt = useMemo(
        () =>
            attempts.find(
                (a) => ACTIVE_ATTEMPT_STATUSES.has(a.status) && !a.is_expired,
            ) ?? null,
        [attempts],
    );

    useEffect(() => {
        if (!activeCatalogEntry) {
            return;
        }
        const stillValid = activeCatalogEntry.documents.some(
            (d) => d.value === selectedDocument,
        );
        if (!stillValid) {
            setSelectedDocument(activeCatalogEntry.documents[0]?.value ?? '');
        }
    }, [activeCatalogEntry, selectedDocument]);

    useEffect(() => {
        if (!activeAttempt) {
            return;
        }
        const timer = window.setInterval(() => {
            router.reload({
                only: ['summary', 'attempts'],
            });
        }, 6000);

        return () => window.clearInterval(timer);
    }, [activeAttempt]);

    const handleStartVerification = (e: React.FormEvent) => {
        e.preventDefault();
        if (!activeCatalogEntry || !selectedDocument || !consentAccepted) {
            return;
        }

        setSubmitting(true);
        router.post(
            '/customer/kyc/sessions',
            {
                verification_method: activeCatalogEntry.method,
                document_type: selectedDocument,
                consent_accepted: consentAccepted ? 1 : 0,
                return_url: returnUrl ?? undefined,
            },
            {
                preserveScroll: true,
                onFinish: () => setSubmitting(false),
            },
        );
    };

    const handleCancelAttempt = (attemptRef: string) => {
        router.post(
            `/customer/kyc/sessions/${attemptRef}/cancel`,
            {},
            { preserveScroll: true },
        );
    };

    const handleRefreshAttempt = (attemptRef: string) => {
        router.get(
            `/customer/kyc/sessions/${attemptRef}`,
            {},
            { preserveScroll: true },
        );
    };

    const handleWithdrawConsent = () => {
        withdrawForm.post('/customer/kyc/consent/withdraw', {
            preserveScroll: true,
            onSuccess: () => {
                setWithdrawOpen(false);
                withdrawForm.reset();
            },
        });
    };

    const statusAlertTone = useMemo(() => {
        switch (summary.status) {
            case 'verified':
                return {
                    icon: CheckCircle2,
                    border: 'border-emerald-300 bg-emerald-50/70 dark:border-emerald-700/60 dark:bg-emerald-950/30',
                    heading: 'Identity Verified',
                    body: 'Your account identity verification is active. You can proceed with new accommodation bookings cleanly.',
                };
            case 'manual_review':
                return {
                    icon: Clock,
                    border: 'border-amber-300 bg-amber-50/70 dark:border-amber-700/60 dark:bg-amber-950/30',
                    heading: 'Pending Assisted Review',
                    body: 'Your alternative verification request is in the trust review queue. Existing reservations and support remain unaffected.',
                };
            case 'initiated':
            case 'in_progress':
            case 'pending_verification':
                return {
                    icon: RefreshCw,
                    border: 'border-brand-warm bg-brand-canvas/60 dark:border-border dark:bg-muted/30',
                    heading: 'Verification In Progress',
                    body: 'Complete your verification session in the hosted window or cancel and choose another supported method.',
                };
            case 'revoked':
                return {
                    icon: ShieldAlert,
                    border: 'border-rose-300 bg-rose-50/70 dark:border-rose-700/60 dark:bg-rose-950/30',
                    heading: 'Verification Revoked',
                    body:
                        summary.revocation_reason ||
                        'Your previous identity verification is no longer active. Complete a new verification session before booking.',
                };
            case 'failed':
            case 'expired':
            case 'cancelled':
                return {
                    icon: XCircle,
                    border: 'border-rose-300 bg-rose-50/70 dark:border-rose-700/60 dark:bg-rose-950/30',
                    heading: summary.status_label,
                    body:
                        summary.last_error_message ||
                        'Your previous attempt did not complete. You can retry with any supported document or request alternative assistance.',
                };
            default:
                return {
                    icon: Info,
                    border: 'border-brand-surface bg-white dark:border-border dark:bg-card',
                    heading: 'Verify Once for Verified Reservations',
                    body: 'Choose an issuer-backed digital method (such as DigiLocker) or an alternative verification document. Full document numbers and biometrics are never stored.',
                };
        }
    }, [summary]);

    const StatusIcon = statusAlertTone.icon;

    return (
        <>
            <Head title="Identity Verification (Digital KYC)" />

            <div className="mx-auto w-full max-w-5xl space-y-6 px-4 py-6 sm:px-6 sm:py-8">
                <PageHeader
                    eyebrow="Trust & Privacy"
                    title="Customer Identity Verification"
                    description="Verify your account identity using supported government-issued documents. Browsing, profile access, existing bookings, cancellations, refunds, and protection cases never require KYC."
                    breadcrumbs={[
                        { title: 'Dashboard', href: '/dashboard' },
                        {
                            title: 'Identity Verification',
                            href: '/customer/kyc',
                        },
                    ]}
                    badges={
                        <StatusBadge
                            status={summary.status_semantic}
                            label={summary.status_label}
                        />
                    }
                    actions={
                        returnUrl ? (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={returnUrl}>
                                    <ArrowLeft
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    <span>Back to Booking</span>
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />

                {status && (
                    <Alert>
                        <CheckCircle2 className="size-4" aria-hidden="true" />
                        <AlertTitle>Verification Update</AlertTitle>
                        <AlertDescription>{status}</AlertDescription>
                    </Alert>
                )}

                {(errors.provider ||
                    errors.callback ||
                    errors.document_type ||
                    errors.consent_accepted) && (
                    <Alert variant="destructive">
                        <AlertTriangle className="size-4" aria-hidden="true" />
                        <AlertTitle>Unable to complete action</AlertTitle>
                        <AlertDescription>
                            {errors.provider ||
                                errors.callback ||
                                errors.document_type ||
                                errors.consent_accepted}
                        </AlertDescription>
                    </Alert>
                )}

                {!summary.kyc_enabled && (
                    <Alert>
                        <Info className="size-4" aria-hidden="true" />
                        <AlertTitle>Verification Currently Optional</AlertTitle>
                        <AlertDescription>
                            Customer digital KYC enforcement is currently
                            disabled on this environment. You can browse and
                            book without completing KYC until mandatory
                            verification is activated.
                        </AlertDescription>
                    </Alert>
                )}

                <Card className={statusAlertTone.border}>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="flex items-start gap-3">
                                <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-ink text-brand-canvas dark:bg-malon-sand dark:text-malon-charcoal">
                                    <StatusIcon
                                        className="size-5"
                                        aria-hidden="true"
                                    />
                                </div>
                                <div className="space-y-1">
                                    <CardTitle>
                                        {statusAlertTone.heading}
                                    </CardTitle>
                                    <CardDescription className="text-pretty">
                                        {statusAlertTone.body}
                                    </CardDescription>
                                </div>
                            </div>
                            <div className="flex items-center gap-3">
                                {summary.status !== 'failed' &&
                                    summary.status !== 'expired' &&
                                    summary.status !== 'cancelled' &&
                                    summary.status !== 'revoked' && (
                                        <MascotIllustration
                                            variant={
                                                summary.status === 'verified'
                                                    ? 'verified-success'
                                                    : 'security-shield'
                                            }
                                            size="xs"
                                            decorative
                                            className="hidden w-20 shrink-0 sm:inline-flex"
                                        />
                                    )}
                                <StatusBadge
                                    status={summary.status_semantic}
                                    label={summary.status_label}
                                />
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <dl className="grid grid-cols-1 gap-3 rounded-xl border border-brand-surface/80 bg-white/80 p-4 text-sm sm:grid-cols-3 dark:border-border dark:bg-card/80">
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    Document Type
                                </dt>
                                <dd className="font-semibold text-brand-ink dark:text-foreground">
                                    {summary.document_type_label ||
                                        'Not selected'}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    Method / Reference
                                </dt>
                                <dd className="font-semibold text-brand-ink dark:text-foreground">
                                    {summary.verification_method_label || '—'}
                                    {summary.masked_identifier
                                        ? ` (${summary.masked_identifier})`
                                        : ''}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    Verified / Valid Until
                                </dt>
                                <dd className="font-semibold text-brand-ink dark:text-foreground">
                                    {summary.is_verified
                                        ? `${formatIso(summary.verified_at)} → ${formatIso(summary.expires_at)}`
                                        : 'Not yet verified'}
                                </dd>
                            </div>
                        </dl>

                        {summary.reverification_required && (
                            <Alert>
                                <AlertTriangle
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <AlertTitle>Reverification Required</AlertTitle>
                                <AlertDescription>
                                    {summary.reverification_reason ||
                                        'Your profile identity details changed or require fresh confirmation before submitting new bookings.'}
                                </AlertDescription>
                            </Alert>
                        )}

                        <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                            <p className="max-w-xl text-xs text-muted-foreground">
                                Account identity verification confirms booking
                                holder details only. It does not guarantee
                                property conduct or replace check-in
                                identification requirements for accompanying
                                guests.
                            </p>
                            <div className="flex flex-wrap items-center gap-2">
                                {summary.is_verified && returnUrl && (
                                    <Button variant="plum" asChild>
                                        <Link href={returnUrl}>
                                            <span>Continue Booking</span>
                                            <ArrowRight
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                    </Button>
                                )}
                                {summary.status !== 'not_started' &&
                                    summary.status !== 'revoked' && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setWithdrawOpen(true)
                                            }
                                        >
                                            Withdraw Consent
                                        </Button>
                                    )}
                                <Button variant="outline" size="sm" asChild>
                                    <Link href="/support/tickets?category=kyc_verification_appeal&subject=Identity+Verification+Appeal">
                                        <span>Appeal / Correction</span>
                                    </Link>
                                </Button>
                                <Button variant="ghost" size="sm" asChild>
                                    <Link href="/grievance-redressal">
                                        <span>Privacy Grievance</span>
                                    </Link>
                                </Button>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {activeAttempt && (
                    <Card className="border-t-4 border-t-brand-accent">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-lg">
                                <RefreshCw
                                    className="size-4 text-brand-accent"
                                    aria-hidden="true"
                                />
                                Active Verification Session
                            </CardTitle>
                            <CardDescription>
                                Attempt {activeAttempt.attempt_reference} ·{' '}
                                {activeAttempt.document_type_label} · Expires{' '}
                                {formatIso(activeAttempt.expires_at)}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="flex flex-wrap items-center gap-3">
                            {activeAttempt.hosted_url && (
                                <Button variant="plum" asChild>
                                    <a
                                        href={activeAttempt.hosted_url}
                                        rel="noopener noreferrer"
                                    >
                                        <span>Open Hosted Verification</span>
                                        <ExternalLink
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    </a>
                                </Button>
                            )}
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() =>
                                    handleRefreshAttempt(
                                        activeAttempt.attempt_reference,
                                    )
                                }
                            >
                                <RefreshCw
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <span>Refresh Status</span>
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() =>
                                    handleCancelAttempt(
                                        activeAttempt.attempt_reference,
                                    )
                                }
                            >
                                Cancel Session
                            </Button>
                        </CardContent>
                    </Card>
                )}

                {(!summary.is_verified || summary.reverification_required) &&
                    summary.kyc_enabled && (
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2">
                                    <ShieldCheck
                                        className="size-5 text-brand-accent"
                                        aria-hidden="true"
                                    />
                                    Start Identity Verification
                                </CardTitle>
                                <CardDescription>
                                    Aadhaar is always voluntary. Choose any
                                    supported issuer-backed or alternative
                                    document verification method below.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                {!summary.provider_available && (
                                    <Alert className="mb-5">
                                        <Info
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        <AlertTitle>
                                            Automated DigiLocker Provider
                                            Temporarily Unavailable
                                        </AlertTitle>
                                        <AlertDescription>
                                            Automated issuer verification is not
                                            configured or temporarily
                                            unavailable. You can still submit an
                                            Alternative Assisted Verification
                                            request below or contact Support.
                                        </AlertDescription>
                                    </Alert>
                                )}

                                {catalog.length === 0 ? (
                                    <div className="space-y-3 rounded-xl border border-dashed border-brand-surface p-6 text-center dark:border-border">
                                        <p className="text-sm text-muted-foreground">
                                            No verification method is currently
                                            operational on this environment.
                                            Please contact MalonStays support
                                            for assistance.
                                        </p>
                                        <Button variant="outline" asChild>
                                            <Link href="/support/tickets">
                                                <LifeBuoy
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                                <span>Contact Support</span>
                                            </Link>
                                        </Button>
                                    </div>
                                ) : (
                                    <form
                                        onSubmit={handleStartVerification}
                                        className="space-y-6"
                                    >
                                        <div className="space-y-3">
                                            <Label className="text-sm font-semibold">
                                                1. Select Verification Method
                                            </Label>
                                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                {catalog.map((entry) => {
                                                    const selected =
                                                        entry.method ===
                                                        activeCatalogEntry?.method;
                                                    return (
                                                        <button
                                                            key={entry.method}
                                                            type="button"
                                                            onClick={() =>
                                                                setSelectedMethod(
                                                                    entry.method,
                                                                )
                                                            }
                                                            className={`flex flex-col items-start gap-1.5 rounded-xl border p-4 text-left transition-colors ${
                                                                selected
                                                                    ? 'border-brand-accent bg-brand-canvas/60 ring-1 ring-brand-accent/40 dark:bg-muted/50'
                                                                    : 'border-brand-surface hover:border-brand-warm dark:border-border'
                                                            }`}
                                                        >
                                                            <div className="flex w-full items-center justify-between gap-2">
                                                                <span className="font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                                                    {
                                                                        entry.label
                                                                    }
                                                                </span>
                                                                <Badge
                                                                    variant={
                                                                        entry.is_issuer_backed
                                                                            ? 'default'
                                                                            : 'secondary'
                                                                    }
                                                                >
                                                                    {entry.is_issuer_backed
                                                                        ? 'Issuer-Backed'
                                                                        : 'Assisted'}
                                                                </Badge>
                                                            </div>
                                                            <span className="text-xs text-muted-foreground">
                                                                {entry.is_issuer_backed
                                                                    ? 'Redirect safely to issuer-backed hosted verification.'
                                                                    : 'Manual review using non-Aadhaar photo ID reference with our trust team.'}
                                                            </span>
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>

                                        {activeCatalogEntry && (
                                            <div className="space-y-3">
                                                <Label className="text-sm font-semibold">
                                                    2. Select Identity Document
                                                </Label>
                                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                    {activeCatalogEntry.documents.map(
                                                        (doc) => {
                                                            const chosen =
                                                                doc.value ===
                                                                selectedDocument;
                                                            return (
                                                                <button
                                                                    key={
                                                                        doc.value
                                                                    }
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setSelectedDocument(
                                                                            doc.value,
                                                                        )
                                                                    }
                                                                    className={`flex flex-col items-start gap-1 rounded-xl border p-3.5 text-left transition-colors ${
                                                                        chosen
                                                                            ? 'border-brand-ink bg-brand-canvas/40 ring-1 ring-brand-ink/30 dark:border-brand-accent dark:bg-muted/40'
                                                                            : 'border-brand-surface hover:border-brand-warm dark:border-border'
                                                                    }`}
                                                                >
                                                                    <span className="flex items-center gap-2 font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                                                        <FileCheck2
                                                                            className="size-4 text-brand-accent"
                                                                            aria-hidden="true"
                                                                        />
                                                                        {
                                                                            doc.label
                                                                        }
                                                                    </span>
                                                                    <span className="text-xs text-muted-foreground">
                                                                        {
                                                                            doc.description
                                                                        }
                                                                    </span>
                                                                </button>
                                                            );
                                                        },
                                                    )}
                                                </div>
                                            </div>
                                        )}

                                        <div className="space-y-3 rounded-2xl border border-brand-surface bg-brand-canvas/40 p-4 dark:border-border dark:bg-muted/30">
                                            <div className="flex items-center gap-2 font-heading text-sm font-semibold text-brand-ink dark:text-foreground">
                                                <Lock
                                                    className="size-4 text-brand-accent"
                                                    aria-hidden="true"
                                                />
                                                Privacy &amp; Data Protection
                                                Disclosure (Consent v
                                                {summary.consent_version})
                                            </div>
                                            <ul className="list-disc space-y-1 pl-5 text-xs leading-relaxed text-muted-foreground">
                                                <li>
                                                    <strong>Purpose:</strong>{' '}
                                                    Confirm booking account
                                                    identity before submitting
                                                    accommodation reservations.
                                                    Never used for marketing or
                                                    credit profiling.
                                                </li>
                                                <li>
                                                    <strong>
                                                        Data Minimization:
                                                    </strong>{' '}
                                                    Full Aadhaar numbers, OTPs,
                                                    biometrics, raw XML/images,
                                                    and full residential
                                                    addresses are never
                                                    persisted by MalonStays.
                                                </li>
                                                <li>
                                                    <strong>
                                                        Partner Visibility:
                                                    </strong>{' '}
                                                    Accommodation partners see
                                                    only that your primary
                                                    account is verified (never
                                                    your document number or
                                                    images).
                                                </li>
                                                <li>
                                                    <strong>
                                                        Your Rights:
                                                    </strong>{' '}
                                                    You may choose a non-Aadhaar
                                                    method, withdraw consent at
                                                    any time, or contact our{' '}
                                                    <Link
                                                        href="/privacy"
                                                        className="underline"
                                                    >
                                                        Privacy Notice
                                                    </Link>{' '}
                                                    &amp;{' '}
                                                    <Link
                                                        href="/support/tickets"
                                                        className="underline"
                                                    >
                                                        Support Desk
                                                    </Link>
                                                    .
                                                </li>
                                            </ul>
                                            <div className="flex items-start gap-3 pt-1">
                                                <Checkbox
                                                    id="kyc-consent-checkbox"
                                                    checked={consentAccepted}
                                                    onCheckedChange={(v) =>
                                                        setConsentAccepted(
                                                            v === true,
                                                        )
                                                    }
                                                />
                                                <Label
                                                    htmlFor="kyc-consent-checkbox"
                                                    className="cursor-pointer text-xs leading-relaxed font-normal text-brand-ink dark:text-foreground"
                                                >
                                                    I explicitly consent to
                                                    MalonStays verifying my
                                                    selected identity document
                                                    for booking eligibility in
                                                    accordance with the Privacy
                                                    Notice (
                                                    {
                                                        summary.privacy_notice_version
                                                    }
                                                    ).
                                                </Label>
                                            </div>
                                            <InputError
                                                message={
                                                    errors.consent_accepted
                                                }
                                            />
                                        </div>

                                        <div className="flex flex-wrap items-center justify-between gap-3">
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                asChild
                                            >
                                                <Link href="/support/tickets">
                                                    <LifeBuoy
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                    <span>
                                                        Need help with
                                                        verification?
                                                    </span>
                                                </Link>
                                            </Button>

                                            <Button
                                                type="submit"
                                                variant="plum"
                                                loading={submitting}
                                                disabled={
                                                    submitting ||
                                                    !consentAccepted ||
                                                    !selectedDocument
                                                }
                                            >
                                                {activeCatalogEntry?.is_issuer_backed
                                                    ? 'Continue to Hosted Verification'
                                                    : 'Request Alternative Verification'}
                                            </Button>
                                        </div>
                                    </form>
                                )}
                            </CardContent>
                        </Card>
                    )}

                <Card>
                    <CardHeader>
                        <CardTitle className="text-lg">
                            Verification Attempt History
                        </CardTitle>
                        <CardDescription>
                            Recent verification sessions initiated from your
                            account (masked references only).
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {attempts.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No verification attempts recorded yet.
                            </p>
                        ) : (
                            <ul className="space-y-3">
                                {attempts.map((a) => (
                                    <li
                                        key={a.attempt_reference}
                                        className="flex flex-col justify-between gap-2 rounded-xl border border-brand-surface/80 p-3.5 text-sm sm:flex-row sm:items-center dark:border-border"
                                    >
                                        <div className="space-y-0.5">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="font-mono text-xs font-semibold text-brand-ink dark:text-foreground">
                                                    {a.attempt_reference}
                                                </span>
                                                <StatusBadge
                                                    status={a.status_semantic}
                                                    label={a.status_label}
                                                />
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                {a.document_type_label} ·{' '}
                                                {a.verification_method_label} ·
                                                Started{' '}
                                                {formatIso(a.initiated_at)}
                                            </p>
                                            {a.sanitized_error_message && (
                                                <p className="text-xs text-status-error-fg">
                                                    {a.sanitized_error_message}
                                                </p>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>

                <Dialog open={withdrawOpen} onOpenChange={setWithdrawOpen}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Withdraw Identity Verification Consent
                            </DialogTitle>
                            <DialogDescription>
                                Withdrawing consent immediately deactivates your
                                verification and removes masked verification
                                attributes. Existing bookings, refunds, and
                                support cases remain accessible, while new
                                restricted bookings will require fresh consent.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="space-y-2 py-2">
                            <Label htmlFor="withdraw-reason">
                                Reason for withdrawing consent
                            </Label>
                            <Textarea
                                id="withdraw-reason"
                                value={withdrawForm.data.reason}
                                onChange={(e) =>
                                    withdrawForm.setData(
                                        'reason',
                                        e.target.value,
                                    )
                                }
                                placeholder="Please tell us why you are withdrawing consent..."
                                rows={3}
                            />
                            <InputError message={withdrawForm.errors.reason} />
                        </div>
                        <DialogFooter className="pt-2">
                            <Button
                                type="button"
                                variant="secondary"
                                disabled={withdrawForm.processing}
                                onClick={() => setWithdrawOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="button"
                                variant="destructive"
                                loading={withdrawForm.processing}
                                disabled={withdrawForm.processing}
                                onClick={handleWithdrawConsent}
                            >
                                Confirm Withdrawal
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </div>
        </>
    );
}
