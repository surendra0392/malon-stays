import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const MOBILE_ROOT = path.resolve(__dirname, '..');

function readMobileFile(relativePath: string): string {
    return fs.readFileSync(path.join(MOBILE_ROOT, relativePath), 'utf8');
}

describe('CG-07 Mobile Partner Analytics, Financial & Operations Parity', () => {
    it('supports filtered analytics and settlement queries in OwnerApi', () => {
        const ownerApi = readMobileFile('src/api/owner.ts');
        const types = readMobileFile('src/api/types.ts');

        assert.match(ownerApi, /\bgetDashboard:\s*\(/);
        assert.match(ownerApi, /range\?:\s*string/);
        assert.match(ownerApi, /property_id\?:\s*number/);
        assert.match(ownerApi, /\bgetReservations:\s*\(/);
        assert.match(ownerApi, /\bgetFinancialSummary:\s*\(/);
        assert.match(ownerApi, /\bgetSettlements:\s*\(/);

        assert.match(types, /export interface PartnerAnalyticsData/);
        assert.match(types, /booking_metrics:/);
        assert.match(types, /duration_mix:/);
        assert.match(types, /bank_account_masked\?:/);
    });

    it('renders period selector, property filter, trend bars, and clean palette on Partner Dashboard', () => {
        const dashboard = readMobileFile('app/(partner)/dashboard.tsx');

        assert.match(dashboard, /selectedRange/);
        assert.match(dashboard, /selectedPropertyId/);
        assert.match(dashboard, /Booking &amp; Revenue Trend/);
        assert.match(dashboard, /last_30_days/);
        assert.match(dashboard, /this_month/);
        assert.doesNotMatch(dashboard, /#7C3AED/i);

        // Preserve auth & empty-state static parity guards
        assert.match(dashboard, /ExceptionalState/);
        assert.match(dashboard, /useAuth/);
        assert.match(dashboard, /authState !== 'owner_authenticated'/);
        assert.match(dashboard, /Sign In as Partner/);
        assert.match(dashboard, /\/\(auth\)\/owner-login/);
    });

    it('upgrades Partner Settlements list and detail screens with full statuses, pagination, and bank destination', () => {
        const settlementsIndex = readMobileFile(
            'app/(partner)/settlements/index.tsx',
        );
        const settlementDetail = readMobileFile(
            'app/(partner)/settlements/[reference].tsx',
        );

        assert.match(settlementsIndex, /transfer_pending/);
        assert.match(settlementsIndex, /on_hold/);
        assert.match(settlementsIndex, /failed/);
        assert.match(settlementsIndex, /Load Older Statements/);
        assert.match(settlementsIndex, /Unable to Load Settlements/);

        assert.match(settlementDetail, /bank_account_masked/);
        assert.match(settlementDetail, /bank_ifsc/);
    });

    it('renders horizontal stage tabs in Partner Reservations and GST composition + edit lock in Financial Profile', () => {
        const reservations = readMobileFile(
            'app/(partner)/reservations/index.tsx',
        );
        const finProfile = readMobileFile(
            'app/(partner)/financial-profile/index.tsx',
        );

        assert.match(reservations, /<ScrollView[\s\S]*horizontal/);
        assert.match(finProfile, /case 'active':/);
        assert.match(finProfile, /isLockedForEditing/);
        assert.match(finProfile, /Composition Scheme/);
    });
});
