# External Integrations Guide

Every external provider integration in MalonStays ships **disabled or sandboxed by default** (`fail-closed`). Automated contract and fail-closed tests cover all adapters locally; live activation requires owner-supplied credentials, provider approvals, and sandbox verification.

---

## 1. Cashfree Payment Gateway (Sole Active Payment Gateway)

- **Purpose:** All new booking payments, stay extension payments, and automatic/manual customer refunds (Web SDK `@cashfreepayments/cashfree-js`; Mobile SDK `react-native-cashfree-pg-sdk`).
- **Configuration (`config/cashfree.php`, `config/malon.php`):**
  - `MALON_PAYMENT_GATEWAY=cashfree`, `MALON_PAYMENTS_LIVE_ENABLED=false`
  - `CASHFREE_ENABLED`, `CASHFREE_MODE` (`sandbox` | `production`), `CASHFREE_LIVE_ENABLED`
  - `CASHFREE_CLIENT_ID`, `CASHFREE_CLIENT_SECRET`, `CASHFREE_API_VERSION=2026-01-01`
  - `CASHFREE_WEBHOOK_TOLERANCE_SECONDS=300`, `CASHFREE_WEBHOOK_MAX_RETRY_WINDOW_SECONDS=86400`
- **Fail-Closed Safety:** `CashfreeGateway` throws `RuntimeException` if `production` mode or live payments are enabled outside `APP_ENV=production`.
- **Webhook Endpoint:** `POST /webhooks/cashfree` — Constant-time HMAC-SHA256 verification (`base64(HMAC-SHA256(x-webhook-timestamp + raw_body, client_secret))`), millisecond timestamp replay window, and deduplication in `payment_webhook_events`.
- **Reconciliation:** `malon:reconcile-payment-events` and `malon:reconcile-refunds` (every 10 minutes).
- **Status:** Code and mocked contract tests complete; **real Cashfree sandbox & production credentials PENDING**.
- **Decommissioned Legacy Endpoint:** `POST /webhooks/razorpay` returns `HTTP 410 Gone`. Historical `gateway = 'razorpay'` rows remain read-only for audit continuity.

---

## 2. Cashfree Easy Split (Partner Marketplace Settlements)

- **Purpose:** Partner vendor onboarding (`POST /pg/easy-split/vendors`), vendor status sync, split order dispatch, and vendor settlement reconciliation (`CashfreeEasySplitService`).
- **Configuration (`config/cashfree.php`):**
  - `CASHFREE_EASY_SPLIT_ENABLED=false`, `CASHFREE_EASY_SPLIT_API_VERSION=2026-01-01`
  - `CASHFREE_EASY_SPLIT_SCHEDULE_OPTION=1`, `CASHFREE_EASY_SPLIT_MIN_DELAY_SECONDS=120`
  - `CASHFREE_EASY_SPLIT_MAX_SPLIT_WINDOW_DAYS=2`
  - `CASHFREE_EASY_SPLIT_DEFERRED_HOLD_ENABLED=false`, `CASHFREE_EASY_SPLIT_DEFERRED_HOLD_MAX_DAYS=45`
- **Commercial Timing Decision (Pending Cashfree Confirmation):** Standard after-payment splits may expire before MalonStays check-in/dispute settlement hold windows conclude. Keep `CASHFREE_EASY_SPLIT_DEFERRED_HOLD_ENABLED=false` until Cashfree confirms account-level extended settlement hold support (`schedule_option` / on-demand release). No automatic fallback payout rail is implemented.
- **Reconciliation:** `malon:reconcile-settlements` (every 10 minutes).

---

## 3. Transactional & Marketing Email (SMTP)

- **Purpose:** Booking confirmations, receipts, password resets, account deletion confirmations, and opt-in marketing mail (`MalonTransactionalMail`, `MalonMarketingMail`).
- **Configuration:** `MAIL_MAILER`, `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT` (`465`/`587`), `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` (default fallback `no-reply@malonstays.com`), `MAIL_FROM_NAME`, `MALON_EMAIL_ENABLED`.
- **Safety & Prerequisites:** Production fails closed if `MAIL_MAILER` is `log` or `array`. Requires verified SMTP credentials plus SPF, DKIM, and DMARC DNS records on `malonstays.com`.

---

## 4. Transactional SMS (MSG91 / TRAI DLT)

- **Purpose:** Essential transactional alerts and optional SMS OTP delivery to Indian (`+91`) mobile numbers (`SmsGatewayManager`, `Msg91OtpDeliveryProvider`).
- **Configuration:** `MALON_SMS_ENABLED`, `MALON_SMS_PROVIDER=msg91`, `MALON_SMS_AUTH_KEY`, `MALON_SMS_SENDER_ID`, `MALON_SMS_DLT_PE_ID`, `MALON_SMS_OTP_TEMPLATE_ID`, `MALON_SMS_WEBHOOK_SECRET`, `MALON_SMS_MODE` (`test` | `live`).
- **Webhook:** `POST /webhooks/sms` (verified via `MALON_SMS_WEBHOOK_SECRET`).
- **Prerequisites:** Approved TRAI DLT Principal Entity ID, registered 6-character sender header, and approved DLT templates. Production blocks dispatch without `MALON_SMS_DLT_PE_ID`.

---

## 5. Phone OTP Verification (Twilio Verify / MSG91)

- **Purpose:** Optional mobile phone login, registration, and verification (`OtpService`, `TwilioVerifyOtpDeliveryProvider`, `Msg91OtpDeliveryProvider`).
- **Configuration:** `MALON_OTP_ENABLED`, `MALON_OTP_PROVIDER` (`disabled` | `twilio_verify` | `msg91`), `MALON_OTP_SECRET`, `MALON_OTP_TEST_MODE`, flow switches (`MALON_OTP_CUSTOMER_*`, `MALON_OTP_PARTNER_*`), `TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN`, `TWILIO_VERIFY_SERVICE_SID`, `TWILIO_VERIFY_TTL_SECONDS`.
- **Safety:** `MALON_OTP_TEST_MODE` must be `false` in production; per-hour/per-day/global send caps enforced under `malon:otp:reserve` cache locks.

---

## 6. WhatsApp Business (Meta Cloud API)

- **Purpose:** Opt-in transactional stay notifications via Meta utility templates (`malon_reservation_submitted`, `malon_payment_reminder`, `malon_booking_confirmed`, `malon_upcoming_stay`, `malon_partner_new_booking`) via `WhatsAppCloudApiChannel`.
- **Configuration:** `MALON_WHATSAPP_ENABLED`, `MALON_WHATSAPP_PHONE_NUMBER_ID`, `MALON_WHATSAPP_WABA_ID`, `MALON_WHATSAPP_ACCESS_TOKEN`, `MALON_WHATSAPP_WEBHOOK_VERIFY_TOKEN`, `MALON_WHATSAPP_APP_SECRET`, `MALON_WHATSAPP_GRAPH_VERSION=v21.0`, `MALON_WHATSAPP_MODE`.
- **Webhooks:** `GET /webhooks/whatsapp` (verification challenge) and `POST /webhooks/whatsapp` (verifies `X-Hub-Signature-256`; processes inbound `STOP` opt-outs automatically).

---

## 7. Customer Digital Identity Verification (Decentro DigiLocker KYC)

- **Purpose:** Provider-independent Aadhaar / Driving Licence KYC (`CustomerKycOrchestrator`, `DecentroDigiLockerProvider`, `SandboxTestIdentityVerificationProvider`).
- **Configuration:** `CUSTOMER_KYC_ENABLED`, `CUSTOMER_KYC_REQUIRED_FOR_BOOKING`, `CUSTOMER_KYC_PROVIDER` (`disabled` | `sandbox` | `decentro`), `CUSTOMER_KYC_PROVIDER_BASE_URL`, `CUSTOMER_KYC_CLIENT_ID`, `CUSTOMER_KYC_CLIENT_SECRET`, `CUSTOMER_KYC_MODULE_SECRET`, `CUSTOMER_KYC_WEBHOOK_SECRET`, `CUSTOMER_KYC_HMAC_KEY`, `CUSTOMER_KYC_CALLBACK_URL`.
- **Callback & Webhook:** `GET /identity-verification/{provider}/callback` and `POST /webhooks/identity-verification/{provider}`.
- **Safety:** Production blocks the `sandbox` provider. Document numbers are masked and HMAC-hashed with `CUSTOMER_KYC_HMAC_KEY`.

---

## 8. Mobile Push (Expo Push) & Browser Web Push (VAPID)

- **Expo Push (`PushNotificationChannel`, `ExpoReceiptService`):** Sends to `EXPO_PUSH_ENDPOINT` and polls receipts via `EXPO_RECEIPTS_ENDPOINT` (`malon:poll-push-receipts` every 10 minutes), revoking `DeviceNotRegistered` tokens automatically.
- **Browser Web Push (`WebPushChannel`):** Configured via `MALON_WEB_PUSH_ENABLED`, `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT`, `MALON_WEB_PUSH_TTL`. Generate VAPID keys with `php artisan malon:generate-vapid-keys`.

---

## 9. Maps, Geocoding, Location Autocomplete, Storage & Deep Links

Verified directly against `resources/js/components/public/search-map.tsx`, `app/Services/LocationAutocompleteService.php`, `app/Http/Controllers/Api/V1/Public/PublicGeocodeController.php`, and `config/services.php`:

| Service | Role in MalonStays | Key / Activation Requirement |
|---|---|---|
| **OpenStreetMap & Carto Basemap Tiles** | Interactive web map rendering (`search-map.tsx`) with OpenStreetMap attribution | No API key required (respect tile usage policies in high-volume production) |
| **Photon (Komoot / OSM)** | Location autocomplete predictions (`LocationAutocompleteService`, `PublicLocationController`) cached by normalized query | No API key required; degrades gracefully if unreachable |
| **OpenStreetMap Nominatim** | Server-side forward & reverse geocoding (`PublicGeocodeController`) | No API key required; rate-limited with fallback |
| **BigDataCloud** | Server-side reverse geocoding fallback (`PublicGeocodeController`) | No API key required |
| **Google Geocoding API (Optional Server-Side Fallback)** | Optional server-side reverse geocoding in `PublicGeocodeController` when `GOOGLE_MAPS_API_KEY` (or legacy fallback `VITE_GOOGLE_MAPS_API_KEY` read only by `config/services.php`) is configured | Optional server key; **no Google Maps JavaScript SDK is bundled or loaded in the React frontend** |
| **File Storage (`config/filesystems.php`)** | Local isolated private disks (`owner_verification`, `property_verification`, `property_media_private`, `local`) served only via authorized controllers, plus `property_media_public` for approved listing photos | **S3 object storage is not currently implemented** (`league/flysystem-aws-s3-v3` is not installed; `AWS_*` env vars are Laravel defaults only) |
| **App Links & Universal Links (`WellKnownLinksController`)** | Serves `/.well-known/assetlinks.json` and `/.well-known/apple-app-site-association` | `MALON_ANDROID_PACKAGE`, `MALON_ANDROID_SHA256_FINGERPRINTS`, `MALON_APPLE_APP_ID` |
