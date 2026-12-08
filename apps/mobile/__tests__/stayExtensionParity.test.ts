import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    canExtendReservation,
    formatExtensionCheckoutNote,
    getActivePendingExtension,
    getReconciliationExtensions,
    isReservationExtended,
} from '../src/utils/reservationState.ts';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const MOBILE_ROOT = path.resolve(__dirname, '..');

function readMobileFile(relativePath: string): string {
    return fs.readFileSync(path.join(MOBILE_ROOT, relativePath), 'utf8');
}

describe('CG-08 Mobile Stay Extension & Continuous Accommodation Parity', () => {
    it('evaluates stay extension helpers accurately', () => {
        assert.equal(isReservationExtended(null), false);
        assert.equal(
            isReservationExtended({
                is_extended: true,
                confirmed_extensions_count: 1,
                confirmed_extension_days: 7,
            }),
            true,
        );

        assert.equal(
            canExtendReservation({
                status: 'confirmed',
                can_extend: true,
                extension_eligibility: {
                    eligible: true,
                    reason_code: null,
                    reason: null,
                    has_reconciliation_issue: false,
                    active_extension_reference: null,
                },
                extensions: [],
            }),
            true,
        );

        assert.equal(
            canExtendReservation({
                status: 'cancelled',
                can_extend: false,
                extension_eligibility: null,
                extensions: [],
            }),
            false,
        );

        const pendingExt = {
            id: 10,
            extension_reference: 'EXT-20261205-TEST',
            sequence_number: 1,
            status: 'awaiting_payment' as const,
            status_label: 'Awaiting Payment',
            status_semantic: 'warning',
            duration_type: 'daily' as const,
            duration_label: 'Daily Stay (+1 day)',
            duration_quantity: 1,
            additional_days: 1,
            previous_checkout_date: '2026-12-10',
            new_checkout_date: '2026-12-11',
            unit_rate_paise: 80000,
            total_amount_paise: 80000,
            currency_code: 'INR',
            is_awaiting_payment: true,
            is_confirmed: false,
            requires_reconciliation: false,
            can_pay: true,
            can_cancel: true,
        };

        assert.equal(
            getActivePendingExtension({ extensions: [pendingExt] })
                ?.extension_reference,
            'EXT-20261205-TEST',
        );
        assert.equal(
            getReconciliationExtensions({ extensions: [pendingExt] }).length,
            0,
        );
        assert.equal(
            formatExtensionCheckoutNote({
                is_extended: true,
                check_out_date: '2026-12-17',
                original_checkout_date: '2026-12-10',
                confirmed_extension_days: 7,
            }),
            'Extended +7 days · Original: 2026-12-10',
        );
    });

    it('wires CustomerApi and Customer Booking detail screen to authoritative stay extension endpoints', () => {
        const customerApi = readMobileFile('src/api/customer.ts');
        const customerDetail = readMobileFile(
            'app/(customer)/bookings/[reference].tsx',
        );

        assert.match(customerApi, /getExtensionOptions:/);
        assert.match(customerApi, /createStayExtension:/);
        assert.match(customerApi, /initiateExtensionPayment:/);
        assert.match(customerApi, /verifyExtensionPayment:/);
        assert.match(customerApi, /getExtensionPaymentStatus:/);
        assert.match(customerApi, /cancelStayExtension:/);

        assert.match(customerDetail, /Extend Stay Instantly/);
        assert.match(customerDetail, /CustomerApi\.getExtensionOptions/);
        assert.match(customerDetail, /CustomerApi\.createStayExtension/);
        assert.match(customerDetail, /CustomerApi\.verifyExtensionPayment/);
        assert.match(customerDetail, /CustomerApi\.cancelStayExtension/);
        assert.match(
            customerDetail,
            /Your current accommodation is not available for the selected extension period\. Your existing booking remains unchanged\./,
        );
    });

    it('renders read-only stay extension visibility on Partner screens without approval controls', () => {
        const partnerList = readMobileFile(
            'app/(partner)/reservations/index.tsx',
        );
        const partnerDetail = readMobileFile(
            'app/(partner)/reservations/[reference].tsx',
        ).replace(/\s+/g, ' ');

        assert.match(partnerList, /Extended \+/);
        assert.match(partnerDetail, /Instant Stay Extensions/);
        assert.match(partnerDetail, /no partner approval is required/);
        assert.doesNotMatch(partnerDetail, /approveExtension/i);
        assert.doesNotMatch(partnerDetail, /rejectExtension/i);
    });
});
