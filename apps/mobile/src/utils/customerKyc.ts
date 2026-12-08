import type {
    CustomerKycStatus,
    CustomerKycSummary,
    ReservationCustomerKycSummary,
} from '../api/types';

export interface KycStatusPresentation {
    label: string;
    tone: 'verified' | 'pending' | 'warning' | 'danger' | 'neutral';
    description: string;
}

export function getKycStatusPresentation(
    status: CustomerKycStatus,
    summary?: Partial<CustomerKycSummary> | null,
): KycStatusPresentation {
    switch (status) {
        case 'verified':
            return {
                label: summary?.status_label || 'Verified',
                tone: 'verified',
                description:
                    'Your primary account identity is verified for MalonStays bookings.',
            };
        case 'initiated':
        case 'in_progress':
        case 'pending_verification':
            return {
                label: summary?.status_label || 'Verification In Progress',
                tone: 'pending',
                description:
                    'Complete your verification session and refresh to confirm status.',
            };
        case 'manual_review':
            return {
                label: summary?.status_label || 'Under Manual Review',
                tone: 'warning',
                description:
                    'Our trust team is reviewing your request. Check back soon or switch to an available digital method.',
            };
        case 'failed':
            return {
                label: summary?.status_label || 'Verification Failed',
                tone: 'danger',
                description:
                    summary?.last_error_message ||
                    'Your previous verification attempt could not be completed. Start a fresh attempt below.',
            };
        case 'expired':
            return {
                label: summary?.status_label || 'Expired',
                tone: 'warning',
                description:
                    'Your previous verification or session expired. Start a new verification session.',
            };
        case 'cancelled':
            return {
                label: summary?.status_label || 'Cancelled',
                tone: 'neutral',
                description:
                    'Your verification attempt was cancelled before completion.',
            };
        case 'revoked':
            return {
                label:
                    summary?.status_label || 'Revoked / Re-verification Needed',
                tone: 'danger',
                description:
                    summary?.revocation_reason ||
                    summary?.reverification_reason ||
                    'Your previous verification is no longer active. Complete verification again to submit new reservations.',
            };
        case 'not_started':
        default:
            return {
                label: summary?.status_label || 'Not Verified',
                tone: 'neutral',
                description:
                    'Verify your government-issued identity once to submit accommodation reservations quickly.',
            };
    }
}

export function shouldPromptCustomerKyc(error: unknown): boolean {
    if (!error || typeof error !== 'object') {
        return false;
    }

    const candidate = error as { errorCode?: unknown; code?: unknown };
    return (
        candidate.errorCode === 'CUSTOMER_KYC_REQUIRED' ||
        candidate.code === 'CUSTOMER_KYC_REQUIRED'
    );
}

const SAFE_INTERNAL_RETURN_ROUTES = [
    /^\/\(customer\)\/(bookings|bookings\/create|profile|explore)(\/.*)?(\?.*)?$/,
];

export function sanitiseReturnToRoute(
    raw?: string | string[] | null,
): string | null {
    const value = Array.isArray(raw) ? raw[0] : raw;
    if (typeof value !== 'string') {
        return null;
    }

    const trimmed = value.trim();
    if (
        !trimmed ||
        trimmed.length > 480 ||
        trimmed.includes('..') ||
        trimmed.includes('\\')
    ) {
        return null;
    }

    return SAFE_INTERNAL_RETURN_ROUTES.some((pattern) => pattern.test(trimmed))
        ? trimmed
        : null;
}

export function getSafeOwnerKycSummary(
    summary?: ReservationCustomerKycSummary | null,
): {
    label: string;
    verified: boolean;
    verifiedAt: string | null;
    scopeNote: string;
} {
    if (!summary) {
        return {
            label: 'Identity Verification Pending',
            verified: false,
            verifiedAt: null,
            scopeNote:
                'Applies only to the primary booking customer account. Accompanying guests remain subject to property check-in ID requirements.',
        };
    }

    return {
        label: summary.status_label,
        verified: Boolean(summary.is_verified),
        verifiedAt: summary.is_verified ? (summary.verified_at ?? null) : null,
        scopeNote: summary.verification_scope_note,
    };
}
