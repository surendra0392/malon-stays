# Operations & Deployment Runbook

This runbook defines build, database initialization, release, queue worker, scheduler, WAF, and recovery procedures for MalonStays. Do not deploy to staging or production or activate live providers without explicit owner authorization.

---

## 1. Environment Architecture

| Environment | Template | Domain | Database | External Providers |
|---|---|---|---|---|
| **Local** | `.env.example` | `http://127.0.0.1:8000` / `http://malon.test` | `malon` (`malon_test` for MySQL tests) | Disabled / log / sandbox |
| **Staging** | `.env.staging.example` | `https://staging.malonstays.com` | `malon_staging` (isolated) | Sandbox only (live payments hard-blocked) |
| **Production** | `.env.production.example` | `https://malonstays.com` | `malonstays_prod` (isolated) | Fail-closed until individually provisioned |

Never share `APP_KEY`, databases, cache prefixes, session cookies, or provider secrets across environments.

---

## 2. Build-Stage vs. Runtime-Stage Separation

Frontend compilation requires Vite/Wayfinder Node `devDependencies` (`@laravel/vite-plugin-wayfinder`, `vite-plus`, `@tailwindcss/vite`), whereas `laravel/wayfinder` itself is a Composer runtime dependency (`require`) so `php artisan wayfinder:generate` remains available even after `composer install --no-dev`.

### Build Stage (CI / Artifact Builder)
```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci
php artisan wayfinder:generate --with-form --no-interaction
npm run build
```

Ship the compiled `public/build/` directory and `vendor/` (from `--no-dev`) to the runtime servers; runtime servers do **not** require `node_modules/` or Composer dev packages.

---

## 3. First-Time Installation vs. Subsequent Releases

### First-Time Fresh Environment Installation
After deploying the build artifact and configuring `.env` (including a unique `APP_KEY`):

```bash
php artisan storage:link
php artisan migrate --force --no-interaction
php artisan db:seed --class=CanonicalReferenceSeeder --force --no-interaction
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

> **Important:** Use `CanonicalReferenceSeeder` (not demo seeders) on live production installs so canonical cities, property categories, amenities, platform setting defaults, SEO redirects, and rewards defaults are initialized with **zero demo accounts or sample bookings**. Provision real administrator accounts securely via `php artisan app:create-admin`. On isolated preview servers where sample properties, CMS content, and `@malon.test` accounts are explicitly desired, run `php artisan malon:seed-demo --allow-demo --force`.

### Adopting the Consolidated Baseline on an Existing Pre-Baseline Database
If upgrading a pre-baseline environment (113 historical migrations):
1. Take and verify a full MySQL backup.
2. Run `php artisan malon:database:adopt-baseline --dry-run` and verify `dry_run_passed` (`0` diffs).
3. Run `php artisan malon:database:adopt-baseline --backup-verified --force`.
4. Confirm `php artisan migrate:status` reports all `21` baseline migrations as `Ran`.

### Subsequent Standard Releases
After taking a verified database backup:

```bash
php artisan down --refresh=15
php artisan migrate --force --no-interaction
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan queue:restart
php artisan up
```

Always run `php artisan queue:restart` after code or configuration deploys so long-running queue workers reload updated code and cached config.

---

## 4. Queue Workers, Timeouts & Scheduler

Verified directly against `config/queue.php` and `app/Jobs/SendNotificationDeliveryJob.php`:

- **Default Queue Driver:** `database` (`jobs` table; `failed_jobs` uses `database-uuids`).
- **Retry Interval (`retry_after`):** `DB_QUEUE_RETRY_AFTER=90` seconds (default `90`s in `config/queue.php`).
- **Job Timeout & Retries (`SendNotificationDeliveryJob`):** `$timeout = 60` seconds (**safely shorter than `retry_after = 90`s** to prevent duplicate concurrent execution!), `$tries = 3`, exponential backoff `[10, 60, 300]` seconds.
- **Queue Priority Order:** `notifications_high,notifications,default`.

### Queue Worker Command (Supervisor / systemd)
```bash
php artisan queue:work database \
  --queue=notifications_high,notifications,default \
  --timeout=60 \
  --sleep=3 \
  --tries=3 \
  --max-time=3600 \
  --memory=256
```

> Never configure `--timeout` greater than or equal to `DB_QUEUE_RETRY_AFTER` (`90`s). Keep worker `--timeout` strictly less than `retry_after` (e.g., `60s < 90s`).

- **Per-Job Settings Refresh:** `AppServiceProvider` clears per-process `PlatformSetting` memoization before and after every job (`Queue::before`, `Queue::after`, `Queue::failing`), ensuring live admin changes to payment, feature, or security settings take effect on the very next job without restarting workers.
- **Failed Jobs:** Inspect via `php artisan queue:failed`; retry selectively via `php artisan queue:retry <id>` after diagnosing root cause.

### Laravel Scheduler (Cron)
Register one cron entry per minute (`onOneServer()` with cache locks prevents duplicate runs across horizontally scaled nodes):

```cron
* * * * * cd /path/to/malonstays && php artisan schedule:run >> /dev/null 2>&1
```

Inspect active scheduled tasks (`12` `malon:*` schedules) with `php artisan schedule:list`.

---

## 5. Reverse Proxy, TLS & Narrow Webhook WAF Policy

- Configure `TRUSTED_PROXIES` with exact reverse-proxy / Cloudflare IP ranges so Laravel resolves accurate client IPs for rate limiting and HTTPS URL generation (never leave `TRUSTED_PROXIES` empty behind a reverse proxy, otherwise shared proxy IPs trigger shared login rate-limit lockouts).
- Enforce HTTPS redirect, HSTS, TLS 1.2+, `SESSION_SECURE_COOKIE=true` (requires HTTPS; browsers reject `Secure` cookies on plain `http://`), `SESSION_DOMAIN=null` (or the exact active hostname — a mismatched `SESSION_DOMAIN` drops session cookies and blocks login), and `SESSION_ENCRYPT=true`.
- **WAF Exceptions (Strictly Scoped — Never Bypass `/api/*`):** If an edge WAF blocks signed provider JSON/HMAC callbacks, allowlist **only** these exact webhook routes:
  - `POST /webhooks/cashfree`
  - `POST /webhooks/whatsapp` (plus `GET /webhooks/whatsapp` during initial Meta verification)
  - `POST /webhooks/sms`
  - `POST /webhooks/identity-verification/{provider}`
  Keep rate limiting, body-size limits, TLS enforcement, and application-level cryptographic signature verification enforced on every webhook route.

---

## 6. Health Checks, Logging & Backup Recovery

- **HTTP Liveness:** `GET /up` (`200 OK` even during maintenance mode).
- **Admin Health Console (`/admin/system/health`):** Reports DB connectivity, queue depth, `failed_jobs` count, and `malon:expire-reservations` heartbeat (`malon:heartbeat:expire-reservations`).
- **Daily Backups (`0600` credentials file):**
  ```bash
  mysqldump --defaults-extra-file=/etc/malonstays/mysql-backup.cnf \
    --single-transaction --routines --triggers --hex-blob \
    --result-file="/var/backups/malonstays/malon_$(date +%Y%m%d_%H%M%S).sql" \
    malonstays_prod
  ```
- Store `APP_KEY` in a separate secret manager — without `APP_KEY`, encrypted `platform_settings` and Admin 2FA secrets cannot be decrypted.
- **Reconciliation Commands:** `malon:reconcile-payment-events`, `malon:reconcile-refunds`, `malon:reconcile-settlements`, `malon:audit-refund-journals`.

---

## 7. Pre-Launch Checklist (Pending External Owner Prerequisites)

1. Provision dedicated production MySQL database, TLS certificates, `APP_KEY`, and `TRUSTED_PROXIES`.
2. Obtain and verify Cashfree sandbox and production credentials, configure `POST https://malonstays.com/webhooks/cashfree`, and confirm Cashfree Easy Split extended hold timing with Cashfree account management.
3. Supply approved corporate legal entity name, registered office address, GSTIN, public support/grievance contacts, and Chartered Accountant sign-off on GST/TDS/TCS rules.
4. Configure production SMTP (SPF/DKIM/DMARC), MSG91 TRAI DLT Entity/Templates, Twilio Verify (if selected), Meta WhatsApp WABA templates, Decentro DigiLocker credentials, VAPID keys, and optional server-side Google Geocoding key.
5. Configure production App Links (`MALON_ANDROID_PACKAGE=com.malonstays.app`, release SHA-256) and Universal Links (`MALON_APPLE_APP_ID`), then perform native Android/iOS builds and physical device QA.
