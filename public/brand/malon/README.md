# MalonStays Production Brand Assets

Official owner-supplied production artwork has been verified, imported into `public/brand/malon/`, and wired across the MalonStays web application, PWA, emails, and Expo mobile application.

- **Non-Public Master Archive:** [`resources/brand/masters/`](../../../resources/brand/masters/) (excluded from the public HTTP document root)
- **Design System & Asset Reference:** [`docs/DESIGN.md`](../../../docs/DESIGN.md)

## Directory Structure

| Folder | Contents | Role |
|---|---|---|
| `logos/` | `logo-primary.png` (`1400x241`), `logo-light.png` (`1200x188`), `logo-dark.png` (`1200x188`) | Primary tagline lockup, light-surface header/email/document wordmark, dark-surface/footer/sidebar wordmark |
| `symbols/` | `symbol-light.png` (`512x512`), `symbol-dark.png` (`512x512`) | Padded transparent house/bed/food emblems for collapsed navigation and compact tiles |
| `icons/` | `app-icon-light.png` (`1001x1001`), `app-icon-dark.png` (`1001x1001`) | Master light and dark app launcher icon copies |
| `app/` | `notification-icon.png` (`96x96`) | Monochrome white alpha silhouette for push/Android notification trays |
| `social/` | `og-malonstays-cover.png` (`1200x630`) | Clean OpenGraph/social preview master matching `/images/public/og-malonstays-cover.{jpg,webp}` |

## Integration Entry Points

- **Web Asset Registry:** [`resources/js/config/brand-assets.ts`](../../../resources/js/config/brand-assets.ts)
- **Web Logo Component:** [`resources/js/components/brand/brand-logo.tsx`](../../../resources/js/components/brand/brand-logo.tsx)
- **Mobile Asset Registry:** [`apps/mobile/src/config/brandAssets.ts`](../../../apps/mobile/src/config/brandAssets.ts)
- **Mobile Logo Component:** [`apps/mobile/src/components/BrandLogo.tsx`](../../../apps/mobile/src/components/BrandLogo.tsx)
