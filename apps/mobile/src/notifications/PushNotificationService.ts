import { Platform } from 'react-native';
import * as Notifications from 'expo-notifications';
import * as SecureStore from 'expo-secure-store';
import { CustomerApi } from '../api/customer';
import { OwnerApi } from '../api/owner';
import { SecureTokenStorage } from '../auth/SecureTokenStorage';
import {
    validatePushDeepLinkPayload,
    type DeepLinkValidationResult,
} from '../utils/deepLinkValidation';

export type { DeepLinkValidationResult };

// Configure notification presentation for foreground alerts
Notifications.setNotificationHandler({
    handleNotification: async () => ({
        shouldShowBanner: true,
        shouldShowList: true,
        shouldPlaySound: true,
        shouldSetBadge: true,
    }),
});

const PUSH_PROMPT_RECORD_KEY = 'malonstays_push_prompt_history';
const PUSH_REGISTRATION_STATE_KEY = 'malonstays_push_registered_state';

function getExpoConfigMetadata(): {
    projectId?: string;
    version: string;
} {
    try {
        // eslint-disable-next-line @typescript-eslint/no-require-imports
        const constantsMod = require('expo-constants');
        const constants = constantsMod?.default ?? constantsMod;
        const expoConfig = constants?.expoConfig;
        return {
            projectId: expoConfig?.extra?.eas?.projectId,
            version:
                typeof expoConfig?.version === 'string' &&
                expoConfig.version.trim() !== ''
                    ? expoConfig.version
                    : '1.0.0',
        };
    } catch {
        return { version: '1.0.0' };
    }
}

export type PushRequestContext =
    | 'booking_placed'
    | 'settings_toggle'
    | 'owner_onboarding'
    | 'in_app_prompt'
    | 'manual_refresh';

export class PushNotificationService {
    /**
     * Configure required Android notification channels before requesting or receiving push alerts.
     */
    static async configureAndroidChannels(): Promise<void> {
        try {
            if (
                Platform.OS === 'android' &&
                typeof Notifications.setNotificationChannelAsync === 'function'
            ) {
                await Notifications.setNotificationChannelAsync(
                    'malonstays_transactions',
                    {
                        name: 'MalonStays Booking & Stay Alerts',
                        importance: Notifications.AndroidImportance.HIGH,
                        vibrationPattern: [0, 250, 250, 250],
                        lightColor: '#7A8166',
                        sound: 'default',
                    },
                );
            }
        } catch {
            // Non-blocking fallback for simulated environments
        }
    }

    /**
     * Request notification permission after an explicit user action.
     * Triggers native OS notification permission dialog on Android 13+ and iOS.
     */
    static async requestInitialPermissionsOnInstall(): Promise<boolean> {
        try {
            const currentStatus = await this.checkPermissionStatus();
            if (currentStatus === Notifications.PermissionStatus.GRANTED) {
                return true;
            }

            const { status } = await Notifications.requestPermissionsAsync({
                ios: {
                    allowAlert: true,
                    allowBadge: true,
                    allowSound: true,
                },
            });

            return status === Notifications.PermissionStatus.GRANTED;
        } catch {
            return false;
        }
    }

    /**
     * Check OS permission status without triggering any user prompt.
     */
    static async checkPermissionStatus(): Promise<Notifications.PermissionStatus> {
        try {
            const settings = await Notifications.getPermissionsAsync();
            return settings.status;
        } catch {
            return Notifications.PermissionStatus.UNDETERMINED;
        }
    }

    /**
     * Request push notification permission contextually during high-intent user moments.
     * Avoids cold-start prompt nagging by caching previous user dismissals.
     */
    static async requestPushPermissionsContextually(
        context: PushRequestContext,
        accountType: 'customer' | 'partner',
        forcePrompt: boolean = false,
    ): Promise<{ granted: boolean; pushToken: string | null }> {
        try {
            const currentStatus = await this.checkPermissionStatus();

            // If already granted, ensure token is registered
            if (currentStatus === Notifications.PermissionStatus.GRANTED) {
                const token =
                    await this.registerForPushNotifications(accountType);
                return { granted: true, pushToken: token };
            }

            // If previously denied and not a direct user settings toggle, respect the choice and do not nag
            if (
                currentStatus === Notifications.PermissionStatus.DENIED &&
                !forcePrompt &&
                context !== 'settings_toggle'
            ) {
                return { granted: false, pushToken: null };
            }

            // Check if user has already declined in this session/app lifetime unless forcePrompt is requested
            const historyRaw = await SecureStore.getItemAsync(
                PUSH_PROMPT_RECORD_KEY,
            ).catch(() => null);
            if (historyRaw && !forcePrompt && context === 'in_app_prompt') {
                let history: Record<string, unknown> = {};
                try {
                    history = JSON.parse(historyRaw);
                } catch {
                    return { granted: false, pushToken: null };
                }
                const declined = (
                    history[context] as
                        | {
                              declinedCount?: number;
                          }
                        | undefined
                )?.declinedCount;
                if (declined !== undefined && declined >= 2) {
                    return { granted: false, pushToken: null };
                }
            }

            // Request permissions from OS
            const requestResult = await Notifications.requestPermissionsAsync({
                ios: {
                    allowAlert: true,
                    allowBadge: true,
                    allowSound: true,
                },
            });

            if (
                requestResult.status !== Notifications.PermissionStatus.GRANTED
            ) {
                // Record prompt outcome
                try {
                    const history = historyRaw
                        ? (JSON.parse(historyRaw) as Record<string, unknown>)
                        : {};
                    const prev =
                        (
                            history[context] as
                                | {
                                      declinedCount?: number;
                                  }
                                | undefined
                        )?.declinedCount || 0;
                    history[context] = {
                        lastPromptedAt: Date.now(),
                        declinedCount: prev + 1,
                    };
                    await SecureStore.setItemAsync(
                        PUSH_PROMPT_RECORD_KEY,
                        JSON.stringify(history),
                    );
                } catch {
                    // Non-blocking
                }
                return { granted: false, pushToken: null };
            }

            // Permission granted - register token with backend
            const token = await this.registerForPushNotifications(accountType);
            return { granted: true, pushToken: token };
        } catch {
            return { granted: false, pushToken: null };
        }
    }

    /**
     * Register push token with backend bound to current authenticated principal.
     */
    static async registerForPushNotifications(
        accountType: 'customer' | 'partner',
    ): Promise<string | null> {
        try {
            const currentStatus = await this.checkPermissionStatus();
            if (currentStatus !== Notifications.PermissionStatus.GRANTED) {
                return null;
            }

            const { projectId, version } = getExpoConfigMetadata();
            await this.configureAndroidChannels();
            const tokenData = await Notifications.getExpoPushTokenAsync(
                projectId ? { projectId } : undefined,
            ).catch(() => null);
            if (!tokenData || !tokenData.data) {
                return null;
            }

            const pushToken = tokenData.data;
            const installationId = await SecureTokenStorage.getInstallationId();

            const payload = {
                device_installation_id: installationId,
                push_token: pushToken,
                platform:
                    Platform.OS === 'ios'
                        ? ('ios' as const)
                        : ('android' as const),
                app_version: version,
                device_name: `${Platform.OS.toUpperCase()} Mobile Device`,
            };

            if (accountType === 'customer') {
                await CustomerApi.registerDevice(payload);
            } else {
                await OwnerApi.registerDevice(payload);
            }

            await SecureStore.setItemAsync(
                PUSH_REGISTRATION_STATE_KEY,
                JSON.stringify({ accountType, installationId }),
            ).catch(() => {});

            return pushToken;
        } catch {
            return null;
        }
    }

    /**
     * Unregister device on logout or session purge.
     */
    static async unregisterDevice(
        accountType: 'customer' | 'partner',
        authTokenOverride?: string,
    ): Promise<void> {
        const installationId = await SecureTokenStorage.getInstallationId();
        try {
            if (accountType === 'customer') {
                await CustomerApi.unregisterDevice(installationId);
            } else {
                await OwnerApi.unregisterDevice(installationId);
            }
            await SecureTokenStorage.clearPendingDeviceUnregister();
        } catch {
            const activeToken =
                authTokenOverride ||
                (await SecureTokenStorage.getToken().catch(() => null));
            if (activeToken) {
                await SecureTokenStorage.recordPendingDeviceUnregister({
                    accountType,
                    installationId,
                    token: activeToken,
                    recordedAt: Date.now(),
                });
            }
        } finally {
            await SecureStore.deleteItemAsync(
                PUSH_REGISTRATION_STATE_KEY,
            ).catch(() => {});
        }
    }

    static async reconcilePendingUnregister(
        requester: (
            endpoint: string,
            options: {
                method: string;
                headers: Record<string, string>;
            },
        ) => Promise<any>,
    ): Promise<void> {
        try {
            const pending =
                await SecureTokenStorage.getPendingDeviceUnregister();
            if (!pending) {
                return;
            }
            if (Date.now() - pending.recordedAt > 7 * 24 * 60 * 60 * 1000) {
                await SecureTokenStorage.clearPendingDeviceUnregister();
                return;
            }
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
        } catch (err: any) {
            if (err?.status === 401) {
                await SecureTokenStorage.clearPendingDeviceUnregister();
            }
        }
    }

    static async syncBadgeCount(count: number): Promise<void> {
        try {
            if (
                Platform.OS !== 'web' &&
                typeof Notifications.setBadgeCountAsync === 'function'
            ) {
                await Notifications.setBadgeCountAsync(Math.max(0, count));
            }
        } catch {
            // Non-blocking fallback
        }
    }

    /**
     * Validate incoming deep-link payloads to ensure strict session authorization
     * and guard against cross-role privilege access or open redirects.
     */
    static validateDeepLink(
        rawPayload:
            | {
                  url?: string;
                  route?: string;
                  action_url?: string;
                  booking_reference?: string;
                  case_reference?: string;
                  ticket_reference?: string;
                  settlement_reference?: string;
                  data?: Record<string, unknown>;
              }
            | string,
        currentPrincipalType: 'customer' | 'owner' | null,
    ): DeepLinkValidationResult {
        return validatePushDeepLinkPayload(rawPayload, currentPrincipalType);
    }

    /**
     * Add listener for foreground notification receipt.
     */
    static addNotificationReceivedListener(
        callback: (notification: Notifications.Notification) => void,
    ) {
        return Notifications.addNotificationReceivedListener(callback);
    }

    /**
     * Add listener for notification tap / interaction.
     */
    static addNotificationResponseReceivedListener(
        callback: (response: Notifications.NotificationResponse) => void,
    ) {
        return Notifications.addNotificationResponseReceivedListener(callback);
    }

    static getLastNotificationResponseAsync() {
        return Notifications.getLastNotificationResponseAsync();
    }
}
