# Security Architecture & Controls

MalonStays implements defense-in-depth across authentication, authorization, secret storage, webhook verification, cache privacy, and payment fail-closed safeguards.

This document distinguishes between controls **enforced in application code**, controls **verified by automated tests**, **environment/configuration-dependent controls**, **external infrastructure responsibilities**, and **known limitations** ahead of public launch.

---

## 1. Multi-Guard Authentication & Role Separation

- **Isolated User Tables & Guards:** Customers (`users` / `web`), Partners (`owners` / `owner`), and Administrators (`admins` / `admin`) operate in separate database tables, authentication guards, sessions, and login endpoints.
- **Mandatory Administrator TOTP 2FA (`EnsureAdminTwoFactorVerified`):** Every active administrator must enroll and confirm Time-Based One-Time Password (TOTP) 2FA before accessing operational or financial admin routes. Deactivated administrators are blocked by `EnsureAdminActive`.
- **WebAuthn Passkeys:** Supported for customer authentication using `laravel/fortify` (`PasskeyAuthenticatable`), `laravel/chisel` (`^0.1.0`), `laravel/passkeys` (`^0.2.1` via `laravel/chisel`), `web-auth/webauthn-lib`, and the browser client `@laravel/passkeys`.
- **Administrator RBAC (`EnsureAdminRole` & `AdminRole`):** Fine-grained role checks prevent non-finance roles (for example, Customer Support) from exporting financial reports, approving or releasing partner settlements, syncing Cashfree vendors, issuing refunds, or modifying platform secrets.
- **Mobile Sanctum Token Domain Isolation (`EnsureCustomerToken`, `EnsureOwnerToken`):** Mobile API tokens are strictly scoped to their principal model. Sending a customer token to `/api/v1/owner/*` or a partner token to `/api/v1/customer/*` is rejected with `HTTP 403` (`INVALID_ACCOUNT_TYPE`). Inactive partner accounts are rejected with `HTTP 403` (`ACCOUNT_NOT_ACTIVE`).

---

## 2. Session, Cookie, Header & Cache Hardening

- **Session Configuration:** Database-backed sessions (`SESSION_DRIVER=database`), HTTP-only cookies, and `SESSION_SAME_SITE=lax` (required to preserve customer sessions across 3DS bank payment redirects). Production and staging templates enforce `SESSION_ENCRYPT=true` and `SESSION_SECURE_COOKIE=true`.
- **Trusted Proxies (`TRUSTED_PROXIES`):** Untrusted `X-Forwarded-For` and `X-Forwarded-Proto` headers are ignored unless explicit reverse-proxy or CDN proxy IP addresses are configured.
- **Baseline Security Headers (`SecurityHeaders` middleware):**
  - `X-Content-Type-Options: nosniff`
  - `X-Frame-Options: SAMEORIGIN`
  - `Referrer-Policy: strict-origin-when-cross-origin`
  - `Permissions-Policy: camera=(), microphone=(), geolocation=(self), payment=(self)`
  - `X-Robots-Tag: noindex, nofollow` (automatically added outside `APP_ENV=production`)
  - `Strict-Transport-Security: max-age=31536000; includeSubDomains` (added on HTTPS requests or when `APP_ENV=production`)
- **Sensitive Response Cache Prevention (`NoStoreSensitiveResponses` middleware):** All authenticated requests (`web`, `owner`, `admin`), auth endpoints, checkout/payment flows, reservations, customer/partner/admin portals, KYC callbacks, and authenticated `/api/v1/*` routes emit:
  - `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private`
  - `Pragma: no-cache`
  - `Expires: 0`
- **PWA Offline Privacy (`public/sw.js`):** The Service Worker strictly excludes all authenticated, transactional, API, payment, webhook, and portal path prefixes from browser caches.

---

## 3. Credential Storage & Exposure Prevention

- **Encrypted Database Secrets:** Secret `platform_settings` rows (`is_secret = true`) are encrypted at rest via Laravel `Crypt::encryptString` (`APP_KEY`) and returned to the Admin Settings UI only in masked form (`••••••••••••XXXX`). Submitting masked placeholders during updates preserves existing encrypted secrets.
- **Zero Client-Side Secret Leakage:** Backend secrets (`CASHFREE_CLIENT_SECRET`, `VAPID_PRIVATE_KEY`, `MALON_OTP_SECRET`, `MALON_SMS_AUTH_KEY`, `MALON_WHATSAPP_ACCESS_TOKEN`, `CUSTOMER_KYC_*_SECRET`) are excluded from Inertia shared props, `/api/v1/public/config`, Vite frontend bundles, serialized queue payloads, and sanitized API error responses.
- **Logging Hygiene:** Operational logs record safe correlation IDs (`request_id`, `booking_reference`, `settlement_reference`, `event_id`) and omit passwords, OTP codes, bearer tokens, payment secrets, KYC documents, and unmasked bank account numbers.

---

## 4. Payment, Settlement & Webhook Security

- **Fail-Closed Payment Mode (`CashfreeGateway`):** Refuses `production` mode whenever `APP_ENV !== 'production'` and requires both `CASHFREE_LIVE_ENABLED=true` and `MALON_PAYMENTS_LIVE_ENABLED=true` before live traffic is permitted.
- **Webhook Cryptographic Verification & Replay Protection:**
  - `POST /webhooks/cashfree` verifies the raw HTTP body HMAC-SHA256 signature (`x-webhook-signature`) and millisecond `x-webhook-timestamp` freshness in constant time before processing, and deduplicates events in `payment_webhook_events`.
  - `POST /webhooks/whatsapp` verifies Meta `X-Hub-Signature-256`.
  - `POST /webhooks/sms` enforces signed/secret verification per provider config.
  - `POST /webhooks/identity-verification/{provider}` verifies KYC provider callback signatures before updating verification state.
  - Legacy `POST /webhooks/razorpay` returns `HTTP 410 Gone`.
- **WAF / Edge Firewall Policy:** Never disable WAF protection globally or across `/api/*`. If an edge WAF sits in front of Laravel, configure **narrowly scoped exceptions strictly for the four signed webhook paths** (`POST /webhooks/cashfree`, `POST /webhooks/whatsapp`, `POST /webhooks/sms`, `POST /webhooks/identity-verification/{provider}`) while retaining rate limiting, HTTP method restrictions, application-level signature verification, and anomaly alerting.

---

## 5. Account & Private File Isolation

- Every customer reservation, support ticket, protection case, review, wishlist item, and KYC record enforces strict ownership checks (`user_id === auth->id()`).
- Every partner property, room type, room, availability block, reservation, financial profile, and settlement enforces strict `owner_id === auth->id()` isolation across both Web and REST API v1.
- Private verification documents (`owner_verification`, `property_verification`), protection case attachments, and private media live on non-public storage disks and are streamed only through authorized controllers with `no-store, private` headers.

---

## 6. Mobile Client Security (`apps/mobile`)

- **Strict Per-Environment Host Allowlists (`src/api/client.ts`):**
  - `production`: HTTPS only, default port, strictly `malonstays.com`, `www.malonstays.com`, `api.malonstays.com`.
  - `preview`: HTTPS only, default port, strictly `staging.malonstays.com`.
  - `development` / `test`: loopback (`localhost`, `127.0.0.1`, `::1`, `10.0.2.2`, `*.malon.test`) and private LAN IPs only.
  - Rejects embedded URL credentials, query strings, fragments, and HTTP redirects (`redirect: 'error'`) to prevent bearer token leakage.
- **Single-Principal Secure Storage & Offline Revocation (`src/auth/SecureTokenStorage.ts`):** Only one active principal (`customer` or `owner`) is stored at a time in native `expo-secure-store` (or ephemeral `sessionStorage` in web preview). Offline logouts enqueue tokens into a bounded FIFO revocation queue replayed on reconnection.

---

## 7. Control Status & Boundary Matrix

| Control Area | Enforced in Code | Automated Test Coverage | Config / Env Dependent | External Infrastructure Responsibility |
|---|---|---|---|---|
| Multi-guard separation & Sanctum role isolation | Yes (`EnsureCustomerToken`, `EnsureOwnerToken`) | Yes (Feature & API auth suites) | — | — |
| Mandatory Admin TOTP 2FA & RBAC | Yes (`EnsureAdminTwoFactorVerified`, `EnsureAdminRole`) | Yes (Admin auth & financial authorization tests) | Admin provisioning via `app:create-admin` | Secure staff password/TOTP management |
| Customer WebAuthn Passkeys | Yes (`laravel/fortify` + `laravel/passkeys` via `laravel/chisel` + `web-auth/webauthn-lib` + `@laravel/passkeys`) | Yes (Passkey & auth tests) | `APP_URL` / RP ID domain match | HTTPS TLS termination on production domains |
| Encrypted `platform_settings` secrets | Yes (`Crypt::encryptString`) | Yes (Settings masking & persistence tests) | Strong unique `APP_KEY` rotation discipline | Secret manager / vault for `.env` & `APP_KEY` |
| Cashfree webhook HMAC-SHA256 & replay check | Yes (`CashfreeGateway`, `ProcessCashfreeWebhookEvent`) | Yes (Signature, timestamp, dedup, replay tests) | `CASHFREE_WEBHOOK_SECRET` | TLS termination & narrow WAF exception |
| Fail-closed live payment & provider guards | Yes (`CashfreeGateway`, channel drivers) | Yes (`CashfreeGatewayTest`, config tests) | `APP_ENV`, `CASHFREE_LIVE_ENABLED`, `MALON_PAYMENTS_LIVE_ENABLED` | Separate sandbox vs production credentials |
| Sensitive response `no-store, private` headers & SW exclusion | Yes (`NoStoreSensitiveResponses`, `public/sw.js`) | Yes (Security header & PWA privacy tests) | — | CDN cache bypass on authenticated/API routes |
| Session encryption & secure cookies | Yes (`config/session.php`) | Partial (config assertions) | `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `TRUSTED_PROXIES` | Reverse proxy TLS & forwarded-header hygiene |
| Mobile host allowlist & offline token revocation | Yes (`src/api/client.ts`, `SecureTokenStorage.ts`) | Yes (`apps/mobile/__tests__/*.test.ts` under Node) | `EXPO_PUBLIC_APP_ENV`, `EXPO_PUBLIC_API_URL` | App Store / Play Store signing & TLS certificates |
| Database / backup encryption at rest & network isolation | Application uses InnoDB & private disks | — | DB credentials & TLS DSN | Managed DB encryption, VPC/firewall, off-host encrypted backups |

---

## 8. Known Security Limitations & Pre-Launch Verifications

1. **Native Mobile Runtime & Networking Verification:** Mobile security tests (`api-client`, `token-storage`, `host-allowlist`, `cashfree-contract`) execute under the Node.js TypeScript test runner. End-to-end native Android/iOS networking behavior (including OS-level redirect handling, `expo-secure-store` Keychain/Keystore persistence, App Links/Universal Links verification, and Cashfree native SDK checkout) has not yet been executed on physical devices or emulators because local JDK, Android SDK, and Xcode toolchains are not present in this workstation environment.
2. **Content-Security-Policy (CSP):** `SecurityHeaders` sets `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, and `HSTS`, but does not currently enforce a strict nonce-based `Content-Security-Policy` header (requiring coordination with Cashfree JS SDK, map tile origins, and Inertia/Vite asset hosts before enabling in enforcement mode).
3. **Live Provider & Penetration Testing:** Live Cashfree sandbox/production webhook verification, third-party penetration testing, and production WAF tuning remain external pre-launch prerequisites.

---

## 9. Dependency Auditing & Vulnerability Reporting

- Audit PHP and Node dependencies regularly:
  - `composer audit --locked`
  - `npm audit`
  - `npm audit --prefix apps/mobile`
- Report suspected security issues privately to the MalonStays engineering/security maintainers with minimal reproduction steps and affected endpoints, without attaching real customer PII or live credentials.
