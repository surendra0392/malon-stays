<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Financial\ReleasePartnerSettlement;
use App\Actions\Financial\SyncCashfreeVendor;
use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Console\Commands\ReconcileSettlementTransfers;
use App\Contracts\PaymentGateway;
use App\Enums\AdminRole;
use App\Enums\CommissionSnapshotStatus;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Jobs\DispatchDelayedCashfreeSplitJob;
use App\Models\Admin;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\PaymentWebhookEvent;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use App\Support\CashfreeJson;
use App\Support\MoneyConverter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class CashfreeCorrectiveVerificationTest extends TestCase
{
    use ReservationTestHelpers;

    private string $clientSecret = 'cf_secret_malon06a_corrective_01';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        config([
            'malon.payments.gateway' => 'cashfree',
            'malon.payments.live_enabled' => false,
            'malon.settlements.enabled' => true,
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => 'cf_test_malon06a_id',
            'cashfree.client_secret' => $this->clientSecret,
            'cashfree.api_version' => '2026-01-01',
            'cashfree.webhook_tolerance_seconds' => 300,
            'cashfree.webhook_max_retry_window_seconds' => 86400,
            'cashfree.webhook_future_skew_seconds' => 60,
            'cashfree.easy_split.enabled' => true,
            'cashfree.easy_split.api_version' => '2026-01-01',
            'cashfree.easy_split.min_split_delay_seconds' => 120,
            'cashfree.easy_split.max_split_window_days' => 2,
            'cashfree.easy_split.deferred_hold_enabled' => false,
        ]);

        $this->app->forgetInstance(PaymentGateway::class);
        $this->app->forgetInstance(CashfreeGateway::class);
        $this->app->forgetInstance(CashfreeEasySplitService::class);
    }

    public function test_cf01_strict_13_digit_ms_timestamps_raw_decimal_preservation_and_delayed_retries(): void
    {
        $gateway = app(CashfreeGateway::class);
        $rawBody = '{"type":"PAYMENT_SUCCESS_WEBHOOK","data":{"payment":{"payment_amount":1200.00}}}';

        // 1. Valid 13-digit ms timestamp
        $nowMs = (string) now()->getTimestampMs();
        $validSig = base64_encode(hash_hmac('sha256', $nowMs.$rawBody, $this->clientSecret, true));
        $this->assertTrue($gateway->verifyWebhookSignature($rawBody, $validSig, $nowMs));

        // 2. Reject 10-digit Unix seconds, 11-digit, 12-digit, whitespace-padded timestamps, or modified decimal body
        foreach ([
            (string) time(),
            '12345678901',
            '123456789012',
            ' '.$nowMs.' ',
            'ms_'.$nowMs,
        ] as $badTs) {
            $sigForBadTs = base64_encode(hash_hmac('sha256', $badTs.$rawBody, $this->clientSecret, true));
            $this->assertFalse($gateway->verifyWebhookSignature($rawBody, $sigForBadTs, $badTs), "Timestamp {$badTs} should be rejected");
        }

        // Changing 1200.00 -> 1200 fails HMAC even with same timestamp & signature
        $reencoded = '{"type":"PAYMENT_SUCCESS_WEBHOOK","data":{"payment":{"payment_amount":1200}}}';
        $this->assertFalse($gateway->verifyWebhookSignature($reencoded, $validSig, $nowMs));

        // 3. Delayed retry (20 minutes old, within Cashfree default 2/10/30m retry policy retaining original timestamp/sig)
        $retryTs = (string) now()->subMinutes(20)->getTimestampMs();
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 120000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();
        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $orderId = 'mln_ord_cf01_retry_01';
        ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_cf01_retry_01',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Pending,
        ]);

        $retryPayload = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->subMinutes(20)->toIso8601String(),
            'data' => [
                'order' => ['order_id' => $orderId, 'order_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor), 'order_currency' => 'INR'],
                'payment' => ['cf_payment_id' => '9007199254740993', 'payment_status' => 'SUCCESS', 'payment_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor), 'payment_currency' => 'INR', 'payment_group' => 'upi'],
            ],
        ], JSON_THROW_ON_ERROR);
        $retrySig = base64_encode(hash_hmac('sha256', $retryTs.$retryPayload, $this->clientSecret, true));

        // Direct strict verification rejects stale >300s timestamp...
        $this->assertFalse($gateway->verifyWebhookSignature($retryPayload, $retrySig, $retryTs));

        // ...while CashfreeWebhookController accepts cryptographically valid retry (`x-webhook-attempt: 3`) and recovers booking!
        $this->call('POST', route('webhooks.cashfree'), server: [
            'HTTP_X_WEBHOOK_SIGNATURE' => $retrySig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => $retryTs,
            'HTTP_X_WEBHOOK_ATTEMPT' => '3',
            'CONTENT_TYPE' => 'application/json',
        ], content: $retryPayload)->assertOk()->assertJsonPath('processing_status', 'success');

        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);
        $this->assertSame('9007199254740993', $reservation->payments()->sole()->gateway_payment_id);
    }

    public function test_cf02_easy_split_min_delay_max_window_split_acceptance_and_vendor_settlement_recon(): void
    {
        Queue::fake();

        $admin = Admin::factory()->create([
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
        $owner = $this->createActiveOwner();
        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Kovalam Heritage Stay',
            'business_constitution' => 'individual',
            'pan_number' => 'KOVAL1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'cashfree_vendor_id' => 'mln_vdr_'.$owner->id,
            'cashfree_vendor_status' => 'ACTIVE',
            'linked_account_status' => LinkedAccountStatus::Active,
            'bank_beneficiary_name' => 'Kovalam Stay',
            'bank_account_number_masked' => '•••• 1122',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 100000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();
        $reservation->forceFill(['status' => ReservationStatus::Confirmed, 'commission_status' => CommissionSnapshotStatus::SettlementPending])->save();

        // Scenario A: Payment captured 30 seconds ago (< 120s stabilization delay) -> queues DispatchDelayedCashfreeSplitJob cleanly with 0 outbound HTTP calls
        $paymentRecent = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_cf02_delay_01',
            'gateway_payment_id' => 'cf_pay_cf02_delay_01',
            'idempotency_key' => 'idemp_cf02_delay_01',
            'amount_minor' => 100000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now()->subSeconds(30),
        ]);

        $settlement = PartnerSettlement::create([
            'settlement_reference' => 'TPS-2026-DELAY01',
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $profile->id,
            'gateway' => 'cashfree',
            'period_start' => now()->subDay()->toDateString(),
            'period_end' => now()->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'statutory_deductions_minor' => 0,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 88200,
            'status' => SettlementStatus::Approved,
            'approved_by_admin_id' => $admin->id,
            'approved_at' => now(),
        ]);

        PartnerSettlementItem::create([
            'partner_settlement_id' => $settlement->id,
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $paymentRecent->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'tax_deduction_minor' => 0,
            'refund_deduction_minor' => 0,
            'net_payable_minor' => 88200,
        ]);

        Http::preventStrayRequests();
        $deferred = app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $this->assertSame(SettlementStatus::TransferPending, $deferred->status);
        $this->assertSame('awaiting_split_delay', $deferred->provider_status);
        $this->assertDatabaseCount('provider_transfers', 0);
        Http::assertNothingSent();
        Queue::assertPushed(DispatchDelayedCashfreeSplitJob::class);

        // Scenario B: Advance past 2-minute delay (180s post-capture) and receive Cashfree's real official `{"status": "OK", "message": "Order split created"}`
        $this->travel(3)->minutes();
        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_cf02_delay_01/split' => function (Request $request) {
                $this->assertTrue(Str::isUuid((string) ($request->header('x-idempotency-key')[0] ?? '')));

                return Http::response([
                    'message' => 'Order split created',
                    'status' => 'OK',
                ]);
            },
            'https://sandbox.cashfree.com/pg/recon/vendor' => Http::response([
                'data' => [[
                    'order_id' => 'mln_ord_cf02_delay_01',
                    'settlement_id' => 9007199254740992,
                    'merchant_vendor_id' => 'mln_vdr_'.$owner->id,
                    'utr' => 'UTR_CF02_LIVE_01',
                ]],
            ]),
        ]);

        $this->artisan(ReconcileSettlementTransfers::class)->assertSuccessful();
        $afterSplitAccept = $settlement->fresh();
        $this->assertSame(SettlementStatus::TransferPending, $afterSplitAccept->status);
        $this->assertSame('pending', $afterSplitAccept->provider_status);
        $this->assertNull($afterSplitAccept->settled_at);
        $this->assertDatabaseHas('provider_transfers', [
            'partner_settlement_id' => $settlement->id,
            'status' => ProviderTransferStatus::Pending->value,
        ]);
        $this->assertDatabaseCount('financial_ledger_entries', 0); // Split accepted != settled!

        // Scenario C: VENDOR_SETTLEMENT_INITIATED keeps TransferPending
        $initTs = (string) now()->getTimestampMs();
        $initRaw = json_encode([
            'type' => 'VENDOR_SETTLEMENT_INITIATED',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'settlement' => [
                    'settlement_id' => 9007199254740992,
                    'vendor_id' => 'mln_vdr_'.$owner->id,
                    'status' => 'INITIATED',
                    'settlement_amount' => 882.00,
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        app(ProcessCashfreeWebhookEvent::class)->execute(
            $initRaw,
            base64_encode(hash_hmac('sha256', $initTs.$initRaw, $this->clientSecret, true)),
            $initTs,
        );
        $this->assertSame(SettlementStatus::TransferPending, $settlement->fresh()->status);

        // Scenario D: Real Cashfree VENDOR_SETTLEMENT_SUCCESS (without order_id/cf_split_id in payload; resolved via provider_settlement_id / recon) completes settlement
        $setlTs = (string) now()->getTimestampMs();
        $setlRaw = json_encode([
            'type' => 'VENDOR_SETTLEMENT_SUCCESS',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'settlement' => [
                    'settlement_id' => 9007199254740992,
                    'status' => 'SUCCESS',
                    'utr' => 'UTR_CF02_LIVE_01',
                    'vendor_id' => 'mln_vdr_'.$owner->id,
                    'settlement_amount' => 882.00,
                    'service_charge' => 2.50,
                    'service_tax' => 0.45,
                    'adjustment' => 0.00,
                    'amount_settled' => 879.05,
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        app(ProcessCashfreeWebhookEvent::class)->execute(
            $setlRaw,
            base64_encode(hash_hmac('sha256', $setlTs.$setlRaw, $this->clientSecret, true)),
            $setlTs,
        );

        $settled = $settlement->fresh();
        $transfer = $settled->providerTransfers()->sole();
        $this->assertSame(SettlementStatus::Settled, $settled->status);
        $this->assertSame('UTR_CF02_LIVE_01', $settled->provider_utr);
        $this->assertSame('9007199254740992', $transfer->provider_settlement_id);
        $this->assertSame(250, $transfer->provider_fee_minor);
        $this->assertSame(45, $transfer->provider_tax_minor);
        $this->assertDatabaseCount('financial_ledger_entries', 2);

        // Scenario E: Without deferred hold configured, a 4-day-old capture (> 2-day default window) is safely blocked
        $paymentRecent->forceFill(['captured_at' => now()->subDays(4)])->save();
        $expiredSettlement = $settlement->replicate(['status', 'settled_at', 'transfer_initiated_at', 'provider_utr', 'provider_status']);
        $expiredSettlement->forceFill([
            'settlement_reference' => 'TPS-2026-EXPIRED01',
            'status' => SettlementStatus::Approved,
        ])->save();
        PartnerSettlementItem::create([
            'partner_settlement_id' => $expiredSettlement->id,
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $paymentRecent->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'tax_deduction_minor' => 0,
            'refund_deduction_minor' => 0,
            'net_payable_minor' => 88200,
        ]);

        $this->expectException(ValidationException::class);
        app(ReleasePartnerSettlement::class)->execute($expiredSettlement, $admin);
    }

    public function test_cf02_vendor_create_conflict_recovers_via_get_and_unverified_vendor_is_blocked(): void
    {
        $admin = Admin::factory()->create([
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
        $owner = $this->createActiveOwner();
        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Varkala Cliff Stays',
            'business_constitution' => 'individual',
            'pan_number' => 'VARKA1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'linked_account_status' => LinkedAccountStatus::Uncreated,
            'bank_beneficiary_name' => 'Varkala Stays',
            'bank_account_number_encrypted' => '998877665544',
            'bank_account_number_masked' => '•••• 5544',
            'bank_ifsc' => 'ICIC0000123',
            'bank_name' => 'ICICI Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        $vendorId = CashfreeEasySplitService::vendorIdFor($owner);
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/vendors' => Http::response([
                'message' => 'Vendor already exists',
                'code' => 'vendor_already_exists',
            ], 409),
            "https://sandbox.cashfree.com/pg/easy-split/vendors/{$vendorId}" => Http::response([
                'vendor_id' => $vendorId,
                'status' => 'SUSPENDED',
                'schedule_option' => 1,
            ]),
        ]);

        $synced = app(SyncCashfreeVendor::class)->sync($owner, $admin);
        $this->assertSame($vendorId, $synced->cashfree_vendor_id);
        $this->assertSame('SUSPENDED', $synced->cashfree_vendor_status);
        $this->assertFalse($synced->isCashfreeVendorEligible());
    }

    public function test_cf03_automatic_refund_handles_captured_payment_and_unposted_duplicate_attempt_without_negative_ledger(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 150000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $orderId = 'mln_ord_cf03_auto_01';
        $primaryCfPaymentId = '9007199254740991';
        $duplicateAttemptCfPaymentId = '9007199254740992';

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'gateway_payment_id' => $primaryCfPaymentId,
            'idempotency_key' => 'idemp_cf03_auto_01',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        Http::preventStrayRequests(); // Guarantees ZERO outbound Cashfree POST /refunds calls are initiated!

        // Capture primary payment into reservation & balanced ledger
        $capTs = (string) now()->getTimestampMs();
        $capRaw = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => $orderId, 'order_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor), 'order_currency' => 'INR'],
                'payment' => ['cf_payment_id' => $primaryCfPaymentId, 'payment_status' => 'SUCCESS', 'payment_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor), 'payment_currency' => 'INR', 'payment_group' => 'upi'],
            ],
        ], JSON_THROW_ON_ERROR);
        app(ProcessCashfreeWebhookEvent::class)->execute(
            $capRaw,
            base64_encode(hash_hmac('sha256', $capTs.$capRaw, $this->clientSecret, true)),
            $capTs,
        );
        $this->assertSame(2, DB::table('financial_ledger_entries')->count());

        // 1. Auto-refund on duplicate unposted second attempt (cf_payment_id = 9007199254740992): must NOT deduct primary capture ledger!
        $dupTs = (string) now()->getTimestampMs();
        $dupAutoRaw = json_encode([
            'type' => 'AUTO_REFUND_STATUS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'auto_refund' => [
                    'event' => 'AUTO-REFUND',
                    'cf_refund_id' => 1919191919191919191,
                    'cf_payment_id' => $duplicateAttemptCfPaymentId,
                    'order_id' => $orderId,
                    'refund_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor),
                    'refund_currency' => 'INR',
                    'refund_type' => 'PAYMENT_AUTO_REFUND',
                    'refund_status' => 'SUCCESS',
                    'refund_arn' => 'ARN_DUP_AUTO_01',
                    'bank_reference' => 'BANK_DUP_01',
                    'refund_reason' => 'Multiple payments were performed against same order.',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $dupRes = app(ProcessCashfreeWebhookEvent::class)->execute(
            $dupAutoRaw,
            base64_encode(hash_hmac('sha256', $dupTs.$dupAutoRaw, $this->clientSecret, true)),
            $dupTs,
        );
        $this->assertSame('success', $dupRes['status']);
        $this->assertDatabaseCount('reservation_refunds', 0);
        $this->assertSame(2, DB::table('financial_ledger_entries')->count());
        $this->assertArrayHasKey('1919191919191919191', $payment->fresh()->metadata['auto_refunds'] ?? []);
        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);

        // 2. Auto-refund on the primary captured payment (`9007199254740991`): PENDING -> SUCCESS creates local refund with nullable admin
        $priTs = (string) now()->getTimestampMs();
        $priPendingRaw = json_encode([
            'type' => 'AUTO_REFUND_STATUS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'auto_refund' => [
                    'event' => 'AUTO-REFUND',
                    'cf_refund_id' => '9007199254740999001',
                    'cf_payment_id' => $primaryCfPaymentId,
                    'order_id' => $orderId,
                    'refund_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor),
                    'refund_currency' => 'INR',
                    'refund_type' => 'PAYMENT_AUTO_REFUND',
                    'refund_status' => 'PENDING',
                    'refund_reason' => 'Provider initiated automatic reversal',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        app(ProcessCashfreeWebhookEvent::class)->execute(
            $priPendingRaw,
            base64_encode(hash_hmac('sha256', $priTs.$priPendingRaw, $this->clientSecret, true)),
            $priTs,
        );

        $autoRefund = ReservationRefund::query()->where('gateway_refund_id', '9007199254740999001')->firstOrFail();
        $this->assertNull($autoRefund->initiated_by_admin_id);
        $this->assertSame('provider_auto_refund', $autoRefund->refund_source);
        $this->assertSame(RefundStatus::Processing, $autoRefund->status);
        $this->assertSame(PaymentStatus::RefundPending, $payment->fresh()->status);
        $this->assertSame(2, DB::table('financial_ledger_entries')->count());

        $priSuccTs = (string) now()->getTimestampMs();
        $priSuccessRaw = json_encode([
            'type' => 'AUTO_REFUND_STATUS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'auto_refund' => [
                    'event' => 'AUTO-REFUND',
                    'cf_refund_id' => '9007199254740999001',
                    'cf_payment_id' => $primaryCfPaymentId,
                    'order_id' => $orderId,
                    'refund_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor),
                    'refund_currency' => 'INR',
                    'refund_type' => 'PAYMENT_AUTO_REFUND',
                    'refund_status' => 'SUCCESS',
                    'refund_arn' => 'ARN_PRIMARY_AUTO_01',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        app(ProcessCashfreeWebhookEvent::class)->execute(
            $priSuccessRaw,
            base64_encode(hash_hmac('sha256', $priSuccTs.$priSuccessRaw, $this->clientSecret, true)),
            $priSuccTs,
        );

        $this->assertSame(RefundStatus::Processed, $autoRefund->fresh()->status);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(4, DB::table('financial_ledger_entries')->count());
        Http::assertNothingSent();
    }

    public function test_cf04_lossless_64bit_and_19_digit_provider_identifier_precision_end_to_end(): void
    {
        // IEEE-754 boundary (`2^53 - 1`, `2^53`, `2^53 + 1`), signed int64 max+1, and 19-digit IDs
        $idSafeMax = '9007199254740991';
        $idUnsafeEven = '9007199254740992';
        $idUnsafeOdd = '9007199254740993';
        $id19DigitOverInt64 = '9223372036854775808';

        // 1. Verify raw unquoted JSON integers > PHP_INT_MAX remain exact strings under CashfreeJson
        $rawApiJson = '{"cf_order_id":9223372036854775808,"order_id":"mln_ord_prec_01","order_amount":1500,"order_currency":"INR","order_status":"ACTIVE","payment_session_id":"session_prec_01"}';
        $decoded = CashfreeJson::decodeAssoc($rawApiJson);
        $this->assertSame($id19DigitOverInt64, CashfreeJson::extractExactId($decoded['cf_order_id']));

        // 2. Round-trip distinctness between 9007199254740992 & 9007199254740993 across CashfreeGateway -> DB -> Admin API
        $gateway = app(CashfreeGateway::class);
        $paymentJsonA = '{"cf_payment_id":'.$idUnsafeEven.',"order_id":"mln_ord_prec_01","payment_amount":1500,"payment_currency":"INR","payment_status":"SUCCESS"}';
        $paymentJsonB = '{"cf_payment_id":'.$idUnsafeOdd.',"order_id":"mln_ord_prec_02","payment_amount":1500,"payment_currency":"INR","payment_status":"SUCCESS"}';

        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_prec_01/payments' => Http::response('['.$paymentJsonA.']', 200, ['Content-Type' => 'application/json']),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_prec_02/payments' => Http::response('['.$paymentJsonB.']', 200, ['Content-Type' => 'application/json']),
        ]);

        $resA = $gateway->fetchOrderPayments('mln_ord_prec_01');
        $resB = $gateway->fetchOrderPayments('mln_ord_prec_02');
        $this->assertSame($idUnsafeEven, $resA[0]['cf_payment_id']);
        $this->assertSame($idUnsafeOdd, $resB[0]['cf_payment_id']);
        $this->assertNotSame($resA[0]['cf_payment_id'], $resB[0]['cf_payment_id']);

        $refundEntity = $gateway->normalizeRefundEntity(
            CashfreeJson::decodeAssoc('{"cf_refund_id":'.$id19DigitOverInt64.',"cf_payment_id":'.$idSafeMax.',"order_id":"mln_ord_prec_01","refund_amount":100,"refund_status":"SUCCESS"}'),
        );
        $this->assertSame($id19DigitOverInt64, $refundEntity['cf_refund_id']);
        $this->assertSame($idSafeMax, $refundEntity['payment_id']);
    }

    public function test_cf06_untrusted_x_idempotency_key_header_cannot_suppress_unrelated_signed_events_and_outbound_keys_are_uuids(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 120000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $orderId = 'mln_ord_cf06_idemp_01';
        ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_cf06_domain_ref',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        // Send PAYMENT_FAILED_WEBHOOK with unsigned x-idempotency-key: "reused_proxy_key"
        $ts1 = (string) now()->getTimestampMs();
        $failRaw = json_encode([
            'type' => 'PAYMENT_FAILED_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => $orderId, 'order_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor), 'order_currency' => 'INR'],
                'payment' => ['cf_payment_id' => '9007199254741101', 'payment_status' => 'FAILED', 'payment_message' => 'Bank declined'],
            ],
        ], JSON_THROW_ON_ERROR);
        $sig1 = base64_encode(hash_hmac('sha256', $ts1.$failRaw, $this->clientSecret, true));
        app(ProcessCashfreeWebhookEvent::class)->execute($failRaw, $sig1, $ts1, 'reused_proxy_key');

        // Send distinct signed PAYMENT_SUCCESS_WEBHOOK reusing SAME unsigned `reused_proxy_key`!
        $ts2 = (string) now()->getTimestampMs();
        $succRaw = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->addSecond()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => $orderId, 'order_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor), 'order_currency' => 'INR'],
                'payment' => ['cf_payment_id' => '9007199254741102', 'payment_status' => 'SUCCESS', 'payment_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor), 'payment_currency' => 'INR', 'payment_group' => 'upi'],
            ],
        ], JSON_THROW_ON_ERROR);
        $sig2 = base64_encode(hash_hmac('sha256', $ts2.$succRaw, $this->clientSecret, true));
        $result2 = app(ProcessCashfreeWebhookEvent::class)->execute($succRaw, $sig2, $ts2, 'reused_proxy_key');

        $this->assertSame('success', $result2['status']);
        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);
        $this->assertSame('9007199254741102', $reservation->payments()->sole()->gateway_payment_id);
        $this->assertSame(2, PaymentWebhookEvent::query()->where('gateway_order_id', $orderId)->count());

        // Verify outbound Cashfree UUID derivation is canonical & deterministic for non-UUID references
        $u1 = CashfreeJson::deterministicUuid('order', 'idemp_cf06_domain_ref');
        $u2 = CashfreeJson::deterministicUuid('order', 'idemp_cf06_domain_ref');
        $this->assertTrue(Str::isUuid($u1));
        $this->assertSame($u1, $u2);
    }

    public function test_cf05_historical_razorpay_isolation_prevents_cashfree_cross_execution(): void
    {
        $admin = Admin::factory()->create([
            'role' => AdminRole::SuperAdmin,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
        $owner = $this->createActiveOwner();
        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Legacy Route Homestay',
            'business_constitution' => 'individual',
            'pan_number' => 'LEGCY1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'cashfree_vendor_id' => 'mln_vdr_'.$owner->id,
            'cashfree_vendor_status' => 'ACTIVE',
            'linked_account_status' => LinkedAccountStatus::Active,
            'bank_beneficiary_name' => 'Legacy Route',
            'bank_account_number_masked' => '•••• 7788',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 100000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();
        $reservation->forceFill(['status' => ReservationStatus::Confirmed])->save();

        $legacyPayment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'razorpay',
            'gateway_mode' => null,
            'gateway_order_id' => 'order_legacy_001',
            'gateway_payment_id' => 'pay_legacy_001',
            'idempotency_key' => 'idemp_legacy_001',
            'amount_minor' => 100000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now()->subDay(),
        ]);

        // 1. Active gateway container binding always resolves CashfreeGateway even when config override tried
        $this->assertInstanceOf(CashfreeGateway::class, app(PaymentGateway::class));

        // 2. Historical Razorpay webhook endpoint always stays 410 Gone
        $this->post('/webhooks/razorpay', ['event' => 'payment.captured'])->assertStatus(410);

        // 3. Cashfree refund action blocks refunding historical razorpay records
        Http::preventStrayRequests();
        $refundBlocked = false;
        try {
            app(InitiateAdminRefund::class)->execute($legacyPayment, $admin, 10000, 'Historical check', 'idemp-cf05-legacy-refund');
        } catch (ValidationException $exception) {
            $refundBlocked = str_contains($exception->getMessage(), 'Historical razorpay');
        }
        $this->assertTrue($refundBlocked);

        // 4. Cashfree Easy Split blocks settling historical razorpay payments
        $settlement = PartnerSettlement::create([
            'settlement_reference' => 'TPS-2026-LEG01',
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $profile->id,
            'gateway' => 'cashfree',
            'period_start' => now()->subDay()->toDateString(),
            'period_end' => now()->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'statutory_deductions_minor' => 0,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 88200,
            'status' => SettlementStatus::Approved,
            'approved_by_admin_id' => $admin->id,
            'approved_at' => now(),
        ]);
        PartnerSettlementItem::create([
            'partner_settlement_id' => $settlement->id,
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $legacyPayment->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'tax_deduction_minor' => 0,
            'refund_deduction_minor' => 0,
            'net_payable_minor' => 88200,
        ]);

        $splitBlocked = false;
        try {
            app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        } catch (ValidationException $exception) {
            $splitBlocked = str_contains($exception->getMessage(), 'historical razorpay');
        }
        $this->assertTrue($splitBlocked);
        Http::assertNothingSent();
    }
}
