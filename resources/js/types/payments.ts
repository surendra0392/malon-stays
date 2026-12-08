export type PaymentStatus =
    | 'created'
    | 'pending'
    | 'authorized'
    | 'captured'
    | 'failed'
    | 'cancelled'
    | 'refund_pending'
    | 'partially_refunded'
    | 'refunded';

export type RefundStatus = 'pending' | 'processed' | 'failed';

export type PaymentPurpose = 'initial_booking' | 'stay_extension';

export type PaymentSummary = {
    id: number;
    payment_purpose?: PaymentPurpose;
    reservation_extension_id?: number | null;
    extension_reference?: string | null;
    gateway: string;
    gateway_order_id: string;
    gateway_payment_id: string | null;
    status: PaymentStatus;
    status_label: string;
    amount_minor: number;
    refunded_amount_minor: number;
    refundable_balance_minor: number;
    currency_code: string;
    payment_method: string | null;
    captured_at: string | null;
    failed_at: string | null;
    failure_reason: string | null;
    created_at: string;
};

export type RefundSummary = {
    id: number;
    gateway_refund_id: string | null;
    amount_minor: number;
    currency_code: string;
    status: RefundStatus;
    status_label: string;
    reason: string | null;
    admin_name?: string | null;
    processed_at: string | null;
    created_at: string;
};

export type PaymentOrderResponse = {
    gateway?: string;
    mode?: 'sandbox' | 'production' | (string & {});
    payment_id: number;
    order_id?: string;
    gateway_order_id: string;
    cf_order_id?: string | null;
    payment_session_id?: string | null;
    return_url?: string;
    amount_minor: number;
    currency: string;
    key?: string;
    key_id?: string;
    prefill: {
        name: string;
        email: string;
        contact: string;
    };
    notes: {
        booking_reference: string;
        reservation_id: number;
        payment_purpose?: PaymentPurpose;
        extension_reference?: string;
    };
    extension_reference?: string;
    new_checkout_date?: string;
    additional_days?: number;
};
