import { CustomerApi } from '../api/customer.ts';
import type { PaymentOrderPayload, Reservation } from '../api/types.ts';

export interface CashfreeNativeStartParams {
    orderId: string;
    paymentSessionId: string;
    environment: 'SANDBOX' | 'PRODUCTION';
    theme: {
        navigationBarBackgroundColor: string;
        navigationBarTextColor: string;
        buttonBackgroundColor: string;
        buttonTextColor: string;
        backgroundColor: string;
        primaryTextColor: string;
        secondaryTextColor: string;
    };
}

export interface NativeCashfreeModule {
    startCheckout(
        params: CashfreeNativeStartParams,
    ): Promise<CashfreeCheckoutReturnPayload>;
}

export interface CashfreeCheckoutReturnPayload {
    order_id: string;
}

export interface PaymentCheckoutResult {
    success: boolean;
    reservation?: Reservation;
    error?: string;
    cancelled?: boolean;
    deferred?: boolean;
}

function resolveNativeCashfreeModule(): NativeCashfreeModule | null {
    try {
        // eslint-disable-next-line @typescript-eslint/no-require-imports
        const RN = require('react-native');
        if (RN?.Platform?.OS === 'web') {
            return null;
        }
        const hasNativeBridge = Boolean(
            RN?.NativeModules?.CashfreePgApi ||
            RN?.TurboModuleRegistry?.get?.('CashfreePgApi'),
        );
        if (!hasNativeBridge) {
            return null;
        }

        // eslint-disable-next-line @typescript-eslint/no-require-imports
        const CF = require('react-native-cashfree-pg-sdk');
        // eslint-disable-next-line @typescript-eslint/no-require-imports
        const Contract = require('cashfree-pg-api-contract');

        const gatewayService = CF?.CFPaymentGatewayService;
        const CFSession = Contract?.CFSession;
        const CFEnvironment = Contract?.CFEnvironment;
        const CFDropCheckoutPayment = Contract?.CFDropCheckoutPayment;
        const CFThemeBuilder = Contract?.CFThemeBuilder;

        if (
            !gatewayService ||
            typeof gatewayService.setCallback !== 'function' ||
            typeof gatewayService.doPayment !== 'function' ||
            !CFSession ||
            !CFEnvironment ||
            !CFDropCheckoutPayment
        ) {
            return null;
        }

        return {
            startCheckout(
                params: CashfreeNativeStartParams,
            ): Promise<CashfreeCheckoutReturnPayload> {
                return new Promise((resolve, reject) => {
                    let settled = false;
                    const cleanup = () => {
                        try {
                            gatewayService.removeCallback();
                        } catch {
                            // Ignore cleanup errors if callback was already removed
                        }
                    };

                    gatewayService.setCallback({
                        onVerify(orderID: string) {
                            if (settled) {
                                return;
                            }
                            settled = true;
                            cleanup();
                            resolve({ order_id: orderID || params.orderId });
                        },
                        onError(error: any, orderID: string) {
                            if (settled) {
                                return;
                            }
                            settled = true;
                            cleanup();
                            const errObj: any = new Error(
                                error?.getMessage?.() ||
                                    error?.message ||
                                    'Cashfree checkout did not complete.',
                            );
                            errObj.code =
                                error?.getCode?.() || error?.code || 'CF_ERROR';
                            errObj.status =
                                error?.getStatus?.() || error?.status;
                            errObj.type = error?.getType?.() || error?.type;
                            errObj.orderId = orderID || params.orderId;
                            reject(errObj);
                        },
                    });

                    try {
                        const env =
                            params.environment === 'PRODUCTION'
                                ? CFEnvironment.PRODUCTION
                                : CFEnvironment.SANDBOX;
                        const session = new CFSession(
                            params.paymentSessionId,
                            params.orderId,
                            env,
                        );
                        const theme = CFThemeBuilder
                            ? new CFThemeBuilder()
                                  .setNavigationBarBackgroundColor(
                                      params.theme.navigationBarBackgroundColor,
                                  )
                                  .setNavigationBarTextColor(
                                      params.theme.navigationBarTextColor,
                                  )
                                  .setButtonBackgroundColor(
                                      params.theme.buttonBackgroundColor,
                                  )
                                  .setButtonTextColor(
                                      params.theme.buttonTextColor,
                                  )
                                  .setBackgroundColor(
                                      params.theme.backgroundColor,
                                  )
                                  .setPrimaryTextColor(
                                      params.theme.primaryTextColor,
                                  )
                                  .setSecondaryTextColor(
                                      params.theme.secondaryTextColor,
                                  )
                                  .build()
                            : null;

                        const dropPayment = new CFDropCheckoutPayment(
                            session,
                            null,
                            theme,
                        );
                        gatewayService.doPayment(dropPayment);
                    } catch (launchErr) {
                        if (!settled) {
                            settled = true;
                            cleanup();
                            reject(launchErr);
                        }
                    }
                });
            },
        };
    } catch {
        return null;
    }
}

let testNativeModuleOverride: NativeCashfreeModule | null | undefined;

export function classifyCashfreeError(
    err: any,
    _platformOs?: string,
): { cancelled: boolean; message: string } {
    const code = String(err?.code ?? '').toLowerCase();
    const status = String(err?.status ?? '').toLowerCase();
    const rawDescription =
        typeof err?.description === 'string' && err.description.trim() !== ''
            ? err.description.trim()
            : typeof err?.message === 'string' && err.message.trim() !== ''
              ? err.message.trim()
              : '';
    const lowerDesc = rawDescription.toLowerCase();

    const isCancelled =
        code === 'action_cancelled' ||
        code === 'user_cancelled' ||
        status === 'cancelled' ||
        status === 'user_dropped' ||
        lowerDesc.includes('cancel') ||
        lowerDesc.includes('dismiss') ||
        lowerDesc.includes('aborted') ||
        lowerDesc.includes('user dropped');

    if (isCancelled) {
        return {
            cancelled: true,
            message: 'Payment was cancelled before completion.',
        };
    }

    return {
        cancelled: false,
        message: rawDescription || 'Payment processing could not be completed.',
    };
}

/**
 * Cashfree Payments native mobile SDK wrapper & server-authoritative reconciliation service.
 *
 * SDK onVerify callbacks are NEVER treated as proof of payment — callers must always verify
 * order/payment state authoritatively through MalonStays backend APIs.
 */
export class CashfreePaymentService {
    static setNativeModuleForTesting(
        module: NativeCashfreeModule | null | undefined,
    ): void {
        testNativeModuleOverride = module;
    }

    private static getNativeModule(): NativeCashfreeModule | null {
        if (testNativeModuleOverride !== undefined) {
            return testNativeModuleOverride;
        }
        return resolveNativeCashfreeModule();
    }

    static isAvailable(): boolean {
        const mod = this.getNativeModule();
        return Boolean(mod && typeof mod.startCheckout === 'function');
    }

    /**
     * Launch native Cashfree Drop Checkout using server-generated payment_session_id & order_id.
     */
    static async openCheckout(
        payload: PaymentOrderPayload,
        _customerDetails?: { name?: string; email?: string; phone?: string },
    ): Promise<CashfreeCheckoutReturnPayload> {
        const nativeModule = this.getNativeModule();
        if (
            !nativeModule ||
            typeof nativeModule.startCheckout !== 'function'
        ) {
            throw new Error(
                'Native Cashfree payment checkout is unavailable in this build. Use a native Android or iOS development/release build (not Expo Go or Web).',
            );
        }

        const orderId = (payload.order_id || '').trim();
        const paymentSessionId = (payload.payment_session_id || '').trim();
        if (!orderId || !paymentSessionId) {
            throw new Error(
                'Incomplete Cashfree payment session payload returned by server.',
            );
        }

        const environment =
            payload.mode === 'production' ? 'PRODUCTION' : 'SANDBOX';
        const primaryBrandColor = payload.theme?.color || '#2E2A26';

        const result = await nativeModule.startCheckout({
            orderId,
            paymentSessionId,
            environment,
            theme: {
                navigationBarBackgroundColor: primaryBrandColor,
                navigationBarTextColor: '#F9F6F1',
                buttonBackgroundColor: primaryBrandColor,
                buttonTextColor: '#F9F6F1',
                backgroundColor: '#F9F6F1',
                primaryTextColor: '#2E2A26',
                secondaryTextColor: '#6B655E',
            },
        });

        if (!result?.order_id) {
            throw new Error(
                'Incomplete payment return payload received from Cashfree checkout.',
            );
        }

        return { order_id: result.order_id };
    }

    /**
     * Full backend-authoritative Cashfree checkout lifecycle:
     * 1. Check native Cashfree SDK availability
     * 2. Request server-created Cashfree order + payment_session_id
     * 3. Launch native Cashfree Checkout
     * 4. Verify payment status authoritatively on MalonStays backend
     */
    static async checkout(
        bookingReference: string,
        customerDetails: { name: string; email: string; phone?: string },
    ): Promise<PaymentCheckoutResult> {
        let platformOs: string | undefined;
        try {
            // eslint-disable-next-line @typescript-eslint/no-require-imports
            platformOs = require('react-native')?.Platform?.OS;
        } catch {
            platformOs = undefined;
        }

        try {
            if (!this.isAvailable()) {
                return {
                    success: false,
                    deferred: true,
                    error: 'Native Cashfree checkout requires an Android or iOS development/release build (not Expo Go or Web).',
                };
            }

            const initRes = await CustomerApi.initiatePayment(bookingReference);
            const payload = initRes.data;

            if (!payload || !payload.payment_session_id) {
                return {
                    success: false,
                    error: 'Cashfree payment session could not be created.',
                };
            }

            const returnData = await this.openCheckout(
                payload,
                customerDetails,
            );

            // Authoritative server-side verification via Cashfree Get Order / Get Payments APIs
            const verifyRes = await CustomerApi.verifyPayment(
                bookingReference,
                { order_id: returnData.order_id },
            );

            return {
                success: true,
                reservation: verifyRes.data,
            };
        } catch (err: any) {
            const classified = classifyCashfreeError(err, platformOs);
            if (classified.cancelled) {
                return {
                    success: false,
                    cancelled: true,
                    error: classified.message,
                };
            }

            return {
                success: false,
                error: classified.message,
            };
        }
    }

    /**
     * Reconcile payment status on app foreground resume or user status check.
     */
    static async reconcile(bookingReference: string): Promise<any> {
        return CustomerApi.getPaymentStatus(bookingReference);
    }
}

export const CashfreeService = CashfreePaymentService;
