import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    MALON_MOBILE_MASCOT_ASSETS,
    isVerifiedMobileBookingMascotEligible,
    resolveMobileBookingLifecycleMascot,
    resolveMobileMascot,
} from '../src/config/mascotAssets.ts';

const MOBILE_ROOT = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '..',
);

function readPngDimensions(filePath: string): { width: number; height: number } {
    const buf = fs.readFileSync(filePath);
    assert.equal(buf.toString('hex', 0, 8), '89504e470d0a1a0a', `Expected valid PNG header at ${filePath}`);
    return {
        width: buf.readUInt32BE(16),
        height: buf.readUInt32BE(20),
    };
}

describe('MalonStays Mobile Mascot Assets & Placement Guards', () => {
    it('resolves every registered mobile mascot entry to an existing PNG with exact matching dimensions', () => {
        const specs = Object.values(MALON_MOBILE_MASCOT_ASSETS);
        assert.equal(specs.length, 20);

        const seenIds = new Set<string>();
        for (const spec of specs) {
            assert.equal(seenIds.has(spec.id), false, `Duplicate ID: ${spec.id}`);
            seenIds.add(spec.id);

            assert.ok(spec.defaultAlt.trim().length > 10);
            assert.ok(spec.context.trim().length > 5);
            assert.ok(
                spec.assetRelPath.startsWith('assets/mascot/') &&
                    spec.assetRelPath.endsWith('.png'),
            );

            const fullPath = path.join(MOBILE_ROOT, spec.assetRelPath);
            assert.equal(fs.existsSync(fullPath), true, `Missing asset file: ${fullPath}`);

            const dims = readPngDimensions(fullPath);
            assert.equal(dims.width, spec.width, `Width mismatch for ${spec.id}`);
            assert.equal(dims.height, spec.height, `Height mismatch for ${spec.id}`);
        }
    });

    it('gracefully resolves valid IDs and falls back safely for unknown mascot variants', () => {
        assert.equal(resolveMobileMascot('welcome').id, 'welcome');
        assert.equal(resolveMobileMascot('booking-confirmed').id, 'booking-confirmed');
        assert.equal(resolveMobileMascot('unknown-key-123').id, 'error-not-found');
        assert.equal(resolveMobileMascot('').id, 'error-not-found');
        assert.equal(resolveMobileMascot(null).id, 'error-not-found');
    });

    it('restricts celebratory booking mascot strictly to verified confirmed reservations', () => {
        assert.equal(isVerifiedMobileBookingMascotEligible('confirmed'), true);
        assert.equal(isVerifiedMobileBookingMascotEligible(' CONFIRMED '), true);

        for (const nonConfirmed of [
            'awaiting_payment',
            'pending',
            'failed',
            'cancelled',
            'expired',
            'refund_pending',
            '',
            null,
            undefined,
        ]) {
            assert.equal(
                isVerifiedMobileBookingMascotEligible(nonConfirmed),
                false,
                `Expected false for non-confirmed status: ${String(nonConfirmed)}`,
            );
        }
    });

    it('differentiates booking confirmation, upcoming, checked-in, completed, and excluded states', () => {
        assert.equal(
            resolveMobileBookingLifecycleMascot({
                status: 'confirmed',
                justConfirmed: true,
            }),
            'booking-confirmed',
        );
        assert.equal(
            resolveMobileBookingLifecycleMascot({
                status: 'confirmed',
                justConfirmed: false,
            }),
            'booking-upcoming',
        );
        assert.equal(
            resolveMobileBookingLifecycleMascot({
                status: 'confirmed',
                isCheckedIn: true,
                fulfillmentStatus: 'checked_in',
            }),
            'stay-checked-in',
        );
        assert.equal(
            resolveMobileBookingLifecycleMascot({
                status: 'confirmed',
                isCheckedOut: true,
                fulfillmentStatus: 'checked_out',
            }),
            'stay-completed',
        );
        assert.equal(
            resolveMobileBookingLifecycleMascot({
                status: 'confirmed',
                isNoShow: true,
            }),
            null,
        );
        assert.equal(
            resolveMobileBookingLifecycleMascot({
                status: 'confirmed',
                requiresRefundReview: true,
            }),
            null,
        );
        assert.equal(
            resolveMobileBookingLifecycleMascot({
                status: 'cancelled',
            }),
            null,
        );
    });

    it('integrates mobile mascot placements cleanly across customer and partner empty/guide states', () => {
        const expectedVariants: Array<[string, string]> = [
            ['app/(customer)/notifications/index.tsx', 'notifications-clear'],
            ['app/(customer)/reviews/index.tsx', 'reviews-empty'],
            ['app/(customer)/rewards/coupons.tsx', 'referral-star'],
            ['app/(customer)/rewards/referrals.tsx', 'referral-star'],
            ['app/(customer)/support/tickets.tsx', 'customer-support'],
            ['app/(customer)/profile/kyc.tsx', 'security-shield'],
            ['app/(customer)/profile/security.tsx', 'security-shield'],
            ['app/(partner)/reservations/index.tsx', 'partner-checkin'],
            ['app/(partner)/reviews/index.tsx', 'reviews-empty'],
            ['app/(partner)/notifications/index.tsx', 'notifications-clear'],
            ['app/(partner)/cases/index.tsx', 'customer-support'],
            ['app/(partner)/dashboard.tsx', 'partner-checkin'],
        ];

        for (const [relPath, variant] of expectedVariants) {
            const content = fs.readFileSync(path.join(MOBILE_ROOT, relPath), 'utf8');
            assert.ok(content.includes(variant), `Expected ${variant} in ${relPath}`);
            assert.ok(
                content.includes('MascotIllustration') ||
                    content.includes('ExceptionalState'),
                `Expected mascot component usage in ${relPath}`,
            );
        }
    });

    it('enforces reduced motion handling and decorative vs informative accessibility in MascotIllustration', () => {
        const componentSrc = fs.readFileSync(
            path.join(MOBILE_ROOT, 'src/components/brand/MascotIllustration.tsx'),
            'utf8',
        );
        assert.ok(componentSrc.includes('isReduceMotionEnabled'));
        assert.ok(componentSrc.includes('accessibilityElementsHidden'));
        assert.ok(componentSrc.includes('importantForAccessibility'));
        assert.ok(componentSrc.includes('accessibilityLabel'));
        assert.ok(componentSrc.includes('MOBILE_MASCOT_SOURCES'));
    });
});
