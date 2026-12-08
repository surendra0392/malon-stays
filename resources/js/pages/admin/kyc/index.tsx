import { Head, Link, router } from '@inertiajs/react';
import {
    Eye,
    Filter,
    RefreshCw,
    ShieldAlert,
    ShieldCheck,
    UserCheck,
} from 'lucide-react';
import { useState } from 'react';
import {
    DataTable,
    type DataTableColumn,
} from '@/components/shared/data-table';
import { StatCard } from '@/components/shared/info-card';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import {
    StatusBadge,
    type SemanticStatus,
} from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

interface VerificationRow {
    id: number;
    verification_reference: string;
    customer_id: number;
    customer_name: string;
    customer_email: string;
    provider: string;
    verification_method: string;
    verification_method_label: string;
    document_type: string | null;
    document_type_label: string | null;
    status: string;
    status_label: string;
    status_semantic: SemanticStatus;
    masked_identifier: string | null;
    reverification_required: boolean;
    verified_at: string | null;
    expires_at: string | null;
    revoked_at: string | null;
    last_error_code: string | null;
    updated_at: string | null;
}

interface AdminKycIndexProps {
    verifications: {
        data: VerificationRow[];
        links?: Array<{ url: string | null; label: string; active: boolean }>;
        current_page: number;
        last_page: number;
        total: number;
    };
    metrics: {
        total_customers: number;
        verified_customers: number;
        unverified_customers: number;
        pending_verification: number;
        failed_attempts: number;
        manual_review_cases: number;
        revoked_verifications: number;
        completion_rate_pct: number;
        provider_error_rate_pct: number;
        avg_duration_seconds: number | null;
    };
    filters: {
        search: string;
        status: string;
        provider: string;
        document_type: string;
        from: string;
        to: string;
    };
    statusOptions: Array<{ value: string; label: string }>;
    documentOptions: Array<{ value: string; label: string }>;
    capabilities: {
        canReview: boolean;
        canRevoke: boolean;
    };
}

export default function AdminCustomerKycIndex({
    verifications,
    metrics,
    filters,
    statusOptions,
    documentOptions,
    capabilities,
}: AdminKycIndexProps) {
    const [search, setSearch] = useState(filters.search);
    const [status, setStatus] = useState(filters.status || 'all');
    const [documentType, setDocumentType] = useState(
        filters.document_type || 'all',
    );
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);

    const applyFilters = (overrides: Record<string, string> = {}) => {
        const nextStatus =
            overrides.status !== undefined ? overrides.status : status;
        const nextDoc =
            overrides.document_type !== undefined
                ? overrides.document_type
                : documentType;

        router.get(
            '/admin/customer-kyc',
            {
                search: overrides.search ?? search,
                status: nextStatus === 'all' ? '' : nextStatus,
                document_type: nextDoc === 'all' ? '' : nextDoc,
                from: overrides.from ?? from,
                to: overrides.to ?? to,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const columns: DataTableColumn<VerificationRow>[] = [
        {
            key: 'reference',
            header: 'Verification Ref',
            render: (row) => (
                <div className="space-y-0.5">
                    <Link
                        href={`/admin/customer-kyc/${row.verification_reference}`}
                        className="font-mono text-xs font-semibold text-brand-ink underline-offset-2 hover:underline dark:text-foreground"
                    >
                        {row.verification_reference}
                    </Link>
                    {row.masked_identifier && (
                        <p className="font-mono text-[11px] text-muted-foreground">
                            {row.masked_identifier}
                        </p>
                    )}
                </div>
            ),
        },
        {
            key: 'customer',
            header: 'Customer',
            render: (row) => (
                <div className="space-y-0.5">
                    <p className="text-sm font-semibold text-foreground">
                        {row.customer_name}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {row.customer_email}
                    </p>
                </div>
            ),
        },
        {
            key: 'method',
            header: 'Method & Document',
            render: (row) => (
                <div className="space-y-1">
                    <p className="text-xs font-medium text-foreground">
                        {row.document_type_label || 'Not selected'}
                    </p>
                    <Badge variant="outline" className="text-[11px]">
                        {row.verification_method_label}
                    </Badge>
                </div>
            ),
        },
        {
            key: 'status',
            header: 'Status',
            render: (row) => (
                <div className="space-y-1">
                    <StatusBadge
                        status={row.status_semantic}
                        label={row.status_label}
                    />
                    {row.reverification_required && (
                        <Badge
                            variant="outline"
                            className="block w-fit text-[10px] text-amber-700 dark:text-amber-300"
                        >
                            Reverification Required
                        </Badge>
                    )}
                </div>
            ),
        },
        {
            key: 'actions',
            header: 'Oversight',
            align: 'right',
            render: (row) => (
                <Button size="sm" variant="outline" asChild>
                    <Link
                        href={`/admin/customer-kyc/${row.verification_reference}`}
                    >
                        <Eye className="size-3.5" aria-hidden="true" />
                        <span>Inspect</span>
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title="Customer Digital KYC Oversight" />

            <div className="space-y-6">
                <PageHeader
                    eyebrow="Operations & Trust"
                    title="Customer Digital KYC"
                    description="Monitor issuer-backed verifications, assisted alternative reviews, revocations, and provider health without storing raw identity numbers or documents."
                    badges={
                        !capabilities.canReview ? (
                            <Badge variant="outline">Read-Only Access</Badge>
                        ) : undefined
                    }
                />

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <StatCard
                        label="Verified Customers"
                        value={`${metrics.verified_customers} / ${metrics.total_customers}`}
                        helperText={`${metrics.unverified_customers} unverified`}
                        icon={ShieldCheck}
                    />
                    <StatCard
                        label="Manual Review Queue"
                        value={metrics.manual_review_cases}
                        helperText={`${metrics.pending_verification} pending provider`}
                        icon={UserCheck}
                    />
                    <StatCard
                        label="Completion Rate"
                        value={`${metrics.completion_rate_pct}%`}
                        helperText={
                            metrics.avg_duration_seconds !== null
                                ? `Avg ${metrics.avg_duration_seconds}s`
                                : 'No completed attempts yet'
                        }
                        icon={RefreshCw}
                    />
                    <StatCard
                        label="Revoked / Provider Errors"
                        value={`${metrics.revoked_verifications} / ${metrics.provider_error_rate_pct}%`}
                        helperText={`${metrics.failed_attempts} failed attempts`}
                        icon={ShieldAlert}
                    />
                </div>

                <Card>
                    <CardContent className="grid gap-3 pt-6 sm:grid-cols-2 lg:grid-cols-5">
                        <Input
                            placeholder="Search ref, masked ID, name, email..."
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    applyFilters();
                                }
                            }}
                        />
                        <Select
                            value={status}
                            onValueChange={(val) => {
                                setStatus(val);
                                applyFilters({ status: val });
                            }}
                        >
                            <SelectTrigger aria-label="Filter by KYC status">
                                <SelectValue placeholder="All Statuses" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    All Statuses
                                </SelectItem>
                                {statusOptions.map((opt) => (
                                    <SelectItem
                                        key={opt.value}
                                        value={opt.value}
                                    >
                                        {opt.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select
                            value={documentType}
                            onValueChange={(val) => {
                                setDocumentType(val);
                                applyFilters({ document_type: val });
                            }}
                        >
                            <SelectTrigger aria-label="Filter by document type">
                                <SelectValue placeholder="All Documents" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    All Documents
                                </SelectItem>
                                {documentOptions.map((opt) => (
                                    <SelectItem
                                        key={opt.value}
                                        value={opt.value}
                                    >
                                        {opt.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Input
                            type="date"
                            aria-label="From date"
                            value={from}
                            onChange={(e) => setFrom(e.target.value)}
                        />
                        <div className="flex gap-2">
                            <Input
                                type="date"
                                aria-label="To date"
                                value={to}
                                onChange={(e) => setTo(e.target.value)}
                            />
                            <Button
                                type="button"
                                variant="plum"
                                onClick={() => applyFilters()}
                            >
                                <Filter className="size-4" aria-hidden="true" />
                                <span>Filter</span>
                            </Button>
                        </div>
                    </CardContent>
                </Card>

                <DataTable
                    caption="Customer digital KYC verification register"
                    title="Verification Register"
                    description="Bulk export of customer identity records is intentionally disabled for privacy compliance."
                    columns={columns}
                    rows={verifications.data}
                    getRowKey={(row) => row.verification_reference}
                    emptyTitle="No Customer KYC Records Found"
                    emptyDescription="No customer identity verification records match your current filters."
                    footer={
                        <Pagination
                            currentPage={verifications.current_page}
                            lastPage={verifications.last_page}
                            total={verifications.total}
                            links={verifications.links}
                        />
                    }
                />
            </div>
        </>
    );
}
