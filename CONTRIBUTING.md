# Contributing to MalonStays

This guide defines the engineering standards expected when modifying, reviewing, or extending the MalonStays codebase.

---

## Code Conventions

### Backend (PHP 8.4 / Laravel 13)
- Always declare `declare(strict_types=1);` at the top of first-party PHP files.
- Use explicit parameter types, return types, constructor property promotion, and typed PHPStan array shapes in PHPDoc blocks.
- Always use curly braces for control structures, even for single-line bodies.
- Keep controllers focused on validation (via Form Requests), authorization (via Policies/Gates/Middleware), invoking Action or Service classes, and building responses.
- Keep domain invariants (booking locks, payment verification, refunds, settlements, ledger posting) inside dedicated Action and Service classes.
- Never place business logic or direct database writes inside Blade templates or unvalidated controller arrays.
- Format modified PHP files with Laravel Pint (`composer run lint` or `php vendor/bin/pint --format agent`) and verify zero PHPStan errors (`composer run types:check`).

### Web Frontend (React 19 / TypeScript / Tailwind CSS v4)
- Keep components strictly typed; avoid `any`, unsafe type assertions, and suppressed compiler checks.
- Generate typed route helpers via Wayfinder (`php artisan wayfinder:generate --with-form --no-interaction`) whenever Laravel routes or controller signatures change.
- Use centralized helpers (`resources/js/lib/currency.ts` for INR/paise formatting), semantic CSS tokens (`resources/css/app.css`, `resources/css/portals.css`), and centralized brand assets (`resources/js/config/brand-assets.ts`).
- Verify changes across both Light and Dark modes and responsive widths down to `320px`.
- Run `npm run types:check`, `npm run check`, `npx vp lint`, and `npm run build` before submitting changes.

### Mobile Application (`apps/mobile`)
- Preserve strict single-active-session role isolation (`customer` vs `owner`) and per-environment API host allowlists in `apps/mobile/src/api/client.ts`.
- Keep API response contracts typed in `apps/mobile/src/api/types.ts` instead of using `as any` casts.
- Route brand artwork and colours through `apps/mobile/src/config/brandAssets.ts` and `apps/mobile/src/theme/tokens.ts`.
- Preserve provider identifiers as strings (`order_id`, `cf_payment_id`, `cf_refund_id`) to avoid precision loss.
- Run `npm run types:check`, `npm run lint`, `npm test`, and `npx expo config --type public --json` from inside `apps/mobile`.

---

## Database & Migration Rules

- Never run destructive commands (`migrate:fresh`, `db:wipe`, `migrate:reset`) against a populated environment database.
- Do not edit the 21 consolidated baseline migrations (`2026_01_01_000001` through `2026_01_01_000021`) after baseline adoption. Every new schema change must be added as a forward-dated incremental migration (`2026_...` or later) that runs cleanly on both **MySQL 8.0** and **SQLite `:memory:`**.
- Keep migrations strictly pure DDL whenever possible; place canonical reference rows in `CanonicalReferenceSeeder` using idempotent insert-only operations so re-running seeders never overwrites operator-configured settings.
- Preserve `DatabaseRollbackGuard` protections and never silently drop columns or tables containing historical financial, payment, refund, settlement, or audit data.

---

## Financial & Payment Change Requirements

- All monetary amounts must be computed and persisted as **integer minor units (paise)**; never use floating-point arithmetic for currency totals, commissions, taxes, refunds, or settlements.
- Never trust client-supplied prices, discounts, refund amounts, or payment statuses. Always verify payment state directly with Cashfree or via verified webhook signatures.
- Any modification to pricing, commission, promotion precedence, GST/TCS/TDS calculation, refund eligibility, settlement calculation, or ledger posting MUST include numerical regression tests asserting exact expected values and balanced double-entry journals (`sum(debit_minor) === sum(credit_minor)`).
- Never bypass fail-closed payment environment safeguards (`CASHFREE_LIVE_ENABLED`, `MALON_PAYMENTS_LIVE_ENABLED`, non-production live-mode blocks).

---

## Security Requirements

- Never commit `.env`, real credentials, private keys, database dumps, or uploaded customer/partner documents.
- Every new route must declare explicit authentication middleware and authorization checks; never rely solely on UI visibility.
- Test cross-account isolation (Customer A vs Customer B, Partner A vs Partner B) and cross-role isolation (Customer vs Partner vs Admin RBAC roles) for any new endpoint.
- Never log passwords, OTP codes, bearer tokens, payment secrets, KYC documents, or unmasked bank account numbers.
- Ensure authenticated, payment, and private document responses emit `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private` (via `NoStoreSensitiveResponses`) and remain excluded from Service Worker caching (`public/sw.js`).

---

## Testing & Review Expectations

- Add or update automated tests for every behavioural, security, authorization, or financial change. Name test files and methods after the business behaviour verified, not internal ticket or phase numbers.
- Run the relevant SQLite PHPUnit tests, MySQL concurrency tests (when touching locks, inventory, payments, settlements, or unique constraints), web checks (`npm run types:check`, `npm run check`, `npx vp lint`, `npm run build`), and mobile checks (`apps/mobile`) before requesting review.
- Do not weaken assertions, skip failing tests, or silence static analysis warnings to make a build pass.
