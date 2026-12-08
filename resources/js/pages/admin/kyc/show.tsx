import { Head, Link, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    CheckCircle2,
    History,
    RefreshCw,
    ShieldAlert,
    ShieldCheck,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/shared/page-header';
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

interface AdminKycDetailProps {
    verification: {
        id: number;
        verification_reference: string;
        customer_id: number;
        customer_name: string;
        customer_email: string;
        customer_phone: string | null;
        verified_name: string | null;
        provider: string;
        verification_method: string;
        verification_method_label: string;
        is_issuer_backed: boolean;
        document_type: string | null;
        document_type_label: string | null;
        status: string;
        status_label: string;
        status_semantic: SemanticStatus;
        masked_identifier: string | null;
        issuer_name: string | null;
        evidence_reference: string | null;
        verified_at: string | null;
        expires_at: string | null;
        reverification_required: boolean;
        reverification_reason: string | null;
        revoked_at: string | null;
        revocation_reason: string | null;
        revoked_by_name: string | null;
        reviewed_at: string | null;
        reviewed_by_name: string | null;
        manual_review_notes: string | null;
        last_error_code: string | null;
        last_error_message: string | null;
    };
    attempts: Array<{
        attempt_reference: string;
        provider: string;
        verification_method_label: string;
        document_type_label: string;
        status: string;
        status_label: string;
        status_semantic: SemanticStatus;
        sanitized_error_code: string | null;
        sanitized_error_message: string | null;
        initiated_at: string;
        completed_at: string | null;
        expires_at: string;
    }>;
    consents: Array<{
        id: number;
        purpose: string;
        consent_version: string;
        privacy_notice_version: string;
        document_type: string;
        verification_method: string;
        consented_at: string;
        withdrawn_at: string | null;
        withdrawal_reason: string | null;
    }>;
    events: Array<{
        id: number;
        event_type: string;
        previous_status: string | null;
        new_status: string | null;
        actor_type: string;
        actor_name: string | null;
        reason: string | null;
        created_at: string;
    }>;
    documentOptions: Array<{ value: string; label: string }>;
    capabilities: {
        canReview: boolean;
        canRevoke: boolean;
    };
    status?: string | null;
}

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

export default function AdminCustomerKycShow({
    verification,
    attempts,
    consents,
    events,
    documentOptions,
    capabilities,
    status,
}: AdminKycDetailProps) {
    const [manualOpen, setManualOpen] = useState(false);
    const [rejectOpen, setRejectOpen] = useState(false);
    const [reverifyOpen, setReverifyOpen] = useState(false);
    const [revokeOpen, setRevokeOpen] = useState(false);

    const manualForm = useForm({
        document_type: verification.document_type || 'driving_licence',
        verified_name: verification.customer_name,
        evidence_reference: '',
        masked_identifier: '',
        issuer_name: '',
        reason: '',
    });

    const rejectForm = useForm({ reason: '' });
    const reverifyForm = useForm({ reason: '' });
    const revokeForm = useForm({ reason: '' });

    return (
        <>
            <Head
                title={`Customer KYC — ${verification.verification_reference}`}
            />

            <div className="space-y-6">
                <PageHeader
                    eyebrow="Customer KYC Detail"
                    title={verification.customer_name}
                    description={`Reference ${verification.verification_reference} · Masked ID ${verification.masked_identifier || 'None'}`}
                    badges={
                        <div className="flex flex-wrap items-center gap-2">
                            <StatusBadge
                                status={verification.status_semantic}
                                label={verification.status_label}
                            />
                            <Badge variant="outline">
                                {verification.is_issuer_backed
                                    ? 'Automated Issuer-Backed'
                                    : 'Alternative / Assisted'}
                            </Badge>
                        </div>
                    }
                    actions={
                        <Button variant="outline" size="sm" asChild>
                            <Link href="/admin/customer-kyc">
                                <ArrowLeft
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <span>Back to Register</span>
                            </Link>
                        </Button>
                    }
                />

                {status && (
                    <Alert>
                        <CheckCircle2 className="size-4" aria-hidden="true" />
                        <AlertTitle>Update Recorded</AlertTitle>
                        <AlertDescription>{status}</AlertDescription>
                    </Alert>
                )}

                <Card className="border-t-4 border-t-brand-accent">
                    <CardHeader>
                        <CardTitle>Administrative Review Actions</CardTitle>
                        <CardDescription>
                            Manual verification requires an auditable evidence
                            reference and reason, and remains strictly
                            distinguished from issuer-backed verification.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="flex flex-wrap gap-2">
                        {capabilities.canReview && (
                            <>
                                <Button
                                    type="button"
                                    variant="plum"
                                    onClick={() => setManualOpen(true)}
                                >
                                    <ShieldCheck
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    <span>Record Alternative Verification</span>
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setReverifyOpen(true)}
                                >
                                    <RefreshCw
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    <span>Request Reverification</span>
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setRejectOpen(true)}
                                >
                                    <XCircle
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    <span>Reject</span>
                                </Button>
                            </>
                        )}
                        {capabilities.canRevoke && (
                            <Button
                                type="button"
                                variant="destructive"
                                onClick={() => setRevokeOpen(true)}
                            >
                                <ShieldAlert
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <span>Revoke Verification</span>
                            </Button>
                        )}
                        {!capabilities.canReview && !capabilities.canRevoke && (
                            <p className="text-xs text-muted-foreground">
                                Your admin role has read-only KYC oversight
                                access.
                            </p>
                        )}
                    </CardContent>
                </Card>

                <Tabs defaultValue="overview" className="space-y-4">
                    <TabsList variant="pill">
                        <TabsTrigger value="overview">Overview</TabsTrigger>
                        <TabsTrigger value="attempts">
                            Attempts ({attempts.length})
                        </TabsTrigger>
                        <TabsTrigger value="consents">
                            Consents ({consents.length})
                        </TabsTrigger>
                        <TabsTrigger value="events">
                            Audit Trail ({events.length})
                        </TabsTrigger>
                    </TabsList>

                    <TabsContent value="overview">
                        <Card>
                            <CardContent className="grid gap-4 pt-6 text-sm sm:grid-cols-2 lg:grid-cols-3">
                                <div>
                                    <p className="text-xs text-muted-foreground">
                                        Customer Account
                                    </p>
                                    <p className="font-semibold">
                                        {verification.customer_name} (
                                        {verification.customer_email})
                                    </p>
                                </div>
                                <div>
                                    <p className="text-xs text-muted-foreground">
                                        Document &amp; Method
                                    </p>
                                    <p className="font-semibold">
                                        {verification.document_type_label ||
                                            '—'}{' '}
                                        ·{' '}
                                        {verification.verification_method_label}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-xs text-muted-foreground">
                                        Verified Name (Encrypted at Rest)
                                    </p>
                                    <p className="font-semibold">
                                        {verification.verified_name || '—'}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-xs text-muted-foreground">
                                        Masked Identifier &amp; Evidence Ref
                                    </p>
                                    <p className="font-mono text-xs font-semibold">
                                        {verification.masked_identifier || '—'}{' '}
                                        ·{' '}
                                        {verification.evidence_reference || '—'}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-xs text-muted-foreground">
                                        Verified / Expires
                                    </p>
                                    <p className="font-semibold">
                                        {formatIso(verification.verified_at)} /{' '}
                                        {formatIso(verification.expires_at)}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-xs text-muted-foreground">
                                        Last Review / Revocation
                                    </p>
                                    <p className="font-semibold">
                                        {verification.revoked_at
                                            ? `Revoked by ${verification.revoked_by_name || 'Admin'}: ${verification.revocation_reason}`
                                            : verification.reviewed_at
                                              ? `Reviewed by ${verification.reviewed_by_name || 'Admin'} at ${formatIso(verification.reviewed_at)}`
                                              : '—'}
                                    </p>
                                </div>
                            </CardContent>
                        </Card>
                    </TabsContent>

                    <TabsContent value="attempts">
                        <Card>
                            <CardContent className="space-y-3 pt-6">
                                {attempts.map((a) => (
                                    <div
                                        key={a.attempt_reference}
                                        className="flex flex-col justify-between gap-2 rounded-xl border p-3.5 text-sm sm:flex-row sm:items-center"
                                    >
                                        <div>
                                            <div className="flex items-center gap-2">
                                                <span className="font-mono text-xs font-semibold">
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
                                                Initiated{' '}
                                                {formatIso(a.initiated_at)}
                                            </p>
                                            {a.sanitized_error_message && (
                                                <p className="text-xs text-status-error-fg">
                                                    [{a.sanitized_error_code}]{' '}
                                                    {a.sanitized_error_message}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    <TabsContent value="consents">
                        <Card>
                            <CardContent className="space-y-3 pt-6">
                                {consents.map((c) => (
                                    <div
                                        key={c.id}
                                        className="space-y-1 rounded-xl border p-3.5 text-sm"
                                    >
                                        <p className="font-semibold">
                                            {c.purpose}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            Consent v{c.consent_version} ·
                                            Notice v{c.privacy_notice_version} ·{' '}
                                            {c.document_type} (
                                            {c.verification_method}) · Accepted{' '}
                                            {formatIso(c.consented_at)}
                                        </p>
                                        {c.withdrawn_at && (
                                            <p className="text-xs text-status-error-fg">
                                                Withdrawn{' '}
                                                {formatIso(c.withdrawn_at)}:{' '}
                                                {c.withdrawal_reason}
                                            </p>
                                        )}
                                    </div>
                                ))}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    <TabsContent value="events">
                        <Card>
                            <CardContent className="space-y-3 pt-6">
                                {events.map((ev) => (
                                    <div
                                        key={ev.id}
                                        className="flex items-start gap-3 rounded-xl border p-3.5 text-sm"
                                    >
                                        <History
                                            className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                        <div className="space-y-0.5">
                                            <p className="font-semibold">
                                                {ev.event_type} (
                                                {ev.previous_status || 'none'} →{' '}
                                                {ev.new_status || 'none'})
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                Actor: {ev.actor_type}
                                                {ev.actor_name
                                                    ? ` (${ev.actor_name})`
                                                    : ''}{' '}
                                                · {formatIso(ev.created_at)}
                                            </p>
                                            {ev.reason && (
                                                <p className="text-xs">
                                                    Reason: {ev.reason}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </CardContent>
                        </Card>
                    </TabsContent>
                </Tabs>

                <Dialog open={manualOpen} onOpenChange={setManualOpen}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Record Evidence-Backed Alternative Verification
                            </DialogTitle>
                            <DialogDescription>
                                Never approve without verifiable supporting
                                evidence. This records an Alternative Assisted
                                Verification status clearly separated from
                                DigiLocker.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="space-y-3">
                            <div>
                                <Label>Document Type</Label>
                                <Select
                                    value={manualForm.data.document_type}
                                    onValueChange={(v) =>
                                        manualForm.setData('document_type', v)
                                    }
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {documentOptions.map((d) => (
                                            <SelectItem
                                                key={d.value}
                                                value={d.value}
                                            >
                                                {d.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div>
                                <Label>Verified Legal Name</Label>
                                <Input
                                    value={manualForm.data.verified_name}
                                    onChange={(e) =>
                                        manualForm.setData(
                                            'verified_name',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={manualForm.errors.verified_name}
                                />
                            </div>
                            <div>
                                <Label>Evidence Reference</Label>
                                <Input
                                    placeholder="e.g. SUPPORT-TKT-1042 or PHYS-LOG-88"
                                    value={manualForm.data.evidence_reference}
                                    onChange={(e) =>
                                        manualForm.setData(
                                            'evidence_reference',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={
                                        manualForm.errors.evidence_reference
                                    }
                                />
                            </div>
                            <div>
                                <Label>
                                    Masked Last-4 Identifier (Optional)
                                </Label>
                                <Input
                                    placeholder="e.g. 4321"
                                    value={manualForm.data.masked_identifier}
                                    onChange={(e) =>
                                        manualForm.setData(
                                            'masked_identifier',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div>
                                <Label>Documented Audit Reason</Label>
                                <Textarea
                                    rows={3}
                                    value={manualForm.data.reason}
                                    onChange={(e) =>
                                        manualForm.setData(
                                            'reason',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={manualForm.errors.reason}
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setManualOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="button"
                                variant="plum"
                                loading={manualForm.processing}
                                onClick={() =>
                                    manualForm.post(
                                        `/admin/customer-kyc/${verification.verification_reference}/approve-manual`,
                                        {
                                            onSuccess: () =>
                                                setManualOpen(false),
                                        },
                                    )
                                }
                            >
                                Approve Alternative Verification
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                {[
                    {
                        open: reverifyOpen,
                        setOpen: setReverifyOpen,
                        title: 'Request Customer Reverification',
                        form: reverifyForm,
                        endpoint: `/admin/customer-kyc/${verification.verification_reference}/request-reverification`,
                        confirmLabel: 'Request Reverification',
                        destructive: false,
                    },
                    {
                        open: rejectOpen,
                        setOpen: setRejectOpen,
                        title: 'Reject Verification',
                        form: rejectForm,
                        endpoint: `/admin/customer-kyc/${verification.verification_reference}/reject`,
                        confirmLabel: 'Reject Verification',
                        destructive: true,
                    },
                    {
                        open: revokeOpen,
                        setOpen: setRevokeOpen,
                        title: 'Revoke Customer Verification',
                        form: revokeForm,
                        endpoint: `/admin/customer-kyc/${verification.verification_reference}/revoke`,
                        confirmLabel: 'Confirm Revocation',
                        destructive: true,
                    },
                ].map((dlg) => (
                    <Dialog
                        key={dlg.title}
                        open={dlg.open}
                        onOpenChange={dlg.setOpen}
                    >
                        <DialogContent>
                            <DialogHeader>
                                <DialogTitle>{dlg.title}</DialogTitle>
                                <DialogDescription>
                                    A documented reason is permanently recorded
                                    in the immutable audit trail and sent to the
                                    customer without exposing sensitive IDs.
                                </DialogDescription>
                            </DialogHeader>
                            <div className="space-y-2">
                                <Label>
                                    Documented Reason (min 10 characters)
                                </Label>
                                <Textarea
                                    rows={3}
                                    value={dlg.form.data.reason}
                                    onChange={(e) =>
                                        dlg.form.setData(
                                            'reason',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError message={dlg.form.errors.reason} />
                            </div>
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => dlg.setOpen(false)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="button"
                                    variant={
                                        dlg.destructive ? 'destructive' : 'plum'
                                    }
                                    loading={dlg.form.processing}
                                    onClick={() =>
                                        dlg.form.post(dlg.endpoint, {
                                            onSuccess: () => dlg.setOpen(false),
                                        })
                                    }
                                >
                                    {dlg.confirmLabel}
                                </Button>
                            </DialogFooter>
                        </DialogContent>
                    </Dialog>
                ))}

                {verification.last_error_code && (
                    <Alert>
                        <AlertTriangle className="size-4" aria-hidden="true" />
                        <AlertTitle>Last Sanitized Provider Error</AlertTitle>
                        <AlertDescription>
                            [{verification.last_error_code}]{' '}
                            {verification.last_error_message}
                        </AlertDescription>
                    </Alert>
                )}
            </div>
        </>
    );
}
