# REST API v1 Reference

MalonStays exposes a versioned JSON REST API under `/api/v1` powering the unified Customer and Partner mobile application, plus signed provider webhook endpoints under `/webhooks/*`.

---

## 1. Base Path & Standard Headers

- **Base Path:** `/api/v1`
- **Standard Request Headers:**
  - `Accept: application/json`
  - `Content-Type: application/json` *(omit for `multipart/form-data` uploads so the boundary is set automatically)*
  - `Authorization: Bearer <sanctum-token>` *(required on `/api/v1/customer/*` and `/api/v1/owner/*`)*
  - `X-Request-ID: <client-request-id>` *(optional correlation ID; allowed by CORS)*
  - `Idempotency-Key: <uuid>` *(verified on payment initiation, stay extension payment initiation, KYC session creation, partner check-in/check-out/no-show, and admin refund creation; reservation creation uses body `submission_token`)*

---

## 2. Authentication & Role Isolation

| Principal | Auth Endpoints | Token Enforcement |
|---|---|---|
| **Customer** (`App\Models\User`) | `POST /api/v1/auth/customer/login`, `register`, `logout`, `forgot-password`, OTP endpoints | Rejected on `/api/v1/owner/*` (`HTTP 403 INVALID_ACCOUNT_TYPE`) |
| **Partner** (`App\Models\Owner`) | `POST /api/v1/auth/owner/login`, `register`, `logout`, `forgot-password`, OTP endpoints | Rejected on `/api/v1/customer/*` (`HTTP 403 INVALID_ACCOUNT_TYPE`) |
| **Feature Discovery** | `GET /api/v1/auth/features` | Public feature flags (registration and OTP toggles) |

---

## 3. Response Envelope & Error Contract

Successful endpoints return JSON with `success: true`, optional `message`, and `data` (plus `meta` / `links` on paginated responses):

```json
{
  "success": true,
  "message": "Reservation created.",
  "data": {
    "booking_reference": "MLR-2026-01JXYZEXAMPLE00000000000000",
    "status": "awaiting_payment",
    "total_amount_minor": 150000,
    "currency": "INR"
  }
}
```

Error responses use standard HTTP codes (`400`, `401`, `403`, `404`, `409`, `410`, `422`, `429`, `503`) with safe messages and structured `error_code` / `errors`:

```json
{
  "success": false,
  "message": "Both check-in date and check-out date must be provided together.",
  "error_code": "VALIDATION_ERROR",
  "errors": {
    "check_out_date": ["Check-out date is required when searching by stay dates."]
  }
}
```

---

## 4. Monetary & Identifier Representation

- **Monetary Amounts:** Always exact integers in **minor units (paise)** (`*_minor`, e.g., `150000` = ₹1,500.00). Never floats.
- **Provider Identifiers:** Always serialized as **strings** (`gateway_order_id`, `provider_order_reference`, `gateway_payment_id`, `payment_session_id`, `gateway_refund_id`, `provider_refund_reference`, `cashfree_vendor_id`, `provider_transfer_id`, `provider_settlement_id`, `utr`) to prevent JavaScript IEEE-754 integer truncation.
- **MalonStays Reference Prefixes (New Records):** `MLR-` (reservations), `MLP-` (properties & partner profiles), `MLV-` (partner verification applications), `MLPV-` (property verification applications), `MLC-SUP` / `MLP-SUP` (customer/partner support tickets). Legacy historical records remain valid and queryable.

---

## 5. Endpoint Groups (Verified Against `routes/api.php` & Controllers)

### Public Discovery (`/api/v1/public/*`)
- `GET /api/v1/public/config` — Allowlisted public brand, timing, currency, feature flags, and Cashfree operational mode (zero secrets).
- `GET /api/v1/public/cities`, `GET /api/v1/public/categories`, `GET /api/v1/public/amenities` — Canonical lookup catalogs (`hostels-pg`, `homestays`, `co-living`).
- `GET /api/v1/public/properties` — Paginated search (`per_page` default `12`, max `50`; `page` default `1`). Verified query parameters (`PublicPropertyController::index`):
  - Location: `city` (ID, slug, or name), `locality`, `lat`, `lng`
  - Dates & occupancy: `check_in_date` (or alias `check_in`), `check_out_date` (or alias `check_out`) — must be supplied together, `quantity` (or aliases `guests`, `guest_count`, clamped `1–20`), `duration_type` (`daily` | `weekly` | `monthly`, default `monthly`)
  - Filters: `category` (CSV or array of slugs/codes/IDs), `gender` (or alias `gender_preference`: `male_only` | `female_only` | `all_genders`), `sharing_capacity` (CSV or array of integers), `ac` (`ac`, `non_ac`, or boolean), `food_meals` (CSV/array: `breakfast`, `lunch`, `dinner`) or boolean `breakfast` / `lunch` / `dinner`, `amenities` (CSV/array of amenity IDs), `min_price`, `max_price` (minor units), `min_rating`, `early_check_in` (boolean)
  - Sorting: `sort` (`relevant`, `recent`, `price_asc`, `price_desc`, `rating_desc`, `distance`)
- `GET /api/v1/public/properties/{slug}` — Full property details, active room types, meal inclusions, amenities, and published reviews.
- `GET /api/v1/public/locations/autocomplete`, `GET /api/v1/public/geocode/reverse` — Photon autocomplete and Nominatim/BigDataCloud reverse geocoding.
- `GET /api/v1/public/content/*`, `POST /api/v1/public/contact` — Published CMS pages, FAQs, blog articles, and contact inquiries.

### Customer API (`/api/v1/customer/*`, Guard: Sanctum `User`)
- **Account & Devices:** `GET/PUT /profile`, `POST /password`, `POST /email/verification-notification`, `POST/DELETE /devices`, `GET/PUT /notification-preferences`, `POST /account-deletion`.
- **Wishlist & Rewards:** `GET /wishlist`, `POST /wishlist/{property}/toggle`, `GET /rewards`, `GET /referrals`.
- **Digital KYC:** `GET /kyc/status`, `GET /kyc/methods`, `POST /kyc/sessions` (supports `Idempotency-Key`).
- **Reservations & Cashfree Payments:**
  - `POST /reservations/quote` — Server-authoritative pricing & promotion quote.
  - `GET /reservations`, `POST /reservations` (idempotent via `submission_token`), `GET /reservations/{reference}`, `POST /reservations/{reference}/cancel`.
  - `POST /reservations/{reference}/payment/initiate` (`Idempotency-Key`) — Creates Cashfree PG order & returns `payment_session_id`.
  - `POST /reservations/{reference}/payment/verify` — Server-side Cashfree payment status verification.
  - `GET /reservations/{reference}/payment/status` — Authoritative payment & booking confirmation state.
- **Stay Extensions:** `POST /reservations/{reference}/extensions/quote`, `POST /reservations/{reference}/extensions`, plus extension `payment/initiate`, `payment/verify`, `payment/status`.
- **Reviews, Protection & Support:** `POST/PUT /reservations/{reference}/reviews`, `GET/POST /cases`, `GET/POST /support-tickets`, `GET /notifications`.

### Partner API (`/api/v1/owner/*`, Guard: Sanctum `Owner`)
- **Dashboard & Operations:** `GET /dashboard`, `GET /analytics`, `GET /reliability`.
- **Verification & Properties:** `GET /verification`, `POST /verification/documents`, `GET/POST/PUT /properties`, room types, physical rooms, pricing, availability blocks, amenities, and `POST /properties/{id}/media`.
- **Reservations & Front Desk:** `GET /reservations`, `GET /reservations/{reference}`, `POST /reservations/{reference}/allocate-room`, `POST /reservations/{reference}/check-in`, `POST /reservations/{reference}/check-out`, `POST /reservations/{reference}/no-show` (check-in/out/no-show support `Idempotency-Key`).
- **Reviews & Cases:** `GET /reviews`, `POST /reviews/{id}/reply`, `GET/POST /cases`.
- **Financials & Settlements:** `GET/PUT /financial-profile`, `GET /financial/summary`, `GET /financial/settlements`, `GET /settlements`, `GET /settlements/summary`, `GET /settlements/{reference}`.

---

## 6. Rate Limiting (`AppServiceProvider::configureRateLimiting`)

- `api`: Guest default `60/min` per IP (configurable via `security.api_rate_limit_per_minute`, clamped `10–600`); authenticated Sanctum principals receive `max(120, guest * 2)/min`.
- `api-auth`: `10/min` keyed by normalized email + IP.
- `api-search`: `120/min` per IP.
- `kyc-initiate`: `10/hour` per user/IP.

---

## 7. Webhook & Provider Callback Boundaries (`routes/web.php`)

Signed provider endpoints bypass CSRF/session middleware and enforce cryptographic verification:
- `POST /webhooks/cashfree` — Cashfree PG & Easy Split webhook receiver (`x-webhook-signature`, `x-webhook-timestamp` ms, `x-idempotency-key`).
- `POST /webhooks/razorpay` — Decommissioned (`HTTP 410 Gone`).
- `GET /webhooks/whatsapp` & `POST /webhooks/whatsapp` — Meta verification challenge and `X-Hub-Signature-256` delivery/opt-out webhook.
- `POST /webhooks/sms` — MSG91 delivery webhook (`MALON_SMS_WEBHOOK_SECRET`).
- `GET /identity-verification/{provider}/callback` & `POST /webhooks/identity-verification/{provider}` — KYC redirect callback and server webhook.

> Inspect the complete live route inventory anytime via `php artisan route:list --path=api/v1` (or `--json` for machine-readable tooling).
