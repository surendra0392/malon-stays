# Testing & Quality Assurance Guide

MalonStays maintains automated suites covering backend business logic, consolidated database baseline integrity, MySQL InnoDB concurrency, financial calculations, security/authorization boundaries, web static checks/builds, browser/PWA behavior, and the unified Expo mobile client.

---

## 1. Backend Automated Tests (PHPUnit — SQLite `:memory:`)

The primary backend suite uses `phpunit.xml` (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`):

```bash
php vendor/bin/phpunit
```

Targeted execution:

```bash
php vendor/bin/phpunit tests/Feature/Payments/CashfreeGatewayTest.php
php vendor/bin/phpunit tests/Feature/Database/DatabaseBaselineAdoptionTest.php
php vendor/bin/phpunit --filter=test_cashfree_webhook
```

Key verified areas:
- **Database Baseline & Safeguards:** `DatabaseBaselineAdoptionTest` (15 adoption/drift/recovery/lock/incremental scenarios), `CanonicalSeederIdempotencyTest`, `SchemaEquivalenceAndSyntheticFinancialParityTest`, and `CashfreeMigrationRollbackTest`.
- **Booking & Stay Operations:** 15-minute holds, expiration, stay extensions, physical room allocation, check-in/check-out/no-show, customer protection cases, and relocations.
- **Cashfree & Financial Integrity:** Cashfree PG `2026-01-01` & Easy Split mocked contracts, raw-body HMAC webhook signatures, millisecond timestamps, deterministic retry/replay clock coverage in `PartnerSettlementTransferTest` (`$this->freezeTime()` so signed `event_time` fingerprints match across retries without weakening financial assertions), refunds, independent financial calculation matrix, GST/TDS/TCS evaluation, settlements, and balanced double-entry journals.
- **Security & Runtime Operations:** Multi-guard isolation, mandatory Admin TOTP 2FA, WebAuthn passkeys, financial endpoint RBAC matrix (`FinancialEndpointAuthorizationTest`), persistent worker `PlatformSetting` refresh (`PersistentWorkerPlatformSettingRefreshTest`), credential exposure audit (`CredentialExposureAndFailClosedAuditTest`), PWA cache-privacy rules, and official mascot asset/boundary integrity (`MascotIntegrationTest` verifying all 30 curated web WebPs, 2 onboarding email PNGs, strict booking lifecycle gating, email mascot boundaries, offline Service Worker precaching, standalone Blade error cards, and admin portal exclusion).

> **Expected Skips:** The `60` MySQL-specific concurrency and benchmark tests intentionally skip under SQLite `:memory:`.

---

## 2. Isolated MySQL InnoDB Concurrency Suite

Concurrency, row locking (`lockForUpdate`), unique constraint contention, and query benchmark tests require an isolated MySQL 8.0 database whose name ends in `_test` (e.g., `malon_test`):

```bash
php vendor/bin/phpunit -c phpunit.mysql.xml --filter="MySql|DatabaseBenchmark"
```

CI strict mode (fails if any test skips):

```bash
php vendor/bin/phpunit -c phpunit.mysql.xml.dist --fail-on-skipped
```

Never point `phpunit.mysql.xml` at the local development database (`malon`) or any populated environment database.

---

## 3. Backend Formatting & Static Analysis

```bash
# Laravel Pint formatting check (or `composer run lint` to apply formatting)
composer run lint:check

# PHPStan / Larastan static analysis
composer run types:check
# On Windows if default PHP memory_limit is low:
php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress
```

---

## 4. Web Frontend Verification

> **Important:** `npm run check` runs `vp check --no-lint` (formatting check only). Run `npx vp lint` separately for type-aware lint verification.

```bash
# TypeScript type checking
npm run types:check

# Formatting check (Vite+ Oxfmt)
npm run check

# Type-aware linting (Vite+ Oxlint, denyWarnings=true)
npx vp lint

# Regenerate Wayfinder typed routes and compile production bundle
php artisan wayfinder:generate --with-form --no-interaction
npm run build
```

*(Note: Web frontend unit tests are not separately configured; web behavior is verified through TypeScript strict compilation, type-aware Oxlint, Inertia PHPUnit feature tests, and live headless Chromium QA against compiled `public/build/` assets.)*

### Live Browser, Responsive & PWA Verification
Run browser QA against compiled assets (`npm run build` with `public/hot` absent):
- Verify Public (`/` , `/search`, property details), Customer, Partner, and Admin portals (including financial/settlement views) across Light and Dark modes.
- Verify `0px` horizontal overflow across responsive viewports from `320px` to `1920px`.
- Verify PWA offline privacy: after signing in and switching offline, navigating to `/dashboard`, `/owner/dashboard`, `/admin/dashboard`, or `/reservations/*` serves `/offline.html` without leaking prior user HTML or financial data.

---

## 5. Mobile Application Verification (`apps/mobile`)

The mobile suite uses the **Node.js built-in test runner** (`node --experimental-strip-types --test __tests__/*.test.ts`) — Jest is not used.

**Windows PowerShell:**
```powershell
npm run types:check --prefix apps/mobile
npm run lint --prefix apps/mobile
npm test --prefix apps/mobile
Push-Location apps\mobile; npx expo config --type public --json | Out-Null; Pop-Location
```

**macOS / Linux (source-reviewed):**
```bash
npm run types:check --prefix apps/mobile
npm run lint --prefix apps/mobile
npm test --prefix apps/mobile
(cd apps/mobile && npx expo config --type public)
```

Verified mobile coverage (`257` tests across `92` suites):
- `ApiClient` per-environment HTTPS/host allowlists, redirect rejection, and envelope parsing.
- `SecureTokenStorage` single-session isolation, offline logout revocation FIFO queue, and corruption recovery.
- Cashfree SDK checkout contracts, string ID preservation, and `withCashfreeConfig.cjs` native plugin behavior.
- Customer & Partner domain flows, design system tokens, guest/role guards, and mascot asset/confirmation-status parity (`mascotAssetsAndPlacement.test.ts` verifying all 20 transparent PNGs, unknown-variant fallback safety, reduced-motion/accessibility guards, and strict verified-booking lifecycle gating via `resolveMobileBookingLifecycleMascot`).

---

## 6. Dependency Security Audits

```bash
composer audit --locked
npm audit
npm audit --prefix apps/mobile
```

> Never run `npm audit fix --force`, which can downgrade `expo` or break React Native SDK compatibility. `npm audit --prefix apps/mobile` currently reports `19` transitive advisories (`3` high, `16` moderate across upstream Expo CLI, Jest, and Metro tooling) to be addressed during coordinated Expo SDK upgrades rather than forced upgrades.

---

## 7. Verification Blocked by External Prerequisites

| Area | Locally Verified Coverage | External / Platform Blocker |
|---|---|---|
| **Cashfree Sandbox & Live** | Mocked HTTP PG `2026-01-01` & Easy Split contract + webhook signature tests | Owner-provisioned Cashfree sandbox/production credentials & Easy Split hold timing confirmation |
| **SMS / WhatsApp / OTP / KYC** | Mocked adapters and fail-closed production guards | Real provider credentials, TRAI DLT, Meta WABA templates, Decentro sandbox |
| **Native Android / iOS Builds & Device QA** | TypeScript, ESLint, 257 Node tests, Expo public config, Android/iOS Metro production exports (`npx expo export --platform android`/`ios`), plugin tests | JDK 17, Android SDK 36 / Build Tools 36.0.0 / NDK 27.1.12297006 (`adb`), or macOS + Xcode / EAS Build; physical-device Cashfree checkout & networking QA |
| **Expo Web Target** | Confirmed failing inside `react-native-cashfree-pg-sdk@2.5.2/lib/module/index.js` (`import "../package.json"`) | Not supported / non-operational unless Web builds exclude native Cashfree SDK |
| **Maestro E2E (`apps/mobile/.maestro`)** | Assertion script unit tests | Running Android/iOS emulator + Maestro CLI |
