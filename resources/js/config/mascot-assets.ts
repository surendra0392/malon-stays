export type MascotAssetId =
    | 'welcome'
    | 'search-empty'
    | 'map-discovery'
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
    | 'offline'
    | 'error-not-found'
    | 'error-server'
    | 'lifestyle-student'
    | 'lifestyle-wfh'
    | 'lifestyle-coliving'
    | 'lifestyle-dining'
    | 'lifestyle-settling-in'
    | 'lifestyle-commute'
    | 'explore-places'
    | 'community-friends'
    | 'search-guide'
    | 'referral-star';

export interface MascotAssetSpec {
    readonly id: MascotAssetId;
    readonly src: string;
    readonly width: number;
    readonly height: number;
    readonly defaultAlt: string;
    readonly decorativeByDefault: boolean;
    readonly category:
        | 'onboarding-auth'
        | 'empty-state'
        | 'success-verified'
        | 'partner'
        | 'support'
        | 'offline-error'
        | 'lifestyle'
        | 'referral';
    readonly context: string;
}

export const MALON_MASCOT_ASSETS: Record<MascotAssetId, MascotAssetSpec> = {
    welcome: {
        id: 'welcome',
        src: '/brand/malon/mascot/welcome.webp',
        width: 576,
        height: 384,
        defaultAlt: 'Mallow the MalonStays sparrow waving with its satchel',
        decorativeByDefault: true,
        category: 'onboarding-auth',
        context: 'Customer and partner portal welcome accent',
    },
    'search-empty': {
        id: 'search-empty',
        src: '/brand/malon/mascot/search-empty.webp',
        width: 510,
        height: 340,
        defaultAlt:
            'Mallow inspecting an empty stay search with a magnifying glass',
        decorativeByDefault: true,
        category: 'empty-state',
        context: 'No search results and active filter mismatch empty state',
    },
    'map-discovery': {
        id: 'map-discovery',
        src: '/brand/malon/mascot/map-discovery.webp',
        width: 510,
        height: 340,
        defaultAlt:
            'Mallow exploring a destination map with a magnifying glass',
        decorativeByDefault: true,
        category: 'empty-state',
        context: 'City destination empty stay state',
    },
    'wishlist-empty': {
        id: 'wishlist-empty',
        src: '/brand/malon/mascot/wishlist-empty.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow holding a heart bookmark plaque',
        decorativeByDefault: true,
        category: 'empty-state',
        context: 'Empty saved stays wishlist state',
    },
    'bookings-empty': {
        id: 'bookings-empty',
        src: '/brand/malon/mascot/bookings-empty.webp',
        width: 400,
        height: 400,
        defaultAlt: 'Mallow checking a blank reservation calendar card',
        decorativeByDefault: true,
        category: 'empty-state',
        context: 'Empty customer reservations state',
    },
    'booking-confirmed': {
        id: 'booking-confirmed',
        src: '/brand/malon/mascot/booking-confirmed.webp',
        width: 510,
        height: 340,
        defaultAlt:
            'Mallow celebrating a verified stay booking confirmation ticket',
        decorativeByDefault: false,
        category: 'success-verified',
        context:
            'Immediate verified booking confirmation celebration banner only',
    },
    'booking-upcoming': {
        id: 'booking-upcoming',
        src: '/brand/malon/mascot/booking-upcoming.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow ready with luggage for an upcoming stay arrival',
        decorativeByDefault: false,
        category: 'success-verified',
        context: 'Confirmed upcoming stay awaiting check-in',
    },
    'stay-checked-in': {
        id: 'stay-checked-in',
        src: '/brand/malon/mascot/stay-checked-in.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow highlighting an active checked-in calendar',
        decorativeByDefault: false,
        category: 'success-verified',
        context: 'Active in-house checked-in stay state',
    },
    'stay-completed': {
        id: 'stay-completed',
        src: '/brand/malon/mascot/stay-completed.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow holding a completed checkout calendar',
        decorativeByDefault: false,
        category: 'success-verified',
        context: 'Checked-out completed stay history state',
    },
    'partner-onboarding': {
        id: 'partner-onboarding',
        src: '/brand/malon/mascot/partner-onboarding.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow holding a partner onboarding checklist',
        decorativeByDefault: true,
        category: 'partner',
        context: 'Partner onboarding and become-a-partner workflow',
    },
    'partner-listing': {
        id: 'partner-listing',
        src: '/brand/malon/mascot/partner-listing.webp',
        width: 510,
        height: 340,
        defaultAlt:
            'Mallow standing beside a cozy property ready to list with a house key',
        decorativeByDefault: true,
        category: 'partner',
        context: 'Partner empty property portfolio and host CTA companion',
    },
    'partner-checkin': {
        id: 'partner-checkin',
        src: '/brand/malon/mascot/partner-checkin.webp',
        width: 510,
        height: 340,
        defaultAlt:
            'Mallow holding a front-desk check-in verification clipboard',
        decorativeByDefault: true,
        category: 'partner',
        context: 'Partner front-desk arrivals and reservations empty states',
    },
    'customer-support': {
        id: 'customer-support',
        src: '/brand/malon/mascot/customer-support.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow wearing a support headset next to a laptop',
        decorativeByDefault: true,
        category: 'support',
        context: 'Support center and contact assistance section',
    },
    'reviews-empty': {
        id: 'reviews-empty',
        src: '/brand/malon/mascot/reviews-empty.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow holding a five-star stay review card',
        decorativeByDefault: true,
        category: 'empty-state',
        context: 'Customer review prompt and partner reviews empty state',
    },
    'notifications-clear': {
        id: 'notifications-clear',
        src: '/brand/malon/mascot/notifications-clear.webp',
        width: 438,
        height: 400,
        defaultAlt:
            'Mallow relaxing contentedly when all notifications are clear',
        decorativeByDefault: true,
        category: 'empty-state',
        context: 'Customer and partner notifications caught-up empty states',
    },
    'security-shield': {
        id: 'security-shield',
        src: '/brand/malon/mascot/security-shield.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow holding a verified safety and privacy shield',
        decorativeByDefault: true,
        category: 'onboarding-auth',
        context: 'Customer identity KYC privacy notice and security protection',
    },
    'verified-success': {
        id: 'verified-success',
        src: '/brand/malon/mascot/verified-success.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow holding a green verified success emblem',
        decorativeByDefault: true,
        category: 'success-verified',
        context:
            'Verified KYC status, approved partner applications, and support acknowledgement',
    },
    offline: {
        id: 'offline',
        src: '/brand/malon/mascot/offline.webp',
        width: 480,
        height: 320,
        defaultAlt:
            'Mallow looking at a phone showing an offline connection symbol',
        decorativeByDefault: false,
        category: 'offline-error',
        context: 'PWA offline fallback screen',
    },
    'error-not-found': {
        id: 'error-not-found',
        src: '/brand/malon/mascot/error-not-found.webp',
        width: 438,
        height: 400,
        defaultAlt: 'Mallow thinking curiously beneath a question mark',
        decorativeByDefault: true,
        category: 'offline-error',
        context: 'HTTP 404 not found and generic mascot fallback',
    },
    'error-server': {
        id: 'error-server',
        src: '/brand/malon/mascot/error-server.webp',
        width: 438,
        height: 400,
        defaultAlt:
            'Mallow reacting with surprise to an unexpected service interruption',
        decorativeByDefault: true,
        category: 'offline-error',
        context: 'HTTP 403, 419, 429, 500 and 503 error cards',
    },
    'lifestyle-student': {
        id: 'lifestyle-student',
        src: '/brand/malon/mascot/lifestyle-student.webp',
        width: 576,
        height: 384,
        defaultAlt:
            'Mallow studying comfortably at a desk with books and laptop',
        decorativeByDefault: true,
        category: 'lifestyle',
        context: 'Student and exam stay lifestyle story',
    },
    'lifestyle-wfh': {
        id: 'lifestyle-wfh',
        src: '/brand/malon/mascot/lifestyle-wfh.webp',
        width: 576,
        height: 384,
        defaultAlt:
            'Mallow working remotely with headphones and warm mug at a desk',
        decorativeByDefault: true,
        category: 'lifestyle',
        context: 'Work-from-home stay lifestyle story',
    },
    'lifestyle-coliving': {
        id: 'lifestyle-coliving',
        src: '/brand/malon/mascot/lifestyle-coliving.webp',
        width: 576,
        height: 384,
        defaultAlt: 'Two Mallow companions sharing cozy living space on a sofa',
        decorativeByDefault: true,
        category: 'lifestyle',
        context: 'Shared living and community stay lifestyle story',
    },
    'lifestyle-dining': {
        id: 'lifestyle-dining',
        src: '/brand/malon/mascot/lifestyle-dining.webp',
        width: 576,
        height: 384,
        defaultAlt: 'Mallow enjoying a warm homestyle meal at the dining table',
        decorativeByDefault: true,
        category: 'lifestyle',
        context: 'Homestyle dining and meal plan story',
    },
    'lifestyle-settling-in': {
        id: 'lifestyle-settling-in',
        src: '/brand/malon/mascot/lifestyle-settling-in.webp',
        width: 576,
        height: 384,
        defaultAlt:
            'Mallow relaxing comfortably with a laptop in a quiet homestay lounge',
        decorativeByDefault: true,
        category: 'lifestyle',
        context: 'Homestay and peaceful settled stay lifestyle story',
    },
    'lifestyle-commute': {
        id: 'lifestyle-commute',
        src: '/brand/malon/mascot/lifestyle-commute.webp',
        width: 576,
        height: 384,
        defaultAlt:
            'Mallow carrying a work bag and ID lanyard on a city commute',
        decorativeByDefault: true,
        category: 'lifestyle',
        context: 'Monthly working-professional relocation and commute story',
    },
    'explore-places': {
        id: 'explore-places',
        src: '/brand/malon/mascot/explore-places.webp',
        width: 510,
        height: 340,
        defaultAlt:
            'Mallow exploring MalonStays launch cities with a map pin and backpack',
        decorativeByDefault: true,
        category: 'lifestyle',
        context: 'Public About launch cities showcase companion',
    },
    'community-friends': {
        id: 'community-friends',
        src: '/brand/malon/mascot/community-friends.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Two Mallow sparrow friends greeting together cheerfully',
        decorativeByDefault: true,
        category: 'lifestyle',
        context: 'Public About community and social connection banner',
    },
    'search-guide': {
        id: 'search-guide',
        src: '/brand/malon/mascot/search-guide.webp',
        width: 510,
        height: 340,
        defaultAlt: 'Mallow looking curiously through a magnifying glass',
        decorativeByDefault: true,
        category: 'support',
        context: 'How It Works platform discovery and stay clarity companion',
    },
    'referral-star': {
        id: 'referral-star',
        src: '/brand/malon/mascot/referral-star.webp',
        width: 438,
        height: 400,
        defaultAlt: 'Mallow smiling while holding a warm gold star',
        decorativeByDefault: true,
        category: 'referral',
        context: 'Referral invitation companion, coupons and rewards accents',
    },
};

export function resolveMascotAsset(id?: string | null): MascotAssetSpec {
    if (id && id in MALON_MASCOT_ASSETS) {
        return MALON_MASCOT_ASSETS[id as MascotAssetId];
    }

    return MALON_MASCOT_ASSETS['error-not-found'];
}

export interface BookingMascotContext {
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

export function resolveBookingLifecycleMascot(
    ctx: BookingMascotContext,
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

export function isVerifiedBookingMascotEligible(
    status?: string | null,
    options?: Omit<BookingMascotContext, 'status'>,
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
        resolveBookingLifecycleMascot({
            status,
            ...options,
        }) !== null
    );
}
