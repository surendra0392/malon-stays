import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    canCancelReservation,
    formatIstDateTime,
    resolveFulfillmentBadge,
} from '../src/utils/reservationState.ts';

test('suppresses cancellation once checked in, checked out, or marked no-show', () => {
    assert.equal(
        canCancelReservation({
            status: 'confirmed',
            is_checked_in: false,
            is_checked_out: false,
            is_no_show: false,
        }),
        true,
    );

    assert.equal(
        canCancelReservation({
            status: 'confirmed',
            is_checked_in: true,
            checked_in_at: '2026-12-04T09:30:00+05:30',
        }),
        false,
    );

    assert.equal(
        canCancelReservation({
            status: 'confirmed',
            is_checked_out: true,
            checked_out_at: '2026-12-05T08:00:00+05:30',
        }),
        false,
    );

    assert.equal(
        canCancelReservation({
            status: 'confirmed',
            is_no_show: true,
            fulfillment_status: 'no_show',
        }),
        false,
    );
});

test('resolves fulfillment status badges accurately across lifecycle states', () => {
    assert.deepEqual(
        resolveFulfillmentBadge({
            status: 'confirmed',
            is_checked_in: false,
            is_checked_out: false,
        }),
        { key: 'awaiting_arrival', label: 'Awaiting Check-In' },
    );

    assert.deepEqual(
        resolveFulfillmentBadge({
            status: 'confirmed',
            is_checked_in: true,
            is_checked_out: false,
        }),
        { key: 'checked_in', label: 'Checked In' },
    );

    assert.deepEqual(
        resolveFulfillmentBadge({
            status: 'confirmed',
            is_checked_in: true,
            is_checked_out: true,
            fulfillment: {
                fulfillment_status: 'checked_out',
                fulfillment_status_label: 'Checked Out',
                fulfillment_semantic: 'completed',
                stay_condition: 'early_departure',
                stay_condition_label: 'Early Departure',
                is_legacy_unrecorded: false,
                is_overdue_arrival: false,
                is_overdue_checkout: false,
                hours_overdue_arrival: 0,
                hours_overdue_checkout: 0,
                scheduled_check_in_at: '2026-12-01T09:00:00+05:30',
                scheduled_checkout_at: '2026-12-10T08:00:00+05:30',
                earliest_permitted_check_in_at: '2026-12-01T09:00:00+05:30',
                early_check_in_approved: false,
                can_approve_early_check_in: false,
                can_check_in: false,
                can_check_out: false,
                can_report_no_show: false,
                is_early_departure_now: false,
                early_departure: true,
                is_no_show: false,
            },
        }),
        { key: 'checked_out', label: 'Early Checkout' },
    );

    assert.deepEqual(
        resolveFulfillmentBadge({
            status: 'confirmed',
            is_no_show: true,
            fulfillment_status: 'no_show',
        }),
        { key: 'no_show', label: 'No-Show' },
    );

    assert.deepEqual(
        resolveFulfillmentBadge({
            status: 'confirmed',
            fulfillment_status: 'review_required',
        }),
        { key: 'review_required', label: 'Under Review' },
    );
});

test('formats UTC ISO timestamps strictly in Asia/Kolkata IST', () => {
    const formatted = formatIstDateTime('2026-12-04T03:30:00Z');
    assert.ok(formatted.includes('09:00') || formatted.includes('9:00'));
    assert.equal(formatIstDateTime(null), '—');
});
