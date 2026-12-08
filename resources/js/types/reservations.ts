import type { SemanticStatus } from '@/components/shared/status-badge';
import type { ReservationCustomerKycSummary } from './kyc';
import type { PaymentStatus, PaymentSummary, RefundSummary } from './payments';
import type { StayTimingData } from './public-search';

export type ReservationStatus =
    | 'awaiting_payment'
    | 'confirmed'
    | 'cancelled'
    | 'expired';

export type ReservationStatusOption = {
    value: ReservationStatus;
    label: string;
};

export type ReservationPaginationMeta = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

export type ReservationFulfillmentStatus =
    | 'awaiting_arrival'
    | 'checked_in'
    | 'checked_out'
    | 'no_show'
    | 'review_required';

export type ReservationFulfillmentSnapshot = {
    fulfillment_status: ReservationFulfillmentStatus;
    fulfillment_status_label: string;
    fulfillment_semantic: SemanticStatus;
    stay_condition: string;
    stay_condition_label: string;
    is_legacy_unrecorded: boolean;
    is_overdue_arrival: boolean;
    is_overdue_checkout: boolean;
    hours_overdue_arrival: number;
    hours_overdue_checkout: number;
    scheduled_check_in_at: string;
    scheduled_checkout_at: string;
    earliest_permitted_check_in_at: string;
    early_check_in_approved: boolean;
    early_check_in_approved_at?: string | null;
    can_approve_early_check_in: boolean;
    can_check_in: boolean;
    check_in_block_reason?: string | null;
    can_check_out: boolean;
    check_out_block_reason?: string | null;
    can_report_no_show: boolean;
    no_show_block_reason?: string | null;
    is_early_departure_now: boolean;
    early_departure: boolean;
    departure_classification?: string | null;
    departure_reason?: string | null;
    is_no_show: boolean;
    no_show_reported_at?: string | null;
    no_show_confirmed_at?: string | null;
    no_show_reason?: string | null;
    fulfillment_review_reason?: string | null;
    fulfillment_corrected_at?: string | null;
};

export type ReservationFulfillmentEvent = {
    id: number;
    event_type: string;
    previous_status?: string | null;
    new_status: string;
    actor_type: string;
    reason?: string | null;
    notes?: string | null;
    occurred_at: string;
};

export type ReservationSummary = {
    booking_reference: string;
    status: ReservationStatus;
    status_label: string;
    status_semantic: SemanticStatus;
    payment_status?: PaymentStatus | null;
    payment_status_label?: string | null;
    payment_deadline_at?: string | null;
    requires_refund_review?: boolean;
    property_name: string;
    room_type_name: string;
    contact_name?: string | null;
    contact_email?: string | null;
    contact_phone?: string | null;
    guest_gender?: string | null;
    guest_composition?: string | null;
    quantity: number;
    quantity_basis: 'guest_places' | 'private_rooms';
    quantity_basis_label: string;
    guest_count: number;
    check_in_date: string;
    checkout_date: string;
    original_checkout_date?: string;
    effective_checkout_date?: string;
    is_extended?: boolean;
    confirmed_extension_days?: number;
    confirmed_extensions_count?: number;
    extended_total_amount_minor?: number;
    combined_total_amount_minor?: number;
    effective_total_stay_days?: number;
    duration_label: string;
    total_amount_minor: number;
    currency_code: string;
    early_check_in_requested: boolean;
    requested_arrival_time: string | null;
    is_checked_in?: boolean;
    checked_in_at?: string | null;
    checked_in_by_type?: string | null;
    check_in_notes?: string | null;
    is_checked_out?: boolean;
    checked_out_at?: string | null;
    checked_out_by_type?: string | null;
    checkout_notes?: string | null;
    fulfillment_status?: ReservationFulfillmentStatus | null;
    is_no_show?: boolean;
    early_check_in_approved?: boolean;
    early_check_in_approved_at?: string | null;
    early_departure?: boolean;
    departure_classification?: string | null;
    departure_reason?: string | null;
    no_show_reported_at?: string | null;
    no_show_confirmed_at?: string | null;
    no_show_reason?: string | null;
    fulfillment?: ReservationFulfillmentSnapshot;
    allocated_quantity?: number;
    allocated_rooms?: string[];
    room_history?: ReservationRoomHistoryEntry[];
    customer_kyc?: ReservationCustomerKycSummary | null;
    created_at: string;
};

export type ReservationAllocation = {
    property_room_id: number;
    room_number: string;
    floor_number?: string | null;
    allocated_quantity: number;
    allocated_at?: string | null;
};

export type ReservationRoomHistoryEntry = {
    property_room_id: number;
    room_number: string;
    floor_number?: string | null;
    allocated_quantity: number;
    status: 'active' | 'changed' | 'checked_out' | 'released';
    status_label: string;
    action: 'initial_allocation' | 'room_changed' | 'quantity_updated';
    previous_rooms: string[];
    replaced_by_rooms: string[];
    allocated_at?: string | null;
    released_at?: string | null;
};

export type ReservationAvailableRoom = {
    id: number;
    room_number: string;
    floor_number: string | null;
    allocated_quantity: number;
    available_quantity: number;
};

export type ReservationExtensionStatus =
    | 'awaiting_payment'
    | 'confirmed'
    | 'expired'
    | 'failed'
    | 'cancelled'
    | 'requires_reconciliation';

export type ReservationExtensionSummary = {
    id: number;
    extension_reference: string;
    sequence_number: number;
    status: ReservationExtensionStatus;
    status_label: string;
    status_semantic: SemanticStatus;
    duration_type: 'daily' | 'weekly' | 'monthly';
    duration_label: string;
    duration_quantity: number;
    additional_days: number;
    previous_checkout_date: string;
    new_checkout_date: string;
    unit_rate_minor: number;
    total_amount_minor: number;
    currency_code: string;
    payment_deadline_at?: string | null;
    confirmed_at?: string | null;
    expired_at?: string | null;
    cancelled_at?: string | null;
    failed_at?: string | null;
    failure_reason?: string | null;
    requires_refund_review?: boolean;
    reconciliation_reason?: string | null;
    is_awaiting_payment: boolean;
    is_confirmed: boolean;
    requires_reconciliation: boolean;
    can_pay: boolean;
    can_cancel: boolean;
    payment_summary?: {
        id: number;
        gateway_payment_id?: string | null;
        status: PaymentStatus;
        status_label: string;
        amount_minor: number;
        payment_method?: string | null;
        captured_at?: string | null;
    } | null;
};

export type StayExtensionEligibility = {
    eligible: boolean;
    reason_code: string | null;
    reason: string | null;
    has_reconciliation_issue: boolean;
    active_extension_reference: string | null;
};

export type StayExtensionPackageOption = {
    duration_type: 'daily' | 'weekly' | 'monthly';
    duration_label: string;
    additional_days: number;
    previous_checkout_date: string;
    new_checkout_date: string | null;
    new_checkout_at: string | null;
    quantity?: number;
    guest_count?: number;
    quantity_basis?: 'guest_places' | 'private_rooms';
    quantity_basis_label?: string;
    rate_unit?: 'per_guest' | 'per_private_room';
    unit_rate_minor: number | null;
    total_amount_minor: number | null;
    currency_code: string;
    available: boolean;
    unavailable_reason_code: string | null;
    unavailable_reason: string | null;
    quote_hash: string | null;
    food_inclusions: {
        food_provided: boolean;
        breakfast_included: boolean;
        lunch_included: boolean;
        dinner_included: boolean;
        differs_from_original: boolean;
    };
};

export type StayExtensionOptionsResponse = {
    eligible: boolean;
    reason_code: string | null;
    reason: string | null;
    has_reconciliation_issue: boolean;
    active_extension: ReservationExtensionSummary | null;
    reservation_reference: string;
    current_effective_checkout_date: string;
    current_effective_checkout_at: string;
    standard_check_out_time: string;
    timezone: string;
    quote_expires_at: string;
    packages: StayExtensionPackageOption[];
};

export type ReservationDetail = ReservationSummary & {
    property_id?: number;
    owner_id?: number;
    property_locality: string;
    property_category: string;
    owner_name?: string;
    customer_name?: string;
    customer_email?: string;
    customer_phone?: string;
    room_type_ac_label: string;
    sharing_label: string;
    contact_name: string;
    contact_email: string;
    contact_phone: string;
    guest_gender: string;
    guest_composition: string;
    unit_rate_minor: number;
    original_amount_minor?: number;
    coupon_code?: string | null;
    coupon_discount_minor?: number;
    points_redeemed?: number;
    points_discount_minor?: number;
    rate_unit_label: string;
    duration_type: 'daily' | 'weekly' | 'monthly';
    duration_quantity: number;
    total_stay_days: number;
    food_provided?: boolean;
    breakfast_included: boolean;
    lunch_included: boolean;
    dinner_included: boolean;
    standard_check_in_time: string;
    standard_check_out_time: string;
    timezone: string;
    submitted_at: string;
    payment_deadline_at?: string | null;
    expired_at?: string | null;
    confirmed_at: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    requires_refund_review?: boolean;
    can_cancel: boolean;
    can_allocate: boolean;
    can_pay?: boolean;
    can_view_receipt?: boolean;
    can_refund?: boolean;
    can_extend?: boolean;
    id?: number;
    stay_duration_summary?: string;
    cases?: Array<{
        id: number;
        case_reference: string;
        category_label: string;
        status: string;
        status_label: string;
    }>;
    active_relocation?: {
        id: number;
        status: string;
        destination_property_name: string;
        destination_room_type_name: string;
    } | null;
    is_relocated_replacement?: boolean;
    cancellation_policy?: {
        id: number;
        name: string;
        version: string;
        description: string;
        rules: Record<string, any>;
    } | null;
    review?: {
        id: number;
        overall_rating: number;
        cleanliness_rating?: number | null;
        food_quality_rating?: number | null;
        communication_rating?: number | null;
        value_rating?: number | null;
        title?: string | null;
        content?: string | null;
        status: string;
        status_label: string;
        can_be_edited?: boolean;
        submitted_at?: string | null;
        published_at?: string | null;
    } | null;
    review_eligibility?: {
        is_eligible: boolean;
        reason: string;
        days_remaining?: number | null;
        window_deadline?: string | null;
    };
    payment_summary?: PaymentSummary | null;
    payments?: PaymentSummary[];
    extensions?: ReservationExtensionSummary[];
    extension_eligibility?: StayExtensionEligibility | null;
    refunds?: RefundSummary[];
    allocations?: ReservationAllocation[];
    available_rooms?: ReservationAvailableRoom[];
    allocated_quantity?: number;
    remaining_quantity?: number;
    fulfillment_events?: ReservationFulfillmentEvent[];
};

export type ReservationListPayload = {
    data: ReservationSummary[];
    meta: ReservationPaginationMeta;
};

export type ReservationPropertyOption = {
    id: number;
    name: string;
};

export type ReservationQuote = {
    property_id: number;
    property_slug: string;
    property_name: string;
    property_locality: string;
    property_category: string;
    room_type_id: number;
    room_type_name: string;
    room_type_ac_label: string;
    sharing_label: string;
    room_type_amenities: Array<{ id: number; name: string }>;
    check_in_date: string;
    checkout_date: string;
    duration_type: 'daily' | 'weekly' | 'monthly';
    duration_quantity: number;
    duration_label: string;
    total_stay_days: number;
    quantity: number;
    quantity_basis: 'guest_places' | 'private_rooms';
    quantity_basis_label: string;
    guest_count: number;
    available_quantity: number;
    unit_rate_minor: number;
    rate_unit: 'per_guest' | 'per_private_room';
    rate_unit_label: string;
    total_amount_minor: number;
    currency_code: string;
    breakfast_included: boolean;
    lunch_included: boolean;
    dinner_included: boolean;
    early_check_in_allowed: boolean;
    allowed_guest_genders: Array<{ value: string; label: string }>;
    preferred_guest_gender?: string;
    preferred_guest_gender_label?: string;
    strict_gender_preference?: boolean;
    allowed_guest_compositions: Array<{ value: string; label: string }>;
    default_guest_composition?: string;
    timing: StayTimingData;
};

export type ReservationCustomerSnapshot = {
    name: string;
    email: string;
    phone: string | null;
};
