import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    formatPropertyDistance,
    resolveStartingPrice,
    validateStayDates,
} from '../src/utils/discovery.ts';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

describe('CG-04 Mobile Discovery Helpers & Contract Fixes', () => {
    it('resolves starting price across monthly, weekly, and daily tiers without ever formatting zero', () => {
        assert.deepEqual(
            resolveStartingPrice({
                starting_price_monthly_paise: 850000,
                starting_price_weekly_paise: 250000,
                starting_price_daily_paise: 50000,
            }),
            {
                paise: 850000,
                amountRupees: 8500,
                formatted: '₹8,500',
                unit: 'month',
            },
        );

        assert.deepEqual(
            resolveStartingPrice({
                starting_price_monthly_paise: null,
                starting_price_weekly_paise: 240000,
                starting_price_daily_paise: 45000,
            }),
            {
                paise: 240000,
                amountRupees: 2400,
                formatted: '₹2,400',
                unit: 'week',
            },
        );

        assert.deepEqual(
            resolveStartingPrice({
                starting_price_monthly_paise: 0,
                starting_price_weekly_paise: null,
                starting_price_daily_paise: 59900,
            }),
            {
                paise: 59900,
                amountRupees: 599,
                formatted: '₹599',
                unit: 'day',
            },
        );

        assert.equal(
            resolveStartingPrice({
                starting_price_monthly_paise: 0,
                starting_price_weekly_paise: 0,
                starting_price_daily_paise: 0,
            }),
            null,
        );
    });

    it('formats distance_label and preserves 0 km values cleanly', () => {
        assert.equal(
            formatPropertyDistance({
                distance_label: '1.4 km away',
                distance_km: 1.4,
            }),
            '1.4 km away',
        );
        assert.equal(
            formatPropertyDistance({ distance_label: null, distance_km: 0 }),
            '0 km',
        );
        assert.equal(
            formatPropertyDistance({ distance_label: null, distance_km: null }),
            null,
        );
    });

    it('validates stay dates before submitting filter requests', () => {
        assert.equal(validateStayDates('', '', '2026-12-04'), null);
        assert.match(
            validateStayDates('2026-12-10', '', '2026-12-04') ?? '',
            /both/i,
        );
        assert.match(
            validateStayDates('2026-02-30', '2026-03-02', '2026-12-04') ?? '',
            /YYYY-MM-DD/,
        );
        assert.match(
            validateStayDates('2026-12-01', '2026-12-05', '2026-12-04') ?? '',
            /today or later/i,
        );
        assert.match(
            validateStayDates('2026-12-10', '2026-12-10', '2026-12-04') ?? '',
            /after/i,
        );
        assert.equal(
            validateStayDates('2026-12-10', '2026-12-15', '2026-12-04'),
            null,
        );
    });

    it('uses Reserve & Pay instant-booking CTA and LocationAutocomplete contract fields', () => {
        const createBookingSource = fs.readFileSync(
            path.resolve(__dirname, '../app/(customer)/bookings/create.tsx'),
            'utf8',
        );
        assert.equal(
            createBookingSource.includes('Request Reservation'),
            false,
        );
        assert.equal(createBookingSource.includes('Reserve & Pay'), true);

        const typesSource = fs.readFileSync(
            path.resolve(__dirname, '../src/api/types.ts'),
            'utf8',
        );
        assert.match(typesSource, /secondary_text\?:\s*string/);
        assert.match(typesSource, /label\?:\s*string/);
        assert.match(typesSource, /city_slug\?:\s*string/);
    });
});
