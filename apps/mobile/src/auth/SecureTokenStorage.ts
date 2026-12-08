/**
 * Storage adapter interface for secure key-value persistence.
 * Defaults to expo-secure-store in production; can be injected for testing.
 */
export interface StorageEngine {
    getItemAsync(key: string): Promise<string | null>;
    setItemAsync(key: string, value: string): Promise<void>;
    deleteItemAsync(key: string): Promise<void>;
}

export class StorageWriteError extends Error {
    readonly cause?: unknown;

    constructor(message: string, cause?: unknown) {
        super(message);
        this.name = 'StorageWriteError';
        this.cause = cause;
    }
}

const inMemoryStore: Record<string, string> = {};

const isWebBrowserRuntime = (): boolean =>
    typeof window !== 'undefined' &&
    typeof document !== 'undefined' &&
    typeof window.sessionStorage !== 'undefined';

const ephemeralWebStorage: StorageEngine = {
    getItemAsync: async (key: string) => {
        try {
            if (isWebBrowserRuntime()) {
                return window.sessionStorage.getItem(key);
            }
        } catch {}
        return inMemoryStore[key] ?? null;
    },
    setItemAsync: async (key: string, value: string) => {
        try {
            if (isWebBrowserRuntime()) {
                window.sessionStorage.setItem(key, value);
                return;
            }
        } catch {}
        inMemoryStore[key] = value;
    },
    deleteItemAsync: async (key: string) => {
        try {
            if (isWebBrowserRuntime()) {
                window.sessionStorage.removeItem(key);
                window.localStorage?.removeItem?.(key);
            }
        } catch {}
        delete inMemoryStore[key];
    },
};

const nodeFallbackStorage: StorageEngine = {
    getItemAsync: async (key: string) => inMemoryStore[key] ?? null,
    setItemAsync: async (key: string, value: string) => {
        inMemoryStore[key] = value;
    },
    deleteItemAsync: async (key: string) => {
        delete inMemoryStore[key];
    },
};

const failClosedStorage: StorageEngine = {
    getItemAsync: async () => null,
    setItemAsync: async () => {
        throw new StorageWriteError(
            'Secure native storage is unavailable on this device.',
        );
    },
    deleteItemAsync: async () => {},
};

let nativeSecureStore: StorageEngine;
if (isWebBrowserRuntime()) {
    nativeSecureStore = ephemeralWebStorage;
} else {
    try {
        // eslint-disable-next-line @typescript-eslint/no-require-imports
        const secureStore = require('expo-secure-store');
        if (
            secureStore &&
            typeof secureStore.getItemAsync === 'function' &&
            typeof secureStore.setItemAsync === 'function' &&
            typeof secureStore.deleteItemAsync === 'function'
        ) {
            nativeSecureStore = {
                getItemAsync: (key: string) => secureStore.getItemAsync(key),
                setItemAsync: (key: string, value: string) =>
                    secureStore.setItemAsync(key, value),
                deleteItemAsync: (key: string) =>
                    secureStore.deleteItemAsync(key),
            };
        } else {
            nativeSecureStore =
                typeof process !== 'undefined' &&
                process.env?.NODE_ENV === 'test'
                    ? nodeFallbackStorage
                    : failClosedStorage;
        }
    } catch {
        nativeSecureStore =
            typeof process !== 'undefined' && process.env?.NODE_ENV === 'test'
                ? nodeFallbackStorage
                : failClosedStorage;
    }
}

let activeStorage: StorageEngine = nativeSecureStore;

export const MAX_REVOCATION_QUEUE_ITEMS = 16;
export const MAX_REVOCATION_QUEUE_BYTES = 1900;

/**
 * Single Active Session Keys
 * Only ONE authenticated principal is permitted in the mobile client at any time.
 */
const ACTIVE_SESSION_TOKEN_KEY = 'malonstays_active_session_token';
const ACTIVE_PRINCIPAL_TYPE_KEY = 'malonstays_active_principal_type';
const ACTIVE_DEVICE_SESSION_ID_KEY = 'malonstays_active_device_session_id';
const DEVICE_INSTALLATION_ID_KEY = 'malonstays_device_installation_id';
const PENDING_DEVICE_UNREGISTER_KEY = 'malonstays_pending_device_unregister';
const ACTIVE_PAYMENT_CONTINUATION_KEY =
    'malonstays_active_payment_continuation';
const PENDING_REVOCATIONS_QUEUE_KEY = 'malonstays_pending_revocations_queue';

export const MAX_REVOCATION_RETENTION_MS = 7 * 24 * 60 * 60 * 1000; // 7 days
export const MAX_REVOCATION_RETRIES = 10;

export type PrincipalType = 'customer' | 'owner';

export interface ActiveSessionRecord {
    token: string;
    principalType: PrincipalType;
    deviceSessionId: string;
}

export interface RevocationQueueItem {
    token: string;
    principalType: PrincipalType;
    recordedAt: number;
    retryCount?: number;
    lastError?: string;
    deviceInstallationId?: string;
}

export interface PendingDeviceUnregisterRecord {
    accountType: 'customer' | 'partner';
    installationId: string;
    token: string;
    recordedAt: number;
}

export interface ActivePaymentContinuationRecord {
    bookingReference: string;
    extensionReference?: string | null;
    orderId?: string | null;
    startedAt: number;
}

export class SecureTokenStorage {
    private static queueLock: Promise<void> = Promise.resolve();

    /**
     * Inject mock storage engine for automated tests without native bridge dependencies.
     */
    static setStorageEngineForTesting(engine: StorageEngine | null): void {
        activeStorage = engine ?? nativeSecureStore;
    }

    /**
     * Retrieve active session record if present.
     */
    static async getActiveSession(): Promise<ActiveSessionRecord | null> {
        try {
            // Clean up any legacy multi-slot tokens first
            await this.cleanupLegacySlots();

            const token = await activeStorage.getItemAsync(
                ACTIVE_SESSION_TOKEN_KEY,
            );
            const principalType = (await activeStorage.getItemAsync(
                ACTIVE_PRINCIPAL_TYPE_KEY,
            )) as PrincipalType | null;

            if (
                !token ||
                !principalType ||
                (principalType !== 'customer' && principalType !== 'owner')
            ) {
                return null;
            }

            const deviceSessionId = await this.getDeviceSessionId();

            return {
                token,
                principalType,
                deviceSessionId,
            };
        } catch (err) {
            console.warn(
                '[SecureTokenStorage] SecureStore read failure in getActiveSession:',
                err,
            );
            return null;
        }
    }

    /**
     * Save a single active authenticated session.
     * Overwrites and purges any prior session context.
     */
    static async setActiveSession(
        token: string,
        principalType: PrincipalType,
    ): Promise<void> {
        const deviceSessionId =
            'sess_' +
            Math.random().toString(36).substring(2, 12) +
            '_' +
            Date.now();

        try {
            await Promise.all([
                activeStorage.setItemAsync(ACTIVE_SESSION_TOKEN_KEY, token),
                activeStorage.setItemAsync(
                    ACTIVE_PRINCIPAL_TYPE_KEY,
                    principalType,
                ),
                activeStorage.setItemAsync(
                    ACTIVE_DEVICE_SESSION_ID_KEY,
                    deviceSessionId,
                ),
                // Clean up legacy keys
                this.cleanupLegacySlots(),
            ]);
        } catch (err) {
            console.warn(
                '[SecureTokenStorage] SecureStore write failure in setActiveSession.',
            );
            throw new StorageWriteError(
                'Failed to persist active session securely in SecureStore',
                err,
            );
        }
    }

    /**
     * Clear active session upon logout or session expiration.
     * Resilient to delete failures: warns and purges all storage tiers unconditionally.
     */
    static async clearActiveSession(): Promise<void> {
        const sessionKeys = [
            ACTIVE_SESSION_TOKEN_KEY,
            ACTIVE_PRINCIPAL_TYPE_KEY,
            ACTIVE_DEVICE_SESSION_ID_KEY,
        ];
        try {
            await Promise.all([
                ...sessionKeys.map((key) =>
                    activeStorage.deleteItemAsync(key).catch((e) => {
                        console.warn(
                            `[SecureTokenStorage] Delete failure for ${key}:`,
                            e,
                        );
                    }),
                ),
                ...sessionKeys.map((key) =>
                    ephemeralWebStorage.deleteItemAsync(key).catch(() => {}),
                ),
                this.cleanupLegacySlots(),
            ]);
        } catch (err) {
            console.warn(
                '[SecureTokenStorage] Error during clearActiveSession:',
                err,
            );
        } finally {
            sessionKeys.forEach((key) => {
                delete inMemoryStore[key];
            });
        }
    }

    /**
     * Retrieve the full queue of pending offline revocations.
     * Self-healing: parses valid entries, drops corrupted ones, and migrates legacy tokens.
     */
    static async getPendingRevocationQueue(): Promise<RevocationQueueItem[]> {
        try {
            let queue: RevocationQueueItem[] = [];
            const rawQueue = await activeStorage.getItemAsync(
                PENDING_REVOCATIONS_QUEUE_KEY,
            );
            if (rawQueue) {
                try {
                    const parsed = JSON.parse(rawQueue);
                    if (Array.isArray(parsed)) {
                        let healed = false;
                        for (const item of parsed) {
                            if (
                                item &&
                                typeof item === 'object' &&
                                typeof item.token === 'string' &&
                                item.token.trim().length > 0 &&
                                (item.principalType === 'customer' ||
                                    item.principalType === 'owner')
                            ) {
                                queue.push({
                                    token: item.token,
                                    principalType: item.principalType,
                                    recordedAt:
                                        typeof item.recordedAt === 'number'
                                            ? item.recordedAt
                                            : Date.now(),
                                    retryCount:
                                        typeof item.retryCount === 'number'
                                            ? item.retryCount
                                            : 0,
                                    lastError: item.lastError,
                                });
                            } else {
                                healed = true;
                                console.warn(
                                    '[SecureTokenStorage] Self-healing: dropping corrupted queue entry.',
                                );
                            }
                        }
                        if (healed) {
                            await activeStorage
                                .setItemAsync(
                                    PENDING_REVOCATIONS_QUEUE_KEY,
                                    JSON.stringify(queue),
                                )
                                .catch(() => {});
                        }
                    } else {
                        console.warn(
                            '[SecureTokenStorage] Self-healing: revocation queue was not an array; resetting.',
                        );
                        await activeStorage
                            .deleteItemAsync(PENDING_REVOCATIONS_QUEUE_KEY)
                            .catch(() => {});
                    }
                } catch (jsonErr) {
                    console.warn(
                        '[SecureTokenStorage] Self-healing: malformed JSON in revocation queue; purging corrupt entry:',
                        jsonErr,
                    );
                    await activeStorage
                        .deleteItemAsync(PENDING_REVOCATIONS_QUEUE_KEY)
                        .catch(() => {});
                }
            }

            return queue;
        } catch (readErr) {
            console.warn(
                '[SecureTokenStorage] SecureStore read failure in getPendingRevocationQueue:',
                readErr,
            );
            return [];
        }
    }

    /**
     * Record a token requiring server-side revocation reconciliation in persistent FIFO queue.
     * Retains multiple offline logouts without overwriting previous events.
     * Serialized via internal promise queue lock to prevent read-modify-write race corruption.
     * Throws StorageWriteError upon persistent write failure so caller can respond appropriately.
     */
    static async recordPendingRevocation(
        token: string,
        principalType: PrincipalType,
        deviceInstallationId?: string,
    ): Promise<boolean> {
        let succeeded = false;
        let thrownError: unknown = null;

        const operation = this.queueLock
            .then(async () => {
                try {
                    const queue = await this.getPendingRevocationQueue();
                    // Deduplicate by token
                    const filtered = queue.filter(
                        (item) => item.token !== token,
                    );
                    filtered.push({
                        token,
                        principalType,
                        recordedAt: Date.now(),
                        retryCount: 0,
                        ...(deviceInstallationId
                            ? { deviceInstallationId }
                            : {}),
                    });
                    while (
                        filtered.length > MAX_REVOCATION_QUEUE_ITEMS ||
                        (filtered.length > 1 &&
                            JSON.stringify(filtered).length >
                                MAX_REVOCATION_QUEUE_BYTES)
                    ) {
                        filtered.shift();
                    }
                    await activeStorage.setItemAsync(
                        PENDING_REVOCATIONS_QUEUE_KEY,
                        JSON.stringify(filtered),
                    );
                    succeeded = true;
                } catch (err) {
                    succeeded = false;
                    thrownError = err;
                    console.warn(
                        '[SecureTokenStorage] SecureStore write failure during recordPendingRevocation:',
                        err,
                    );
                }
            })
            .catch((lockErr) => {
                thrownError = lockErr;
            });

        this.queueLock = operation;
        await operation;

        if (!succeeded && thrownError) {
            throw new StorageWriteError(
                'Failed to record pending revocation token in SecureStore',
                thrownError,
            );
        }

        return succeeded;
    }

    /**
     * Update an existing queue item (e.g. increment retry count or record lastError).
     */
    static async updatePendingRevocationItem(
        updatedItem: RevocationQueueItem,
    ): Promise<void> {
        const operation = this.queueLock
            .then(async () => {
                try {
                    const queue = await this.getPendingRevocationQueue();
                    const index = queue.findIndex(
                        (i) => i.token === updatedItem.token,
                    );
                    if (index !== -1) {
                        queue[index] = updatedItem;
                        await activeStorage.setItemAsync(
                            PENDING_REVOCATIONS_QUEUE_KEY,
                            JSON.stringify(queue),
                        );
                    }
                } catch (e) {
                    console.warn(
                        '[SecureTokenStorage] Failed to update pending revocation item:',
                        e,
                    );
                }
            })
            .catch(() => {});

        this.queueLock = operation;
        await operation;
    }

    /**
     * Remove a specific successfully reconciled token from the pending revocation queue.
     * Serialized via internal promise queue lock to prevent read-modify-write race corruption.
     */
    static async removePendingRevocation(token: string): Promise<void> {
        const operation = this.queueLock
            .then(async () => {
                try {
                    const queue = await this.getPendingRevocationQueue();
                    const remaining = queue.filter(
                        (item) => item.token !== token,
                    );
                    if (remaining.length === 0) {
                        await activeStorage
                            .deleteItemAsync(PENDING_REVOCATIONS_QUEUE_KEY)
                            .catch(() => {});
                    } else {
                        await activeStorage.setItemAsync(
                            PENDING_REVOCATIONS_QUEUE_KEY,
                            JSON.stringify(remaining),
                        );
                    }
                } catch (e) {
                    console.warn(
                        '[SecureTokenStorage] Failed to remove pending revocation token:',
                        e,
                    );
                }
            })
            .catch(() => {});

        this.queueLock = operation;
        await operation;
    }

    /**
     * Pop the first pending revocation record (for backward compatibility).
     */
    static async popPendingRevocation(): Promise<{
        token: string;
        principalType: PrincipalType;
    } | null> {
        try {
            const queue = await this.getPendingRevocationQueue();
            if (queue.length === 0) return null;
            const first = queue[0];
            await this.removePendingRevocation(first.token);
            return { token: first.token, principalType: first.principalType };
        } catch {
            return null;
        }
    }

    /**
     * Persistent hardware/device installation ID (unique per installation).
     */
    static async getDeviceSessionId(): Promise<string> {
        try {
            let id = await activeStorage.getItemAsync(
                ACTIVE_DEVICE_SESSION_ID_KEY,
            );
            if (!id) {
                id =
                    'dev_' +
                    Math.random().toString(36).substring(2, 15) +
                    '_' +
                    Date.now().toString(36);
                await activeStorage.setItemAsync(
                    ACTIVE_DEVICE_SESSION_ID_KEY,
                    id,
                );
            }
            return id;
        } catch {
            return 'dev_fallback_' + Date.now().toString(36);
        }
    }

    /**
     * Remove old legacy multi-slot token keys to prevent dormant token attacks.
     */
    private static async cleanupLegacySlots(): Promise<void> {
        const legacyKeys = [
            ACTIVE_SESSION_TOKEN_KEY,
            ACTIVE_PRINCIPAL_TYPE_KEY,
            ACTIVE_DEVICE_SESSION_ID_KEY,
        ];
        try {
            await Promise.all([
                ...(isWebBrowserRuntime()
                    ? legacyKeys.map((key) =>
                          Promise.resolve().then(() => {
                              try {
                                  window.localStorage?.removeItem?.(key);
                              } catch {}
                          }),
                      )
                    : []),
            ]);
        } catch {
            // Ignored
        }
    }

    // Persistent device installation identifier across login/logout lifecycles
    static async getInstallationId(): Promise<string> {
        try {
            let id = await activeStorage.getItemAsync(
                DEVICE_INSTALLATION_ID_KEY,
            );
            if (!id) {
                id =
                    'inst_' +
                    Math.random().toString(36).substring(2, 15) +
                    '_' +
                    Date.now().toString(36);
                await activeStorage.setItemAsync(
                    DEVICE_INSTALLATION_ID_KEY,
                    id,
                );
            }
            return id;
        } catch {
            return 'inst_fallback_' + Date.now().toString(36);
        }
    }

    static async recordPendingDeviceUnregister(
        record: PendingDeviceUnregisterRecord,
    ): Promise<void> {
        try {
            await activeStorage.setItemAsync(
                PENDING_DEVICE_UNREGISTER_KEY,
                JSON.stringify(record),
            );
        } catch {
            // Non-blocking fallback
        }
    }

    static async getPendingDeviceUnregister(): Promise<PendingDeviceUnregisterRecord | null> {
        try {
            const raw = await activeStorage.getItemAsync(
                PENDING_DEVICE_UNREGISTER_KEY,
            );
            if (!raw) {
                return null;
            }
            const parsed = JSON.parse(raw);
            if (
                parsed &&
                (parsed.accountType === 'customer' ||
                    parsed.accountType === 'partner') &&
                typeof parsed.installationId === 'string' &&
                typeof parsed.token === 'string'
            ) {
                return parsed as PendingDeviceUnregisterRecord;
            }
            await activeStorage
                .deleteItemAsync(PENDING_DEVICE_UNREGISTER_KEY)
                .catch(() => {});
            return null;
        } catch {
            return null;
        }
    }

    static async clearPendingDeviceUnregister(): Promise<void> {
        await activeStorage
            .deleteItemAsync(PENDING_DEVICE_UNREGISTER_KEY)
            .catch(() => {});
    }

    static async setActivePaymentContinuation(
        record: ActivePaymentContinuationRecord,
    ): Promise<void> {
        try {
            await activeStorage.setItemAsync(
                ACTIVE_PAYMENT_CONTINUATION_KEY,
                JSON.stringify(record),
            );
        } catch {
            // Non-blocking fallback
        }
    }

    static async getActivePaymentContinuation(): Promise<ActivePaymentContinuationRecord | null> {
        try {
            const raw = await activeStorage.getItemAsync(
                ACTIVE_PAYMENT_CONTINUATION_KEY,
            );
            if (!raw) {
                return null;
            }
            const parsed = JSON.parse(raw);
            if (
                !parsed ||
                typeof parsed.bookingReference !== 'string' ||
                typeof parsed.startedAt !== 'number'
            ) {
                await this.clearActivePaymentContinuation();
                return null;
            }
            // Expire stale continuation records older than 30 minutes
            if (Date.now() - parsed.startedAt > 30 * 60 * 1000) {
                await this.clearActivePaymentContinuation();
                return null;
            }
            return parsed as ActivePaymentContinuationRecord;
        } catch {
            return null;
        }
    }

    static async clearActivePaymentContinuation(): Promise<void> {
        await activeStorage
            .deleteItemAsync(ACTIVE_PAYMENT_CONTINUATION_KEY)
            .catch(() => {});
    }

    static async getToken(): Promise<string | null> {
        const session = await this.getActiveSession();
        return session ? session.token : null;
    }

    static async getAccountType(): Promise<'customer' | 'partner' | null> {
        const session = await this.getActiveSession();
        if (!session) return null;
        return session.principalType === 'owner' ? 'partner' : 'customer';
    }

    static async clearAll(): Promise<void> {
        await this.clearActiveSession();
    }
}

export interface ReconcileResult {
    reconciled: string[];
    retained: string[];
    terminalPurged: string[];
    agedOutPurged: string[];
}

/**
 * Reconcile all pending server-side revocations queued during offline logouts.
 * HTTP semantics for token revocation reconciliation:
 * - 200..299 / 204: Reconciled & purged.
 * - 401 Unauthenticated: Dead token on backend, safely purged.
 * - Explicit revoked payload: Confirmed revoked, purged.
 * - Age > 7 days or retries >= 10: Aged out & purged.
 * - 403 Forbidden: Token remains VALID on backend; RETAINED for retry/re-routing.
 * - 404 Not Found: Endpoint or version mismatch; RETAINED for retry.
 * - 422, 429, 5xx, Network failure: RETAINED for retry.
 */
export async function reconcilePendingRevocationQueue(
    requester?: (
        endpoint: string,
        options: {
            method: string;
            headers: Record<string, string>;
            body?: string;
        },
    ) => Promise<any>,
): Promise<ReconcileResult> {
    const result: ReconcileResult = {
        reconciled: [],
        retained: [],
        terminalPurged: [],
        agedOutPurged: [],
    };

    try {
        const queue = await SecureTokenStorage.getPendingRevocationQueue();
        if (!queue.length) return result;

        const now = Date.now();

        for (const item of queue) {
            // 1. Age and retry count retention expiration check
            const ageMs = now - item.recordedAt;
            const retryCount = item.retryCount ?? 0;

            if (
                ageMs > MAX_REVOCATION_RETENTION_MS ||
                retryCount >= MAX_REVOCATION_RETRIES
            ) {
                await SecureTokenStorage.removePendingRevocation(item.token);
                result.agedOutPurged.push(item.token);
                continue;
            }

            const endpoint =
                item.principalType === 'customer'
                    ? 'auth/customer/logout'
                    : 'auth/owner/logout';

            try {
                if (requester) {
                    await requester(endpoint, {
                        method: 'POST',
                        headers: { Authorization: `Bearer ${item.token}` },
                        ...(item.deviceInstallationId
                            ? {
                                  body: JSON.stringify({
                                      device_installation_id:
                                          item.deviceInstallationId,
                                  }),
                              }
                            : {}),
                    });
                }

                await SecureTokenStorage.removePendingRevocation(item.token);
                result.reconciled.push(item.token);
            } catch (e: any) {
                const status =
                    e?.status ?? e?.statusCode ?? e?.response?.status;
                const responseBody = e?.data ?? e?.response?.data;
                const isExplicitRevoked =
                    responseBody?.revoked === true ||
                    responseBody?.status === 'revoked' ||
                    (typeof responseBody?.message === 'string' &&
                        responseBody.message.toLowerCase().includes('revoked'));

                if (status === 401 || isExplicitRevoked) {
                    // Token is dead or expired on backend: safe to terminal-purge
                    await SecureTokenStorage.removePendingRevocation(
                        item.token,
                    );
                    result.terminalPurged.push(item.token);
                } else if (status === 403) {
                    // 403 Forbidden (e.g. INVALID_ACCOUNT_TYPE): Token is still valid on backend!
                    // DO NOT purge. Retain in queue.
                    item.retryCount = retryCount + 1;
                    item.lastError =
                        'HTTP 403 Forbidden (retained, valid token)';
                    await SecureTokenStorage.updatePendingRevocationItem(item);
                    result.retained.push(item.token);
                } else if (status === 404) {
                    // 404 Not Found: Route mismatch or proxy issue; DO NOT purge.
                    item.retryCount = retryCount + 1;
                    item.lastError =
                        'HTTP 404 Not Found (retained for route retry)';
                    await SecureTokenStorage.updatePendingRevocationItem(item);
                    result.retained.push(item.token);
                } else if (
                    status === 422 ||
                    status === 429 ||
                    (status >= 500 && status < 600)
                ) {
                    // 422 Validation, 429 Rate Limit, 5xx Server Error: Retain.
                    item.retryCount = retryCount + 1;
                    item.lastError = `HTTP ${status} (transient failure, retained)`;
                    await SecureTokenStorage.updatePendingRevocationItem(item);
                    result.retained.push(item.token);
                    break; // Pause batch on server error or rate limiting
                } else {
                    // Network connection error / timeout: Retain and pause batch until next network reconnect
                    item.retryCount = retryCount + 1;
                    item.lastError = e?.message || 'Network connection error';
                    await SecureTokenStorage.updatePendingRevocationItem(item);
                    result.retained.push(item.token);
                    break;
                }
            }
        }
    } catch (err) {
        console.warn(
            '[SecureTokenStorage] Error during reconcilePendingRevocationQueue:',
            err,
        );
    }

    return result;
}
