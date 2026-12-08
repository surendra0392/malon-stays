# Architecture Overview

MalonStays is a monolithic Laravel 13 web and API backend paired with an Inertia.js v3 + React 19 web frontend and an Expo / React Native unified mobile application (`apps/mobile`).

---

## System Topology

```mermaid
flowchart LR
    Web["Web Browser / PWA (React 19 + Inertia v3)"] --> Laravel["Laravel 13 Application"]
    Mobile["Unified Mobile App (Expo / React Native)"] -->|"REST API v1 (Sanctum)"| Laravel
    Cashfree["Cashfree PG & Easy Split"] -->|"Signed Webhooks (/webhooks/cashfree)"| Laravel
    Comms["SMTP / MSG91 / Twilio / Meta WhatsApp / Expo Push / Web Push"] <--> Laravel
    KYC["Identity Verification Provider (Decentro DigiLocker)"] <--> Laravel
    Maps["OSM / Carto Tiles, Photon, Nominatim, BigDataCloud (+ optional Google Geocoding)"] <--> Laravel
    Laravel --> MySQL["MySQL 8.0 (InnoDB + Cache + Queue)"]
    Laravel --> Storage["Private & Public File Disks"]
    Worker["Queue Worker (database queue)"] --> MySQL
    Scheduler["Laravel Scheduler (cron)"] --> Laravel
```

---

## Backend Layering (`app/`)

- **`app/Http/Controllers/`**: Organized by boundary (`Public`, `Auth`, `Customer`, `Owner`, `Admin`, `Api/V1`, `Webhooks`, `Notifications`, `Settings`, `Shared`, `Dev`). Controllers validate via Form Requests, enforce authorization, invoke Actions/Services, and return Inertia or JSON responses.
- **`app/Actions/`**: Single-purpose state-changing domain operations grouped by area (`Admin`, `Auth`, `Financial`, `Fortify`, `Notifications`, `Owner`, `Payments`, `Protection`, `Reservations`).
- **`app/Services/`**: Reusable domain and infrastructure services (`ReservationPricingService`, `ReservationQuoteService`, `ReservationAvailabilityService`, `PropertySearchService`, `LocationAutocompleteService`, `Database/*`, `Financial/*`, `Payments/*`, `Notifications/*`, `Kyc/*`, `Auth/*`, `Analytics/*`, `Promotions/*`, `Reviews/*`, `Rewards/*`, `Seo/*`, `Settings/*`).
- **`app/Models/` & `app/Enums/`**: 93 Eloquent models backed by 107 domain tables (109 total tables including Laravel `migrations` and `schema_baseline_adoptions`) with strict PHP 8.4 backed enums for lifecycle states, roles, channels, and financial classifications.
- **`app/Policies/`**: Explicit resource ownership and role authorization policies registered in `AppServiceProvider`.
- **`app/Jobs/` & `app/Console/Commands/`**: Asynchronous notification dispatch (`SendNotificationDeliveryJob`), delayed Easy Split dispatch, and 17 Artisan commands (12 scheduled `malon:*` commands, 3 on-demand `malon:*` maintenance commands, and 2 administrative/preflight commands).
- **`app/Support/`**: Shared utilities including `DatabaseRollbackGuard`, `CustomerPhone`, `Settings`, and formatting/validation helpers.
- **`config/malon.php` & `config/cashfree.php`**: Centralized platform configuration (pricing, timings, settlements, reviews, OTP, notifications, KYC, App Links) and Cashfree gateway/Easy Split settings.

---

## Database Architecture & Consolidated Baseline

- **Consolidated Cross-Engine Baseline:** `database/migrations/` contains **21 dependency-ordered pure-DDL PHP baseline migrations** (`2026_01_01_000001` through `2026_01_01_000021`) that build all `107` domain tables plus `schema_baseline_adoptions` identically on **MySQL 8.0** and **SQLite `:memory:`**.
- **Canonical Schema Contract:** `database/schema/baseline-v1.manifest.json` records the exact baseline schema structure and SHA-256 fingerprint verified by `SchemaBaselineVerifier`.
- **Reference Seeders vs Demo Data:** Production-safe insert-only reference data lives in `CanonicalReferenceSeeder` (cities, canonical categories, category redirects, amenities, platform settings, rewards settings); demo/promotional sample seeders are isolated to `local`/`testing` environments.
- **Non-Destructive Existing-DB Adoption:** Existing pre-baseline databases adopt the 21-migration sequence without data loss via `php artisan malon:database:adopt-baseline` (`DatabaseBaselineAdopter` + `SchemaBaselineVerifier`), guarded by `DatabaseRollbackGuard`. See [DATABASE.md](DATABASE.md).

---

## Authentication & Portal Isolation

MalonStays enforces strict separation between three distinct user models and authentication guards:

| Actor | Model | Web Guard | Mobile API Auth | Extra Controls |
|---|---|---|---|---|
| **Customer** | `App\Models\User` | `web` (Fortify + Passkeys) | Sanctum token (`EnsureCustomerToken`) | Optional phone OTP & email verification |
| **Partner** | `App\Models\Owner` | `owner` (`EnsureOwnerActive`) | Sanctum token (`EnsureOwnerToken`) | KYC/business verification & property approval workflow |
| **Administrator** | `App\Models\Admin` | `admin` (`EnsureAdminActive`) | Web console only | Mandatory TOTP 2FA (`EnsureAdminTwoFactorVerified`) + RBAC role permissions (`EnsureAdminRole` / `AdminRole`) |

Cross-portal Sanctum middleware (`EnsureCustomerToken` and `EnsureOwnerToken`) rejects customer tokens sent to `/api/v1/owner/*` and partner tokens sent to `/api/v1/customer/*` with `HTTP 403` (`INVALID_ACCOUNT_TYPE`).

---

## Core Lifecycles

### 1. Discovery & Availability
- Public discovery (`PropertySearchService`) filters strictly approved, published properties across canonical categories (`hostels-pg`, `homestays`, `co-living`) with orthogonal meal flags (`food_provided`, `breakfast_included`, `lunch_included`, `dinner_included`).
- Availability (`ReservationAvailabilityService`) checks room-type capacity and `PropertyAvailabilityBlock` overlaps over `[check_in_date, check_out_date)`.

### 2. Reservation & Payment Lifecycle
```mermaid
stateDiagram-v2
    [*] --> awaiting_payment: CreateReservation (15-min InnoDB hold)
    awaiting_payment --> confirmed: Verified Cashfree Payment Capture
    awaiting_payment --> expired: Hold Expiry (malon:expire-reservations)
    confirmed --> checked_in: Partner Front Desk Check-In
    confirmed --> cancelled: Cancellation + Automated/Manual Refund
    confirmed --> no_show: Past Grace Period
    checked_in --> checked_out: Partner Check-Out (unlocks review & reward qualification)
```
1. `CreateReservation` acquires InnoDB row locks on room capacity, calculates integer minor-unit pricing and promotion discounts (`CentralPromotionService`), creates the reservation in `awaiting_payment` with an `MLR-` booking reference, and writes a 15-minute `PropertyAvailabilityBlock` hold.
2. `InitiatePaymentOrder` creates a `ReservationPayment` row and Cashfree PG order (`mln_ord_*`), returning a `payment_session_id` to Web (`@cashfreepayments/cashfree-js`) or Mobile (`react-native-cashfree-pg-sdk`).
3. `VerifyCheckoutPayment` and `ProcessCashfreeWebhookEvent` independently verify payment status via Cashfree API/signed webhook before invoking `RecordCapturedPayment`, transitioning the reservation to `confirmed`, posting double-entry ledger entries, and queueing confirmation notifications.
4. Partners allocate specific physical rooms post-confirmation (`SaveReservationAllocations` -> `PropertyRoom` / `ReservationRoomAllocation`). Stay extensions (`CreateStayExtension`, `InitiateExtensionPaymentOrder`, `VerifyExtensionCheckoutPayment`, `ConfirmStayExtension`) verify same-room continuity across the extended window.

### 3. Financial Ledger & Settlements
- Every captured payment, refund, commission snapshot, tax calculation (`TaxCalculationService`), relocation subsidy (`RecordRelocationSubsidy`), and partner settlement writes balanced double-entry journal rows (`financial_ledger_entries` via `FinancialLedgerService`).
- Settlements (`CreatePartnerSettlement`, `ApprovePartnerSettlement`, `ReleasePartnerSettlement`, `UpdatePartnerSettlementTransferStatus`, `ReconcilePartnerTransfer`, `SyncCashfreeVendor`) track partner entitlements and integrate with Cashfree Easy Split (`CashfreeEasySplitService`) while preserving historical read-only `gateway = 'razorpay'` records.

---

## Web Frontend & Mobile Architecture

- **Web (`resources/js/`):** Inertia.js v3 pages organized by portal (`public/`, `auth/`, `customer/`, `owner/`, `admin/`, `reservations/`, `settings/`, `support/`), typed Laravel routes generated via Wayfinder (`resources/js/actions/`, `resources/js/routes/`), centralized currency formatting (`resources/js/lib/currency.ts`), semantic Tailwind v4 tokens (`resources/css/app.css`, `resources/css/portals.css`), and PWA service worker (`public/sw.js`).
- **Mobile (`apps/mobile/`):** Expo Router file-based navigation split into `(auth)`, `(customer)`, and `(partner)` route groups. `SecureTokenStorage` enforces a single active principal session in `expo-secure-store` (or ephemeral `sessionStorage` on web preview) with a persistent FIFO offline logout revocation queue. `ApiClient` enforces per-environment HTTPS and host allowlists.

---

## Queues & Scheduled Tasks

Background jobs run on the configured Laravel queue (`database` by default) across `default`, `notifications`, and `notifications_high` queues (`retry_after = 90`s in `config/queue.php`, `SendNotificationDeliveryJob::$timeout = 60`s). `AppServiceProvider` clears per-process `PlatformSetting` memoization on `Queue::before`, `Queue::after`, `Queue::failing`, `RequestHandled`, `CommandStarting`, and `TransactionRolledBack` so persistent workers always observe fresh configuration updates.

### Scheduled Commands (`routes/console.php`)

| Command | Schedule | Purpose |
|---|---|---|
| `malon:expire-reservations` | Every minute | Expire unpaid holds past 15-minute checkout window; update health heartbeat |
| `malon:publish-scheduled-content` | Every minute | Publish scheduled CMS pages, blog articles, and marketing banners |
| `malon:send-notification-reminders` | Every 5 minutes | Dispatch upcoming check-in, payment, and stay reminders |
| `malon:recover-notification-deliveries` | Every 5 minutes | Retry stuck or transient notification delivery failures |
| `malon:poll-push-receipts` | Every 10 minutes | Poll Expo Push API receipts and prune invalid device tokens |
| `malon:kyc:maintain` | Every 10 minutes | Expire stale KYC sessions and enforce retention cleanup |
| `malon:reconcile-payment-events` | Every 10 minutes | Reconcile unresolved payment webhook events (when payment gateway active) |
| `malon:reconcile-refunds` | Every 10 minutes | Reconcile pending provider refunds (when payment gateway active) |
| `malon:reconcile-settlements` | Every 10 minutes | Reconcile pending/held Cashfree Easy Split transfers (when Easy Split active) |
| `malon:process-account-deletion-requests` | Every 10 minutes | Process scheduled account deletion requests past grace window |
| `malon:rewards:qualify-pending` | Hourly | Qualify pending reward/referral earnings after completed stays |
| `malon:rewards:process-expiry` | Daily (`00:05`) | Expire unused reward point lots using FEFO accounting |

### On-Demand Operational & Administrative Commands

- `malon:database:adopt-baseline` — Verify full schema equivalence and safely adopt the consolidated 21-migration baseline on an existing database.
- `malon:audit-refund-journals` — Audit processed refunds for missing or inconsistent ledger journals and optionally post verified corrective entries.
- `malon:generate-vapid-keys` — Generate P-256 VAPID key pairs compatible with `WebPushChannel`.
- `app:create-admin` — Provision a new administrator account securely via CLI without public registration.
- `auth:otp-phone-preflight` — Audit customer and partner phone formatting conflicts without printing account identifiers or mutating data.
