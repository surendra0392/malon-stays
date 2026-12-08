declare module '@cashfreepayments/cashfree-js' {
    export type CashfreeMode = 'sandbox' | 'production';

    export interface CashfreeCheckoutOptions {
        paymentSessionId: string;
        redirectTarget?: '_self' | '_blank' | '_top' | '_modal' | HTMLElement;
        returnUrl?: string;
        appearance?: Record<string, string>;
    }

    export interface CashfreeCheckoutResult {
        error?: {
            message?: string;
            code?: string;
            type?: string;
        };
        redirect?: boolean;
        paymentDetails?: {
            paymentMessage?: string;
        };
    }

    export interface CashfreeInstance {
        checkout(
            options: CashfreeCheckoutOptions,
        ): Promise<CashfreeCheckoutResult | undefined>;
        version?: string;
    }

    export function load(params?: {
        mode?: CashfreeMode;
    }): Promise<CashfreeInstance | null>;
}
