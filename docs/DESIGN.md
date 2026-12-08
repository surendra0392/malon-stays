# MalonStays Design System

This document is the authoritative visual, typography, colour token, and brand asset specification for both the MalonStays web application and unified mobile application.

---

## 1. Brand Identity

- **Brand Name:** `MalonStays` (wordmark styling: `malon stays`)
- **Tagline:** `Space for Every Story.`
- **Design Tone:** Warm, architectural, editorial neutrality. Real stay photography and transparent meal/rate data lead; decorative clutter is avoided.
- **Official Mascot:** **Mallow** (warm ivory and taupe plush sparrow featuring three-lobe scalloped chest feathers and a crossbody sand satchel with round brass clasp). Integrated selectively for emotional warmth across lifestyle highlights, empty states, welcome/onboarding panels, support guidance, offline fallback, error cards, and verified confirmed bookings — never replacing real stay photography, never cluttering financial/operational tables, and excluded from Admin screens.

---

## 2. Approved Colour Palette

### Core Primitives

| Token | Name | HEX | RGB | Primary Role |
|---|---|---|---|---|
| `--color-malon-ivory` | Warm Ivory | `#F9F6F1` | `249, 246, 241` | Light-mode canvas, dark-mode primary ink |
| `--color-malon-sand` | Sand Beige | `#E6D8C9` | `230, 216, 201` | Secondary surfaces, badges, dark-mode primary CTA |
| `--color-malon-taupe` | Taupe | `#C5B6A6` | `197, 182, 166` | Supporting dividers, dark-mode muted ink |
| `--color-malon-stone` | Stone | `#9A8B7D` | `154, 139, 125` | Control borders, subtle chrome |
| `--color-malon-charcoal` | Charcoal | `#2E2A26` | `46, 42, 38` | Light-mode primary ink & CTA, dark-mode canvas |
| `--color-malon-sage` | Sage Accent | `#7A8166` | `122, 129, 102` | Restrained supporting accent & highlights |

### Derived Accessible Neutrals & Surfaces

| Token | HEX | Usage |
|---|---|---|
| `--color-malon-muted` | `#5C534A` | High-contrast light-mode muted text (`> 7.0:1` contrast ratio on Warm Ivory & White) |
| `--color-malon-ivory-subtle` | `#F3EEE6` | Quiet light-mode containers & table headers |
| `--color-malon-charcoal-deep` | `#24201D` | Dark-mode sidebar & deep backdrop |
| `--color-malon-charcoal-elevated` | `#38332E` | Dark-mode cards & inputs |
| `--color-malon-charcoal-surface` | `#423C36` | Dark-mode popovers & hover elevation |
| `--color-malon-charcoal-border` | `#544C44` | Dark-mode borders & dividers |

### Semantic Adaptive Tokens (`resources/css/app.css`, `resources/css/portals.css`)
- Brand utility tokens (`--color-brand-ink`, `--color-brand-ink-muted`, `--color-brand-ink-subtle`, `--color-brand-accent`, `--color-brand-accent-hover`, `--color-brand-warm`, `--color-brand-canvas`, `--color-brand-surface`, `--color-brand-control-border`, `--color-brand-emerald`) adapt automatically between Light Mode and Dark Mode across `.malon-public`, `.malon-auth`, `.malon-customer`, `.malon-owner`, `.malon-admin`, and `.malon-admin-theme`.
- Status tokens (`--status-success-*`, `--status-warning-*`, `--status-error-*`, `--status-info-*`, `--status-neutral-*`) pair colour with explicit icons and text labels.

---

## 3. Typography

- **Primary UI & Reading Font:** **Manrope** (`400`, `500`, `600`, `700`, `800`) — headings, navigation, labels, tables, buttons, and body copy (`--font-primary-family`, `font-heading`, `font-body`).
- **Secondary Display Font:** **Poppins** (`400`, `500`, `600`, `700`) — hero display headlines and promotional accents (`--font-secondary-family`, `font-display`, `.malon-display`).
- **Tabular Numerals:** Financial totals, room rates (`₹`), counts, and ledgers use `tabular-nums` and centralized formatting (`resources/js/lib/currency.ts`).
- **Distribution & Font Licenses:**
  - Web builds bundle local `.woff2` assets under Vite (`public/build/assets/*.woff2`).
  - Mobile bundles unsubsetted TTF font files in `apps/mobile/assets/fonts/` (`Manrope-{400,500,600,700,800}.ttf`, `Poppins-{400,500,600,700}.ttf`) alongside their SIL Open Font License 1.1 notices (`OFL-Manrope.txt`, `OFL-Poppins.txt`).

---

## 4. Brand Asset Registry

All UI components must reference artwork through the centralized registries:
- **Web Registry:** `resources/js/config/brand-assets.ts` (`BrandLogo` component in `resources/js/components/brand/brand-logo.tsx`)
- **Mobile Registry:** `apps/mobile/src/config/brandAssets.ts`
- **Source Masters (Non-Public):** `resources/brand/masters/`

### Web, Favicon & PWA Derivatives (`public/`)
- **Logos:** `/brand/malon/logos/logo-primary.png` (main lockup with tagline), `/brand/malon/logos/logo-light.png` (dark ink for light surfaces), `/brand/malon/logos/logo-dark.png` (light ink for dark surfaces)
- **Symbols & App Icons:** `/brand/malon/symbols/symbol-light.png`, `/brand/malon/symbols/symbol-dark.png`, `/brand/malon/icons/app-icon-light.png`, `/brand/malon/icons/app-icon-dark.png`, `/brand/malon/app/notification-icon.png`
- **Favicons:** `/favicon.ico`, `/favicon.png`, `/favicon-{16,32,48}x{16,32,48}.png`, `/favicon-light.png`, `/favicon-light-{16,32,48}x{16,32,48}.png`, `/favicon-dark.png`, `/favicon-dark-{16,32,48}x{16,32,48}.png`, `/apple-touch-icon.png`
- **PWA Icons & Splash (`public/manifest.webmanifest`):** `/pwa/icon-192x192.png`, `/pwa/icon-512x512.png`, `/pwa/icon-dark-192x192.png`, `/pwa/icon-dark-512x512.png`, `/pwa/icon-maskable-192x192.png`, `/pwa/icon-maskable-512x512.png`, and Apple launch images in `/pwa/splash/apple-splash-*.png`
- **Open Graph Cover:** `/images/public/og-malonstays-cover.jpg` (with `.webp` variant and `/brand/malon/social/og-malonstays-cover.png`)

### Mobile Launcher, Splash & UI Assets (`apps/mobile/assets/` & `apps/mobile/app.json`)
- **Launcher icons:** `assets/icon.png`, `assets/icon-dark.png`
- **Android adaptive icon:** `assets/adaptive-icon.png` (`foregroundImage`), `assets/adaptive-icon-monochrome.png` (`monochromeImage`), paired with `#F9F6F1` background
- **Notification icon:** `assets/notification-icon.png` (tint `#7A8166`)
- **Splash artwork:** `assets/splash-icon.png` (`#F9F6F1` light background), `assets/splash-icon-light.png`, `assets/splash-icon-dark.png` (`#2E2A26` dark background)
- **Web preview favicon:** `assets/favicon.png`
- **In-app brand artwork:** `assets/brand/{logo-primary,logo-light,logo-dark,symbol-light,symbol-dark,app-icon-light,app-icon-dark}.png`
- **Fonts & licenses:** `assets/fonts/Manrope-*.ttf`, `assets/fonts/Poppins-*.ttf`, `assets/fonts/OFL-Manrope.txt`, `assets/fonts/OFL-Poppins.txt`

### 4.1 Mascot Asset Registry (`Mallow`)
Approved master artwork remains archived outside this repository in owner-controlled media storage (`62` original illustrations); curated runtime derivatives preserve exact original proportions, colours, character geometry, and transparent alpha channels without cropping or distortion:
- **Web Mascot Registry & Component:** `resources/js/config/mascot-assets.ts` (`MALON_MASCOT_ASSETS`, `30` curated `.webp` assets plus `2` `192×128` onboarding email PNGs in `public/brand/malon/mascot/`) rendered via `resources/js/components/brand/mascot-illustration.tsx` (`MascotIllustration`, with explicit dimensions, default lazy loading, graceful error fallback, `prefers-reduced-motion` compliance, `decorative` vs informative `alt`, and transparent Light/Dark adaptation).
- **Mobile Mascot Registry & Component:** `apps/mobile/src/config/mascotAssets.ts` (`MALON_MOBILE_MASCOT_ASSETS`, `20` curated transparent `.png` assets in `apps/mobile/assets/mascot/*.png`) rendered via `apps/mobile/src/components/brand/MascotIllustration.tsx` (`resizeMode="contain"`, static Metro `require(...)` map, `AccessibilityInfo.isReduceMotionEnabled()`, and `accessible`/`accessibilityElementsHidden` boundaries).
- **PWA, Error & Onboarding Email Integration:** Standalone `public/offline.html` (`/brand/malon/mascot/offline.webp`, precached in `public/sw.js` cache `malon-static-2026-12-08-v1`) and Blade error cards `resources/views/errors/{403,404,419,429,500,503}.blade.php` load lightweight WebP assets directly without the React bundle. Optional `email-welcome.png` and `email-approved.png` header badges appear only on non-sensitive onboarding/approval notices (`VerifyEmailNotification`, partner/property approval notifications), never on OTP, password reset, payment/refund, or Admin emails.
- **Behavioral Boundaries:** Booking lifecycle celebration poses (`booking-confirmed` within 30 minutes of confirmation or flash confirmation, `booking-upcoming`, `stay-checked-in`, and `stay-completed`) resolve deterministically via `resolveBookingLifecycleMascot()` / `resolveMobileBookingLifecycleMascot()` and strictly exclude pending, awaiting-payment, failed, cancelled, expired, or no-show states via `isVerifiedBookingMascotEligible()` / `isVerifiedMobileBookingMascotEligible()`. Admin consoles, financial/settlement ledgers, baked-text graphics, and social-tile assets are excluded across all surfaces.
- **Adding Future Owner-Approved Mascot Assets:** Source new artwork only from owner-approved master deliverables, generate proportional transparent WebP/PNG runtime derivatives (avoiding baked English raster text or third-party social platform icons), register exact dimensions and semantic roles in `resources/js/config/mascot-assets.ts` and `apps/mobile/src/config/mascotAssets.ts` (+ static `require(...)` mapping in `apps/mobile/src/components/brand/MascotIllustration.tsx`), respect Light/Dark contrast and Admin/financial exclusions, and update `tests/Feature/MascotIntegrationTest.php` and `apps/mobile/__tests__/mascotAssetsAndPlacement.test.ts`.

---

## 5. Layout, Spacing, Radii & Accessibility Design Targets

- **Spacing Scale:** `4px` base rhythm (`4, 8, 12, 16, 20, 24, 32, 40, 48, 64`).
- **Corner Radii:** Controls `8px` (`--radius-sm`), inputs/buttons `12px` (`--radius-md`), standard cards `16px` (`--radius-lg`), featured cards `20px` (`--radius-xl`), dialogs/hero panels `24px` (`--radius-2xl`), chips/pills `999px`.
- **Responsive Breakpoints:** Verified in headless Chromium across mobile (`320px` / `390px`) through desktop (`1440px+`) viewports with zero horizontal overflow on core journeys. Operational data tables wrap in `.malon-table-region` containers for horizontal scroll / narrow-card adaptation.
- **Accessibility Design Targets & Implemented Practices:**
  - Colour tokens are engineered targeting WCAG 2.2 AA contrast thresholds (normal text `>= 4.5:1`, interactive UI graphics `>= 3.0:1`); low-contrast Stone (`#9A8B7D`) and Sage (`#7A8166`) are restricted from small body text on Warm Ivory or Charcoal.
  - Interactive touch target guideline: minimum `44px × 44px` on Web (`48dp` on Mobile).
  - Implemented semantics include visible `:focus-visible` outlines, HTML landmarks, labelled icon buttons, keyboard-navigable Radix UI dialogs/menus, and `prefers-reduced-motion` media query support.
  - *Verification note:* Formal third-party WCAG 2.2 AA certification and full assistive-technology / screen-reader usability testing (NVDA, VoiceOver, TalkBack) have not yet been conducted and are recommended before public launch.
