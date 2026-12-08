# Development Setup Guide

This guide explains how to install, configure, run, and verify MalonStays from a clean checkout on Windows (PowerShell 5.1 / 7+), macOS, or Linux.

> **Platform Verification Note:** Windows PowerShell commands below have been executed end-to-end on clean isolated checkouts. macOS and Linux bash equivalents are source-reviewed and follow standard Laravel, Node.js, and Expo tooling conventions.

---

## 1. Prerequisites

| Tool | Required Version | Notes |
|---|---|---|
| **PHP** | `8.4` or `8.5` | Required extensions: `bcmath`, `curl`, `dom`, `fileinfo`, `gd`, `mbstring`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `sodium`, `zip` |
| **Composer** | `2.x` | Backend dependency management (`composer.lock`) |
| **Node.js & npm** | Node `22.x`–`26.x` | Web Vite 8 (`vite-plus`) build and mobile Expo/Node test runner (`--experimental-strip-types`) |
| **MySQL** | `8.0+` | Local runtime database (`malon`) and isolated MySQL concurrency tests (`malon_test`) |
| **Expo SDK / React Native** | Expo `~55.0.32`, RN `0.83.10`, Expo Router `~55.0.18` | Installed locally inside `apps/mobile` via `npm ci` |
| **Native Android Build Toolchain** *(optional)* | **JDK 17**, **Android SDK Platform 36**, **Build Tools 36.0.0**, **NDK 27.1.12297006**, `adb` | Required only for native Android compilation (`expo run:android` / Gradle) and emulator/device QA |
| **Native iOS Build Toolchain** *(optional)* | **macOS**, **Xcode 16+**, **CocoaPods** | Required only for native iOS compilation (`expo run:ios`) |
| **Laravel Herd** *(optional)* | Latest | Optional local web server serving `http://malon.test` (not required; `php artisan serve` works everywhere) |

---

## 2. Install Dependencies

From the project root:

```bash
# macOS / Linux / Windows PowerShell
composer install --no-interaction
npm ci
npm ci --prefix apps/mobile
```

---

## 3. Environment Configuration

Create `.env` from `.env.example` and generate an application key:

**Windows PowerShell:**
```powershell
Copy-Item .env.example .env
php artisan key:generate
```

**macOS / Linux (source-reviewed):**
```bash
cp .env.example .env
php artisan key:generate
```

Configure local MySQL settings in `.env`:

```dotenv
APP_URL=http://127.0.0.1:8000     # Or http://malon.test when using Laravel Herd
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=malon
DB_USERNAME=root
DB_PASSWORD=
```

All external providers (Cashfree, SMTP, SMS, WhatsApp, OTP, Decentro KYC, Push, Web Push) ship **disabled, sandboxed, or in log mode** by default.

---

## 4. Database Initialization

Create two independent MySQL databases:
- `malon` — Local development database.
- `malon_test` — Dedicated empty test database for isolated MySQL concurrency tests (must end in `_test`; never share with `malon`).

```sql
CREATE DATABASE malon CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE malon_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Run the consolidated 21-migration baseline, seed local reference + demo data, and link public storage:

```bash
php artisan storage:link
php artisan migrate --seed
```

To initialize **only** canonical reference data (4 launch cities, 3 categories, amenities, settings defaults, SEO redirects, rewards defaults) with zero demo accounts:

```bash
php artisan migrate
php artisan db:seed --class=CanonicalReferenceSeeder
```

For isolated MySQL concurrency testing, copy `phpunit.mysql.xml.dist` to `phpunit.mysql.xml` (git-ignored) and configure `DB_DATABASE=malon_test` plus your local DB credentials:

**Windows PowerShell:**
```powershell
Copy-Item phpunit.mysql.xml.dist phpunit.mysql.xml
```

**macOS / Linux (source-reviewed):**
```bash
cp phpunit.mysql.xml.dist phpunit.mysql.xml
```

---

## 5. Build & Run the Web Application

### Generate Typed Routes & Production Assets
```bash
php artisan wayfinder:generate --with-form --no-interaction
npm run build
```

### Interactive Local Development
- **Single-command runner (PHP server + queue + Vite):** `composer run dev`
- **Manual two-terminal setup:** `php artisan serve --host=127.0.0.1 --port=8000` and `npm run dev`
- **Queue worker (when testing async notifications):**
  ```bash
  php artisan queue:work --queue=notifications_high,notifications,default --timeout=60 --tries=3
  ```

> If you see `"Unable to locate file in Vite manifest"`, run `npm run build` or remove a stale `public/hot` file left by a stopped `npm run dev` process.

---

## 6. Mobile Application Setup (`apps/mobile`)

Run from inside `apps/mobile`:

**Windows PowerShell:**
```powershell
Set-Location apps\mobile
Copy-Item .env.example .env
```

**macOS / Linux (source-reviewed):**
```bash
cd apps/mobile
cp .env.example .env
```

Set `EXPO_PUBLIC_ENVIRONMENT=development` and `EXPO_PUBLIC_API_URL` in `apps/mobile/.env`:
- Localhost / iOS simulator: `http://127.0.0.1:8000/api/v1`
- Android emulator: `http://10.0.2.2:8000/api/v1`
- Physical device on same LAN: `http://<YOUR-LAN-IP>:8000/api/v1`

Verify Expo public configuration and start Metro **from inside `apps/mobile`**:

```bash
npx expo config --type public
npm start
```

> **Cashfree Native Module Note:** `react-native-cashfree-pg-sdk` (`^2.5.2`) requires a custom native development build (`npx expo prebuild` + JDK 17 / Android SDK 36 / Build Tools 36.0.0 / NDK 27.1.12297006 or Xcode / EAS Build). Native Cashfree checkout cannot run inside Expo Go.

---

## 7. Formatting, Linting & Static Analysis Commands

| Scope | Command | Purpose |
|---|---|---|
| PHP Format | `composer run lint` | Formats PHP files with Laravel Pint |
| PHP Format Check | `composer run lint:check` | Verifies Pint style without modifying files |
| PHP Static Analysis | `composer run types:check` | Runs PHPStan / Larastan (on Windows with low default RAM: `php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress`) |
| Web TypeScript | `npm run types:check` | Runs `tsc --noEmit` |
| Web Formatting Check | `npm run check` | Runs `vp check --no-lint` (formatting only; use `npm run check:fix` to auto-format) |
| Web Lint | `npx vp lint` | Runs type-aware Vite+ Oxlint with `denyWarnings: true` |
| Mobile TypeScript | `npm run types:check --prefix apps/mobile` | Runs `tsc --noEmit` in `apps/mobile` |
| Mobile ESLint | `npm run lint --prefix apps/mobile` | Runs ESLint across `apps/mobile/app` and `apps/mobile/src` |

---

## 8. Common Troubleshooting

- **MySQL tests skip under `php vendor/bin/phpunit`:** Expected — default `phpunit.xml` runs against SQLite `:memory:`. Execute `php vendor/bin/phpunit -c phpunit.mysql.xml --filter="MySql|DatabaseBenchmark"` against `malon_test`.
- **Stale cached config after `.env` changes:** Run `php artisan optimize:clear`.
- **Wayfinder TypeScript import errors:** Run `php artisan wayfinder:generate --with-form --no-interaction`.
- **Mobile `DISALLOWED_API_HOST` error:** `apps/mobile/src/api/client.ts` enforces strict per-environment host allowlists (`development` allows only `localhost`, `127.0.0.1`, `::1`, `10.0.2.2`, `*.malon.test`, and RFC 1918 LAN IPs).
- **Running `expo config` from repository root:** Always `cd` / `Set-Location` into `apps/mobile` before running `npx expo config --type public`; `npx --prefix apps/mobile` resolves binaries but still inspects the current working directory.
