import assert from 'node:assert/strict';
import { test } from 'node:test';
import { OtpApi } from '../src/api/otp.ts';
import { SecureTokenStorage } from '../src/auth/SecureTokenStorage.ts';

test('OTP requests keep registration, passwordless login and authenticated profile contracts separate', async (context) => {
    const temporaryStorage = new Map<string, string>();
    SecureTokenStorage.setStorageEngineForTesting({
        getItemAsync: async (key) => temporaryStorage.get(key) ?? null,
        setItemAsync: async (key, value) => {
            temporaryStorage.set(key, value);
        },
        deleteItemAsync: async (key) => {
            temporaryStorage.delete(key);
        },
    });

    const requests: { url: string; body: unknown; bearer: string | null }[] =
        [];
    context.mock.method(
        globalThis,
        'fetch',
        async (url: string, options: RequestInit) => {
            requests.push({
                url: new URL(url).pathname,
                body:
                    typeof options.body === 'string'
                        ? JSON.parse(options.body)
                        : null,
                bearer: new Headers(options.headers).get('Authorization'),
            });

            return Response.json({
                success: true,
                data: {
                    challenge_id: 'opaque-ref',
                    expires_in: 300,
                    resend_in: 60,
                },
            });
        },
    );

    const phone = '9876543210';
    const result = await OtpApi.requestLogin(phone);
    assert.equal(result.data.challenge_id, 'opaque-ref');
    await OtpApi.verifyRegistration(
        'partner',
        phone,
        result.data.challenge_id,
        '123456',
    );
    await SecureTokenStorage.setActiveSession('fixture-bearer', 'owner');
    await OtpApi.requestProfile('partner', 'change', phone, 'fixture-password');
    await OtpApi.verifyProfile(
        'partner',
        'change',
        'opaque-ref',
        '123456',
        phone,
    );

    assert.deepEqual(requests, [
        {
            url: '/api/v1/auth/customer/request-otp',
            body: { phone, purpose: 'customer_login' },
            bearer: null,
        },
        {
            url: '/api/v1/auth/owner/verify-otp',
            body: {
                phone,
                challenge_id: 'opaque-ref',
                code: '123456',
                purpose: 'partner_registration',
            },
            bearer: null,
        },
        {
            url: '/api/v1/owner/profile/phone/request-otp',
            body: {
                action: 'change',
                phone,
                current_password: 'fixture-password',
            },
            bearer: 'Bearer fixture-bearer',
        },
        {
            url: '/api/v1/owner/profile/phone/verify-otp',
            body: {
                action: 'change',
                phone,
                challenge_id: 'opaque-ref',
                code: '123456',
            },
            bearer: 'Bearer fixture-bearer',
        },
    ]);
});
