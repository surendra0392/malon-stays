# Database Architecture & Operations

MalonStays uses **MySQL 8.0 (InnoDB, `utf8mb4_unicode_ci`)** for development, staging, production, and isolated concurrency tests, and **SQLite `:memory:`** for the fast PHPUnit automated test suite.

---

## 1. Schema Overview

The consolidated schema baseline defines **109 tables** (**107** application domain tables, Laravel's `migrations` table, and the `schema_baseline_adoptions` audit table), with **1,661** domain columns (**1,677** including `schema_baseline_adoptions`), **622** domain indexes (**224** unique constraints), and **205** foreign keys.

```mermaid
erDiagram
    USERS ||--o{ RESERVATIONS : books
    OWNERS ||--o{ PROPERTIES : operates
    OWNERS ||--|| OWNER_FINANCIAL_PROFILES : owns
    CITIES ||--o{ PROPERTIES : locates
    PROPERTY_CATEGORIES ||--o{ PROPERTIES : classifies
    PROPERTIES ||--o{ PROPERTY_ROOM_TYPES : offers
    PROPERTY_ROOM_TYPES ||--o{ PROPERTY_ROOMS : instances
    PROPERTY_ROOM_TYPES ||--o{ RESERVATIONS : reserves
    RESERVATIONS ||--o{ RESERVATION_ROOM_ALLOCATIONS : allocates
    RESERVATIONS ||--o{ RESERVATION_PAYMENTS : paid_by
    RESERVATION_PAYMENTS ||--o{ RESERVATION_REFUNDS : refunded_by
    RESERVATIONS ||--o{ RESERVATION_EXTENSIONS : extended_by
    OWNERS ||--o{ PARTNER_SETTLEMENTS : settles
    PARTNER_SETTLEMENTS ||--o{ PARTNER_SETTLEMENT_ITEMS : itemizes
    PARTNER_SETTLEMENTS ||--o{ PROVIDER_TRANSFERS : dispatches
    OWNERS ||--o{ FINANCIAL_LEDGER_ENTRIES : journals
```

---

## 2. Consolidated Migration Baseline (`21` Active Files)

All active schema definitions live in `database/migrations/` as **21 dependency-ordered, cross-engine PHP baseline migrations** using Laravel's Schema Builder (zero external `mysql` or `sqlite3` CLI binaries required; zero data inserts embedded in DDL):

| # | Migration File | Domain Scope |
|---|---|---|
| 01 | `2026_01_01_000001_create_framework_infrastructure_tables.php` | `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions` (+ unadopted populated DB guard) |
| 02 | `2026_01_01_000002_create_identity_and_account_tables.php` | `users`, `admins`, `owners`, password reset tokens, `account_deletion_requests` |
| 03 | `2026_01_01_000003_create_authentication_security_tables.php` | `personal_access_tokens`, `passkeys`, `otp_challenges` |
| 04 | `2026_01_01_000004_create_platform_configuration_and_policy_tables.php` | `platform_settings`, `platform_setting_audit_logs`, `tax_configurations`, `cancellation_refund_policies`, `rewards_settings` |
| 05 | `2026_01_01_000005_create_geography_and_catalogue_tables.php` | `cities`, `property_categories`, `amenity_categories`, `amenities` |
| 06 | `2026_01_01_000006_create_partner_onboarding_and_verification_tables.php` | `owner_business_profiles`, `owner_operating_cities`, `owner_verification_*`, `owner_financial_profiles` |
| 07 | `2026_01_01_000007_create_property_and_verification_tables.php` | `properties`, `property_verification_*` (deferred mutual FK), `property_amenities`, `customer_wishlists` |
| 08 | `2026_01_01_000008_create_room_inventory_and_media_tables.php` | `property_room_types`, `property_rooms`, `property_room_type_amenities`, `amenity_assignment_events`, `property_media`, `property_availability_blocks*` |
| 09 | `2026_01_01_000009_create_promotions_and_commissions_tables.php` | `promotional_campaigns`, `coupon_codes`, `partner_commission_agreements` |
| 10 | `2026_01_01_000010_create_reservations_and_fulfillment_tables.php` | `reservations`, `reservation_room_allocations`, `reservation_fulfillment_events`, `reservation_extensions` |
| 11 | `2026_01_01_000011_create_customer_protection_and_support_tables.php` | `customer_protection_cases*`, `platform_relocation_subsidies`, `support_tickets*` |
| 12 | `2026_01_01_000012_create_payments_and_webhooks_tables.php` | `reservation_payments`, `payment_webhook_events` |
| 13 | `2026_01_01_000013_create_refunds_and_relocations_tables.php` | `reservation_refunds`, `reservation_relocations` |
| 14 | `2026_01_01_000014_create_settlements_and_financial_ledger_tables.php` | `partner_settlements`, `partner_settlement_items`, `provider_transfers*`, `financial_ledger_entries` |
| 15 | `2026_01_01_000015_create_coupon_and_loyalty_rewards_tables.php` | `coupon_holds`, `coupon_redemptions`, `customer_points_*`, `points_reservation_holds`, `customer_referral*` |
| 16 | `2026_01_01_000016_create_customer_kyc_tables.php` | `customer_identity_verifications`, `customer_verification_attempts`, `customer_kyc_*` |
| 17 | `2026_01_01_000017_create_reviews_and_ratings_tables.php` | `property_reviews`, `property_review_*`, `property_rating_summaries` |
| 18 | `2026_01_01_000018_create_notifications_and_devices_tables.php` | `notifications`, `notification_*`, `mobile_devices` (virtual generated uniqueness columns), `web_push_subscriptions` |
| 19 | `2026_01_01_000019_create_cms_and_blog_tables.php` | `content_authors`, `blog_*`, `content_pages*`, `content_faqs`, `media_assets` |
| 20 | `2026_01_01_000020_create_seo_and_marketing_tables.php` | `seo_settings`, `seo_redirects`, `marketing_*` |
| 21 | `2026_01_01_000021_create_schema_baseline_adoptions_table.php` | `schema_baseline_adoptions` (auditable adoption bookkeeping) |

- **Package-managed migrations:** `0` runtime auto-loaded vendor migration directories. Published package tables (`personal_access_tokens`, `passkeys`, `web_push_subscriptions`, Fortify `two_factor_*` columns on `users`) are incorporated directly into the 21 baseline files.
- **Canonical Schema Manifest:** `database/schema/baseline-v1.manifest.json` stores the structural schema contract, SHA-256 fingerprint, baseline migration checksums, and supported 113-migration pre-baseline lineage used by `SchemaBaselineVerifier`.

---

## 3. Fresh Installation & Canonical Reference Seeders

Schema migrations execute pure DDL only. Reference data is seeded idempotently via `Database\Seeders\CanonicalReferenceSeeder`:

### Production / Staging Fresh Installation (No Demo Accounts or Sample Bookings)
```bash
php artisan migrate --force --no-interaction
php artisan db:seed --class=CanonicalReferenceSeeder --force --no-interaction
```

`CanonicalReferenceSeeder` populates (strictly insert-only — never overwriting operator customizations on re-runs):
- `PlatformSettingSeeder` (platform/brand/SEO/timing/financial/security/feature/integration defaults)
- `PropertyCategorySeeder` (`hostels-pg`, `homestays`, `co-living`)
- `CitySeeder` (`hyderabad`, `guntur`, `vijayawada`, `visakhapatnam`)
- `AmenityCatalogueSeeder` (canonical amenity categories and amenities)
- `CategoryRedirectSeeder` (301 SEO redirects for legacy category/city URLs)
- `RewardsSettingsSeeder` (loyalty points and referral defaults)

### Local Development Fresh Installation (Includes Synthetic Demo Ecosystem)
```bash
php artisan migrate --seed --no-interaction
```

In `local` and `testing` environments only, `DatabaseSeeder` invokes `CanonicalReferenceSeeder` followed by `DemoEcosystemSeeder` (`PromotionalCampaignSeeder`, `AdminSeeder`, `OwnerSeeder`, `CustomerSeeder`, `PropertySeeder`, `ReservationSeeder`, `DemoContentSeeder`). None of these demo seeders run automatically in `staging` or `production`.

### Preview-Server Explicit Demo Opt-In
On an isolated preview/staging server that runs under `APP_ENV=production` or `APP_ENV=staging` and explicitly requires synthetic demo properties, bookings, campaigns, CMS content, and `@malon.test` demo accounts:
```bash
php artisan malon:seed-demo --allow-demo --force
```
`malon:seed-demo` fails closed outside `local`/`testing` unless `--allow-demo` is passed (and prompts for confirmation unless `--force` is specified). Remove or rotate `@malon.test` accounts and sample records before opening a live public production environment.

---

## 4. Existing Database Baseline Adoption

Pre-baseline databases that were created with the historical 113-migration sequence must adopt the consolidated baseline before running future `php artisan migrate` releases. Running ordinary `php artisan migrate` against an unadopted populated database is blocked immediately by `DatabaseRollbackGuard::assertNotUnadoptedPopulatedDatabase()`.

### Supported Lineage
- Supported pre-baseline databases must have all **113** archived pre-consolidation migrations applied and zero schema drift against `database/schema/baseline-v1.manifest.json`.
- Older database snapshots must first be upgraded through the archived historical migration sequence before adopting the baseline.

### Safe Adoption Procedure
1. Create and verify a full MySQL backup (`mysqldump --single-transaction --routines --triggers --hex-blob`).
2. Run a read-only dry run to verify connection identity, historical migration lineage, full 107-table schema equivalence (columns, types, nullability, indexes, unique constraints, foreign keys), canonical reference data, and balanced ledger invariants:
   ```bash
   php artisan malon:database:adopt-baseline --dry-run
   ```
3. If the dry run reports `dry_run_passed` with `0` discrepancies, perform atomic adoption (add `--force` in `production`):
   ```bash
   php artisan malon:database:adopt-baseline --backup-verified
   ```
4. Confirm clean migration status:
   ```bash
   php artisan migrate:status
   ```

- **Idempotency & Concurrency:** Repeated execution returns `already_adopted` without duplicating migration records. Concurrent execution is blocked via cache lock + MySQL advisory `GET_LOCK`.
- **Interrupted Recovery:** If an adoption is interrupted mid-flight (`status = 'in_progress'`), re-verify database state and rerun with `--backup-verified --recover-interrupted`.
- **Audit Trail:** `schema_baseline_adoptions` stores the full archived 113-row `migrations` snapshot, its SHA-256 digest, schema fingerprint, and preflight summary.

---

## 5. Future Forward Migrations & Rollback Policy

- All future schema changes must be added as timestamped forward PHP migrations after `2026_01_01_000021` that work on both **MySQL 8.0** and **SQLite `:memory:`**.
- **Rollback Restrictions (`App\Support\DatabaseRollbackGuard`):**
  - `production`: Destructive rollbacks of baseline migrations are blocked (`RuntimeException`) and `AppServiceProvider` enforces `DB::prohibitDestructiveCommands(true)`. Use forward corrective migrations instead.
  - **Financial / Cashfree Protection:** Baseline domains owning `reservation_payments`, `payment_webhook_events`, `reservation_refunds`, `owner_financial_profiles`, `partner_settlements`, `partner_settlement_items`, `provider_transfers`, and `financial_ledger_entries` refuse `down()` whenever protected Cashfree/financial records exist (payment sessions, order references, provider payment IDs, webhook hashes, refunds/auto-refunds, vendor IDs, settlements, UTRs, transfers, or ledger rows) unless an explicit emergency override (`MALON_ALLOW_DESTRUCTIVE_CASHFREE_ROLLBACK=true`) is set.
  - **Populated Non-Disposable Databases:** Dropping populated baseline tables is blocked unless explicitly overridden (`MALON_ALLOW_DESTRUCTIVE_BASELINE_ROLLBACK=true`).
  - **Disposable Test Databases:** Empty pre-transaction rollbacks and `RefreshDatabase` on isolated `:memory:` SQLite or `*_test` MySQL databases operate normally.

---

## 6. Test Database Isolation & Backup Verification

- **Fast Suite (`phpunit.xml`):** Forces `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`. `Tests\TestCase` automatically seeds `CitySeeder` and `PropertyCategorySeeder` after `RefreshDatabase` unless a test sets `$seedCanonicalReference = false`.
- **Isolated MySQL Suite (`phpunit.mysql.xml.dist` → `phpunit.mysql.xml`):** Must target a dedicated empty database ending in `_test` (e.g., `malon_test`). Concurrency test classes skip/abort if aimed at any non-`_test` database.
- **Historical Data Integrity:** Read-only historical records with `gateway = 'razorpay'` remain untouched and are never rewritten during consolidation or upgrades.
- **Backup Verification:** Pass MySQL credentials via `--defaults-extra-file` (`0600`), store `APP_KEY` separately from SQL dumps, and verify table/FK/index counts plus row-level financial checksums and balanced ledger journals on isolated restore drills.
