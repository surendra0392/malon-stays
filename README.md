# MalonStays

**Space for Every Story.**

MalonStays is an India-focused accommodation discovery, booking, and partner management platform built with Laravel 13, Inertia.js v3 + React 19, and an Expo / React Native unified customer and partner mobile application.

---

## Implemented Capabilities

- **Canonical Accommodation Categories:** Three supported categories across database, search, web, and mobile APIs — **Hostels/PG** (`hostels-pg`), **Homestays** (`homestays`), and **Co-Living** (`co-living`).
- **Transparent Meal Disclosure:** Independent property-level flags (`food_provided`, `breakfast_included`, `lunch_included`, `dinner_included`) surfaced consistently across search, detail views, and booking summaries.
- **Instant Booking & Inventory Locking:** 15-minute inventory holds backed by MySQL InnoDB row-level locks (`lockForUpdate`), backend-authoritative pricing in integer minor units (paise), instant confirmation upon verified payment, `MLR-` booking references (with backward compatibility for historical records), and post-confirmation physical room allocation.
- **Stay Operations:** Check-in, check-out, no-show handling, stay extensions with same-room continuity checks, customer protection cases, relocation workflows, verified stay reviews, and rewards/referral accounting.
- **Payments & Partner Settlements:** Cashfree Payments (`PG API 2026-01-01`) and Cashfree Easy Split marketplace settlements, double-entry financial ledger, GST/TCS/TDS calculation support, idempotent webhooks, and reconciliation commands.
- **Multi-Guard Portal Architecture:** Isolated Customer (`web`), Partner (`owner`), and Administrator (`admin`, with mandatory TOTP 2FA) portals, plus scoped Laravel Sanctum REST API v1 endpoints for the unified mobile client.
- **PWA & Notifications:** Installable Progressive Web App with strict offline privacy (authenticated and financial routes are never cached), plus multi-channel transactional notifications (In-App, SMTP Email, DLT SMS, Meta WhatsApp, Expo Push, and Browser Web Push).

---

## Technology Stack

| Layer | Technologies |
|---|---|
| **Backend** | PHP 8.4+, Laravel 13, Fortify, Sanctum, Passkeys (`laravel/chisel` + `laravel/passkeys`), Wayfinder, PHPStan (Larastan), Laravel Pint |
| **Database & Queues** | MySQL 8.0 (InnoDB), 21 consolidated cross-engine PHP baseline migrations (`database/schema/baseline-v1.manifest.json`), SQLite `:memory:` fast test suite, database cache & queue |
| **Web Frontend** | React 19, Inertia.js v3, TypeScript 5.7, Tailwind CSS v4, Radix UI, Lucide React, Vite 8 (`vite-plus`) |
| **Mobile Application** | Expo SDK 55 (`~55.0.32`), React Native `0.83.10`, Expo Router, Expo SecureStore, Cashfree React Native SDK (`apps/mobile`) |
| **External Integrations** | Cashfree PG & Easy Split, SMTP, MSG91 / Twilio Verify, Meta WhatsApp Cloud API, Decentro DigiLocker KYC, Expo Push, Web Push (VAPID), OpenStreetMap / Carto tiles, Photon / Nominatim / BigDataCloud (+ optional server-side Google Geocoding) |

---

## Repository Structure

```text
app/                Laravel backend (Actions, Console, Contracts, Enums, Http, Jobs, Mail, Models, Policies, Providers, Services, Support)
apps/mobile/        Unified Customer & Partner Expo / React Native mobile application
bootstrap/          Laravel bootstrap, middleware, and exception registration
config/             Application and integration configuration (including config/malon.php and config/cashfree.php)
database/           21 consolidated cross-engine baseline migrations, schema manifest, factories, and idempotent seeders
docs/               Authoritative engineering, operations, API, finance, security, and design documentation
public/             Public entry point, brand artwork derivatives, favicons, PWA manifest, service worker, built web assets
resources/          React/TypeScript Inertia pages & components, Tailwind CSS tokens, Blade templates, brand source masters
routes/             Web, Owner, Admin, API v1, webhook, and scheduled console routes
storage/            Runtime framework storage, logs, and private file disks
tests/              PHPUnit Unit, Feature, baseline adoption, and isolated MySQL concurrency suites
```

---

## Minimum System Requirements

- **PHP:** `8.4` or `8.5` with extensions `bcmath`, `curl`, `dom`, `gd`, `mbstring`, `pdo_mysql`, `pdo_sqlite`, `sodium`, `zip`
- **Composer:** `2.x`
- **Node.js:** `22.x` or `24.x` with `npm`
- **MySQL:** `8.0+` (for local application runtime and MySQL InnoDB concurrency tests)
- **Native Mobile Builds (Optional):** JDK 17+, Android SDK Platform 36 (`compileSdk`/`targetSdk` 36, Build Tools `36.0.0`, NDK `27.1.12297006`), and `adb` for local Android builds; macOS + Xcode for iOS builds

---

## Quick Start

### 1. Install Dependencies

```bash
composer install --no-interaction
npm ci
npm ci --prefix apps/mobile
```

### 2. Configure Environment & Database

Create `.env` from `.env.example`, configure your local MySQL credentials (`DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`), and initialize the application:

**macOS / Linux:**
```bash
cp .env.example .env
php artisan key:generate
php artisan storage:link
php artisan migrate --force
php artisan db:seed --class=CanonicalReferenceSeeder --force
```

**Windows PowerShell:**
```powershell
Copy-Item .env.example .env
php artisan key:generate
php artisan storage:link
php artisan migrate --force
php artisan db:seed --class=CanonicalReferenceSeeder --force
```

- For local demo accounts and sample listings (non-production only), you may also run `php artisan db:seed`.
- On an isolated preview/staging server where you explicitly want synthetic `@malon.test` demo accounts, sample properties, reservations, campaigns, and CMS content, opt in via `php artisan malon:seed-demo --allow-demo --force` (for real production deployments, use `CanonicalReferenceSeeder` and provision administrators securely via `php artisan app:create-admin`).
- If upgrading an existing pre-baseline database created before the 21-migration baseline consolidation, see [docs/DATABASE.md](docs/DATABASE.md) and run `php artisan malon:database:adopt-baseline` after verifying a full database backup.

### 3. Generate Wayfinder Routes & Build Web Assets

```bash
php artisan wayfinder:generate --with-form --no-interaction
npm run build
```

For interactive local development with hot reload:

```bash
composer run dev
```

Or run the web server and Vite dev server separately (`php artisan serve` and `npm run dev`), or serve the project directory via Laravel Herd (`http://malon.test`).

### 4. Start the Mobile Application (Optional)

**macOS / Linux:**
```bash
cd apps/mobile
cp .env.example .env
# Set EXPO_PUBLIC_API_URL to your local backend (e.g. http://127.0.0.1:8000/api/v1 or LAN IP)
npm start
```

**Windows PowerShell:**
```powershell
Push-Location apps\mobile
Copy-Item .env.example .env
# Set EXPO_PUBLIC_API_URL to your local backend (e.g. http://127.0.0.1:8000/api/v1 or LAN IP)
npm start
Pop-Location
```

---

## Verification & Test Commands

```bash
# Backend formatting, static analysis, and SQLite test suite
composer run lint:check
composer run types:check
php vendor/bin/phpunit

# Isolated MySQL InnoDB concurrency suite (configure a dedicated *_test database)
php vendor/bin/phpunit -c phpunit.mysql.xml --filter=MySql

# Web frontend type check, formatting check, ESLint/oxlint check, and production build
npm run types:check
npm run check
npx vp lint
npm run build

# Mobile type check, ESLint, Node test runner suite, and Expo config check (run inside apps/mobile)
cd apps/mobile
npm run types:check
npm run lint
npm test
npx expo config --type public --json

# Dependency security audits
composer audit --locked
npm audit
npm audit --prefix apps/mobile
```

---

## Documentation

| Document | Contents |
|---|---|
| [ARCHITECTURE.md](docs/ARCHITECTURE.md) | System overview, guards, booking/payment/ledger lifecycle, queues, and scheduled commands |
| [DEVELOPMENT.md](docs/DEVELOPMENT.md) | Prerequisites, portable local setup, environment setup, mobile development, and troubleshooting |
| [DATABASE.md](docs/DATABASE.md) | Consolidated 21-file migration baseline, canonical seeders, safe existing-DB adoption, and invariants |
| [API.md](docs/API.md) | REST API v1 authentication, headers, endpoints, pagination, errors, rate limits, and webhooks |
| [INTEGRATIONS.md](docs/INTEGRATIONS.md) | Cashfree PG & Easy Split, SMTP, SMS/DLT, OTP, WhatsApp, KYC, Push, OSM/Geocoding, and App Links |
| [FINANCE.md](docs/FINANCE.md) | Minor-unit accounting, pricing, commissions, promotions, GST/TCS/TDS rules, refunds, settlements, and ledger |
| [DESIGN.md](docs/DESIGN.md) | Brand identity, colour tokens, Manrope/Poppins typography, asset registry, PWA/mobile icons, and a11y targets |
| [TESTING.md](docs/TESTING.md) | SQLite, MySQL concurrency, financial, security, web, browser, PWA, and mobile testing practices |
| [SECURITY.md](docs/SECURITY.md) | Multi-guard isolation, mandatory admin TOTP, passkeys, secret encryption, cache privacy, and control boundaries |
| [OPERATIONS.md](docs/OPERATIONS.md) | Build vs runtime stages, migration/adoption flow, worker/scheduler ops, narrow WAF rules, and release checklist |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Coding standards, formatting, testing, database/financial change rules, and code review expectations |
| [CHANGELOG.md](CHANGELOG.md) | Product and engineering change history (unreleased pre-handover status) |

---

## Handover Status & Remaining External / Technical Prerequisites

This repository contains the proprietary MalonStays source baseline prepared for the investor-appointed engineering team. All external payment, messaging, KYC, push, and statutory integrations ship **disabled or sandboxed by default** (`fail-closed`). Ahead of any staging or production launch, the platform owner and engineering team must address the following prerequisites:

1. **Cashfree Production & Sandbox Verification:** Actual Cashfree merchant sandbox testing, production credentials, webhook activation, and Cashfree account confirmation for Easy Split deferred settlement hold timing remain pending. Existing financial policies must not be changed without business approval.
2. **Corporate, Legal & Statutory Approval:** Owner-approved legal entity name, registered office address, GSTIN, approved support/grievance contacts, and Chartered Accountant / legal sign-off on GST Section 52 / CGST Section 9(5) / Income-Tax TDS Section 393(1) treatment are required before live invoicing.
3. **Messaging, KYC, Push & Geocoding Providers:** Production SMTP (SPF/DKIM/DMARC), MSG91 TRAI DLT Entity/Header/Template IDs, Twilio Verify credentials (if enabled), Meta WhatsApp Business utility templates, Decentro DigiLocker credentials, VAPID web-push keys, and optional server-side Google Geocoding API key must be provisioned separately.
4. **Native Mobile Builds & Expo Web Limitation:** Android and iOS Metro production exports (`npx expo export --platform android` / `ios`) pass, which verifies bundling but not native compilation or device runtime behaviour. Building APK/AAB or IPA artifacts and verifying on-device Cashfree checkout / networking / mascot rendering requires JDK 17 + Android SDK 36 (`adb`) or macOS + Xcode / EAS Build. **Expo Web is not operational**: `npx expo export --platform web` fails inside third-party `react-native-cashfree-pg-sdk@2.5.2` (`lib/module/index.js` imports `../package.json`).
5. **Mobile Dependency Advisories:** `npm audit --prefix apps/mobile` reports `19` transitive advisories (`3` high, `16` moderate across upstream Expo CLI, Jest, and Metro tooling). Remediate on coordinated Expo SDK upgrades rather than running forced breaking upgrades (`npm audit fix --force`).
6. **Staging, Production & Unimplemented Roadmap Scope:** Cloud/server infrastructure, encrypted off-host database backups, monitoring, and TLS termination are not provisioned in this repository. Advanced Financial Reports & Business Analytics and other planned roadmap extensions are not implemented in this baseline.
