/**
 * Centralized MalonStays Mobile Brand & Asset Slot Registry
 *
 * Production owner-supplied artwork and platform derivatives are verified
 * and active across launcher icons, adaptive icons, splash screens, and UI headers.
 */
export const MALON_MOBILE_BRAND = {
    name: 'MalonStays',
    wordmark: 'malon stays',
    tagline: 'Space for Every Story.',
    domain: 'malonstays.com',
    secondaryDomain: 'malonstays.in',
    socialHandle: '@malonstays',
    scheme: 'malonstays',
    packageId: 'com.malonstays.app.dev',
    version: '3.0',
} as const;

export const MALON_MOBILE_ASSET_SLOTS = {
    logoPrimary: './assets/brand/logo-primary.png',
    logoLight: './assets/brand/logo-light.png',
    logoDark: './assets/brand/logo-dark.png',
    symbolLight: './assets/brand/symbol-light.png',
    symbolDark: './assets/brand/symbol-dark.png',
    appIconLight: './assets/brand/app-icon-light.png',
    appIconDark: './assets/brand/app-icon-dark.png',
    icon: './assets/icon.png',
    iconDark: './assets/icon-dark.png',
    adaptiveIcon: './assets/adaptive-icon.png',
    adaptiveIconMonochrome: './assets/adaptive-icon-monochrome.png',
    splashIcon: './assets/splash-icon.png',
    splashIconDark: './assets/splash-icon-dark.png',
    notificationIcon: './assets/notification-icon.png',
    favicon: './assets/favicon.png',
} as const;
