# Changelog

All notable product and engineering changes to MalonStays are documented in this file.

> **Status:** Unreleased development build prepared for developer handover. MalonStays has not yet been publicly released to production. No public release tags, commit hashes, or launch dates are asserted here.

---

## [Unreleased]

### Platform Architecture & Core Marketplace
- Built multi-guard Laravel 13 backend isolating Customer (`web`), Partner (`owner`), and Administrator (`admin`) portals alongside scoped Sanctum REST API v1 endpoints (`EnsureCustomerToken`, `EnsureOwnerToken`).
- Implemented canonical three-category accommodation taxonomy (`hostels-pg`, `homestays`, `co-living`) with orthogonal property-level meal flags (`food_provided`, `breakfast_included`, `lunch_included`, `dinner_included`).
- Implemented server-authoritative reservation pricing in integer minor units (paise), 15-minute inventory holds backed by MySQL InnoDB pessimistic row locks, instant confirmation upon verified payment, physical room allocation, check-in/check-out/no-show lifecycle, stay extensions, customer protection cases, relocation workflows, verified stay reviews, and rewards/referral accounting.

### Database Rebaselining & Migration Governance
- Consolidated 113 historical incremental migrations into **21 dependency-ordered, pure-DDL cross-engine PHP baseline migrations** (`2026_01_01_000001` through `2026_01_01_000021`) achieving full schema equivalence between MySQL 8.0 and SQLite `:memory:` alongside a versioned canonical schema contract (`database/schema/baseline-v1.manifest.json`).
- Extracted all canonical reference seed records into strictly idempotent insert-only seeders orchestrated by `CanonicalReferenceSeeder`, isolating demo and promotional sample seeders strictly to `local`/`testing` environments.
- Added safe, non-destructive existing-database adoption (`php artisan malon:database:adopt-baseline`) backed by `SchemaBaselineVerifier` and `DatabaseBaselineAdopter`, enforcing full schema/reference/financial preflight verification, distributed locking, idempotent re-runs, and interrupted-adoption recovery.
- Added `DatabaseRollbackGuard` to protect Cashfree/financial tables, populated databases, and unadopted databases against destructive rollbacks or accidental baseline re-execution.

### Payments & Financial Integrity
- Implemented Cashfree Payments (`PG API 2026-01-01`) as the sole active payment gateway for web and mobile checkout, order creation, server-side payment verification, automatic and manual refunds, millisecond webhook timestamp validation, and delayed webhook reconciliation.
- Implemented Cashfree Easy Split marketplace vendor onboarding, status synchronization, settlement creation/approval/hold/release, double-entry financial ledger journals, and vendor settlement reconciliation.
- Decommissioned legacy Razorpay webhook ingestion (`HTTP 410 Gone`) while preserving read-only historical database record identity (`gateway = 'razorpay'`) and rollback safeguards against destructive schema drops.

### Web, Design System & PWA
- Built Inertia.js v3 + React 19 + Tailwind CSS v4 frontend using the approved MalonStays warm neutral design system (`#F9F6F1`, `#E6D8C9`, `#C5B6A6`, `#9A8B7D`, `#2E2A26`, `#7A8166`), Manrope and Poppins typography, Light/Dark themes, centralized currency formatting (`resources/js/lib/currency.ts`), and centralized production brand assets.
- Integrated the official MalonStays mascot (**Mallow**) cleanly via centralized typed registries (`resources/js/config/mascot-assets.ts`, `30` optimized lossless-aspect WebP assets plus `2` `192×128` onboarding email PNGs in `public/brand/malon/mascot/`) and reusable `MascotIllustration` component (`hideOnError` fallback, reduced-motion & semantic alt guards) across 6-card homepage lifestyle discovery (`LifestyleStoriesSection` pointing to verified HTTP 200 `/search` filters), `ReferralSection`, `PublicCtaBand` (`How It Works`), `About` channels banner, `Contact` support card, `Blog` & property room empty states, Customer/Partner auth split layouts, Customer & Partner dashboards, verified booking lifecycle states (`resolveBookingLifecycleMascot` covering `booking-confirmed`, `booking-upcoming`, `stay-checked-in`, `stay-completed` while blocking pending/no-show/cancelled), Customer KYC/security/reviews/notifications/rewards/referrals/support screens, Partner onboarding/front-desk/reservations/reviews/notifications/support/complaints screens, optional onboarding/approval emails (`VerifyEmailNotification`, partner/property approval), lightweight Blade error templates (`403`/`404`/`419`/`429`/`500`/`503`), and PWA offline fallback (`public/offline.html` + `public/sw.js` cache `malon-static-2026-12-08-v1`), while keeping Admin views, financial/settlement tables, and OTP/reset/payment emails strictly mascot-free.
- Implemented Progressive Web App manifest, icons, splash assets, and service worker with strict offline privacy (authenticated, payment, and transactional routes are never cached).

### Unified Mobile Application (`apps/mobile`)
- Integrated `20` optimized transparent PNG derivatives (`apps/mobile/assets/mascot/*.png`) via `apps/mobile/src/config/mascotAssets.ts` and `apps/mobile/src/components/brand/MascotIllustration.tsx` with `prefers-reduced-motion` and screen-reader accessibility across onboarding slide 4, auth welcome headers, `ExceptionalState` (`no-internet`, `no-results`, `auth-required`, `session-expired`, custom `mascotVariant`), Explore, Saved Stays, Customer booking list & verified lifecycle states (`resolveMobileBookingLifecycleMascot`), Customer notifications/reviews/rewards/coupons/referrals/KYC/security/support screens, and Partner dashboard/reservations/reviews/notifications/cases workflows.
- Built unified Customer and Partner Expo SDK 55 / React Native 0.83 application using Expo Router, strict per-environment API host allowlists, `expo-secure-store` single-active-session isolation, offline logout token revocation queue, typed API models, native Cashfree checkout SDK integration, and Expo push notification registration.

### Security, Reliability & Developer Handover Readiness
- Enforced mandatory Administrator TOTP 2FA (`EnsureAdminTwoFactorVerified`), WebAuthn passkeys (`laravel/fortify` + `laravel/passkeys` via `laravel/chisel`), encrypted `platform_settings` secret storage, persistent queue worker settings cache invalidation, cross-account/cross-role RBAC authorization checks, and fail-closed production guards for all external providers.
- Standardized application configuration (`config/malon.php`, `config/cashfree.php`), environment variable namespaces (`MALON_*`, `CASHFREE_*`), Artisan commands (`malon:*`), active reference prefixes (`MLR-`, `MLP-`, `MLV-`, `MLPV-`, `MLC-SUP`, `MLP-SUP` with backward compatibility for existing historical records), CSS tokens (`--color-malon-*`, `--color-brand-*`), and mobile identifiers under the independent MalonStays identity.
- Authored and source-verified the complete handover documentation suite (`README.md`, `CONTRIBUTING.md`, `CHANGELOG.md`, and 10 guides under `docs/`).
