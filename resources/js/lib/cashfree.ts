export type CashfreeCheckoutMode = 'sandbox' | 'production';

export type CashfreeCheckoutOutcome =
    | { status: 'completed'; message?: string }
    | { status: 'redirecting' }
    | { status: 'cancelled'; message: string }
    | { status: 'failed'; message: string };

/**
 * Dynamically load Cashfree JS SDK (@cashfreepayments/cashfree-js) on demand
 * and launch Cashfree Checkout using a server-generated payment_session_id.
 *
 * Client checkout completion is NEVER treated as payment proof; callers MUST
 * invoke MalonStays' authoritative backend verify endpoint afterward.
 */
export async function launchCashfreeCheckout(params: {
    paymentSessionId: string;
    mode?: string;
    returnUrl?: string;
    redirectTarget?: '_self' | '_modal';
}): Promise<CashfreeCheckoutOutcome> {
    const mode: CashfreeCheckoutMode =
        params.mode === 'production' ? 'production' : 'sandbox';

    if (!params.paymentSessionId || params.paymentSessionId.trim() === '') {
        return {
            status: 'failed',
            message:
                'Cashfree payment session is missing. Please refresh and try again.',
        };
    }

    try {
        const { load } = await import('@cashfreepayments/cashfree-js');
        const cashfree = await load({ mode });

        if (!cashfree) {
            return {
                status: 'failed',
                message:
                    'Unable to initialize Cashfree Checkout SDK. Please check your internet connection.',
            };
        }

        const result = (await cashfree.checkout({
            paymentSessionId: params.paymentSessionId,
            redirectTarget: params.redirectTarget ?? '_modal',
            ...(params.returnUrl ? { returnUrl: params.returnUrl } : {}),
        })) as
            | {
                  error?: { message?: string; code?: string };
                  redirect?: boolean;
                  paymentDetails?: { paymentMessage?: string };
              }
            | undefined;

        if (!result) {
            return {
                status: 'cancelled',
                message:
                    'Payment checkout was closed before completion. You can retry within your hold window.',
            };
        }

        if (result.redirect) {
            return { status: 'redirecting' };
        }

        if (result.error) {
            const rawMessage =
                result.error.message ||
                'Payment was not completed at Cashfree. Please try again.';
            const cancelled = /cancel|close|dismiss|abort/i.test(rawMessage);

            return {
                status: cancelled ? 'cancelled' : 'failed',
                message: rawMessage,
            };
        }

        return {
            status: 'completed',
            message: result.paymentDetails?.paymentMessage,
        };
    } catch (error: unknown) {
        return {
            status: 'failed',
            message:
                error instanceof Error
                    ? error.message
                    : 'Unable to load Cashfree Checkout SDK. Please try again.',
        };
    }
}
