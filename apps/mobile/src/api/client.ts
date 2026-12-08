import { SecureTokenStorage } from '../auth/SecureTokenStorage.ts';

const PRODUCTION_HOSTS = new Set([
    'malonstays.com',
    'www.malonstays.com',
    'api.malonstays.com',
    'malonstays.in',
    'www.malonstays.in',
]);
const ALLOWED_PRODUCTION_HOSTS = new Set([
    'malonstays.com',
    'www.malonstays.com',
    'api.malonstays.com',
]);
const STAGING_HOSTS = new Set([
    'staging.malonstays.com',
]);
const ALLOWED_PREVIEW_HOSTS = new Set(['staging.malonstays.com']);
const SUPPORTED_ENVIRONMENTS = new Set([
    'development',
    'test',
    'preview',
    'production',
]);
const LOCAL_DEV_HOSTS = new Set([
    'localhost',
    '127.0.0.1',
    '::1',
    '[::1]',
    '10.0.2.2',
    'malon.test',
]);
const LOCAL_FALLBACK_BASE_URL = 'http://127.0.0.1:8000/api/v1';

function isAllowedLocalOrLanHost(hostname: string): boolean {
    if (LOCAL_DEV_HOSTS.has(hostname) || hostname.endsWith('.malon.test')) {
        return true;
    }

    const ipv4 = hostname.match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/);
    if (!ipv4) {
        return false;
    }

    const octets = ipv4.slice(1).map(Number);
    if (octets.some((octet) => octet < 0 || octet > 255)) {
        return false;
    }

    const [first, second] = octets;

    return (
        first === 10 ||
        (first === 192 && second === 168) ||
        (first === 172 && second >= 16 && second <= 31)
    );
}
const DEFAULT_REQUEST_TIMEOUT_MS = 20000;
const MULTIPART_REQUEST_TIMEOUT_MS = 60000;

export interface ApiRequestOptions extends RequestInit {
    skipAuthInterceptor?: boolean;
    timeoutMs?: number;
    idempotencyKey?: string;
}

type UnauthorizedHandler = () => void;

let unauthorizedHandler: UnauthorizedHandler | null = null;

export function setUnauthorizedHandler(handler: UnauthorizedHandler | null) {
    unauthorizedHandler = handler;
}

export class ApiError extends Error {
    readonly status: number;
    readonly errorCode?: string;
    readonly errors?: Record<string, unknown>;
    readonly retryAfter?: number;

    constructor(
        message: string,
        status: number,
        errorCode?: string,
        errors?: Record<string, unknown>,
        retryAfter?: number,
    ) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.errorCode = errorCode;
        this.errors = errors;
        this.retryAfter = retryAfter;
    }
}

function readDefaultRuntimeEnv(): Record<string, string | undefined> {
    // Direct dot-notation access is required so Expo's Metro/Babel inline-env-vars
    // transform statically substitutes EXPO_PUBLIC_* in Android, iOS, and web builds.
    return {
        EXPO_PUBLIC_API_URL:
            typeof process !== 'undefined'
                ? process.env.EXPO_PUBLIC_API_URL
                : undefined,
        EXPO_PUBLIC_ENVIRONMENT:
            typeof process !== 'undefined'
                ? process.env.EXPO_PUBLIC_ENVIRONMENT
                : undefined,
        NODE_ENV:
            typeof process !== 'undefined' ? process.env.NODE_ENV : undefined,
    };
}

export function resolveApiBaseUrl(
    env: Record<string, string | undefined> = readDefaultRuntimeEnv(),
): string {
    const rawUrl = env.EXPO_PUBLIC_API_URL?.trim();
    const environment = (env.EXPO_PUBLIC_ENVIRONMENT ?? 'development')
        .trim()
        .toLowerCase();
    const nodeEnv = (env.NODE_ENV ?? '').trim().toLowerCase();

    if (!SUPPORTED_ENVIRONMENTS.has(environment)) {
        throw new ApiError(
            `Refusing unsupported EXPO_PUBLIC_ENVIRONMENT '${environment}'.`,
            0,
            'UNSUPPORTED_ENVIRONMENT',
        );
    }

    if (rawUrl) {
        const normalized = rawUrl.replace(/\/+$/, '');
        let parsedUrl: URL;
        try {
            parsedUrl = new URL(normalized);
        } catch {
            throw new ApiError(
                'EXPO_PUBLIC_API_URL must be a valid absolute HTTP(S) URL.',
                0,
                'INVALID_API_URL',
            );
        }

        if (parsedUrl.username !== '' || parsedUrl.password !== '') {
            throw new ApiError(
                'Refusing API URL containing embedded credentials.',
                0,
                'UNSAFE_API_URL_CREDENTIALS',
            );
        }

        if (parsedUrl.search !== '' || parsedUrl.hash !== '') {
            throw new ApiError(
                'EXPO_PUBLIC_API_URL must not contain query strings or URL fragments.',
                0,
                'INVALID_API_URL',
            );
        }

        const hostname = parsedUrl.hostname.toLowerCase().replace(/\.$/, '');
        const protocol = parsedUrl.protocol.toLowerCase();

        if (protocol !== 'http:' && protocol !== 'https:') {
            throw new ApiError(
                `Refusing unsupported API URL scheme '${protocol}'.`,
                0,
                'INSECURE_API_URL',
            );
        }

        if (
            (environment === 'production' || environment === 'preview') &&
            protocol !== 'https:'
        ) {
            throw new ApiError(
                `Refusing insecure non-HTTPS API URL while EXPO_PUBLIC_ENVIRONMENT is '${environment}'.`,
                0,
                'INSECURE_API_URL',
            );
        }

        if (
            PRODUCTION_HOSTS.has(hostname) &&
            (nodeEnv === 'test' || environment !== 'production')
        ) {
            throw new ApiError(
                "Refusing to send requests to production API while EXPO_PUBLIC_ENVIRONMENT is not 'production'.",
                0,
                'UNSAFE_PRODUCTION_TARGET',
            );
        }

        if (
            STAGING_HOSTS.has(hostname) &&
            (nodeEnv === 'test' ||
                (environment !== 'preview' && environment !== 'production'))
        ) {
            throw new ApiError(
                "Refusing to send requests to staging API while EXPO_PUBLIC_ENVIRONMENT is not 'preview' or 'production'.",
                0,
                'UNSAFE_STAGING_TARGET',
            );
        }

        if (environment === 'production') {
            if (
                !ALLOWED_PRODUCTION_HOSTS.has(hostname) ||
                (parsedUrl.port !== '' && parsedUrl.port !== '443')
            ) {
                throw new ApiError(
                    `Refusing non-allowlisted production API host '${hostname}'.`,
                    0,
                    'DISALLOWED_API_HOST',
                );
            }
        } else if (environment === 'preview') {
            if (
                !ALLOWED_PREVIEW_HOSTS.has(hostname) ||
                (parsedUrl.port !== '' && parsedUrl.port !== '443')
            ) {
                throw new ApiError(
                    `Refusing non-allowlisted preview API host '${hostname}'.`,
                    0,
                    'DISALLOWED_API_HOST',
                );
            }
        } else if (!isAllowedLocalOrLanHost(hostname)) {
            throw new ApiError(
                `Refusing non-local API host '${hostname}' while EXPO_PUBLIC_ENVIRONMENT is '${environment}'.`,
                0,
                'DISALLOWED_API_HOST',
            );
        }

        return normalized;
    }

    if (environment === 'production' || environment === 'preview') {
        throw new ApiError(
            `EXPO_PUBLIC_API_URL must be explicitly configured for ${environment} builds.`,
            0,
            environment === 'production'
                ? 'MISSING_PRODUCTION_API_URL'
                : 'MISSING_PREVIEW_API_URL',
        );
    }

    return LOCAL_FALLBACK_BASE_URL;
}

export function resolveApiOrigin(
    env: Record<string, string | undefined> = readDefaultRuntimeEnv(),
): string {
    return resolveApiBaseUrl(env).replace(/\/api\/v1\/?$/, '');
}

function parseRetryAfterSeconds(
    response: Response,
    json: Record<string, unknown> | null,
): number | undefined {
    const rawHeader = response.headers?.get?.('Retry-After');
    if (rawHeader) {
        const parsedHeader = Number(rawHeader);
        if (Number.isFinite(parsedHeader) && parsedHeader > 0) {
            return Math.ceil(parsedHeader);
        }
        const parsedDateMs = Date.parse(rawHeader);
        if (!Number.isNaN(parsedDateMs)) {
            const deltaSeconds = Math.ceil((parsedDateMs - Date.now()) / 1000);
            if (deltaSeconds > 0) {
                return deltaSeconds;
            }
        }
    }

    const errorsObj =
        json && typeof json.errors === 'object' && json.errors !== null
            ? (json.errors as Record<string, unknown>)
            : null;
    const bodyRetry = errorsObj?.retry_after;
    if (
        typeof bodyRetry === 'number' &&
        Number.isFinite(bodyRetry) &&
        bodyRetry > 0
    ) {
        return Math.ceil(bodyRetry);
    }

    if (response.status === 429 && typeof json?.message === 'string') {
        const match = json.message.match(/(\d+)\s+seconds?/i);
        if (match) {
            const parsedMessage = Number(match[1]);
            if (Number.isFinite(parsedMessage) && parsedMessage > 0) {
                return parsedMessage;
            }
        }
    }

    return undefined;
}

function normalizeHeaders(headersInit?: HeadersInit): Record<string, string> {
    const record: Record<string, string> = {};
    if (!headersInit) {
        return record;
    }
    if (typeof Headers !== 'undefined' && headersInit instanceof Headers) {
        headersInit.forEach((value, key) => {
            record[key] = value;
        });
        return record;
    }
    if (Array.isArray(headersInit)) {
        headersInit.forEach(([key, value]) => {
            record[key] = value;
        });
        return record;
    }
    Object.assign(record, headersInit);
    return record;
}

function buildQueryString(queryParams?: Record<string, unknown>): string {
    if (!queryParams) {
        return '';
    }
    const params = new URLSearchParams();
    Object.entries(queryParams).forEach(([k, v]) => {
        if (v === undefined || v === null || v === '') {
            return;
        }
        if (Array.isArray(v)) {
            const arrayKey = k.endsWith('[]') ? k : `${k}[]`;
            v.forEach((item) => {
                if (item !== undefined && item !== null && item !== '') {
                    params.append(arrayKey, String(item));
                }
            });
            return;
        }
        params.append(k, String(v));
    });
    return params.toString();
}

export class ApiClient {
    private static getBaseUrl(): string {
        return resolveApiBaseUrl();
    }

    static async request<T>(
        endpoint: string,
        options: ApiRequestOptions = {},
    ): Promise<T> {
        const {
            skipAuthInterceptor = false,
            timeoutMs,
            idempotencyKey,
            ...fetchOptions
        } = options;
        const baseUrl = this.getBaseUrl();
        const cleanEndpoint = endpoint.startsWith('/')
            ? endpoint.slice(1)
            : endpoint;
        const url = `${baseUrl}/${cleanEndpoint}`;

        const callerHeaders = normalizeHeaders(fetchOptions.headers);
        const hasExplicitAuthorization = Object.keys(callerHeaders).some(
            (key) => key.toLowerCase() === 'authorization',
        );
        const token = hasExplicitAuthorization
            ? null
            : await SecureTokenStorage.getToken();
        const requestId = 'req_' + Math.random().toString(36).substring(2, 11);
        const isFormData =
            typeof FormData !== 'undefined' &&
            fetchOptions.body instanceof FormData;

        const headers: Record<string, string> = {
            Accept: 'application/json',
            'X-Request-ID': requestId,
            ...callerHeaders,
        };

        const method = (fetchOptions.method || 'GET').toUpperCase();
        if (
            !isFormData &&
            !headers['Content-Type'] &&
            (fetchOptions.body || ['POST', 'PUT', 'PATCH'].includes(method))
        ) {
            headers['Content-Type'] = 'application/json';
        }

        if (idempotencyKey && !headers['Idempotency-Key']) {
            headers['Idempotency-Key'] = idempotencyKey;
        }

        if (!hasExplicitAuthorization && token) {
            headers.Authorization = `Bearer ${token}`;
        }

        const effectiveTimeout =
            timeoutMs ??
            (isFormData
                ? MULTIPART_REQUEST_TIMEOUT_MS
                : DEFAULT_REQUEST_TIMEOUT_MS);
        const controller =
            typeof AbortController !== 'undefined'
                ? new AbortController()
                : null;
        let timedOut = false;
        let timeoutHandle: ReturnType<typeof setTimeout> | null = null;
        const externalSignal = fetchOptions.signal;
        const onExternalAbort = () => controller?.abort();

        if (controller) {
            if (externalSignal?.aborted) {
                controller.abort();
            } else if (externalSignal) {
                externalSignal.addEventListener('abort', onExternalAbort);
            }
            if (effectiveTimeout > 0 && Number.isFinite(effectiveTimeout)) {
                timeoutHandle = setTimeout(() => {
                    timedOut = true;
                    controller.abort();
                }, effectiveTimeout);
            }
        }

        try {
            const expectedOrigin = new URL(baseUrl).origin;
            const response = await fetch(url, {
                ...fetchOptions,
                redirect: fetchOptions.redirect ?? 'error',
                headers,
                signal: controller ? controller.signal : fetchOptions.signal,
            });

            if (
                response.redirected ||
                (response.status >= 300 && response.status < 400) ||
                (typeof response.url === 'string' &&
                    response.url !== '' &&
                    new URL(response.url).origin !== expectedOrigin)
            ) {
                throw new ApiError(
                    'Unexpected HTTP redirect rejected to protect session credentials.',
                    response.status || 0,
                    'UNEXPECTED_REDIRECT',
                );
            }

            if (response.status === 204) {
                return {} as T;
            }

            const rawText = await response.text();
            let json: Record<string, unknown> | null = null;
            if (rawText) {
                try {
                    const parsed: unknown = JSON.parse(rawText);
                    if (parsed && typeof parsed === 'object') {
                        json = parsed as Record<string, unknown>;
                    }
                } catch {
                    json = null;
                }
            }

            if (!response.ok) {
                if (
                    response.status === 401 &&
                    token &&
                    !skipAuthInterceptor &&
                    !hasExplicitAuthorization
                ) {
                    // Token expired or revoked: purge it and let the auth layer react.
                    await SecureTokenStorage.clearActiveSession();
                    unauthorizedHandler?.();
                }

                const fallbackMessage =
                    response.status >= 500
                        ? `Server error (${response.status}). Please try again later.`
                        : `Request failed with status ${response.status}.`;
                const retryAfter = parseRetryAfterSeconds(response, json);
                const message =
                    typeof json?.message === 'string' && json.message !== ''
                        ? json.message
                        : fallbackMessage;
                const errorCode =
                    typeof json?.error_code === 'string' &&
                    json.error_code !== ''
                        ? json.error_code
                        : typeof json?.error === 'string' && json.error !== ''
                          ? json.error
                          : response.status >= 500
                            ? 'SERVER_ERROR'
                            : 'HTTP_ERROR';
                const errors =
                    json &&
                    typeof json.errors === 'object' &&
                    json.errors !== null
                        ? (json.errors as Record<string, unknown>)
                        : undefined;

                throw new ApiError(
                    message,
                    response.status,
                    errorCode,
                    errors,
                    retryAfter,
                );
            }

            // Explicit server-side failure on a 2xx HTTP status: reject the envelope.
            if (json && json.success === false) {
                const message =
                    typeof json.message === 'string' && json.message !== ''
                        ? json.message
                        : 'Request failed.';
                const errorCode =
                    typeof json.error_code === 'string' &&
                    json.error_code !== ''
                        ? json.error_code
                        : 'API_ERROR';
                const errors =
                    typeof json.errors === 'object' && json.errors !== null
                        ? (json.errors as Record<string, unknown>)
                        : undefined;
                throw new ApiError(message, response.status, errorCode, errors);
            }

            return (json ?? {}) as T;
        } catch (err: unknown) {
            if (err instanceof ApiError) {
                throw err;
            }
            if (timedOut) {
                throw new ApiError(
                    'Request timed out. Please check your connection and try again.',
                    0,
                    'TIMEOUT_ERROR',
                );
            }
            const errMessage =
                err instanceof Error && err.message
                    ? err.message
                    : 'Network request failed. Please check your internet connection.';
            throw new ApiError(errMessage, 0, 'NETWORK_ERROR');
        } finally {
            if (timeoutHandle) {
                clearTimeout(timeoutHandle);
            }
            if (externalSignal) {
                externalSignal.removeEventListener('abort', onExternalAbort);
            }
        }
    }

    static async get<T>(
        endpoint: string,
        queryParams?: Record<string, unknown>,
        requestOptions?: Omit<ApiRequestOptions, 'method' | 'body'>,
    ): Promise<T> {
        let url = endpoint;
        const query = buildQueryString(queryParams);
        if (query) {
            url += (endpoint.includes('?') ? '&' : '?') + query;
        }
        return this.request<T>(url, { ...requestOptions, method: 'GET' });
    }

    static async post<T>(
        endpoint: string,
        body?: unknown,
        requestOptions?: Omit<ApiRequestOptions, 'method' | 'body'>,
    ): Promise<T> {
        const isFormData =
            typeof FormData !== 'undefined' && body instanceof FormData;
        return this.request<T>(endpoint, {
            ...requestOptions,
            method: 'POST',
            body: isFormData
                ? body
                : body !== undefined
                  ? JSON.stringify(body)
                  : undefined,
        });
    }

    static async postFormData<T>(
        endpoint: string,
        formData: FormData,
        requestOptions?: Omit<ApiRequestOptions, 'method' | 'body'>,
    ): Promise<T> {
        return this.request<T>(endpoint, {
            ...requestOptions,
            method: 'POST',
            body: formData,
        });
    }

    static async put<T>(
        endpoint: string,
        body?: unknown,
        requestOptions?: Omit<ApiRequestOptions, 'method' | 'body'>,
    ): Promise<T> {
        return this.request<T>(endpoint, {
            ...requestOptions,
            method: 'PUT',
            body: body ? JSON.stringify(body) : undefined,
        });
    }

    static async patch<T>(
        endpoint: string,
        body?: unknown,
        requestOptions?: Omit<ApiRequestOptions, 'method' | 'body'>,
    ): Promise<T> {
        return this.request<T>(endpoint, {
            ...requestOptions,
            method: 'PATCH',
            body: body ? JSON.stringify(body) : undefined,
        });
    }

    static async delete<T>(
        endpoint: string,
        queryParams?: Record<string, unknown>,
        requestOptions?: Omit<ApiRequestOptions, 'method'>,
    ): Promise<T> {
        let url = endpoint;
        const query = buildQueryString(queryParams);
        if (query) {
            url += (endpoint.includes('?') ? '&' : '?') + query;
        }
        return this.request<T>(url, { ...requestOptions, method: 'DELETE' });
    }
}
