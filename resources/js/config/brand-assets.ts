export const MALON_BRAND = {
    name: 'MalonStays',
    wordmark: 'malon stays',
    tagline: 'Space for Every Story.',
    primaryDomain: 'malonstays.com',
    secondaryDomain: 'malonstays.in',
    socialHandle: '@malonstays',
    socialUsername: 'malonstays',
    identityVersion: '3.0',
} as const;

/**
 * Centralized production brand asset registry.
 * Maps approved MalonStays runtime logos, symbols, app icons, favicons,
 * PWA assets, splash screens, social previews, and email header artwork.
 */
export const MALON_BRAND_ASSETS = {
    primaryMainLogo: '/brand/malon/logos/logo-primary.png',
    primaryHorizontal: '/brand/malon/logos/logo-light.png',
    lightHorizontal: '/brand/malon/logos/logo-light.png',
    darkHorizontal: '/brand/malon/logos/logo-dark.png',
    symbolOnly: '/brand/malon/symbols/symbol-light.png',
    symbolLight: '/brand/malon/symbols/symbol-light.png',
    symbolDark: '/brand/malon/symbols/symbol-dark.png',
    monochrome: '/brand/malon/symbols/symbol-light.png',
    appIconDefault: '/brand/malon/icons/app-icon-light.png',
    appIconLight: '/brand/malon/icons/app-icon-light.png',
    appIconDark: '/brand/malon/icons/app-icon-dark.png',
    favicon: '/favicon-32x32.png',
    faviconLight16: '/favicon-light-16x16.png',
    faviconLight32: '/favicon-light-32x32.png',
    faviconLight48: '/favicon-light-48x48.png',
    faviconDark16: '/favicon-dark-16x16.png',
    faviconDark32: '/favicon-dark-32x32.png',
    faviconDark48: '/favicon-dark-48x48.png',
    faviconDark: '/favicon-dark.png',
    faviconLight: '/favicon-light.png',
    customerAppIcon: '/pwa/icon-192x192.png',
    partnerAppIcon: '/pwa/icon-192x192.png',
    pwaIcon512: '/pwa/icon-512x512.png',
    splash: '/pwa/splash/apple-splash-1179-2556.png',
    social: '/images/public/og-malonstays-cover.jpg',
    emailHeaderLogo: '/brand/malon/logos/logo-light.png',
    notificationIcon: '/brand/malon/app/notification-icon.png',
} as const;
