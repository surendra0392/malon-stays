import test from 'node:test';
import assert from 'node:assert/strict';
import { resolveDeepLinkPath } from '../src/utils/deepLinkRouting.ts';
import {
    getKycStatusPresentation,
    getSafeOwnerKycSummary,
    sanitiseReturnToRoute,
    shouldPromptCustomerKyc,
} from '../src/utils/customerKyc.ts';
import type { CustomerKycStatus } from '../src/api/types.ts';

test('resolveDeepLinkPath maps KYC callback deep links safely without forwarding query params', () => {
    assert.equal(
        resolveDeepLinkPath(
            'malonstays://kyc/callback?status=verified&token=spoofed',
        ),
        '/(customer)/profile/kyc?callback=1',
    );
    assert.equal(
        resolveDeepLinkPath(
            'https://malonstays.com/identity-verification/sandbox/callback?status=verified',
        ),
        '/(customer)/profile/kyc?callback=1',
    );
    assert.equal(
        resolveDeepLinkPath(
            'https://malonstays.com/identity-verification/decentro_digilocker/callback?attempt_reference=spoof&token=bad',
        ),
        '/(customer)/profile/kyc?callback=1',
    );
    assert.equal(
        resolveDeepLinkPath('https://malonstays.com/identity-verification'),
        '/(customer)/profile/kyc',
    );
    assert.equal(resolveDeepLinkPath('malonstays://kyc/../admin'), '/');
});

test('shouldPromptCustomerKyc detects structured CUSTOMER_KYC_REQUIRED backend responses', () => {
    assert.equal(
        shouldPromptCustomerKyc({ errorCode: 'CUSTOMER_KYC_REQUIRED' }),
        true,
    );
    assert.equal(
        shouldPromptCustomerKyc({ code: 'CUSTOMER_KYC_REQUIRED' }),
        true,
    );
    assert.equal(
        shouldPromptCustomerKyc({ errorCode: 'PAYMENT_FAILED' }),
        false,
    );
    assert.equal(shouldPromptCustomerKyc(null), false);
});

test('sanitiseReturnToRoute allows only safe internal customer booking/profile routes', () => {
    assert.equal(
        sanitiseReturnToRoute(
            '/(customer)/bookings/create?property_slug=test-stay&property_room_type_id=3',
        ),
        '/(customer)/bookings/create?property_slug=test-stay&property_room_type_id=3',
    );
    assert.equal(
        sanitiseReturnToRoute('/(customer)/bookings/MLN-2026-0001'),
        '/(customer)/bookings/MLN-2026-0001',
    );
    assert.equal(sanitiseReturnToRoute('https://evil.example.com'), null);
    assert.equal(sanitiseReturnToRoute('//evil.example.com/bookings'), null);
    assert.equal(sanitiseReturnToRoute('/(customer)/bookings/../admin'), null);
});

test('getKycStatusPresentation covers all 10 CustomerKycStatus states cleanly', () => {
    const statuses: CustomerKycStatus[] = [
        'not_started',
        'initiated',
        'in_progress',
        'pending_verification',
        'manual_review',
        'verified',
        'failed',
        'expired',
        'cancelled',
        'revoked',
    ];

    for (const status of statuses) {
        const result = getKycStatusPresentation(status);
        assert.ok(result.label.length > 0);
        assert.ok(result.description.length > 0);
    }
});

test('getSafeOwnerKycSummary minimizes payload and includes accompanying-guest scope note', () => {
    const verified = getSafeOwnerKycSummary({
        status: 'verified',
        status_label: 'Primary Guest Identity Verified',
        status_semantic: 'verified',
        is_verified: true,
        verified_at: '2026-12-04T00:00:00Z',
        verification_scope_note:
            'Applies only to the primary booking customer account. Accompanying guests remain subject to property check-in ID requirements.',
    });

    assert.equal(verified.verified, true);
    assert.equal(verified.label, 'Primary Guest Identity Verified');
    assert.equal(verified.verifiedAt, '2026-12-04T00:00:00Z');
    assert.match(verified.scopeNote, /Accompanying guests/i);

    const pending = getSafeOwnerKycSummary(null);
    assert.equal(pending.verified, false);
    assert.equal(pending.verifiedAt, null);
    assert.match(pending.scopeNote, /primary booking customer/i);
});
