import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
    CashfreePaymentService,
    classifyCashfreeError,
} from '../src/payments/CashfreeService.ts';
import {
    canCancelReservation,
    canPayReservation,
    canSubmitReview,
    shouldShowRefundSection,
} from '../src/utils/reservationState.ts';

describe('Behavioral Suite 3: Cashfree Payment Checkout & Reservation Lifecycle Guards', () => {
    it('fails closed when native Cashfree module is unavailable', async () => {
        CashfreePaymentService.setNativeModuleForTesting(null);
        try {
            assert.equal(CashfreePaymentService.isAvailable(), false);
            await assert.rejects(async () => {
                await CashfreePaymentService.openCheckout({
                    gateway: 'cashfree',
                    mode: 'sandbox',
                    order_id: 'mln_ord_test123',
                    payment_session_id: 'session_test_123',
                    amount_minor: 150000,
                    currency: 'INR',
                    booking_reference: 'TIJ-2026-0001',
                    business_name: 'MalonStays',
                    description: 'Stay Reservation',
                    payment_deadline_at: '2026-11-23T12:00:00Z',
                });
            }, /Native Cashfree payment checkout is unavailable/i);
        } finally {
            CashfreePaymentService.setNativeModuleForTesting(undefined);
        }
    });

    it('returns server-verifiable order_id from mocked native Cashfree SDK and rejects missing session', async () => {
        CashfreePaymentService.setNativeModuleForTesting({
            startCheckout: async (params) => ({
                order_id: params.orderId,
            }),
        });

        try {
            assert.equal(CashfreePaymentService.isAvailable(), true);
            const result = await CashfreePaymentService.openCheckout(
                {
                    gateway: 'cashfree',
                    mode: 'sandbox',
                    order_id: 'mln_ord_test999',
                    payment_session_id: 'session_cf_999',
                    amount_minor: 250000,
                    currency: 'INR',
                    booking_reference: 'TIJ-2026-0099',
                    business_name: 'MalonStays',
                    description: 'Stay Reservation',
                    payment_deadline_at: '2026-11-23T12:00:00Z',
                },
                {
                    name: 'Aarav',
                    email: 'aarav@example.com',
                    phone: '9876543210',
                },
            );
            assert.equal(result.order_id, 'mln_ord_test999');

            await assert.rejects(async () => {
                await CashfreePaymentService.openCheckout({
                    gateway: 'cashfree',
                    mode: 'sandbox',
                    order_id: 'mln_ord_missing_session',
                    payment_session_id: '',
                    amount_minor: 250000,
                    currency: 'INR',
                    booking_reference: 'TIJ-2026-0100',
                    business_name: 'MalonStays',
                    description: 'Stay Reservation',
                    payment_deadline_at: '2026-11-23T12:00:00Z',
                });
            }, /Incomplete Cashfree payment session payload/i);
        } finally {
            CashfreePaymentService.setNativeModuleForTesting(undefined);
        }
    });

    it('classifies user dismissal vs network/gateway errors accurately on Android and iOS', () => {
        const androidCancel = classifyCashfreeError(
            { code: 'action_cancelled', message: 'Payment cancelled by user' },
            'android',
        );
        assert.equal(androidCancel.cancelled, true);

        const androidNetworkErr = classifyCashfreeError(
            { code: 'network_error', message: 'Network timeout occurred' },
            'android',
        );
        assert.equal(androidNetworkErr.cancelled, false);

        const iosCancel = classifyCashfreeError(
            { status: 'USER_DROPPED', message: 'Checkout dismissed' },
            'ios',
        );
        assert.equal(iosCancel.cancelled, true);
    });

    it('enforces reservation payment, cancellation, refund, and review eligibility transitions', () => {
        const pendingRes = {
            status: 'awaiting_payment',
            is_payment_deadline_expired: false,
        };
        assert.equal(canPayReservation(pendingRes), true);
        assert.equal(canCancelReservation(pendingRes), true);
        assert.equal(canSubmitReview(pendingRes), false);

        const expiredRes = {
            status: 'awaiting_payment',
            is_payment_deadline_expired: true,
        };
        assert.equal(canPayReservation(expiredRes), false);

        const completedEligibleRes = {
            status: 'completed',
            is_reviewed: false,
            review_eligibility: { is_eligible: true },
        };
        assert.equal(canSubmitReview(completedEligibleRes), true);

        const cancelledWithRefund = {
            status: 'cancelled',
            refunds: [{ id: 1 }],
        };
        assert.equal(shouldShowRefundSection(cancelledWithRefund), true);
    });
});
