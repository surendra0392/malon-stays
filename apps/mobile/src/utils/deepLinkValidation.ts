import { resolveDeepLinkPath } from './deepLinkRouting.ts';

export interface DeepLinkValidationResult {
    allowed: boolean;
    targetRoute: string | null;
    intendedRoute?: string | null;
    reason?: string;
}

export function validatePushDeepLinkPayload(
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
    let route = '';

    if (typeof rawPayload === 'string') {
        route = rawPayload;
    } else if (rawPayload?.booking_reference) {
        route = rawPayload.action_url?.includes('/owner/')
            ? `/(partner)/reservations/${rawPayload.booking_reference}`
            : `/(customer)/bookings/${rawPayload.booking_reference}`;
    } else if (rawPayload?.case_reference) {
        const isOwnerCase =
            Boolean(rawPayload.action_url?.includes('/owner/')) ||
            (currentPrincipalType === 'owner' &&
                !rawPayload.action_url?.includes('/my-support/'));
        route = isOwnerCase
            ? `/(partner)/cases/${rawPayload.case_reference}`
            : `/(customer)/support/${rawPayload.case_reference}`;
    } else if (rawPayload?.ticket_reference) {
        route = `/(customer)/support/ticket/${rawPayload.ticket_reference}`;
    } else if (rawPayload?.settlement_reference) {
        route = `/(partner)/settlements/${rawPayload.settlement_reference}`;
    } else if (rawPayload?.route) {
        route = rawPayload.route;
    } else if (rawPayload?.url || rawPayload?.action_url) {
        route = rawPayload.url ?? rawPayload.action_url ?? '';
    }

    if (!route || typeof route !== 'string') {
        return {
            allowed: false,
            targetRoute: null,
            reason: 'Empty or invalid route target',
        };
    }

    route = resolveDeepLinkPath(route);

    const isPublic =
        route === '/' ||
        route === '/help' ||
        route.startsWith('/legal/') ||
        route.startsWith('/(auth)/') ||
        route === '/(customer)/explore' ||
        route.startsWith('/(customer)/explore/property/');

    if (isPublic) {
        return { allowed: true, targetRoute: route };
    }

    if (route.startsWith('/(customer)')) {
        if (currentPrincipalType !== 'customer') {
            return {
                allowed: false,
                targetRoute: '/(auth)/customer-login',
                intendedRoute: route,
                reason: 'Customer authentication required for this destination',
            };
        }
        return { allowed: true, targetRoute: route };
    }

    if (route.startsWith('/(partner)')) {
        if (currentPrincipalType !== 'owner') {
            return {
                allowed: false,
                targetRoute: '/(auth)/owner-login',
                intendedRoute: route,
                reason: 'Partner authentication required for this destination',
            };
        }
        return { allowed: true, targetRoute: route };
    }

    return {
        allowed: false,
        targetRoute: null,
        reason: 'Route not recognized in application schema',
    };
}
