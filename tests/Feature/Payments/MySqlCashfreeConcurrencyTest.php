<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Financial\ReleasePartnerSettlement;
use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Actions\Payments\VerifyCheckoutPayment;
use App\Contracts\PaymentGateway;
use App\Enums\AdminRole;
use App\Enums\CommissionSnapshotStatus;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class MySqlCashfreeConcurrencyTest extends TestCase
{
    use ReservationTestHelpers;

    private string $clientSecret = 'cf_test_mysql_concur_secret';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql'
            || ! str_ends_with((string) DB::getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires an isolated MySQL database ending in _test.');
        }

        config([
            'malon.payments.gateway' => 'cashfree',
            'malon.payments.live_enabled' => false,
            'malon.settlements.enabled' => true,
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => 'cf_test_mysql_concur',
            'cashfree.client_secret' => $this->clientSecret,
            'cashfree.api_version' => '2026-01-01',
            'cashfree.easy_split.enabled' => true,
            'cashfree.easy_split.deferred_hold_enabled' => true,
            'cashfree.easy_split.schedule_option' => 1,
        ]);

        $this->app->forgetInstance(PaymentGateway::class);
        $this->app->forgetInstance(CashfreeGateway::class);
        $this->app->forgetInstance(CashfreeEasySplitService::class);
    }

    public function test_mysql_concurrent_cashfree_capture_and_webhook_keep_single_capture_and_balanced_ledger(): void
    {
        $uniq = bin2hex(random_bytes(5));
        $owner = $this->createActiveOwner(['email' => "cf_concur_owner_{$uniq}@example.com"]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 150000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['email' => "cf_concur_user_{$uniq}@example.com"]);

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $orderId = 'mln_ord_mysql_cap_'.$uniq;
        $paymentId = 'cf_pay_mysql_cap_'.$uniq;

        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_mysql_cap_'.$uniq,
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            "https://sandbox.cashfree.com/pg/orders/{$orderId}" => Http::response([
                'order_id' => $orderId,
                'cf_order_id' => 'cf_ord_'.$uniq,
                'order_amount' => 1500.00,
                'order_currency' => 'INR',
                'order_status' => 'PAID',
            ]),
            "https://sandbox.cashfree.com/pg/orders/{$orderId}/payments" => Http::response([[
                'cf_payment_id' => $paymentId,
                'order_id' => $orderId,
                'payment_amount' => 1500.00,
                'payment_currency' => 'INR',
                'payment_status' => 'SUCCESS',
                'payment_group' => 'upi',
            ]]),
        ]);

        $lockConnName = 'mysql_cf_cap_lock_'.$uniq;
        Config::set(
            'database.connections.'.$lockConnName,
            Config::get('database.connections.'.DB::getDefaultConnection()),
        );
        $lockConnection = DB::connection($lockConnName);
        $lockConnection->beginTransaction();
        $lockConnection->table('reservations')->where('id', $reservation->id)->lockForUpdate()->first();

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $timedOut = false;
        try {
            app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);
        } catch (QueryException $e) {
            $timedOut = (int) ($e->errorInfo[1] ?? 0) === 1205;
        } finally {
            $lockConnection->rollBack();
            DB::purge($lockConnName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }
        $this->assertTrue($timedOut, 'Expected VerifyCheckoutPayment to wait on InnoDB reservation row lock.');

        // Capture once, then race with duplicate verify + PAYMENT_SUCCESS_WEBHOOK
        $confirmed = app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);
        $this->assertSame(ReservationStatus::Confirmed, $confirmed->status);
        $this->assertSame(PaymentStatus::Captured, $payment->fresh()->status);

        $idempotent = app(VerifyCheckoutPayment::class)->execute($reservation->fresh(), $user, $orderId);
        $this->assertSame(ReservationStatus::Confirmed, $idempotent->status);

        $ts = (string) now()->getTimestampMs();
        $rawBody = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => $orderId, 'order_amount' => 1500.00, 'order_currency' => 'INR'],
                'payment' => [
                    'cf_payment_id' => $paymentId,
                    'payment_status' => 'SUCCESS',
                    'payment_amount' => 1500.00,
                    'payment_currency' => 'INR',
                    'payment_group' => 'upi',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $sig = base64_encode(hash_hmac('sha256', $ts.$rawBody, $this->clientSecret, true));

        app(ProcessCashfreeWebhookEvent::class)->execute($rawBody, $sig, $ts, 'evt_mysql_cap_'.$uniq);

        $this->assertSame(1, ReservationPayment::query()->where('reservation_id', $reservation->id)->count());
        $debit = (int) DB::table('financial_ledger_entries')
            ->where('entity_type', ReservationPayment::class)
            ->where('entity_id', $payment->id)
            ->sum('debit_minor');
        $credit = (int) DB::table('financial_ledger_entries')
            ->where('entity_type', ReservationPayment::class)
            ->where('entity_id', $payment->id)
            ->sum('credit_minor');
        $this->assertSame(150000, $debit);
        $this->assertSame($debit, $credit);
    }

    public function test_mysql_concurrent_cashfree_refund_and_easy_split_balance_protection(): void
    {
        $uniq = bin2hex(random_bytes(5));
        $admin = Admin::factory()->create([
            'email' => "cf_concur_fin_{$uniq}@malonstays.test",
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
        $owner = $this->createActiveOwner(['email' => "cf_split_owner_{$uniq}@example.com"]);
        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => "Beachfront {$uniq} Pvt Ltd",
            'business_constitution' => 'private_limited',
            'pan_number' => 'CFCON1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'cashfree_vendor_id' => "mln_vnd_concur_{$uniq}",
            'cashfree_vendor_status' => 'ACTIVE',
            'linked_account_status' => LinkedAccountStatus::Active,
            'bank_beneficiary_name' => "Beachfront {$uniq}",
            'bank_account_number_masked' => '•••• •••• 3434',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 100000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['email' => "cf_split_guest_{$uniq}@example.com"]);

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();
        $reservation->forceFill([
            'status' => ReservationStatus::Confirmed,
            'commission_status' => CommissionSnapshotStatus::SettlementPending,
            'check_in_date' => CarbonImmutable::now('Asia/Kolkata')->subDays(4)->toDateString(),
            'checkout_date' => CarbonImmutable::now('Asia/Kolkata')->subDays(2)->toDateString(),
        ])->save();

        $orderId = 'mln_ord_mysql_mix_'.$uniq;
        $paymentId = 'cf_pay_mysql_mix_'.$uniq;
        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'gateway_payment_id' => $paymentId,
            'idempotency_key' => 'idemp_mysql_mix_'.$uniq,
            'amount_minor' => 100000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now()->subDays(4),
        ]);

        $settlement = PartnerSettlement::create([
            'settlement_reference' => "TPS-2026-CFMIX-{$uniq}",
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $profile->id,
            'period_start' => now()->subDays(4)->toDateString(),
            'period_end' => now()->subDays(2)->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'statutory_deductions_minor' => 100,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 88100,
            'status' => SettlementStatus::Approved,
            'approved_by_admin_id' => $admin->id,
            'approved_at' => now(),
        ]);

        PartnerSettlementItem::create([
            'partner_settlement_id' => $settlement->id,
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $payment->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'tax_deduction_minor' => 100,
            'net_payable_minor' => 88100,
        ]);

        $defaultConnection = DB::getDefaultConnection();
        $concurrentConn = 'mysql_cf_mix_race_'.$uniq;
        Config::set('database.connections.'.$concurrentConn, Config::get('database.connections.'.$defaultConnection));

        // During in-flight ₹400 Cashfree refund, second connection attempting Easy Split release of ₹881 must block cleanly
        Http::preventStrayRequests();
        Http::fake([
            "https://sandbox.cashfree.com/pg/orders/{$orderId}/refunds" => function (Request $request) use ($settlement, $admin, $defaultConnection, $concurrentConn, $orderId, $paymentId, $uniq) {
                $this->assertSame(0, DB::transactionLevel());
                DB::setDefaultConnection($concurrentConn);
                try {
                    $splitBlocked = false;
                    try {
                        app(ReleasePartnerSettlement::class)->execute($settlement->fresh(), $admin);
                    } catch (ValidationException) {
                        $splitBlocked = true;
                    }
                    $this->assertTrue($splitBlocked, 'Easy Split release must be blocked while a concurrent Cashfree refund is pending/uncertain.');
                } finally {
                    DB::setDefaultConnection($defaultConnection);
                    DB::purge($concurrentConn);
                }

                return Http::response([
                    'refund_id' => $request['refund_id'],
                    'cf_refund_id' => 'cf_rfnd_mix_'.$uniq,
                    'order_id' => $orderId,
                    'cf_payment_id' => $paymentId,
                    'refund_amount' => 400.00,
                    'refund_currency' => 'INR',
                    'refund_status' => 'SUCCESS',
                ]);
            },
        ]);

        $refund = app(InitiateAdminRefund::class)->execute($payment, $admin, 40000, 'Partial cancellation before split', 'ref-mix-'.$uniq);
        $this->assertSame(40000, $refund->amount_minor);
        $this->assertSame(0, ProviderTransfer::query()->where('partner_settlement_id', $settlement->id)->count());

        // Even after refund finishes, stale ₹881 settlement cannot oversplit remaining ₹600 order balance
        $overSplitBlocked = false;
        try {
            app(ReleasePartnerSettlement::class)->execute($settlement->fresh(), $admin);
        } catch (ValidationException $e) {
            $overSplitBlocked = array_key_exists('settlement', $e->errors());
        }
        $this->assertTrue($overSplitBlocked);
        Http::assertSentCount(1);
    }

    public function test_mysql_concurrent_duplicate_auto_refund_and_payment_webhook_preserve_ledger_invariants(): void
    {
        $uniq = bin2hex(random_bytes(5));
        $owner = $this->createActiveOwner(['email' => "cf_auto_owner_{$uniq}@example.com"]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 150000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['email' => "cf_auto_user_{$uniq}@example.com"]);

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $orderId = 'mln_ord_mysql_auto_'.$uniq;
        $primaryCfId = '900719925474'.random_int(100000, 999999);
        $autoRefundId = '900719925475'.random_int(100000, 999999);
        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'gateway_payment_id' => $primaryCfId,
            'idempotency_key' => 'idemp_mysql_auto_'.$uniq,
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        $capTs = (string) now()->getTimestampMs();
        $capRaw = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => $orderId, 'order_amount' => 1500.00, 'order_currency' => 'INR'],
                'payment' => ['cf_payment_id' => $primaryCfId, 'payment_status' => 'SUCCESS', 'payment_amount' => 1500.00, 'payment_currency' => 'INR', 'payment_group' => 'upi'],
            ],
        ], JSON_THROW_ON_ERROR);
        app(ProcessCashfreeWebhookEvent::class)->execute(
            $capRaw,
            base64_encode(hash_hmac('sha256', $capTs.$capRaw, $this->clientSecret, true)),
            $capTs,
        );

        // Deliver two identical signed AUTO_REFUND_STATUS_WEBHOOK requests for primary payment
        $rfndTs = (string) now()->getTimestampMs();
        $rfndRaw = json_encode([
            'type' => 'AUTO_REFUND_STATUS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'auto_refund' => [
                    'event' => 'AUTO-REFUND',
                    'cf_refund_id' => $autoRefundId,
                    'cf_payment_id' => $primaryCfId,
                    'order_id' => $orderId,
                    'refund_amount' => 1500.00,
                    'refund_currency' => 'INR',
                    'refund_type' => 'PAYMENT_AUTO_REFUND',
                    'refund_status' => 'SUCCESS',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $rfndSig = base64_encode(hash_hmac('sha256', $rfndTs.$rfndRaw, $this->clientSecret, true));

        $first = app(ProcessCashfreeWebhookEvent::class)->execute($rfndRaw, $rfndSig, $rfndTs, 'shared_header_id');
        $second = app(ProcessCashfreeWebhookEvent::class)->execute($rfndRaw, $rfndSig, $rfndTs, 'shared_header_id');

        $this->assertSame('success', $first['status']);
        $this->assertSame('ignored', $second['status']);
        $this->assertSame(1, $payment->fresh()->refunds()->count());
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);

        $refund = $payment->refunds()->firstOrFail();
        $debitSum = (int) DB::table('financial_ledger_entries')
            ->where(function ($q) use ($payment, $refund): void {
                $q->where(fn ($p) => $p->where('entity_type', ReservationPayment::class)->where('entity_id', $payment->id))
                    ->orWhere(fn ($r) => $r->where('entity_type', ReservationRefund::class)->where('entity_id', $refund->id));
            })
            ->sum('debit_minor');
        $creditSum = (int) DB::table('financial_ledger_entries')
            ->where(function ($q) use ($payment, $refund): void {
                $q->where(fn ($p) => $p->where('entity_type', ReservationPayment::class)->where('entity_id', $payment->id))
                    ->orWhere(fn ($r) => $r->where('entity_type', ReservationRefund::class)->where('entity_id', $refund->id));
            })
            ->sum('credit_minor');
        $this->assertGreaterThan(0, $debitSum);
        $this->assertSame($debitSum, $creditSum);
    }
}
