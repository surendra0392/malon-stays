import { afterEach, beforeEach, describe, it } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import {
    SecureTokenStorage,
    type StorageEngine,
} from '../src/auth/SecureTokenStorage.ts';
import {
    CashfreePaymentService,
    classifyCashfreeError,
} from '../src/payments/CashfreeService.ts';

const require = createRequire(import.meta.url);

const memoryStore: Record<string, string> = {};
const memoryEngine: StorageEngine = {
    getItemAsync: async (key) => memoryStore[key] ?? null,
    setItemAsync: async (key, value) => {
        memoryStore[key] = value;
    },
    deleteItemAsync: async (key) => {
        delete memoryStore[key];
    },
};

function clearMemoryStore(): void {
    for (const key of Object.keys(memoryStore)) {
        delete memoryStore[key];
    }
}

describe('MALON-06A Cashfree Mobile Corrective Verification & Expo Plugin Tests', () => {
    const originalFetch = globalThis.fetch;

    beforeEach(async () => {
        clearMemoryStore();
        SecureTokenStorage.setStorageEngineForTesting(memoryEngine);
        await SecureTokenStorage.setActiveSession(
            'mobile-sanctum-token-cf-06a',
            'customer',
        );
    });

    afterEach(async () => {
        globalThis.fetch = originalFetch;
        CashfreePaymentService.setNativeModuleForTesting(undefined);
        await SecureTokenStorage.clearActiveSession();
        clearMemoryStore();
    });

    it('defers gracefully when native Cashfree SDK is unavailable (Expo Go / Web)', async () => {
        CashfreePaymentService.setNativeModuleForTesting(null);
        let networkCalled = false;
        globalThis.fetch = (async () => {
            networkCalled = true;
            return new Response('{}', { status: 200 });
        }) as typeof fetch;

        const result = await CashfreePaymentService.checkout('MLN-2026-0001', {
            name: 'Asha Rao',
            email: 'asha@example.test',
        });

        assert.equal(result.success, false);
        assert.equal(result.deferred, true);
        assert.equal(networkCalled, false);
    });

    it('fails closed when server initiatePayment omits payment_session_id', async () => {
        let sdkInvoked = false;
        CashfreePaymentService.setNativeModuleForTesting({
            startCheckout: async () => {
                sdkInvoked = true;
                return { order_id: 'mln_ord_never' };
            },
        });

        globalThis.fetch = (async () =>
            new Response(
                JSON.stringify({
                    success: true,
                    data: {
                        provider: 'cashfree',
                        order_id: 'mln_ord_incomplete',
                        payment_session_id: '',
                        amount_minor: 250000,
                        currency: 'INR',
                        mode: 'sandbox',
                        reservation_reference: 'MLN-2026-0002',
                    },
                }),
                {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                },
            )) as typeof fetch;

        const result = await CashfreePaymentService.checkout('MLN-2026-0002', {
            name: 'Asha Rao',
            email: 'asha@example.test',
        });

        assert.equal(result.success, false);
        assert.equal(sdkInvoked, false);
        assert.match(result.error ?? '', /session could not be created/i);
    });

    it('never confirms reservation from SDK return alone when backend verifyPayment rejects', async () => {
        const calls: string[] = [];
        CashfreePaymentService.setNativeModuleForTesting({
            startCheckout: async (params) => {
                assert.equal(params.environment, 'SANDBOX');
                assert.equal(params.orderId, 'mln_ord_cf_06a_1');
                assert.equal(params.paymentSessionId, 'session_cf_06a_secret');
                assert.equal(
                    params.theme.navigationBarBackgroundColor,
                    '#2E2A26',
                );
                assert.equal(params.theme.backgroundColor, '#F9F6F1');
                return { order_id: params.orderId };
            },
        });

        globalThis.fetch = (async (input: RequestInfo | URL) => {
            const url = String(input);
            calls.push(url);
            if (url.endsWith('/payment/initiate')) {
                return new Response(
                    JSON.stringify({
                        success: true,
                        data: {
                            provider: 'cashfree',
                            order_id: 'mln_ord_cf_06a_1',
                            payment_session_id: 'session_cf_06a_secret',
                            amount_minor: 350000,
                            currency: 'INR',
                            mode: 'sandbox',
                            reservation_reference: 'MLN-2026-0003',
                            theme: { color: '#2E2A26' },
                        },
                    }),
                    {
                        status: 200,
                        headers: { 'Content-Type': 'application/json' },
                    },
                );
            }

            if (url.endsWith('/payment/verify')) {
                return new Response(
                    JSON.stringify({
                        success: false,
                        message:
                            'Payment amount mismatch detected against server order.',
                        error_code: 'PAYMENT_VERIFICATION_FAILED',
                    }),
                    {
                        status: 422,
                        headers: { 'Content-Type': 'application/json' },
                    },
                );
            }

            throw new Error(`Unexpected endpoint: ${url}`);
        }) as typeof fetch;

        const result = await CashfreePaymentService.checkout('MLN-2026-0003', {
            name: 'Asha Rao',
            email: 'asha@example.test',
        });

        assert.equal(calls.length, 2);
        assert.equal(result.success, false);
        assert.equal(result.reservation, undefined);
        assert.match(result.error ?? '', /amount mismatch/i);
    });

    it('completes full checkout and sends authoritative order_id and idempotency header on verifyPayment', async () => {
        const requests: Array<{
            url: string;
            headers: Record<string, string>;
            body?: string;
        }> = [];

        CashfreePaymentService.setNativeModuleForTesting({
            startCheckout: async (params) => {
                assert.equal(params.environment, 'PRODUCTION');
                return { order_id: params.orderId };
            },
        });

        globalThis.fetch = (async (
            input: RequestInfo | URL,
            init?: RequestInit,
        ) => {
            const url = String(input);
            const headers = (init?.headers as Record<string, string>) || {};
            requests.push({
                url,
                headers,
                body:
                    typeof init?.body === 'string' ? init.body : undefined,
            });

            if (url.endsWith('/payment/initiate')) {
                return new Response(
                    JSON.stringify({
                        success: true,
                        data: {
                            provider: 'cashfree',
                            order_id: 'mln_ord_cf_06a_2',
                            payment_session_id: 'session_cf_06a_live_test',
                            amount_minor: 500000,
                            currency: 'INR',
                            mode: 'production',
                            reservation_reference: 'MLN-2026-0004',
                        },
                    }),
                    {
                        status: 200,
                        headers: { 'Content-Type': 'application/json' },
                    },
                );
            }

            if (url.endsWith('/payment/verify')) {
                return new Response(
                    JSON.stringify({
                        success: true,
                        data: {
                            id: 88,
                            reference: 'MLN-2026-0004',
                            status: 'confirmed',
                            total_amount_minor: 500000,
                        },
                    }),
                    {
                        status: 200,
                        headers: { 'Content-Type': 'application/json' },
                    },
                );
            }

            throw new Error(`Unexpected endpoint: ${url}`);
        }) as typeof fetch;

        const result = await CashfreePaymentService.checkout('MLN-2026-0004', {
            name: 'Asha Rao',
            email: 'asha@example.test',
        });

        assert.equal(result.success, true);
        assert.equal(result.reservation?.status, 'confirmed');
        assert.equal(requests.length, 2);
        assert.match(requests[0].url, /\/customer\/reservations\/MLN-2026-0004\/payment\/initiate$/);
        assert.match(requests[1].url, /\/customer\/reservations\/MLN-2026-0004\/payment\/verify$/);
        assert.equal(
            requests[1].headers['Idempotency-Key'],
            'pay_MLN-2026-0004_mln_ord_cf_06a_2',
        );
        assert.deepEqual(JSON.parse(requests[1].body ?? '{}'), {
            order_id: 'mln_ord_cf_06a_2',
        });
    });

    it('classifies Android and iOS checkout cancellations cleanly without masking gateway failures', async () => {
        for (const err of [
            { code: 'action_cancelled' },
            { code: 'user_cancelled' },
            { status: 'USER_DROPPED' },
            { description: 'User canceled payment sheet' },
        ]) {
            const c = classifyCashfreeError(err);
            assert.equal(c.cancelled, true);
            assert.match(c.message, /cancelled before completion/i);
        }

        const gatewayErr = classifyCashfreeError({
            code: 'PG_BANK_TIMEOUT',
            description: 'Acquiring bank did not respond in time.',
        });
        assert.equal(gatewayErr.cancelled, false);
        assert.equal(
            gatewayErr.message,
            'Acquiring bank did not respond in time.',
        );

        CashfreePaymentService.setNativeModuleForTesting({
            startCheckout: async () => {
                throw { status: 'CANCELLED', message: 'Dismissed by guest' };
            },
        });
        globalThis.fetch = (async () =>
            new Response(
                JSON.stringify({
                    success: true,
                    data: {
                        provider: 'cashfree',
                        order_id: 'mln_ord_cancel_1',
                        payment_session_id: 'session_cancel_1',
                        amount_minor: 150000,
                        currency: 'INR',
                        mode: 'sandbox',
                        reservation_reference: 'MLN-2026-0005',
                    },
                }),
                {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                },
            )) as typeof fetch;

        const res = await CashfreePaymentService.checkout('MLN-2026-0005', {
            name: 'Asha Rao',
            email: 'asha@example.test',
        });
        assert.equal(res.success, false);
        assert.equal(res.cancelled, true);
    });

    it('supports foreground/restart recovery via reconcile -> GET payment/status', async () => {
        let requestedUrl = '';
        let authHeader = '';
        globalThis.fetch = (async (
            input: RequestInfo | URL,
            init?: RequestInit,
        ) => {
            requestedUrl = String(input);
            authHeader =
                ((init?.headers as Record<string, string>) || {})
                    .Authorization ?? '';
            return new Response(
                JSON.stringify({
                    success: true,
                    data: {
                        reservation_status: 'confirmed',
                        payment_status: 'captured',
                    },
                }),
                {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                },
            );
        }) as typeof fetch;

        const statusRes = await CashfreePaymentService.reconcile(
            'MLN-2026-0006',
        );
        assert.match(
            requestedUrl,
            /\/customer\/reservations\/MLN-2026-0006\/payment\/status$/,
        );
        assert.equal(authHeader, 'Bearer mobile-sanctum-token-cf-06a');
        assert.equal(statusRes.data.payment_status, 'captured');
    });

    it('verifies withCashfreeConfig Expo plugin injects Android/iOS UPI schemes and ProGuard rules idempotently', async () => {
        const pluginPath = path.resolve(
            import.meta.dirname,
            '../plugins/withCashfreeConfig.cjs',
        );
        const appJsonPath = path.resolve(
            import.meta.dirname,
            '../app.json',
        );
        const withCashfreeConfig = require(pluginPath);
        const appJson = JSON.parse(fs.readFileSync(appJsonPath, 'utf8'));

        assert.ok(
            Array.isArray(appJson.expo.plugins) &&
                appJson.expo.plugins.includes('./plugins/withCashfreeConfig.cjs'),
            'app.json must register ./plugins/withCashfreeConfig.cjs',
        );
        assert.ok(
            !JSON.stringify(appJson).toLowerCase().includes('razorpay'),
            'app.json must not retain Razorpay config',
        );

        const initialConfig = {
            name: 'MalonStays',
            slug: 'malonstays',
            mods: {},
        };

        const modded = withCashfreeConfig(initialConfig);
        assert.ok(modded.mods?.ios?.infoPlist);
        assert.ok(modded.mods?.android?.manifest);
        assert.ok(modded.mods?.android?.dangerous);

        const iosResult = await modded.mods.ios.infoPlist({
            modResults: { LSApplicationQueriesSchemes: ['mailto'] },
        });
        const schemes = iosResult.modResults.LSApplicationQueriesSchemes;
        for (const scheme of [
            'tez',
            'phonepe',
            'paytmmp',
            'credpay',
            'bhim',
            'upi',
        ]) {
            assert.ok(schemes.includes(scheme), `Missing iOS scheme ${scheme}`);
        }
        // Idempotency on second pass
        const iosSecond = await modded.mods.ios.infoPlist({
            modResults: iosResult.modResults,
        });
        assert.equal(
            iosSecond.modResults.LSApplicationQueriesSchemes.filter(
                (s: string) => s === 'tez',
            ).length,
            1,
        );

        const androidManifestInput = {
            modResults: {
                manifest: {},
            },
        };
        const manifestResult =
            await modded.mods.android.manifest(androidManifestInput);
        const queries = manifestResult.modResults.manifest.queries?.[0];
        const pkgNames = (queries?.package ?? []).map(
            (entry: { $?: Record<string, string> }) => entry?.$?.['android:name'],
        );
        for (const expectedPkg of [
            'com.google.android.apps.nbu.paisa.user',
            'com.phonepe.app',
            'net.one97.paytm',
            'in.org.npci.upiapp',
            'in.amazon.mShop.android.shopping',
            'com.dreamplug.androidapp',
        ]) {
            assert.ok(
                pkgNames.includes(expectedPkg),
                `Missing Android UPI package query ${expectedPkg}`,
            );
        }

        // Idempotency on second pass of Android manifest mod
        const firstPkgCount = queries.package.length;
        const manifestSecond =
            await modded.mods.android.manifest(manifestResult);
        assert.equal(
            manifestSecond.modResults.manifest.queries[0].package.length,
            firstPkgCount,
        );

        // Verify ProGuard mod injects Cashfree keep rules idempotently
        const tmpAndroidRoot = fs.mkdtempSync(
            path.join(require('node:os').tmpdir(), 'cf_proguard_'),
        );
        try {
            const appDir = path.join(tmpAndroidRoot, 'app');
            fs.mkdirSync(appDir, { recursive: true });
            const proguardFile = path.join(appDir, 'proguard-rules.pro');
            fs.writeFileSync(proguardFile, '# base rules\n', 'utf8');

            await modded.mods.android.dangerous({
                modRequest: { platformProjectRoot: tmpAndroidRoot },
            });
            const afterFirst = fs.readFileSync(proguardFile, 'utf8');
            assert.match(afterFirst, /-keep class com\.cashfree\.\*\*/);

            await modded.mods.android.dangerous({
                modRequest: { platformProjectRoot: tmpAndroidRoot },
            });
            const afterSecond = fs.readFileSync(proguardFile, 'utf8');
            assert.equal(afterSecond, afterFirst);
        } finally {
            fs.rmSync(tmpAndroidRoot, { recursive: true, force: true });
        }
    });
});
