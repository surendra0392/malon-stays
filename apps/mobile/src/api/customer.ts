import { ApiClient } from './client.ts';
import type {
    ApiResponse,
    CustomerProfile,
    MobileSessionToken,
    NotificationItem,
    NotificationPreferences,
    CustomerCaseSummary,
    SupportTicketDetail,
    SupportTicketIndexData,
    SupportTicketMessage,
    SupportTicketSummary,
    PaymentOrderPayload,
    PropertyCard,
    Reservation,
    ReservationExtensionSummary,
    StayExtensionOptionsResponse,
    StayQuoteResponse,
} from './types.ts';

export const CustomerApi = {
    // Profile
    getProfile: () =>
        ApiClient.get<ApiResponse<CustomerProfile>>('customer/profile'),
    updateProfile: (data: {
        name: string;
        phone?: string | null;
        marketing_consent?: boolean;
    }) => ApiClient.put<ApiResponse<CustomerProfile>>('customer/profile', data),
    changePassword: (data: {
        current_password: string;
        password: string;
        password_confirmation: string;
    }) => ApiClient.put<ApiResponse<null>>('customer/password', data),
    resendEmailVerification: () =>
        ApiClient.post<ApiResponse<{ email_verified: boolean }>>(
            'customer/email/verification-notification',
        ),
    getTokens: () =>
        ApiClient.get<ApiResponse<MobileSessionToken[]>>(
            'auth/customer/tokens',
        ),
    revokeAllTokens: () =>
        ApiClient.post<ApiResponse<null>>('auth/customer/revoke-all'),

    // Reservations
    getReservations: (
        stage?: 'upcoming' | 'awaiting_action' | 'past' | 'cancelled',
        page: number = 1,
    ) =>
        ApiClient.get<ApiResponse<Reservation[]>>('customer/reservations', {
            stage,
            page,
        }),

    quoteReservation: (
        propertyId: number,
        data: {
            property_room_type_id: number;
            check_in_date: string;
            duration_type: 'daily' | 'weekly' | 'monthly';
            duration_quantity: number;
            quantity: number;
            guest_count?: number;
            early_check_in_requested?: boolean;
            requested_arrival_time?: string;
        },
    ) =>
        ApiClient.post<ApiResponse<StayQuoteResponse>>(
            `customer/reservations/quote/${propertyId}`,
            data,
        ),

    createReservation: (data: {
        submission_token: string;
        property_id: number;
        property_room_type_id: number;
        check_in_date: string;
        duration_type: 'daily' | 'weekly' | 'monthly';
        duration_quantity: number;
        quantity: number;
        guest_count?: number;
        guest_gender: 'male' | 'female' | 'mixed';
        guest_composition?: string;
        booking_for?: 'self' | 'other';
        contact_name?: string;
        contact_email?: string;
        contact_phone?: string;
        early_check_in_requested?: boolean;
        requested_arrival_time?: string;
        notes?: string;
        coupon_code?: string;
        points_to_redeem?: number;
    }) =>
        ApiClient.post<ApiResponse<Reservation>>(
            'customer/reservations',
            {
                ...data,
                submission_token: data.submission_token,
                guest_count: data.guest_count ?? data.quantity,
                guest_composition: data.guest_composition ?? 'individuals',
            },
            { idempotencyKey: data.submission_token },
        ),

    getReservation: (reference: string) =>
        ApiClient.get<ApiResponse<Reservation>>(
            `customer/reservations/${reference}`,
        ),

    cancelReservation: (reference: string, reason: string) =>
        ApiClient.post<ApiResponse<Reservation>>(
            `customer/reservations/${reference}/cancel`,
            { reason },
        ),

    // Payments (Authoritative backend integration)
    initiatePayment: (reference: string) =>
        ApiClient.post<ApiResponse<PaymentOrderPayload>>(
            `customer/reservations/${reference}/payment/initiate`,
            undefined,
            { idempotencyKey: `book_pay_${reference}` },
        ),

    verifyPayment: (
        reference: string,
        data: {
            order_id: string;
            payment_id?: string;
        },
    ) =>
        ApiClient.post<ApiResponse<Reservation>>(
            `customer/reservations/${reference}/payment/verify`,
            data,
            {
                idempotencyKey: `pay_${reference}_${data.order_id}`,
            },
        ),

    getPaymentStatus: (reference: string) =>
        ApiClient.get<ApiResponse<any>>(
            `customer/reservations/${reference}/payment/status`,
        ),

    // Instant Stay Extensions
    getExtensionOptions: (reference: string) =>
        ApiClient.get<ApiResponse<StayExtensionOptionsResponse>>(
            `customer/reservations/${reference}/extensions/options`,
        ),

    createStayExtension: (
        reference: string,
        data: {
            duration_type: 'daily' | 'weekly' | 'monthly';
            submission_token: string;
            expected_total_amount_minor?: number;
            quote_hash?: string | null;
        },
    ) =>
        ApiClient.post<ApiResponse<ReservationExtensionSummary>>(
            `customer/reservations/${reference}/extensions`,
            data,
            { idempotencyKey: data.submission_token },
        ),

    initiateExtensionPayment: (reference: string, extensionReference: string) =>
        ApiClient.post<ApiResponse<PaymentOrderPayload>>(
            `customer/reservations/${reference}/extensions/${extensionReference}/payment/initiate`,
            undefined,
            { idempotencyKey: `ext_pay_${extensionReference}` },
        ),

    verifyExtensionPayment: (
        reference: string,
        extensionReference: string,
        data: {
            order_id: string;
            payment_id?: string;
        },
    ) =>
        ApiClient.post<
            ApiResponse<{
                extension: ReservationExtensionSummary;
                reservation: Reservation;
            }>
        >(
            `customer/reservations/${reference}/extensions/${extensionReference}/payment/verify`,
            data,
            {
                idempotencyKey: `ext_verify_${extensionReference}_${data.order_id}`,
            },
        ),

    getExtensionPaymentStatus: (
        reference: string,
        extensionReference: string,
    ) =>
        ApiClient.get<ApiResponse<any>>(
            `customer/reservations/${reference}/extensions/${extensionReference}/payment/status`,
        ),

    cancelStayExtension: (reference: string, extensionReference: string) =>
        ApiClient.post<
            ApiResponse<{
                extension: ReservationExtensionSummary;
                reservation: Reservation;
            }>
        >(
            `customer/reservations/${reference}/extensions/${extensionReference}/cancel`,
        ),

    // Reviews
    getReviews: (page: number = 1) =>
        ApiClient.get<ApiResponse<any[]>>('customer/reviews', { page }),
    getEligibleReviews: () =>
        ApiClient.get<ApiResponse<any[]>>('customer/reviews/eligible'),
    submitReview: (
        bookingReference: string,
        data: {
            overall_rating: number;
            cleanliness_rating?: number;
            food_quality_rating?: number;
            communication_rating?: number;
            value_rating?: number;
            title?: string;
            content?: string;
        },
    ) =>
        ApiClient.post<ApiResponse<any>>(
            `customer/reviews/${bookingReference}`,
            data,
        ),

    // Support / Grievance Cases
    getCases: (page: number = 1) =>
        ApiClient.get<ApiResponse<CustomerCaseSummary[]>>('customer/cases', {
            page,
        }),
    decideRelocation: (id: number, decision: 'accepted' | 'declined') =>
        ApiClient.post<
            ApiResponse<{ status: string; booking_reference: string | null }>
        >(`customer/relocations/${id}/decision`, { decision }),
    getCase: (reference: string) =>
        ApiClient.get<ApiResponse<any>>(`customer/cases/${reference}`),
    createCase: (data: {
        booking_reference: string;
        category: string;
        description: string;
    }) => ApiClient.post<ApiResponse<any>>('customer/cases', data),
    addCaseMessage: (reference: string, message: string) =>
        ApiClient.post<ApiResponse<any>>(
            `customer/cases/${reference}/messages`,
            { message },
        ),

    getSupportTickets: (status?: string) =>
        ApiClient.get<ApiResponse<SupportTicketIndexData>>(
            'customer/support-tickets',
            { status },
        ),
    createSupportTicket: (data: {
        subject: string;
        category: string;
        priority: 'low' | 'standard' | 'high' | 'urgent';
        message: string;
        booking_reference?: string;
    }) =>
        ApiClient.post<ApiResponse<SupportTicketSummary>>(
            'customer/support-tickets',
            data,
        ),
    getSupportTicket: (reference: string) =>
        ApiClient.get<
            ApiResponse<{
                ticket: SupportTicketDetail;
                messages: SupportTicketMessage[];
            }>
        >(`customer/support-tickets/${reference}`),
    addSupportTicketMessage: (reference: string, message: string) =>
        ApiClient.post<ApiResponse<SupportTicketMessage>>(
            `customer/support-tickets/${reference}/messages`,
            { message },
        ),
    closeSupportTicket: (reference: string) =>
        ApiClient.post<ApiResponse<SupportTicketSummary>>(
            `customer/support-tickets/${reference}/close`,
        ),

    // Notifications & Preferences
    getNotifications: (page: number = 1) =>
        ApiClient.get<ApiResponse<NotificationItem[]>>(
            'customer/notifications',
            { page },
        ),
    getUnreadCount: () =>
        ApiClient.get<ApiResponse<{ unread_count: number }>>(
            'customer/notifications/unread-count',
        ),
    markRead: (id: number) =>
        ApiClient.post<ApiResponse<null>>(`customer/notifications/${id}/read`),
    markAllRead: () =>
        ApiClient.post<ApiResponse<null>>(
            'customer/notifications/mark-all-read',
        ),
    getNotificationPreferences: () =>
        ApiClient.get<ApiResponse<NotificationPreferences>>(
            'customer/notifications/preferences',
        ),
    updateNotificationPreferences: (data: {
        in_app_operational?: boolean;
        email_operational?: boolean;
        push_operational?: boolean;
        sms_operational?: boolean;
        whatsapp_opted_in?: boolean;
    }) =>
        ApiClient.put<ApiResponse<NotificationPreferences>>(
            'customer/notifications/preferences',
            data,
        ),

    // Wishlist
    getWishlist: (params?: { page?: number; per_page?: number }) =>
        ApiClient.get<ApiResponse<PropertyCard[]>>('customer/wishlist', params),
    addToWishlist: (propertyId: number) =>
        ApiClient.post<ApiResponse<any>>(`customer/wishlist/${propertyId}`),
    removeFromWishlist: (propertyId: number) =>
        ApiClient.delete<ApiResponse<any>>(`customer/wishlist/${propertyId}`),
    toggleWishlist: (
        propertyId: number,
    ): Promise<{ wishlisted: boolean; data?: any }> =>
        ApiClient.post<any>(`customer/wishlist/${propertyId}/toggle`).then(
            (res) => ({
                wishlisted: Boolean(
                    res?.data?.wishlisted ?? res?.wishlisted ?? false,
                ),
                data: res?.data,
            }),
        ),

    // Push Device Registration
    registerDevice: (data: {
        device_installation_id: string;
        push_token?: string;
        platform: 'android' | 'ios';
        app_version?: string;
        device_name?: string;
    }) => ApiClient.post<ApiResponse<any>>('customer/devices/register', data),

    unregisterDevice: (deviceInstallationId: string) =>
        ApiClient.delete<ApiResponse<null>>('customer/devices/unregister', {
            device_installation_id: deviceInstallationId,
        }),
    deleteAccount: (password: string) =>
        ApiClient.delete<ApiResponse<null>>('customer/account', undefined, {
            body: JSON.stringify({ password }),
        }),

    // Digital Identity Verification
    getKycStatus: () =>
        ApiClient.get<
            ApiResponse<{
                summary: import('./types').CustomerKycSummary;
                attempts: import('./types').CustomerKycAttempt[];
            }>
        >('customer/kyc/status'),
    getKycMethods: () =>
        ApiClient.get<ApiResponse<import('./types').CustomerKycMethodsPayload>>(
            'customer/kyc/methods',
        ),
    createKycSession: (
        data: {
            verification_method: string;
            document_type: string;
            consent_accepted: boolean;
            consent_version?: string;
            privacy_notice_version?: string;
            return_url?: string;
            manual_review_note?: string;
        },
        idempotencyKey?: string,
    ) =>
        ApiClient.post<
            ApiResponse<{
                attempt_reference: string;
                provider: string;
                verification_method: string;
                document_type: string;
                status: import('./types').CustomerKycStatus;
                status_label: string;
                hosted_url: string | null;
                replayed: boolean;
                expires_at: string;
            }>
        >(
            'customer/kyc/sessions',
            data,
            idempotencyKey ? { idempotencyKey } : undefined,
        ),
    getKycSession: (reference: string) =>
        ApiClient.get<ApiResponse<import('./types').CustomerKycAttempt>>(
            `customer/kyc/sessions/${encodeURIComponent(reference)}`,
        ),
    cancelKycSession: (reference: string) =>
        ApiClient.post<
            ApiResponse<{
                attempt_reference: string;
                status: import('./types').CustomerKycStatus;
                status_label: string;
            }>
        >(`customer/kyc/sessions/${encodeURIComponent(reference)}/cancel`),
    withdrawKycConsent: (reason: string) =>
        ApiClient.post<
            ApiResponse<{
                verification_reference: string;
                status: import('./types').CustomerKycStatus;
                status_label: string;
            }>
        >('customer/kyc/consent/withdraw', { reason }),
};
