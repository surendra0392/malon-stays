import type {
    PhysicalRoom,
    Reservation,
    ReservationExtensionSummary,
} from '../api/types.ts';

export type ReservationButtonTarget =
    | Reservation
    | {
          status: string;
          can_pay?: boolean;
          can_cancel?: boolean;
          is_cancellable?: boolean;
          is_checked_in?: boolean;
          checked_in_at?: string | null;
          is_checked_out?: boolean;
          checked_out_at?: string | null;
          is_no_show?: boolean;
          fulfillment_status?: string | null;
          is_payment_deadline_expired?: boolean;
          payment_deadline_at?: string | null;
          payment_window_expires_at?: string | null;
          requires_refund_review?: boolean;
          has_captured_payment?: boolean;
          is_reviewed?: boolean;
          review?: Record<string, unknown> | null;
          review_eligibility?: {
              is_eligible: boolean;
              reason?: string;
          } | null;
          refunds?: unknown[];
      };

export function canPayReservation(
    reservation: ReservationButtonTarget | null | undefined,
    nowMs: number = Date.now(),
): boolean {
    if (!reservation) {
        return false;
    }

    if (reservation.can_pay === false) {
        return false;
    }

    if (reservation.status !== 'awaiting_payment') {
        return false;
    }

    if (reservation.is_payment_deadline_expired === true) {
        return false;
    }

    const deadline =
        reservation.payment_deadline_at ||
        reservation.payment_window_expires_at;
    if (!deadline) {
        return true;
    }

    const expiresMs = new Date(deadline).getTime();
    return Number.isNaN(expiresMs) ? false : expiresMs > nowMs;
}

export function canCancelReservation(
    reservation: ReservationButtonTarget | null | undefined,
): boolean {
    if (!reservation) {
        return false;
    }

    if (
        reservation.is_checked_in ||
        reservation.checked_in_at ||
        reservation.is_checked_out ||
        reservation.checked_out_at ||
        reservation.is_no_show ||
        reservation.fulfillment_status === 'no_show'
    ) {
        return false;
    }

    if (typeof reservation.can_cancel === 'boolean') {
        return reservation.can_cancel;
    }

    if (typeof reservation.is_cancellable === 'boolean') {
        return reservation.is_cancellable;
    }

    return (
        reservation.status === 'awaiting_payment' ||
        reservation.status === 'confirmed'
    );
}

export function formatIstDateTime(iso?: string | null): string {
    if (!iso) {
        return '—';
    }
    try {
        return new Date(iso).toLocaleString('en-IN', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            timeZone: 'Asia/Kolkata',
        });
    } catch {
        return iso;
    }
}

export function resolveFulfillmentBadge(
    reservation: Pick<
        Reservation,
        | 'status'
        | 'is_checked_in'
        | 'is_checked_out'
        | 'is_no_show'
        | 'fulfillment_status'
        | 'fulfillment'
    >,
): { label: string; key: string } {
    const fStatus =
        reservation.fulfillment?.fulfillment_status ??
        reservation.fulfillment_status;

    if (fStatus === 'no_show' || reservation.is_no_show) {
        return {
            key: 'no_show',
            label: reservation.fulfillment?.no_show_confirmed_at
                ? 'No-Show Confirmed'
                : 'No-Show',
        };
    }
    if (fStatus === 'review_required') {
        return { key: 'review_required', label: 'Under Review' };
    }
    if (reservation.is_checked_out) {
        return {
            key: 'checked_out',
            label: reservation.fulfillment?.early_departure
                ? 'Early Checkout'
                : 'Checked Out',
        };
    }
    if (reservation.is_checked_in) {
        return { key: 'checked_in', label: 'Checked In' };
    }
    return { key: 'awaiting_arrival', label: 'Awaiting Check-In' };
}

export function canSubmitReview(
    reservation: ReservationButtonTarget | null | undefined,
): boolean {
    if (!reservation) {
        return false;
    }

    if (reservation.is_reviewed || reservation.review) {
        return false;
    }

    return reservation.review_eligibility?.is_eligible === true;
}

export function shouldShowRefundSection(
    reservation: ReservationButtonTarget | null | undefined,
): boolean {
    if (!reservation) {
        return false;
    }

    return (
        reservation.status === 'cancelled' ||
        reservation.status === 'expired' ||
        Boolean(reservation.requires_refund_review) ||
        (reservation.refunds?.length ?? 0) > 0
    );
}

export function resolveRefundNotice(
    reservation: ReservationButtonTarget,
): string {
    if (reservation.requires_refund_review) {
        if (reservation.status === 'expired') {
            return 'A payment was received after this reservation expired or could not be fulfilled. MalonStays support is reviewing it for refund processing to your original payment method.';
        }

        return 'Refund review underway. Eligible amounts are processed to your original payment method in 5-7 banking days pursuant to our Cancellation Policy.';
    }

    if (reservation.status === 'expired' && !reservation.has_captured_payment) {
        return 'The 15-minute payment window expired before payment was completed. No charges were deducted.';
    }

    if (
        reservation.status === 'cancelled' &&
        !reservation.has_captured_payment
    ) {
        return 'Reservation was cancelled prior to payment capture. No charges were deducted.';
    }

    if (reservation.has_captured_payment) {
        return 'Payment was captured for this stay. Please contact MalonStays support if you need help with refund tracking.';
    }

    return 'No refund transactions are pending for this reservation.';
}

export function resolvePaymentVerifyAlert(
    reservation: Pick<Reservation, 'status' | 'requires_refund_review'>,
    serverMessage?: string,
): { title: string; message: string } {
    if (
        reservation.requires_refund_review ||
        reservation.status !== 'confirmed'
    ) {
        return {
            title: 'Payment Under Review',
            message:
                serverMessage ||
                'Payment was received, but this reservation could not be confirmed automatically and is under refund review.',
        };
    }

    return {
        title: 'Payment Successful',
        message:
            serverMessage ||
            'Your reservation is now fully confirmed. Enjoy your stay!',
    };
}

export function resolveReservationListActionRoute(reference: string): string {
    return `/(customer)/bookings/${reference}`;
}

export function formatPartnerBookingAmounts(
    reservation: Pick<
        Reservation,
        | 'original_amount_paise'
        | 'total_amount_paise'
        | 'estimated_partner_payout_paise'
    >,
): { grossBookingValue: string; estimatedPayout: string } {
    const formatPaise = (amount: number) =>
        `₹${(amount / 100).toLocaleString('en-IN')}`;
    return {
        grossBookingValue: formatPaise(
            reservation.original_amount_paise ?? reservation.total_amount_paise,
        ),
        estimatedPayout:
            reservation.estimated_partner_payout_paise == null
                ? 'Settlement calculation pending'
                : formatPaise(reservation.estimated_partner_payout_paise),
    };
}

export function filterAssignableRooms(
    rooms: PhysicalRoom[],
    reservation: Pick<Reservation, 'room_type' | 'property_room_type_id'>,
): PhysicalRoom[] {
    const roomTypeId =
        reservation.room_type?.id ?? reservation.property_room_type_id;
    return rooms
        .filter(
            (room) =>
                room.is_active && room.property_room_type_id === roomTypeId,
        )
        .sort((first, second) =>
            first.room_number.localeCompare(second.room_number, undefined, {
                numeric: true,
            }),
        );
}

export function isReservationExtended(
    reservation:
        | Pick<
              Reservation,
              | 'is_extended'
              | 'confirmed_extensions_count'
              | 'confirmed_extension_days'
          >
        | null
        | undefined,
): boolean {
    if (!reservation) {
        return false;
    }

    return Boolean(
        reservation.is_extended ||
        (reservation.confirmed_extensions_count ?? 0) > 0 ||
        (reservation.confirmed_extension_days ?? 0) > 0,
    );
}

export function getActivePendingExtension(
    reservation: Pick<Reservation, 'extensions'> | null | undefined,
): ReservationExtensionSummary | null {
    const list = reservation?.extensions ?? [];

    return list.find((ext) => ext.is_awaiting_payment) ?? null;
}

export function getReconciliationExtensions(
    reservation: Pick<Reservation, 'extensions'> | null | undefined,
): ReservationExtensionSummary[] {
    const list = reservation?.extensions ?? [];

    return list.filter((ext) => ext.requires_reconciliation);
}

export function canExtendReservation(
    reservation:
        | Pick<
              Reservation,
              'status' | 'can_extend' | 'extension_eligibility' | 'extensions'
          >
        | null
        | undefined,
): boolean {
    if (!reservation || reservation.status !== 'confirmed') {
        return false;
    }

    if (reservation.extension_eligibility?.eligible) {
        return true;
    }

    if (getActivePendingExtension(reservation) !== null) {
        return true;
    }

    return Boolean(reservation.can_extend);
}

export function formatExtensionCheckoutNote(
    reservation:
        | Pick<
              Reservation,
              | 'is_extended'
              | 'check_out_date'
              | 'original_checkout_date'
              | 'confirmed_extension_days'
          >
        | null
        | undefined,
): string | null {
    if (!reservation || !isReservationExtended(reservation)) {
        return null;
    }

    const days = reservation.confirmed_extension_days ?? 0;
    const orig = reservation.original_checkout_date
        ? ` · Original: ${reservation.original_checkout_date}`
        : '';

    return `Extended +${days} day${days === 1 ? '' : 's'}${orig}`;
}
