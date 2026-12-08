<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Payments\AuditAndRepairRefundJournals;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Actions\Payments\ReconcilePaymentRefund;
use App\Contracts\PaymentGateway;
use App\Enums\CommissionSnapshotStatus;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LedgerEntryCategory;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\FinancialLedgerEntry;
use App\Models\NotificationDelivery;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Payments\CashfreeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class RefundJournalReconciliationTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());

        config([
            'malon.payments.live_enabled' => false,
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => 'cf_test_refund_journal',
            'cashfree.client_secret' => 'cf_test_refund_journal_secret',
            'cashfree.api_version' => '2026-01-01',
        ]);

        $this->app->forgetInstance(PaymentGateway::class);
    }

    public function test_processed_historical_refund_with_missing_journal_is_repaired_once_after_authoritative_provider_confirmation(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');
        [$owner, $payment, $refund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_hist_1',
            gatewayPaymentId: 'cf_pay_hist_1',
            gatewayRefundId: 'mln_rfnd_hist_1',
            amountMinor: 25000,
            processedAt: $processedAt,
        );

        $repairStartedAt = CarbonImmutable::now()->startOfSecond();

        $this->assertDatabaseCount('financial_ledger_entries', 2); // PaymentCaptured + PartnerPayable
        $deliveriesBefore = NotificationDelivery::query()->count();

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_hist_1/refunds/mln_rfnd_hist_1' => Http::response([
                'refund_id' => 'mln_rfnd_hist_1',
                'cf_refund_id' => 'cf_rfnd_hist_1',
                'order_id' => 'mln_ord_hist_1',
                'cf_payment_id' => 'cf_pay_hist_1',
                'refund_amount' => 250.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
        ]);

        $reconciled = app(ReconcilePaymentRefund::class)->byProviderId('mln_rfnd_hist_1');

        $this->assertInstanceOf(ReservationRefund::class, $reconciled);
        $this->assertSame(RefundStatus::Processed, $reconciled->status);
        $reloadedRefund = $refund->fresh();
        $this->assertNotNull($reloadedRefund);
        $this->assertNotNull($reloadedRefund->gateway_processed_at);
        $this->assertSame(
            $processedAt->toIso8601String(),
            $reloadedRefund->gateway_processed_at->toIso8601String(),
        );
        $this->assertSame($deliveriesBefore, NotificationDelivery::query()->count());

        $entries = FinancialLedgerEntry::query()
            ->where('entity_type', ReservationRefund::class)
            ->where('entity_id', $refund->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $entries);
        $this->assertDatabaseCount('financial_ledger_entries', 4);

        $partnerPayable = $entries->firstWhere('entry_category', LedgerEntryCategory::PartnerPayable);
        $refundCompleted = $entries->firstWhere('entry_category', LedgerEntryCategory::RefundCompleted);

        $this->assertNotNull($partnerPayable);
        $this->assertNotNull($refundCompleted);
        $this->assertSame($owner->id, $partnerPayable->owner_id);
        $this->assertSame($owner->id, $refundCompleted->owner_id);
        $this->assertSame($partnerPayable->journal_reference, $refundCompleted->journal_reference);
        $this->assertSame($processedAt->toIso8601String(), $partnerPayable->effective_at?->toIso8601String());
        $this->assertTrue($partnerPayable->is_corrective);
        $this->assertTrue($partnerPayable->posted_at->greaterThanOrEqualTo($repairStartedAt));
        $firstPostedAt = $partnerPayable->posted_at->toIso8601String();
        $this->assertSame(25000, $partnerPayable->debit_minor);
        $this->assertSame(0, $partnerPayable->credit_minor);
        $this->assertSame(0, $refundCompleted->debit_minor);
        $this->assertSame(25000, $refundCompleted->credit_minor);
        $this->assertSame(25000, (int) $entries->sum('debit_minor'));
        $this->assertSame(25000, (int) $entries->sum('credit_minor'));
        $this->assertSame(PaymentStatus::Captured, $payment->fresh()->status);

        $reconciledAgain = app(ReconcilePaymentRefund::class)->byProviderId('mln_rfnd_hist_1');

        $this->assertInstanceOf(ReservationRefund::class, $reconciledAgain);
        $this->assertDatabaseCount('financial_ledger_entries', 4);
        $this->assertSame($firstPostedAt, $partnerPayable->fresh()->posted_at->toIso8601String());
        $reloadedRefund = $refund->fresh();
        $this->assertNotNull($reloadedRefund);
        $this->assertNotNull($reloadedRefund->gateway_processed_at);
        $this->assertSame(
            $processedAt->toIso8601String(),
            $reloadedRefund->gateway_processed_at->toIso8601String(),
        );
        $this->assertSame($deliveriesBefore, NotificationDelivery::query()->count());
        Http::assertSentCount(2);
    }

    public function test_processed_historical_refund_without_provider_confirmation_or_with_contradictory_status_does_not_post_journal(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');

        [, , $contradictoryRefund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_hist_failed',
            gatewayPaymentId: 'cf_pay_hist_failed',
            gatewayRefundId: 'mln_rfnd_hist_failed',
            amountMinor: 20000,
            processedAt: $processedAt,
        );
        [, , $mismatchedPaymentRefund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_hist_bad_pay',
            gatewayPaymentId: 'cf_pay_hist_bad_pay',
            gatewayRefundId: 'mln_rfnd_hist_bad_pay',
            amountMinor: 20000,
            processedAt: $processedAt,
        );
        [, , $mismatchedAmountRefund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_hist_bad_amt',
            gatewayPaymentId: 'cf_pay_hist_bad_amt',
            gatewayRefundId: 'mln_rfnd_hist_bad_amt',
            amountMinor: 20000,
            processedAt: $processedAt,
        );
        [, , $unconfirmedRefund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_hist_processing',
            gatewayPaymentId: 'cf_pay_hist_processing',
            gatewayRefundId: 'mln_rfnd_hist_processing',
            amountMinor: 20000,
            processedAt: $processedAt,
        );

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_hist_failed/refunds/mln_rfnd_hist_failed' => Http::response([
                'refund_id' => 'mln_rfnd_hist_failed',
                'cf_refund_id' => 'cf_rfnd_hist_failed',
                'order_id' => 'mln_ord_hist_failed',
                'cf_payment_id' => 'cf_pay_hist_failed',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'FAILED',
            ]),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_hist_bad_pay/refunds/mln_rfnd_hist_bad_pay' => Http::response([
                'refund_id' => 'mln_rfnd_hist_bad_pay',
                'cf_refund_id' => 'cf_rfnd_hist_bad_pay',
                'order_id' => 'mln_ord_hist_bad_pay',
                'cf_payment_id' => 'cf_pay_other_mismatch',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_hist_bad_amt/refunds/mln_rfnd_hist_bad_amt' => Http::response([
                'refund_id' => 'mln_rfnd_hist_bad_amt',
                'cf_refund_id' => 'cf_rfnd_hist_bad_amt',
                'order_id' => 'mln_ord_hist_bad_amt',
                'cf_payment_id' => 'cf_pay_hist_bad_amt',
                'refund_amount' => 150.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_hist_processing/refunds/mln_rfnd_hist_processing' => Http::response([
                'refund_id' => 'mln_rfnd_hist_processing',
                'cf_refund_id' => 'cf_rfnd_hist_processing',
                'order_id' => 'mln_ord_hist_processing',
                'cf_payment_id' => 'cf_pay_hist_processing',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'PENDING',
            ]),
        ]);

        $reconciler = app(ReconcilePaymentRefund::class);

        $failedThrew = false;
        try {
            $reconciler->byProviderId('mln_rfnd_hist_failed');
        } catch (RuntimeException) {
            $failedThrew = true;
        }

        $this->assertTrue($failedThrew, 'Expected contradictory failed status on a processed refund to throw RuntimeException.');
        $this->assertSame(RefundStatus::Processed, $contradictoryRefund->fresh()->status);

        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->count());

        $paymentMismatchThrew = false;
        try {
            $reconciler->byProviderId('mln_rfnd_hist_bad_pay');
        } catch (RuntimeException) {
            $paymentMismatchThrew = true;
        }

        $this->assertTrue($paymentMismatchThrew, 'Expected payment_id mismatch on a processed refund to throw RuntimeException.');
        $this->assertSame(RefundStatus::Processed, $mismatchedPaymentRefund->fresh()->status);
        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->count());

        $amountMismatchThrew = false;
        try {
            $reconciler->byProviderId('mln_rfnd_hist_bad_amt');
        } catch (RuntimeException) {
            $amountMismatchThrew = true;
        }

        $this->assertTrue($amountMismatchThrew, 'Expected amount mismatch on a processed refund to throw RuntimeException.');
        $this->assertSame(RefundStatus::Processed, $mismatchedAmountRefund->fresh()->status);
        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->count());

        $stillProcessing = $reconciler->byProviderId('mln_rfnd_hist_processing');

        $this->assertInstanceOf(ReservationRefund::class, $stillProcessing);
        $this->assertSame(RefundStatus::Processed, $unconfirmedRefund->fresh()->status);
        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->count());
        Http::assertSentCount(4);
    }

    public function test_historical_refund_repair_quarantines_missing_or_inconsistent_capture_journal(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');
        [, , $missingCaptureRefund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_no_cap_jrn',
            gatewayPaymentId: 'cf_pay_no_cap_jrn',
            gatewayRefundId: 'mln_rfnd_no_cap_jrn',
            amountMinor: 20000,
            processedAt: $processedAt,
            seedCaptureJournal: false,
        );

        [$owner2, $halfPayment, $halfCaptureRefund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_half_cap_jrn',
            gatewayPaymentId: 'cf_pay_half_cap_jrn',
            gatewayRefundId: 'mln_rfnd_half_cap_jrn',
            amountMinor: 20000,
            processedAt: $processedAt,
            seedCaptureJournal: false,
        );
        // Half-posted PaymentCaptured journal (missing PartnerPayable credit leg)
        FinancialLedgerEntry::create([
            'entry_reference' => 'TLE-HALF-CAP-1',
            'journal_reference' => 'JRN-HALF-CAP-1',
            'entry_category' => LedgerEntryCategory::PaymentCaptured,
            'debit_minor' => $halfPayment->amount_minor,
            'credit_minor' => 0,
            'currency' => 'INR',
            'entity_type' => ReservationPayment::class,
            'entity_id' => $halfPayment->id,
            'owner_id' => $owner2->id,
            'posted_at' => $processedAt->subHours(2),
        ]);

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_no_cap_jrn/refunds/mln_rfnd_no_cap_jrn' => Http::response([
                'refund_id' => 'mln_rfnd_no_cap_jrn',
                'cf_refund_id' => 'cf_rfnd_no_cap_jrn',
                'order_id' => 'mln_ord_no_cap_jrn',
                'cf_payment_id' => 'cf_pay_no_cap_jrn',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_half_cap_jrn/refunds/mln_rfnd_half_cap_jrn' => Http::response([
                'refund_id' => 'mln_rfnd_half_cap_jrn',
                'cf_refund_id' => 'cf_rfnd_half_cap_jrn',
                'order_id' => 'mln_ord_half_cap_jrn',
                'cf_payment_id' => 'cf_pay_half_cap_jrn',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
        ]);

        $reconciler = app(ReconcilePaymentRefund::class);
        $reconciler->byProviderId('mln_rfnd_no_cap_jrn');
        $reconciler->byProviderId('mln_rfnd_half_cap_jrn');

        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->count());
        $this->assertNotNull($missingCaptureRefund->fresh()->metadata['accounting_quarantine'] ?? null);
        $this->assertNotNull($halfCaptureRefund->fresh()->metadata['accounting_quarantine'] ?? null);
    }

    public function test_historical_refund_repair_detects_half_posted_and_duplicate_refund_journals(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');
        [$owner1, , $halfRefund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_half_ref_jrn',
            gatewayPaymentId: 'cf_pay_half_ref_jrn',
            gatewayRefundId: 'mln_rfnd_half_ref_jrn',
            amountMinor: 20000,
            processedAt: $processedAt,
        );
        // Only PartnerPayable debit posted; RefundCompleted leg missing!
        FinancialLedgerEntry::create([
            'entry_reference' => 'TLE-HALF-REF-1',
            'journal_reference' => 'JRN-HALF-REF-1',
            'entry_category' => LedgerEntryCategory::PartnerPayable,
            'debit_minor' => 20000,
            'credit_minor' => 0,
            'currency' => 'INR',
            'entity_type' => ReservationRefund::class,
            'entity_id' => $halfRefund->id,
            'owner_id' => $owner1->id,
            'posted_at' => $processedAt,
        ]);

        [$owner2, , $dupRefund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_dup_ref_jrn',
            gatewayPaymentId: 'cf_pay_dup_ref_jrn',
            gatewayRefundId: 'mln_rfnd_dup_ref_jrn',
            amountMinor: 20000,
            processedAt: $processedAt,
        );
        foreach (['1', '2'] as $n) {
            FinancialLedgerEntry::create([
                'entry_reference' => 'TLE-DUP-REF-A'.$n,
                'journal_reference' => 'JRN-DUP-REF-'.$n,
                'entry_category' => LedgerEntryCategory::PartnerPayable,
                'debit_minor' => 20000,
                'credit_minor' => 0,
                'currency' => 'INR',
                'entity_type' => ReservationRefund::class,
                'entity_id' => $dupRefund->id,
                'owner_id' => $owner2->id,
                'posted_at' => $processedAt,
            ]);
            FinancialLedgerEntry::create([
                'entry_reference' => 'TLE-DUP-REF-B'.$n,
                'journal_reference' => 'JRN-DUP-REF-'.$n,
                'entry_category' => LedgerEntryCategory::RefundCompleted,
                'debit_minor' => 0,
                'credit_minor' => 20000,
                'currency' => 'INR',
                'entity_type' => ReservationRefund::class,
                'entity_id' => $dupRefund->id,
                'owner_id' => $owner2->id,
                'posted_at' => $processedAt,
            ]);
        }

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_half_ref_jrn/refunds/mln_rfnd_half_ref_jrn' => Http::response([
                'refund_id' => 'mln_rfnd_half_ref_jrn',
                'cf_refund_id' => 'cf_rfnd_half_ref_jrn',
                'order_id' => 'mln_ord_half_ref_jrn',
                'cf_payment_id' => 'cf_pay_half_ref_jrn',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_dup_ref_jrn/refunds/mln_rfnd_dup_ref_jrn' => Http::response([
                'refund_id' => 'mln_rfnd_dup_ref_jrn',
                'cf_refund_id' => 'cf_rfnd_dup_ref_jrn',
                'order_id' => 'mln_ord_dup_ref_jrn',
                'cf_payment_id' => 'cf_pay_dup_ref_jrn',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
        ]);

        $reconciler = app(ReconcilePaymentRefund::class);
        $reconciler->byProviderId('mln_rfnd_half_ref_jrn');
        $reconciler->byProviderId('mln_rfnd_dup_ref_jrn');

        $this->assertSame(1, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->where('entity_id', $halfRefund->id)->count());
        $this->assertSame(4, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->where('entity_id', $dupRefund->id)->count());
        $this->assertSame('incomplete_refund_journal', $halfRefund->fresh()->metadata['accounting_quarantine']['reason'] ?? null);
        $this->assertSame('duplicate_refund_journal', $dupRefund->fresh()->metadata['accounting_quarantine']['reason'] ?? null);
    }

    public function test_already_settled_reservation_receiving_refund_does_not_silently_debit_closed_settlement(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');
        [$owner, $payment, $refund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_settled_late_ref',
            gatewayPaymentId: 'cf_pay_settled_late_ref',
            gatewayRefundId: 'mln_rfnd_settled_late_ref',
            amountMinor: 20000,
            processedAt: $processedAt,
        );

        $reservation = $payment->reservation->fresh();
        $reservation->forceFill([
            'status' => ReservationStatus::Confirmed,
            'commission_status' => CommissionSnapshotStatus::Settled,
        ])->save();

        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Settled Owner LLP',
            'business_constitution' => 'llp',
            'pan_number' => 'SETLD1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'cashfree_vendor_id' => 'mln_vnd_settled_late',
            'cashfree_vendor_status' => 'ACTIVE',
            'linked_account_status' => LinkedAccountStatus::Active,
            'bank_beneficiary_name' => 'Settled Owner',
            'bank_account_number_masked' => '•••• •••• 9999',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        $settlement = PartnerSettlement::create([
            'settlement_reference' => 'TPS-2026-CLOSED-01',
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $profile->id,
            'period_start' => now()->subDays(10)->toDateString(),
            'period_end' => now()->subDays(5)->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 50000,
            'commission_amount_minor' => 5000,
            'commission_tax_amount_minor' => 900,
            'statutory_deductions_minor' => 50,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 44050,
            'status' => SettlementStatus::Settled,
            'settled_at' => now()->subDays(3),
        ]);

        PartnerSettlementItem::create([
            'partner_settlement_id' => $settlement->id,
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $payment->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 50000,
            'commission_amount_minor' => 5000,
            'commission_tax_amount_minor' => 900,
            'tax_deduction_minor' => 50,
            'refund_deduction_minor' => 0,
            'net_payable_minor' => 44050,
        ]);

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_settled_late_ref/refunds/mln_rfnd_settled_late_ref' => Http::response([
                'refund_id' => 'mln_rfnd_settled_late_ref',
                'cf_refund_id' => 'cf_rfnd_settled_late_ref',
                'order_id' => 'mln_ord_settled_late_ref',
                'cf_payment_id' => 'cf_pay_settled_late_ref',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
        ]);

        // Test historical repair case AND live post-settlement refund case
        app(ReconcilePaymentRefund::class)->byProviderId('mln_rfnd_settled_late_ref');

        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->where('entity_id', $refund->id)->count());
        $this->assertSame('post_settlement_refund', $refund->fresh()->metadata['accounting_quarantine']['reason'] ?? null);
        $this->assertTrue($reservation->fresh()->requires_refund_review);
        $this->assertSame(44050, $settlement->fresh()->net_settlement_amount_minor);

        // Live transition to Processed on a settled reservation must save provider status while quarantining PartnerPayable debit
        $receipt = CashfreeGateway::merchantRefundIdFor('idemp_live_after_settle');
        $liveRefund = ReservationRefund::create([
            'reservation_payment_id' => $payment->id,
            'reservation_id' => $reservation->id,
            'initiated_by_admin_id' => $refund->initiated_by_admin_id,
            'gateway' => 'cashfree',
            'gateway_refund_id' => null,
            'idempotency_key' => 'idemp_live_after_settle',
            'amount_minor' => 10000,
            'currency' => 'INR',
            'status' => RefundStatus::Uncertain,
            'reason' => 'Live goodwill refund after settlement closed',
            'metadata' => [
                'request_receipt' => $receipt,
                'request_order_id' => 'mln_ord_settled_late_ref',
                'request_payment_id' => 'cf_pay_settled_late_ref',
                'request_mode' => 'sandbox',
            ],
        ]);
        app(ReconcilePaymentRefund::class)->apply($liveRefund, [
            'id' => $receipt,
            'cf_refund_id' => 'cf_rfnd_live_settled_2',
            'order_id' => 'mln_ord_settled_late_ref',
            'payment_id' => 'cf_pay_settled_late_ref',
            'amount' => 10000,
            'currency' => 'INR',
            'receipt' => $receipt,
            'status' => 'processed',
        ]);

        $this->assertSame(RefundStatus::Processed, $liveRefund->fresh()->status);
        $this->assertSame('post_settlement_refund', $liveRefund->fresh()->metadata['accounting_quarantine']['reason'] ?? null);
        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->where('entity_id', $liveRefund->id)->count());
    }

    public function test_audit_refund_journals_command_supports_dry_run_before_apply_and_is_idempotent(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');
        [, , $repairable] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_cmd_ok',
            gatewayPaymentId: 'cf_pay_cmd_ok',
            gatewayRefundId: 'mln_rfnd_cmd_ok',
            amountMinor: 20000,
            processedAt: $processedAt,
            seedCaptureJournal: true,
        );
        [, , $quarantined] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_cmd_bad',
            gatewayPaymentId: 'cf_pay_cmd_bad',
            gatewayRefundId: 'mln_rfnd_cmd_bad',
            amountMinor: 15000,
            processedAt: $processedAt,
            seedCaptureJournal: false,
        );
        [, , $historicalRazorpay] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'order_hist_rzp',
            gatewayPaymentId: 'pay_hist_rzp',
            gatewayRefundId: 'rfnd_hist_rzp',
            amountMinor: 10000,
            processedAt: $processedAt,
            seedCaptureJournal: true,
            gateway: 'razorpay',
        );

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_cmd_ok/refunds/mln_rfnd_cmd_ok' => Http::response([
                'refund_id' => 'mln_rfnd_cmd_ok',
                'cf_refund_id' => 'cf_rfnd_cmd_ok',
                'order_id' => 'mln_ord_cmd_ok',
                'cf_payment_id' => 'cf_pay_cmd_ok',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_cmd_bad/refunds/mln_rfnd_cmd_bad' => Http::response([
                'refund_id' => 'mln_rfnd_cmd_bad',
                'cf_refund_id' => 'cf_rfnd_cmd_bad',
                'order_id' => 'mln_ord_cmd_bad',
                'cf_payment_id' => 'cf_pay_cmd_bad',
                'refund_amount' => 150.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
        ]);

        // 1. Dry-run makes zero ledger writes
        $dryReport = app(AuditAndRepairRefundJournals::class)->execute(apply: false);
        $this->assertSame(1, $dryReport['repairable']);
        $this->assertGreaterThanOrEqual(2, $dryReport['quarantined']);
        $this->assertSame(0, $dryReport['repaired']);
        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->count());

        $this->artisan('malon:audit-refund-journals')->assertSuccessful();
        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->count());

        // 2. Apply repairs only the prerequisite-clean Cashfree refund, quarantines missing-capture, and never misroutes historical Razorpay
        $this->artisan('malon:audit-refund-journals --apply')->assertSuccessful();
        $this->assertSame(2, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->where('entity_id', $repairable->id)->count());
        $this->assertSame(0, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->where('entity_id', $quarantined->id)->count());
        $this->assertSame('missing_capture_journal', $quarantined->fresh()->metadata['accounting_quarantine']['reason'] ?? null);
        $this->assertSame('historical_gateway_unavailable', $historicalRazorpay->fresh()->metadata['accounting_quarantine']['reason'] ?? null);

        // 3. Re-running --apply creates zero duplicates
        $secondReport = app(AuditAndRepairRefundJournals::class)->execute(apply: true);
        $this->assertSame(0, $secondReport['repaired']);
        $this->assertSame(2, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->where('entity_id', $repairable->id)->count());
    }

    public function test_two_concurrent_refund_completion_callbacks_post_exactly_one_journal(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');
        [, $payment, $refund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_cb_race',
            gatewayPaymentId: 'cf_pay_cb_race',
            gatewayRefundId: null,
            amountMinor: 20000,
            processedAt: $processedAt,
            seedCaptureJournal: true,
        );

        $receipt = CashfreeGateway::merchantRefundIdFor('idemp_cb_race');
        $refund->forceFill([
            'gateway' => 'cashfree',
            'idempotency_key' => 'idemp_cb_race',
            'gateway_refund_id' => $receipt,
            'status' => RefundStatus::Processing,
            'gateway_processed_at' => null,
            'metadata' => [
                'request_receipt' => $receipt,
                'request_order_id' => 'mln_ord_cb_race',
                'request_payment_id' => 'cf_pay_cb_race',
                'request_mode' => 'sandbox',
            ],
        ])->save();

        Http::fake([
            "https://sandbox.cashfree.com/pg/orders/mln_ord_cb_race/refunds/{$receipt}" => Http::response([
                'refund_id' => $receipt,
                'cf_refund_id' => 'cf_rfnd_cb_race_1',
                'order_id' => 'mln_ord_cb_race',
                'cf_payment_id' => 'cf_pay_cb_race',
                'refund_amount' => 200.0,
                'refund_currency' => 'INR',
                'refund_status' => 'SUCCESS',
            ]),
        ]);

        $ts = (string) now()->getTimestampMs();
        $raw = json_encode([
            'type' => 'REFUND_STATUS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'refund' => [
                    'order_id' => 'mln_ord_cb_race',
                    'refund_id' => $receipt,
                    'cf_refund_id' => 'cf_rfnd_cb_race_1',
                    'cf_payment_id' => 'cf_pay_cb_race',
                    'refund_amount' => 200.0,
                    'refund_currency' => 'INR',
                    'refund_status' => 'SUCCESS',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $sig = base64_encode(hash_hmac('sha256', $ts.$raw, 'cf_test_refund_journal_secret', true));
        $webhook = app(ProcessCashfreeWebhookEvent::class);

        $this->assertSame('success', $webhook->execute($raw, $sig, $ts, 'evt_cb_race_1')['status']);
        // CF-06: unsigned x-idempotency-key alone cannot bypass signed composite deduplication on identical payload
        $this->assertSame('ignored', $webhook->execute($raw, $sig, $ts, 'evt_cb_race_2')['status']);

        $rawDistinctSignedDelivery = json_encode([
            'type' => 'REFUND_STATUS_WEBHOOK',
            'event_time' => now()->addSecond()->toIso8601String(),
            'data' => [
                'refund' => [
                    'order_id' => 'mln_ord_cb_race',
                    'refund_id' => $receipt,
                    'cf_refund_id' => 'cf_rfnd_cb_race_1',
                    'cf_payment_id' => 'cf_pay_cb_race',
                    'refund_amount' => 200.0,
                    'refund_currency' => 'INR',
                    'refund_status' => 'SUCCESS',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $sigDistinct = base64_encode(hash_hmac('sha256', $ts.$rawDistinctSignedDelivery, 'cf_test_refund_journal_secret', true));
        $this->assertSame('success', $webhook->execute($rawDistinctSignedDelivery, $sigDistinct, $ts, 'evt_cb_race_2')['status']);

        $this->assertSame(2, FinancialLedgerEntry::query()->where('entity_type', ReservationRefund::class)->where('entity_id', $refund->id)->count());
        $this->assertSame(PaymentStatus::PartiallyRefunded, $payment->fresh()->status);
    }

    public function test_newly_processed_refund_quarantines_when_parent_capture_journal_is_missing(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');
        [, $payment, $refund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_new_ref_no_cap',
            gatewayPaymentId: 'cf_pay_new_ref_no_cap',
            gatewayRefundId: null,
            amountMinor: 20000,
            processedAt: $processedAt,
            seedCaptureJournal: false,
        );

        $receipt = CashfreeGateway::merchantRefundIdFor('idemp_new_ref_no_cap');
        $refund->forceFill([
            'gateway' => 'cashfree',
            'idempotency_key' => 'idemp_new_ref_no_cap',
            'status' => RefundStatus::Processing,
            'gateway_processed_at' => null,
            'metadata' => [
                'request_receipt' => $receipt,
                'request_order_id' => 'mln_ord_new_ref_no_cap',
                'request_payment_id' => 'cf_pay_new_ref_no_cap',
                'request_mode' => 'sandbox',
            ],
        ])->save();

        $reconciled = app(ReconcilePaymentRefund::class)->apply($refund, [
            'id' => $receipt,
            'cf_refund_id' => 'cf_rfnd_new_no_cap_1',
            'order_id' => 'mln_ord_new_ref_no_cap',
            'payment_id' => 'cf_pay_new_ref_no_cap',
            'amount' => 20000,
            'currency' => 'INR',
            'receipt' => $receipt,
            'status' => 'processed',
        ]);

        $this->assertSame(RefundStatus::Processed, $reconciled->status);
        $this->assertSame(
            0,
            FinancialLedgerEntry::query()
                ->where('entity_type', ReservationRefund::class)
                ->where('entity_id', $refund->id)
                ->count(),
        );
        $this->assertDatabaseCount('financial_ledger_entries', 0);
        $this->assertSame(
            'missing_capture_journal',
            $refund->fresh()->metadata['accounting_quarantine']['reason'] ?? null,
        );
        $this->assertTrue($payment->reservation->fresh()->requires_refund_review);
    }

    public function test_audit_quarantines_complete_refund_journal_when_parent_capture_journal_is_missing_or_corrupt(): void
    {
        $processedAt = CarbonImmutable::parse('2026-11-10 14:30:00');
        [, $payment, $refund] = $this->seedHistoricalProcessedRefund(
            gatewayOrderId: 'mln_ord_comp_ref_no_cap',
            gatewayPaymentId: 'cf_pay_comp_ref_no_cap',
            gatewayRefundId: 'mln_rfnd_comp_ref_no_cap',
            amountMinor: 20000,
            processedAt: $processedAt,
            seedCaptureJournal: false,
        );

        // Post a complete 2-leg refund journal directly while parent capture journal is missing
        app(FinancialLedgerService::class)->recordRefundCompleted($refund);
        $this->assertSame(
            'complete',
            app(FinancialLedgerService::class)->inspectRefundJournal($refund)['status'],
        );
        $this->assertSame(
            'missing',
            app(FinancialLedgerService::class)->inspectPaymentCaptureJournal($payment)['status'],
        );

        $report = app(AuditAndRepairRefundJournals::class)->execute(apply: false);

        $this->assertSame(0, $report['complete']);
        $this->assertSame(1, $report['quarantined']);
        $this->assertSame($refund->id, $report['items'][0]['refund_id']);
        $this->assertSame('missing_capture_journal', $report['items'][0]['reason']);
    }

    /**
     * @return array{0: Owner, 1: ReservationPayment, 2: ReservationRefund}
     */
    private function seedHistoricalProcessedRefund(
        string $gatewayOrderId,
        string $gatewayPaymentId,
        ?string $gatewayRefundId,
        int $amountMinor,
        CarbonImmutable $processedAt,
        bool $seedCaptureJournal = true,
        string $gateway = 'cashfree',
    ): array {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();
        $admin = Admin::factory()->superAdmin()->create();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => $gateway,
            'gateway_mode' => $gateway === 'cashfree' ? 'sandbox' : 'test',
            'gateway_order_id' => $gatewayOrderId,
            'gateway_payment_id' => $gatewayPaymentId,
            'amount_minor' => 50000,
            'currency' => 'INR',
            'idempotency_key' => 'idemp_'.$gatewayPaymentId,
            'status' => PaymentStatus::Captured,
            'captured_at' => $processedAt->subHours(2),
        ]);

        if ($seedCaptureJournal) {
            app(FinancialLedgerService::class)->recordPaymentCaptured($payment);
        }

        $refund = ReservationRefund::create([
            'reservation_payment_id' => $payment->id,
            'reservation_id' => $reservation->id,
            'initiated_by_admin_id' => $admin->id,
            'gateway' => $gateway,
            'gateway_refund_id' => $gatewayRefundId,
            'idempotency_key' => 'idemp_'.($gatewayRefundId ?? $gatewayPaymentId),
            'amount_minor' => $amountMinor,
            'currency' => 'INR',
            'status' => RefundStatus::Processed,
            'reason' => 'Processed refund without ledger journal',
            'gateway_processed_at' => $processedAt,
        ]);

        return [$owner, $payment, $refund];
    }
}
