# Financial Architecture & Accounting Rules

MalonStays operates a backend-authoritative financial engine built on integer minor units, immutable reservation snapshots, and a balanced double-entry ledger.

---

## 1. Currency & Monetary Representation

- **Currency:** Indian Rupee (`INR`, `₹`), configured via `MALON_PRICING_CURRENCY=INR`, `MALON_PRICING_CURRENCY_MINOR_UNIT=2`.
- **Integer Minor Units (Paise):** Every calculation, database column (`*_minor`, `debit_minor`, `credit_minor`), API field, and ledger posting uses exact integer paise (`100` paise = `₹1.00`). Floating-point math is never used for monetary totals.
- **Overflow Protection:** `ReservationPricingService` uses checked integer multiplication (`checkedMultiply`) before persisting totals.
- **Provider Identifiers:** All Cashfree order, payment, refund, vendor, and transfer identifiers are persisted and serialized strictly as strings to avoid 64-bit integer precision loss.

---

## 2. Booking Pricing, Meal Components & Promotion Precedence

1. **Base Accommodation & Meal-Inclusive Pricing (`ReservationPricingService`):**
   - Computes gross stay charges directly from room-type integer tariffs (`daily_rate_minor`, `weekly_rate_minor`, `monthly_rate_minor`) multiplied by `quantity` and `duration_quantity`.
   - Shared rooms bill per guest (`PerGuest`); private rooms bill per room (`PerPrivateRoom`).
   - Meal inclusions (`food_provided`, `breakfast_included`, `lunch_included`, `dinner_included`) are declared transparently at property level and bundled into the accommodation tariff rather than billed as separate line-item surcharges.
   - Early check-in carries no separate surcharge unless explicitly approved and implemented later.
2. **Discounts, Promotions & Loyalty Rewards (`CentralPromotionService`):**
   - **Precedence:** Coupon discounts are evaluated first (fixed minor-unit or percentage with cap), followed by eligible loyalty point redemptions (`FEFO` — First-Expiring, First-Out lots), strictly bounded so net customer payable cannot drop below `0`.
   - **Funding Allocation:** Immutable snapshots record `original_amount_minor`, `coupon_discount_minor`, `coupon_funding_source` (`platform`, `property`, `split`), `coupon_property_share_minor`, `points_redeemed`, and `points_discount_minor`.
   - Platform-funded discounts and loyalty redemptions do **not** reduce the partner's `commissionable_base_minor`; partner-funded coupon shares (`coupon_property_share_minor`) reduce the partner's base (`original_amount_minor - coupon_property_share_minor`) before commission calculation.

---

## 3. Commission, Tax & Statutory Withholding Implementation Status

Commission snapshots are computed by `CommissionCalculationService` and persisted directly on `reservations` and `reservation_extensions` (linked to `partner_commission_agreements`). Tax rules are evaluated by `TaxCalculationService` using `tax_configurations` and `owner_financial_profiles`.

| Financial Component | Current Implementation Status | Exact Implemented Behavior |
|---|---|---|
| **Gross Booking Value & Customer Payable** | Implemented and active | Server-authoritative integer minor units; immutable snapshot on `reservations` / `reservation_extensions` |
| **Marketplace Commission** | Implemented and configurable (rates subject to partner agreement / commercial sign-off) | Basis points (`commission_rate_bps`) from active property-level or owner-level `PartnerCommissionAgreement`, defaulting to `financial.default_commission_rate_bps` (`1200` = `12.00%`) |
| **GST on Commission (`Exclusive` vs `Inclusive`)** | Implemented and configurable (subject to CA approval) | Configured default `financial.commission_gst_rate_bps = 1800` (`18.00%`, SAC `998552`). Under `CommissionGstType::Exclusive`, `commission_tax_amount_minor = round(commission_amount_minor * gst_bps / 10000)` is deducted in addition to commission. Under `CommissionGstType::Inclusive`, `commission_tax_amount_minor = 0` because GST is embedded within `commission_amount_minor` (never double-deducted). |
| **Income-Tax TDS (Section 393(1) / former 194-O)** | Implemented and configurable; awaiting CA & statutory approval before live billing | Evaluates approved `tax_configurations` (`code = 'ITA_2025_SEC_393'`, fallback `10` bps = `0.10%`). Tracks cumulative Indian Financial Year (Apr 1 – Mar 31) confirmed sales net of processed refunds per owner. Individual/HUF partners with verified PAN are exempt up to `tds_individual_huf_threshold_minor` (`50000000` paise = ₹5,00,000); order-level exemption requires verified PAN + explicit `ca_approval_reference`. |
| **CGST Section 9(5) Classification** | Implemented classification flag; tax collection/remittance workflow awaiting CA sign-off | Sets `is_section_9_5_applicable = true` when partner `supplier_legal_classification === 'unregistered'` and `gst_registered === false`. Disables Section 52 TCS when Section 9(5) applies. Ledger enum supports `section_9_5_liability`. |
| **GST TCS (Section 52 CGST Act)** | Implemented and configurable via `tax_configurations`; inactive by default until CA-approved `GST_TCS_SEC_52` rule is activated | Applied by `TaxCalculationService::evaluateTaxes()` only when `! is_section_9_5_applicable && $profile->gst_registered === true` AND an active, approved, non-exempt `tax_configurations` row with `code = 'GST_TCS_SEC_52'` exists (`tcs_amount_minor = round(gross_amount_minor * rate_bps / 10000)`). Posted under `LedgerEntryCategory::TcsLiability` when non-zero. |
| **Platform Legal Entity & GSTIN** | Pending owner & statutory confirmation | Defaults to `PENDING-OWNER-APPROVAL` in `platform_settings`; must be replaced before live invoicing. |
| **Cashfree Easy Split Deferred Hold Timing** | Implemented behind fail-closed flag (`CASHFREE_EASY_SPLIT_DEFERRED_HOLD_ENABLED=false`); awaiting Cashfree account confirmation | Standard Easy Split windows may be shorter than platform check-in/dispute hold intervals; deferred holds remain off until Cashfree confirms extended hold capability. |

> **Statutory Disclaimer:** All default basis-point rates, SAC `998552`, threshold amounts, and Section 393(1) / Section 52 / Section 9(5) classifications are configurable engineering parameters requiring formal Chartered Accountant and legal sign-off before live production billing.

---

## 4. Payment & Refund Lifecycles

### Payment Capture
- `InitiatePaymentOrder` and `InitiateExtensionPaymentOrder` create a `ReservationPayment` (`gateway = 'cashfree'`, `gateway_order_id = 'mln_ord_*'`) and Cashfree PG order (`2026-01-01`).
- `VerifyCheckoutPayment` and `ProcessCashfreeWebhookEvent` confirm capture strictly against Cashfree server-side state (`RecordCapturedPayment`), validating currency and exact minor-unit amount before confirming the booking and posting ledger entries.
- Concurrent callbacks and duplicate webhooks are serialized via InnoDB row locks and unique constraints.

### Refunds & Provider Deductions
- Initiated automatically on eligible customer cancellations / late-payment auto-refunds (`refund_source = 'system_auto_*'`, `initiated_by_admin_id = null`) or manually by authorized Finance/SuperAdmin staff (`ProcessPaymentRefund`).
- Strictly enforces `cumulative_refunded_minor <= captured_amount_minor`.
- Reconciles pending statuses via Cashfree webhooks and `malon:reconcile-refunds`.
- Provider gateway/transfer fees (`provider_fee_minor`, `provider_tax_minor`) are tracked separately on `provider_transfers` and ledger categories (`gateway_fee`, `transfer_fee`) rather than silently mutating gross booking amounts.

---

## 5. Partner Entitlement, Subsidies & Settlement Lifecycle

```mermaid
stateDiagram-v2
    [*] --> draft: CreatePartnerSettlement
    draft --> approved: ApprovePartnerSettlement (Finance/SuperAdmin)
    approved --> on_hold: HoldPartnerSettlement (dispute/tax review)
    on_hold --> approved: Release hold
    approved --> transfer_pending: ReleasePartnerSettlement (Provider Accepted)
    transfer_pending --> settled: Verified Bank Settlement & UTR (ReconcilePartnerTransfer)
    transfer_pending --> failed: Provider Transfer Failure
```

- **Partner Entitlement Formula:**
  `net_settlement_amount_minor = gross_booking_value_minor - commission_amount_minor - commission_tax_amount_minor - statutory_deductions_minor - refund_adjustments_minor +/- relocation_adjustments_minor +/- other_adjustments_minor`
- **Relocation Subsidies (`PlatformRelocationSubsidy`):** Platform-funded relocation price differences are funded via dedicated `platform_relocation_subsidies` records linked to `partner_settlement_items` and `provider_transfers` (`LedgerEntryCategory::RelocationSubsidy`) rather than distorting original reservation totals.
- **Pending Settlement Liabilities vs Completed Bank Settlement:**
  - `transfer_pending` (`ProviderTransferStatus::Pending` / `Processed` without verified UTR) represents **provider acceptance / in-flight settlement liability** (`TransferPending`).
  - `settled` represents **completed bank settlement** corroborated by provider settlement ID (`provider_settlement_id`) and bank UTR (`provider_utr` / `utr`), clearing partner payable liability (`TransferCompleted`).
- **Historical Provider Records:** Existing rows with `gateway = 'razorpay'` remain read-only for historical reconciliation and are never relabeled as Cashfree.

---

## 6. Double-Entry Ledger Invariants

Managed by `FinancialLedgerService` (`financial_ledger_entries`):
1. **Per-Journal Balance Invariant:** Every `journal_reference` MUST satisfy `SUM(debit_minor) === SUM(credit_minor)` with non-negative integer lines.
2. **Idempotent Posting:** Deterministic `idempotency_key` / `entry_reference` values prevent duplicate journals on webhook retries or reconciliation reruns.
3. **Append-Only Auditability:** Adjustments and refund reversals post explicit corrective entries (`is_corrective = true`) rather than overwriting historical journal rows.
4. **Audit Command:** `php artisan malon:audit-refund-journals` verifies historical refund journal integrity.

---

## 7. Existing Financial Reporting & Export Capabilities

Currently implemented financial views and CSV exports (all strictly RBAC-protected and non-cacheable with `Cache-Control: no-store, private`):
- **Admin Reconciliation Console:** `/admin/financial-reconciliation` and CSV export (`/admin/financial-reconciliation/export`).
- **Admin Settlements & Candidates:** `/admin/settlements`, `/admin/settlements/candidates`, `/admin/settlements/{settlement}`, and CSV export (`/admin/settlements/{settlement}/export-csv`).
- **Admin Report Exports (`/admin/reports/export`):** Supports `report=reservations|payments|refunds|customer-cases|settlements|partner-commissions|reconciliation-exceptions|partner-reliability` with formula-injection cell sanitization.
- **Partner Statements:** `/owner/settlements`, `/owner/settlements/{reference}/statement`, and scoped CSV export strictly filtered to `owner_id === auth('owner')->id()`.

*(Advanced GST/TDS statutory return filing exports and Financial Reports & Business Analytics are not implemented in this handover baseline and remain left to future product development.)*
