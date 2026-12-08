export type MobileMascotId =
    | 'welcome'
    | 'search-empty'
    | 'wishlist-empty'
    | 'bookings-empty'
    | 'booking-confirmed'
    | 'booking-upcoming'
    | 'stay-checked-in'
    | 'stay-completed'
    | 'partner-onboarding'
    | 'partner-listing'
    | 'partner-checkin'
    | 'customer-support'
    | 'reviews-empty'
    | 'notifications-clear'
    | 'security-shield'
    | 'verified-success'
    | 'referral-star'
    | 'offline'
    | 'error-not-found'
    | 'error-server';

export interface MobileMascotSpec {
    readonly id: MobileMascotId;
    readonly assetRelPath: string;
    readonly width: number;
    readonly height: number;
    readonly defaultAlt: string;
    readonly decorativeByDefault: boolean;
    readonly context: string;
}

export const MALON_MOBILE_MASCOT_ASSETS: Record<
    MobileMascotId,
    MobileMascotSpec
> = {
    welcome: {
        id: 'welcome',
        assetRelPath: 'assets/mascot/welcome.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow the MalonStays sparrow waving cheerfully',
        decorativeByDefault: true,
        context: 'Onboarding permission prompt and account welcome states',
    },
    'search-empty': {
        id: 'search-empty',
        assetRelPath: 'assets/mascot/search-empty.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow inspecting an empty search result',
        decorativeByDefault: true,
        context: 'Explore empty search and filtered results',
    },
    'wishlist-empty': {
        id: 'wishlist-empty',
        assetRelPath: 'assets/mascot/wishlist-empty.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow holding a heart bookmark plaque',
        decorativeByDefault: true,
        context: 'Saved stays wishlist empty state',
    },
    'bookings-empty': {
        id: 'bookings-empty',
        assetRelPath: 'assets/mascot/bookings-empty.png',
        width: 360,
        height: 360,
        defaultAlt: 'Mallow looking at a blank booking card',
        decorativeByDefault: true,
        context: 'Customer bookings empty state',
    },
    'booking-confirmed': {
        id: 'booking-confirmed',
        assetRelPath: 'assets/mascot/booking-confirmed.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow celebrating a confirmed stay reservation ticket',
        decorativeByDefault: false,
        context: 'Immediate verified booking confirmation celebration banner only',
    },
    'booking-upcoming': {
        id: 'booking-upcoming',
        assetRelPath: 'assets/mascot/booking-upcoming.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow ready with luggage for an upcoming stay arrival',
        decorativeByDefault: false,
        context: 'Confirmed upcoming stay awaiting check-in',
    },
    'stay-checked-in': {
        id: 'stay-checked-in',
        assetRelPath: 'assets/mascot/stay-checked-in.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow highlighting an active checked-in calendar',
        decorativeByDefault: false,
        context: 'Active in-house checked-in stay state',
    },
    'stay-completed': {
        id: 'stay-completed',
        assetRelPath: 'assets/mascot/stay-completed.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow holding a completed checkout calendar',
        decorativeByDefault: false,
        context: 'Checked-out completed stay history state',
    },
    'partner-onboarding': {
        id: 'partner-onboarding',
        assetRelPath: 'assets/mascot/partner-onboarding.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow holding a partner onboarding checklist',
        decorativeByDefault: true,
        context: 'Partner verification and onboarding status guidance',
    },
    'partner-listing': {
        id: 'partner-listing',
        assetRelPath: 'assets/mascot/partner-listing.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow standing beside a partner home listing with key',
        decorativeByDefault: true,
        context: 'Partner empty properties state and listing readiness',
    },
    'partner-checkin': {
        id: 'partner-checkin',
        assetRelPath: 'assets/mascot/partner-checkin.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow holding a front-desk check-in verification clipboard',
        decorativeByDefault: true,
        context: 'Partner reservations and front-desk arrivals empty states',
    },
    'customer-support': {
        id: 'customer-support',
        assetRelPath: 'assets/mascot/customer-support.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow with support headset beside laptop',
        decorativeByDefault: true,
        context: 'Help, support tickets & partner protection cases empty states',
    },
    'reviews-empty': {
        id: 'reviews-empty',
        assetRelPath: 'assets/mascot/reviews-empty.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow holding a five-star stay review card',
        decorativeByDefault: true,
        context: 'Customer and partner empty stay reviews states',
    },
    'notifications-clear': {
        id: 'notifications-clear',
        assetRelPath: 'assets/mascot/notifications-clear.png',
        width: 394,
        height: 360,
        defaultAlt: 'Mallow relaxing contentedly when all notifications are clear',
        decorativeByDefault: true,
        context: 'Customer and partner notifications caught-up empty states',
    },
    'security-shield': {
        id: 'security-shield',
        assetRelPath: 'assets/mascot/security-shield.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow holding a verified safety and privacy shield',
        decorativeByDefault: true,
        context: 'Customer identity KYC privacy notice and security protection',
    },
    'verified-success': {
        id: 'verified-success',
        assetRelPath: 'assets/mascot/verified-success.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow holding a green verified success emblem',
        decorativeByDefault: true,
        context: 'Verified identity, active coupons and reward highlights',
    },
    'referral-star': {
        id: 'referral-star',
        assetRelPath: 'assets/mascot/referral-star.png',
        width: 394,
        height: 360,
        defaultAlt: 'Mallow smiling while holding a warm gold reward star',
        decorativeByDefault: true,
        context: 'Refer & Earn invitations and loyalty rewards hub',
    },
    offline: {
        id: 'offline',
        assetRelPath: 'assets/mascot/offline.png',
        width: 420,
        height: 280,
        defaultAlt: 'Mallow holding phone with offline Wi-Fi symbol',
        decorativeByDefault: false,
        context: 'Offline no-internet exceptional state',
    },
    'error-not-found': {
        id: 'error-not-found',
        assetRelPath: 'assets/mascot/error-not-found.png',
        width: 394,
        height: 360,
        defaultAlt: 'Mallow pondering thoughtfully beneath a question mark',
        decorativeByDefault: true,
        context: 'Generic error fallback mascot',
    },
    'error-server': {
        id: 'error-server',
        assetRelPath: 'assets/mascot/error-server.png',
        width: 394,
        height: 360,
        defaultAlt: 'Mallow alerting unexpectedly when a session or request needs attention',
        decorativeByDefault: true,
        context: 'Session expired and service interruption fallback state',
    },
};

export function resolveMobileMascot(id?: string | null): MobileMascotSpec {
    if (id && id in MALON_MOBILE_MASCOT_ASSETS) {
        return MALON_MOBILE_MASCOT_ASSETS[id as MobileMascotId];
    }

    return MALON_MOBILE_MASCOT_ASSETS['error-not-found'];
}

export interface MobileBookingMascotContext {
    status?: string | null;
    fulfillmentStatus?: string | null;
    isCheckedIn?: boolean;
    checkedInAt?: string | null;
    isCheckedOut?: boolean;
    checkedOutAt?: string | null;
    isNoShow?: boolean;
    requiresRefundReview?: boolean;
    justConfirmed?: boolean;
}

export function resolveMobileBookingLifecycleMascot(
    ctx: MobileBookingMascotContext,
):
    | 'booking-confirmed'
    | 'booking-upcoming'
    | 'stay-checked-in'
    | 'stay-completed'
    | null {
    const statusOk =
        typeof ctx.status === 'string' &&
        ctx.status.trim().toLowerCase() === 'confirmed';

    if (!statusOk || ctx.requiresRefundReview || ctx.isNoShow) {
        return null;
    }

    const fulfillment = ctx.fulfillmentStatus?.trim().toLowerCase() ?? '';
    if (fulfillment === 'no_show' || fulfillment === 'review_required') {
        return null;
    }

    if (
        ctx.isCheckedOut ||
        Boolean(ctx.checkedOutAt) ||
        fulfillment === 'checked_out'
    ) {
        return 'stay-completed';
    }

    if (
        ctx.isCheckedIn ||
        Boolean(ctx.checkedInAt) ||
        fulfillment === 'checked_in'
    ) {
        return 'stay-checked-in';
    }

    return ctx.justConfirmed ? 'booking-confirmed' : 'booking-upcoming';
}

export function isVerifiedMobileBookingMascotEligible(
    status?: string | null,
    options?: Omit<MobileBookingMascotContext, 'status'>,
): boolean {
    const statusOk =
        typeof status === 'string' &&
        status.trim().toLowerCase() === 'confirmed';

    if (!statusOk) {
        return false;
    }

    if (!options) {
        return true;
    }

    return (
        resolveMobileBookingLifecycleMascot({
            status,
            ...options,
        }) !== null
    );
}
