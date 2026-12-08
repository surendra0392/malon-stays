import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
    ApiClient,
    ApiError,
    resolveApiBaseUrl,
    setUnauthorizedHandler,
} from '../src/api/client.ts';
import {
    SecureTokenStorage,
    type StorageEngine,
} from '../src/auth/SecureTokenStorage.ts';

const mem: Record<string, string> = {};
const memoryEngine: StorageEngine = {
    getItemAsync: async (k) => mem[k] ?? null,
    setItemAsync: async (k, v) => {
        mem[k] = v;
    },
    deleteItemAsync: async (k) => {
        delete mem[k];
    },
};

describe('Behavioral Suite 1: ApiClient HTTP Lifecycle, FormData & Session Revocation', () => {
    it('attaches Bearer token and parses standard Laravel JSON envelope on 200 OK', async () => {
        SecureTokenStorage.setStorageEngineForTesting(memoryEngine);
        await SecureTokenStorage.setActiveSession(
            'test-sanctum-token-123',
            'customer',
        );
        const originalFetch = globalThis.fetch;
        let capturedHeaders: Record<string, string> = {};

        globalThis.fetch = (async (
            _input: RequestInfo | URL,
            init?: RequestInit,
        ) => {
            capturedHeaders = (init?.headers as Record<string, string>) || {};
            return new Response(
                JSON.stringify({
                    success: true,
                    message: 'Profile fetched',
                    data: {
                        id: 7,
                        name: 'Aarav Rao',
                        account_type: 'customer',
                    },
                }),
                {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                },
            );
        }) as typeof fetch;

        try {
            const res = await ApiClient.get<{
                success: boolean;
                data: { id: number; name: string };
            }>('customer/profile');
            assert.equal(res.data.id, 7);
            assert.equal(res.data.name, 'Aarav Rao');
            assert.equal(
                capturedHeaders.Authorization,
                'Bearer test-sanctum-token-123',
            );
            assert.equal(capturedHeaders.Accept, 'application/json');
        } finally {
            globalThis.fetch = originalFetch;
            await SecureTokenStorage.clearActiveSession();
        }
    });

    it('triggers unauthorizedHandler on HTTP 401 when authenticated', async () => {
        await SecureTokenStorage.setActiveSession(
            'expired-token-999',
            'customer',
        );
        const originalFetch = globalThis.fetch;
        let unauthorizedTriggered = false;

        setUnauthorizedHandler(() => {
            unauthorizedTriggered = true;
        });

        globalThis.fetch = (async () =>
            new Response(
                JSON.stringify({
                    success: false,
                    message: 'Unauthenticated.',
                    error_code: 'UNAUTHENTICATED',
                }),
                {
                    status: 401,
                    headers: { 'Content-Type': 'application/json' },
                },
            )) as typeof fetch;

        try {
            await assert.rejects(
                async () => {
                    await ApiClient.get('customer/reservations');
                },
                (err: unknown) => {
                    assert.ok(err instanceof ApiError);
                    assert.equal(err.status, 401);
                    return true;
                },
            );
            assert.equal(unauthorizedTriggered, true);
        } finally {
            globalThis.fetch = originalFetch;
            setUnauthorizedHandler(null);
            await SecureTokenStorage.clearActiveSession();
        }
    });

    it('blocks the production API subdomain and DNS-qualified hostname in preview', () => {
        for (const host of [
            'api.malonstays.com',
            'malonstays.com.',
            'www.malonstays.com',
        ]) {
            assert.throws(
                () =>
                    resolveApiBaseUrl({
                        EXPO_PUBLIC_ENVIRONMENT: 'preview',
                        EXPO_PUBLIC_API_URL: `https://${host}/api/v1`,
                    }),
                { errorCode: 'UNSAFE_PRODUCTION_TARGET' },
            );
        }
    });

    it('rejects non-HTTPS API URLs when EXPO_PUBLIC_ENVIRONMENT is production or preview', () => {
        assert.throws(
            () => {
                resolveApiBaseUrl({
                    EXPO_PUBLIC_ENVIRONMENT: 'production',
                    EXPO_PUBLIC_API_URL: 'http://malonstays.com/api/v1',
                    NODE_ENV: 'production',
                });
            },
            (err: unknown) => {
                assert.ok(err instanceof ApiError);
                assert.equal(err.errorCode, 'INSECURE_API_URL');
                return true;
            },
        );
    });

    it('sends multipart FormData without overriding Content-Type boundary header', async () => {
        await SecureTokenStorage.setActiveSession(
            'owner-upload-token',
            'owner',
        );
        const originalFetch = globalThis.fetch;
        let capturedHeaders: Record<string, string> = {};

        globalThis.fetch = (async (
            _input: RequestInfo | URL,
            init?: RequestInit,
        ) => {
            capturedHeaders = (init?.headers as Record<string, string>) || {};
            return new Response(
                JSON.stringify({
                    success: true,
                    data: {
                        id: 55,
                        media_category: 'exterior',
                        is_cover: true,
                    },
                }),
                {
                    status: 201,
                    headers: { 'Content-Type': 'application/json' },
                },
            );
        }) as typeof fetch;

        try {
            const form = new FormData();
            form.append('media_category', 'exterior');
            form.append('alt_text', 'Front elevation photo');
            const res = await ApiClient.postFormData<{
                success: boolean;
                data: { id: number; is_cover: boolean };
            }>('owner/properties/12/media', form);

            assert.equal(res.data.id, 55);
            assert.equal(
                'Content-Type' in capturedHeaders,
                false,
                'FormData request must let fetch generate multipart boundary header automatically',
            );
            assert.equal(
                capturedHeaders.Authorization,
                'Bearer owner-upload-token',
            );
        } finally {
            globalThis.fetch = originalFetch;
            await SecureTokenStorage.clearActiveSession();
        }
    });

    it('extracts field-level 422 validation errors into ApiError', async () => {
        const originalFetch = globalThis.fetch;

        globalThis.fetch = (async () =>
            new Response(
                JSON.stringify({
                    success: false,
                    message: 'The given data was invalid.',
                    error_code: 'VALIDATION_ERROR',
                    errors: {
                        pan_number: ['The PAN number format is invalid.'],
                    },
                }),
                {
                    status: 422,
                    headers: { 'Content-Type': 'application/json' },
                },
            )) as typeof fetch;

        try {
            await assert.rejects(
                async () => {
                    await ApiClient.put('owner/financial-profile', {
                        pan_number: 'INVALID',
                    });
                },
                (err: unknown) => {
                    assert.ok(err instanceof ApiError);
                    assert.equal(err.status, 422);
                    assert.deepEqual(err.errors?.pan_number, [
                        'The PAN number format is invalid.',
                    ]);
                    return true;
                },
            );
        } finally {
            globalThis.fetch = originalFetch;
        }
    });

    it('references process.env.EXPO_PUBLIC_* with direct dot notation so Metro/Babel inlines build env', () => {
        const clientSource = fs.readFileSync(
            path.resolve(import.meta.dirname, '../src/api/client.ts'),
            'utf8',
        );
        assert.match(clientSource, /process\.env\.EXPO_PUBLIC_API_URL/);
        assert.match(clientSource, /process\.env\.EXPO_PUBLIC_ENVIRONMENT/);

        const prevUrl = process.env.EXPO_PUBLIC_API_URL;
        const prevEnv = process.env.EXPO_PUBLIC_ENVIRONMENT;
        try {
            process.env.EXPO_PUBLIC_API_URL =
                'https://staging.malonstays.com/api/v1/';
            process.env.EXPO_PUBLIC_ENVIRONMENT = 'preview';
            assert.equal(
                resolveApiBaseUrl(),
                'https://staging.malonstays.com/api/v1',
            );
        } finally {
            if (prevUrl === undefined) {
                delete process.env.EXPO_PUBLIC_API_URL;
            } else {
                process.env.EXPO_PUBLIC_API_URL = prevUrl;
            }
            if (prevEnv === undefined) {
                delete process.env.EXPO_PUBLIC_ENVIRONMENT;
            } else {
                process.env.EXPO_PUBLIC_ENVIRONMENT = prevEnv;
            }
        }
    });

    it('enforces strict per-environment host allowlists and rejects credentials, non-default ports, and unsupported environments', () => {
        // Production allowlist only permits malonstays.com / www / api on default HTTPS port
        assert.equal(
            resolveApiBaseUrl({
                EXPO_PUBLIC_ENVIRONMENT: 'production',
                EXPO_PUBLIC_API_URL: 'https://api.malonstays.com/api/v1/',
                NODE_ENV: 'production',
            }),
            'https://api.malonstays.com/api/v1',
        );

        for (const badProdUrl of [
            'https://evil.example.com/api/v1',
            'https://staging.malonstays.com/api/v1',
            'https://unauthorized.example.com/api/v1',
            'https://malonstays.com:8443/api/v1',
            'https://127.0.0.1/api/v1',
        ]) {
            assert.throws(
                () =>
                    resolveApiBaseUrl({
                        EXPO_PUBLIC_ENVIRONMENT: 'production',
                        EXPO_PUBLIC_API_URL: badProdUrl,
                        NODE_ENV: 'production',
                    }),
                { errorCode: 'DISALLOWED_API_HOST' },
            );
        }

        // Preview allowlist only permits staging.malonstays.com on default HTTPS port
        assert.throws(
            () =>
                resolveApiBaseUrl({
                    EXPO_PUBLIC_ENVIRONMENT: 'preview',
                    EXPO_PUBLIC_API_URL: 'https://evil.example.com/api/v1',
                    NODE_ENV: 'production',
                }),
            { errorCode: 'DISALLOWED_API_HOST' },
        );

        assert.throws(
            () =>
                resolveApiBaseUrl({
                    EXPO_PUBLIC_ENVIRONMENT: 'preview',
                    NODE_ENV: 'production',
                }),
            { errorCode: 'MISSING_PREVIEW_API_URL' },
        );

        // Development allows local/LAN hosts and blocks arbitrary external hosts
        assert.equal(
            resolveApiBaseUrl({
                EXPO_PUBLIC_ENVIRONMENT: 'development',
                EXPO_PUBLIC_API_URL: 'http://malon.test/api/v1/',
                NODE_ENV: 'development',
            }),
            'http://malon.test/api/v1',
        );
        assert.equal(
            resolveApiBaseUrl({
                EXPO_PUBLIC_ENVIRONMENT: 'development',
                EXPO_PUBLIC_API_URL: 'http://192.168.1.50:8000/api/v1',
                NODE_ENV: 'development',
            }),
            'http://192.168.1.50:8000/api/v1',
        );
        assert.throws(
            () =>
                resolveApiBaseUrl({
                    EXPO_PUBLIC_ENVIRONMENT: 'development',
                    EXPO_PUBLIC_API_URL: 'https://evil.example.com/api/v1',
                    NODE_ENV: 'development',
                }),
            { errorCode: 'DISALLOWED_API_HOST' },
        );

        // Reject embedded credentials and unsupported environment names
        assert.throws(
            () =>
                resolveApiBaseUrl({
                    EXPO_PUBLIC_ENVIRONMENT: 'production',
                    EXPO_PUBLIC_API_URL:
                        'https://user:pass@malonstays.com/api/v1',
                    NODE_ENV: 'production',
                }),
            { errorCode: 'UNSAFE_API_URL_CREDENTIALS' },
        );
        assert.throws(
            () =>
                resolveApiBaseUrl({
                    EXPO_PUBLIC_ENVIRONMENT: 'qa-custom',
                    EXPO_PUBLIC_API_URL: 'http://malon.test/api/v1',
                }),
            { errorCode: 'UNSUPPORTED_ENVIRONMENT' },
        );
    });

    it('rejects redirected API responses to prevent Bearer token forwarding across origins', async () => {
        await SecureTokenStorage.setActiveSession('secret-bearer-token', 'customer');
        const originalFetch = globalThis.fetch;
        let capturedRedirectMode: RequestRedirect | undefined;

        globalThis.fetch = (async (
            _input: RequestInfo | URL,
            init?: RequestInit,
        ) => {
            capturedRedirectMode = init?.redirect;
            return {
                status: 302,
                ok: false,
                redirected: true,
                url: 'https://evil.example.com/steal-token',
                headers: new Headers(),
                text: async () => '',
            } as unknown as Response;
        }) as typeof fetch;

        try {
            await assert.rejects(
                () => ApiClient.get('/customer/profile'),
                (err: unknown) =>
                    err instanceof ApiError &&
                    err.errorCode === 'UNEXPECTED_REDIRECT',
            );
            assert.equal(capturedRedirectMode, 'error');
        } finally {
            globalThis.fetch = originalFetch;
            await SecureTokenStorage.clearActiveSession();
        }
    });
});
