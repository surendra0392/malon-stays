import type { SemanticStatus } from '@/components/shared/status-badge';

export type CustomerKycStatus =
    | 'not_started'
    | 'initiated'
    | 'in_progress'
    | 'pending_verification'
    | 'manual_review'
    | 'verified'
    | 'failed'
    | 'expired'
    | 'cancelled'
    | 'revoked';

export type CustomerKycSummary = {
    kyc_enabled: boolean;
    kyc_required_for_booking: boolean;
    provider_available: boolean;
    status: CustomerKycStatus;
    status_label: string;
    status_semantic: SemanticStatus;
    is_verified: boolean;
    can_book: boolean;
    document_type: string | null;
    document_type_label: string | null;
    verification_method: string | null;
    verification_method_label: string | null;
    is_issuer_backed: boolean;
    masked_identifier: string | null;
    verified_at: string | null;
    expires_at: string | null;
    reverification_required: boolean;
    reverification_reason: string | null;
    revoked_at: string | null;
    revocation_reason: string | null;
    last_error_code: string | null;
    last_error_message: string | null;
    consent_version: string;
    privacy_notice_version: string;
    verification_url?: string;
};

export type CustomerKycCatalogDocument = {
    value: string;
    label: string;
    description: string;
};

export type CustomerKycCatalogMethod = {
    method: string;
    label: string;
    is_issuer_backed: boolean;
    provider: string;
    operational: boolean;
    documents: CustomerKycCatalogDocument[];
};

export type CustomerKycAttempt = {
    attempt_reference: string;
    provider: string;
    verification_method: string;
    verification_method_label: string;
    document_type: string;
    document_type_label: string;
    status: CustomerKycStatus;
    status_label: string;
    status_semantic: SemanticStatus;
    has_hosted_url: boolean;
    hosted_url: string | null;
    sanitized_error_code: string | null;
    sanitized_error_message: string | null;
    initiated_at: string;
    completed_at: string | null;
    expires_at: string;
    is_expired: boolean;
};

export type ReservationCustomerKycSummary = {
    status: CustomerKycStatus;
    status_label: string;
    status_semantic: SemanticStatus;
    is_verified: boolean;
    verified_at: string | null;
    verification_scope_note: string;
};
