import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { SecureTokenStorage } from '../src/auth/SecureTokenStorage.ts';
import { validatePushDeepLinkPayload } from '../src/utils/deepLinkValidation.ts';
import { resolveDeepLinkPath } from '../src/utils/deepLinkRouting.ts';
import { CashfreePaymentService } from '../src/payments/CashfreeService.ts';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const mobileRoot = path.resolve(__dirname, '..');

function createMemoryStorage() {
    const store = new Map<string, string>();
    return {
        store,
        engine: {
            async getItemAsync(key: string) {
                return store.get(key) ?? null;
            },
            async setItemAsync(key: string, value: string) {
                store.set(key, value);
            },
            async deleteItemAsync(key: string) {
                store.delete(key);
            },
        },
    };
}

describe('CG-09 Mobile Reliability, Push & Payment Recovery Hardening', () => {
    it('keeps device installation ID persistent across logout clearActiveSession cycles', async () => {
        const mem = createMemoryStorage();
        SecureTokenStorage.setStorageEngineForTesting(mem.engine);
        try {
            const firstId = await SecureTokenStorage.getInstallationId();
            assert.ok(firstId.startsWith('inst_'));

            await SecureTokenStorage.setActiveSession('tok-1', 'customer');
            await SecureTokenStorage.clearActiveSession();

            const afterLogoutId = await SecureTokenStorage.getInstallationId();
            assert.equal(afterLogoutId, firstId);
        } finally {
            SecureTokenStorage.setStorageEngineForTesting(null);
        }
    });

    it('persists active payment continuation state cleanly and clears terminal/expired entries', async () => {
        const mem = createMemoryStorage();
        SecureTokenStorage.setStorageEngineForTesting(mem.engine);
        try {
            await SecureTokenStorage.setActivePaymentContinuation({
                bookingReference: 'TIJ-RES-900',
                orderId: 'order_abc123',
                startedAt: Date.now(),
            });

            const active =
                await SecureTokenStorage.getActivePaymentContinuation();
            assert.equal(active?.bookingReference, 'TIJ-RES-900');
            assert.equal(active?.orderId, 'order_abc123');

            await SecureTokenStorage.clearActivePaymentContinuation();
            assert.equal(
                await SecureTokenStorage.getActivePaymentContinuation(),
                null,
            );

            // Stale (>30m) continuation auto-expires
            await SecureTokenStorage.setActivePaymentContinuation({
                bookingReference: 'TIJ-RES-STALE',
                startedAt: Date.now() - 31 * 60 * 1000,
            });
            assert.equal(
                await SecureTokenStorage.getActivePaymentContinuation(),
                null,
            );
        } finally {
            SecureTokenStorage.setStorageEngineForTesting(null);
        }
    });

    it('queues and reconciles offline device unregister requests', async () => {
        const mem = createMemoryStorage();
        SecureTokenStorage.setStorageEngineForTesting(mem.engine);
        try {
            await SecureTokenStorage.recordPendingDeviceUnregister({
                accountType: 'partner',
                installationId: 'inst-offline-9',
                token: 'tok-offline-9',
                recordedAt: Date.now(),
            });

            const calls: { endpoint: string; method: string; auth: string }[] =
                [];
            const requester = async (
                endpoint: string,
                options: { method: string; headers: Record<string, string> },
            ) => {
                calls.push({
                    endpoint,
                    method: options.method,
                    auth: options.headers.Authorization,
                });
                return { success: true };
            };

            const pending =
                await SecureTokenStorage.getPendingDeviceUnregister();
            assert.ok(pending);
            const endpoint =
                pending.accountType === 'customer'
                    ? `customer/devices/unregister?device_installation_id=${encodeURIComponent(pending.installationId)}`
                    : `owner/devices/unregister?device_installation_id=${encodeURIComponent(pending.installationId)}`;
            await requester(endpoint, {
                method: 'DELETE',
                headers: {
                    Authorization: `Bearer ${pending.token}`,
                },
            });
            await SecureTokenStorage.clearPendingDeviceUnregister();

            assert.equal(calls.length, 1);
            assert.equal(calls[0].method, 'DELETE');
            assert.ok(
                calls[0].endpoint.includes(
                    'owner/devices/unregister?device_installation_id=inst-offline-9',
                ),
            );
            assert.equal(
                await SecureTokenStorage.getPendingDeviceUnregister(),
                null,
            );
        } finally {
            SecureTokenStorage.setStorageEngineForTesting(null);
        }
    });

    it('preserves intended destination on blocked notification deep links and maps newly added paths', () => {
        const guestBooking = validatePushDeepLinkPayload(
            { url: 'https://malonstays.com/reservations/MLN-DL-1' },
            null,
        );
        assert.equal(guestBooking.allowed, false);
        assert.equal(guestBooking.targetRoute, '/(auth)/customer-login');
        assert.equal(
            guestBooking.intendedRoute,
            '/(customer)/bookings/MLN-DL-1',
        );

        const wrongRoleOwner = validatePushDeepLinkPayload(
            { action_url: 'https://malonstays.com/owner/settlements/SET-22' },
            'customer',
        );
        assert.equal(wrongRoleOwner.allowed, false);
        assert.equal(wrongRoleOwner.targetRoute, '/(auth)/owner-login');
        assert.equal(
            wrongRoleOwner.intendedRoute,
            '/(partner)/settlements/SET-22',
        );

        assert.equal(
            resolveDeepLinkPath(
                'https://malonstays.com/reservations/MLN-9/review',
            ),
            '/(customer)/bookings/MLN-9?review=1',
        );
        assert.equal(
            resolveDeepLinkPath('https://malonstays.com/owner/properties'),
            '/(partner)/properties',
        );
        assert.equal(
            resolveDeepLinkPath('https://malonstays.com/settings/security'),
            '/(customer)/profile/security',
        );
    });

    it('passes backend theme color and Cashfree session into native Cashfree checkout options', async () => {
        let capturedParams: Record<string, unknown> | null = null;
        CashfreePaymentService.setNativeModuleForTesting({
            async startCheckout(params) {
                capturedParams = params as unknown as Record<string, unknown>;
                return {
                    order_id: params.orderId,
                };
            },
        });
        try {
            await CashfreePaymentService.openCheckout(
                {
                    gateway: 'cashfree',
                    mode: 'sandbox',
                    order_id: 'mln_ord_cg09_1',
                    payment_session_id: 'session_cg09_1',
                    amount_minor: 150000,
                    currency: 'INR',
                    business_name: 'MalonStays',
                    description: 'Test Reservation',
                    booking_reference: 'MLN-CF-1',
                    payment_deadline_at: new Date().toISOString(),
                    theme: { color: '#2E2A26' },
                    notes: { booking_reference: 'MLN-CF-1' },
                },
                {
                    name: 'Asha',
                    email: 'asha@example.test',
                    phone: '9876543210',
                },
            );

            assert.ok(capturedParams);
            assert.equal((capturedParams as any).orderId, 'mln_ord_cg09_1');
            assert.equal(
                (capturedParams as any).paymentSessionId,
                'session_cg09_1',
            );
            assert.equal((capturedParams as any).environment, 'SANDBOX');
            assert.equal(
                (capturedParams as any).theme.navigationBarBackgroundColor,
                '#2E2A26',
            );
        } finally {
            CashfreePaymentService.setNativeModuleForTesting(undefined);
        }
    });

    it('verifies store compliance metadata in app.json and partner property upload field contracts', () => {
        const appJson = JSON.parse(
            fs.readFileSync(path.join(mobileRoot, 'app.json'), 'utf8'),
        );
        assert.equal(
            appJson.expo.ios.infoPlist.NSLocationWhenInUseUsageDescription,
            undefined,
        );
        const imagePickerPlugin = appJson.expo.plugins.find(
            (p: unknown) => Array.isArray(p) && p[0] === 'expo-image-picker',
        );
        assert.equal(imagePickerPlugin?.[1]?.microphonePermission, false);

        const dataPrefixes =
            appJson.expo.android.intentFilters[0]?.data?.map(
                (entry: { pathPrefix: string }) => entry.pathPrefix,
            ) ?? [];
        for (const expectedPrefix of [
            '/r',
            '/my-support',
            '/support-tickets',
            '/rewards',
            '/settings',
        ]) {
            assert.ok(
                dataPrefixes.includes(expectedPrefix),
                `Missing Android App Link pathPrefix: ${expectedPrefix}`,
            );
        }

        const partnerEditSource = fs.readFileSync(
            path.join(mobileRoot, 'app/(partner)/properties/[id]/edit.tsx'),
            'utf8',
        );
        assert.ok(partnerEditSource.includes("formData.append('document'"));
        assert.ok(partnerEditSource.includes('property_address_proof'));
        assert.ok(partnerEditSource.includes('ownership_or_lease_proof'));
        assert.ok(partnerEditSource.includes('contact_person_name:'));
        assert.ok(
            partnerEditSource.includes('description: description.trim()'),
        );
    });
});
