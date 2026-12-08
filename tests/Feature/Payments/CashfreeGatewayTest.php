<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Financial\SyncCashfreeVendor;
use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\InitiatePaymentOrder;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Actions\Payments\ReconcilePaymentRefund;
use App\Actions\Payments\VerifyCheckoutPayment;
use App\Contracts\PaymentGateway;
use App\Enums\AdminRole;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use App\Support\MoneyConverter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class CashfreeGatewayTest extends TestCase
{
    use ReservationTestHelpers;

    private string $clientSecret = 'cf_test_gateway_secret_001';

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
            'cashfree.client_id' => 'cf_test_client_001',
            'cashfree.client_secret' => $this->clientSecret,
            'cashfree.api_version' => '2026-01-01',
            'cashfree.webhook_tolerance_seconds' => 300,
            'cashfree.easy_split.enabled' => true,
            'cashfree.easy_split.schedule_option' => 1,
        ]);

        $this->app->forgetInstance(PaymentGateway::class);
        $this->app->forgetInstance(CashfreeGateway::class);
        $this->app->forgetInstance(CashfreeEasySplitService::class);
    }

    public function test_order_creation_uses_pg_2026_01_01_precision_phone_normalization_and_omits_secrets(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 12345); // INR 123.45
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType, overrides: [
            'contact_phone' => '+91-98765 43210',
        ]);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $expectedPhone = '9876543210';
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders' => function (Request $request) use (&$expectedPhone) {
                $this->assertSame('2026-01-01', $request->header('x-api-version')[0] ?? null);
                $this->assertSame('cf_test_client_001', $request->header('x-client-id')[0] ?? null);
                $this->assertSame($this->clientSecret, $request->header('x-client-secret')[0] ?? null);
                $this->assertSame(123.45, (float) $request['order_amount']);
                $this->assertSame('INR', $request['order_currency']);
                $this->assertSame($expectedPhone, $request['customer_details']['customer_phone']);

                return Http::response([
                    'order_id' => $request['order_id'],
                    'cf_order_id' => 'cf_ord_precision_'.$expectedPhone,
                    'payment_session_id' => 'session_precision_'.$expectedPhone,
                    'order_amount' => 123.45,
                    'order_currency' => 'INR',
                    'order_status' => 'ACTIVE',
                ]);
            },
        ]);

        $orderData = app(InitiatePaymentOrder::class)->execute($reservation, $user);

        $this->assertTrue(CashfreeGateway::isCashfreeOrderId($orderData['order_id']));
        $this->assertSame('session_precision_9876543210', $orderData['payment_session_id']);
        $this->assertSame('sandbox', $orderData['mode']);
        $this->assertSame(12345, $orderData['amount_minor']);
        $this->assertStringNotContainsString($this->clientSecret, json_encode($orderData, JSON_THROW_ON_ERROR));

        // Verify fallback for malformed guest phones
        $reservation->forceFill(['contact_phone' => 'invalid'])->save();
        $payment = $reservation->payments()->sole();
        $expectedPhone = '9999999999';
        $gateway = app(CashfreeGateway::class);
        $direct = $gateway->createOrder($reservation, $payment);
        $this->assertSame('session_precision_9999999999', $direct['payment_session_id']);
    }

    public function test_checkout_verification_is_server_authoritative_and_ignores_client_tampering(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 150000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $orderId = 'mln_ord_auth_verify_01';
        $cfPaymentId = 'cf_pay_auth_verify_01';

        ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_auth_verify_01',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        Http::preventStrayRequests();
        $mode = 'pending';
        Http::fake([
            "https://sandbox.cashfree.com/pg/orders/{$orderId}" => function () use ($orderId, $reservation, &$mode) {
                $amount = $mode === 'amount_tampered'
                    ? MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor - 500)
                    : MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor);

                return Http::response([
                    'order_id' => $orderId,
                    'cf_order_id' => 'cf_ord_auth_verify_01',
                    'order_amount' => $amount,
                    'order_currency' => 'INR',
                    'order_status' => $mode === 'pending' ? 'ACTIVE' : 'PAID',
                ]);
            },
            "https://sandbox.cashfree.com/pg/orders/{$orderId}/payments" => function () use ($orderId, $cfPaymentId, $reservation, &$mode) {
                return Http::response([[
                    'cf_payment_id' => $cfPaymentId,
                    'order_id' => $orderId,
                    'payment_amount' => MoneyConverter::paiseToRupeesFloat($reservation->total_amount_minor),
                    'payment_currency' => 'INR',
                    'payment_status' => $mode === 'pending' ? 'PENDING' : 'SUCCESS',
                    'payment_group' => 'upi',
                ]]);
            },
        ]);

        // 1. Even if client claims PAID/SUCCESS in POST params, server queries Cashfree & rejects ACTIVE/PENDING
        $this->actingAs($user, 'web')
            ->postJson(route('reservations.verify-payment', $reservation), [
                'order_id' => $orderId,
                'payment_id' => 'cf_forged_client_id',
                'status' => 'paid',
                'order_status' => 'PAID',
                'amount_minor' => 100,
            ])
            ->assertStatus(422);
        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->fresh()->status);

        // 2. Order amount mismatch from Cashfree fails validation loudly
        $mode = 'amount_tampered';
        try {
            app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);
            $this->fail('Expected mismatched Cashfree order amount to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        // 3. Authoritative PAID + SUCCESS settles reservation via server-fetched cf_payment_id
        $mode = 'paid';
        $this->actingAs($user, 'web')
            ->post(route('reservations.verify-payment', $reservation), [
                'cashfree_order_id' => $orderId,
                'payment_id' => 'cf_forged_ignored',
            ])
            ->assertRedirect(route('reservations.show', $reservation))
            ->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);
        $this->assertSame($cfPaymentId, $reservation->payments()->sole()->gateway_payment_id);
    }

    #[DataProvider('invalidWebhookHeaders')]
    public function test_webhook_rejects_invalid_tampered_stale_or_hex_signatures(callable $headerBuilder): void
    {
        $rawBody = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => 'mln_ord_invalid_wh_01', 'order_amount' => 1000.00, 'order_currency' => 'INR'],
                'payment' => ['cf_payment_id' => 'cf_pay_invalid_wh_01', 'payment_status' => 'SUCCESS'],
            ],
        ], JSON_THROW_ON_ERROR);

        $headers = $headerBuilder($rawBody, $this->clientSecret);

        $this->call('POST', route('webhooks.cashfree'), server: array_merge([
            'CONTENT_TYPE' => 'application/json',
        ], $headers), content: $rawBody)->assertStatus(400);

        $this->assertDatabaseCount('payment_webhook_events', 0);
    }

    /**
     * @return array<string, array{callable(string, string): array<string, string>}>
     */
    public static function invalidWebhookHeaders(): array
    {
        return [
            'missing headers' => [static fn (): array => []],
            'wrong secret signature' => [static function (string $body): array {
                $ts = (string) now()->getTimestampMs();

                return [
                    'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$body, 'wrong_secret', true)),
                    'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                ];
            }],
            'hex instead of base64 signature' => [static function (string $body, string $secret): array {
                $ts = (string) now()->getTimestampMs();

                return [
                    'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $ts.$body, $secret),
                    'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                ];
            }],
            'ten-digit Unix seconds timestamp rejected' => [static function (string $body, string $secret): array {
                $ts = (string) time();

                return [
                    'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$body, $secret, true)),
                    'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                ];
            }],
            'stale timestamp past max retry window' => [static function (string $body, string $secret): array {
                $ts = (string) now()->subSeconds(86401)->getTimestampMs();

                return [
                    'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$body, $secret, true)),
                    'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                ];
            }],
            'future skewed timestamp past tolerance' => [static function (string $body, string $secret): array {
                $ts = (string) now()->addSeconds(601)->getTimestampMs();

                return [
                    'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$body, $secret, true)),
                    'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                ];
            }],
            'non-numeric timestamp' => [static function (string $body, string $secret): array {
                $ts = 'not-an-epoch';

                return [
                    'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$body, $secret, true)),
                    'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                ];
            }],
        ];
    }

    public function test_valid_webhook_replay_is_idempotent_and_retired_razorpay_webhook_returns_410(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 120000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $orderId = 'mln_ord_wh_valid_01';
        $paymentId = 'cf_pay_wh_valid_01';
        ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_wh_valid_01',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        $ts = (string) now()->getTimestampMs();
        $rawBody = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => $orderId, 'order_amount' => 1200.00, 'order_currency' => 'INR'],
                'payment' => [
                    'cf_payment_id' => $paymentId,
                    'payment_status' => 'SUCCESS',
                    'payment_amount' => 1200.00,
                    'payment_currency' => 'INR',
                    'payment_group' => 'net_banking',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $sig = base64_encode(hash_hmac('sha256', $ts.$rawBody, $this->clientSecret, true));

        $this->call('POST', route('webhooks.cashfree'), server: [
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'cf_idem_valid_01',
            'CONTENT_TYPE' => 'application/json',
        ], content: $rawBody)
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processing_status', 'success');

        // Replay must be ignored without duplicating payment or ledger rows
        $this->call('POST', route('webhooks.cashfree'), server: [
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'cf_idem_valid_01',
            'CONTENT_TYPE' => 'application/json',
        ], content: $rawBody)
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processing_status', 'ignored');

        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);
        $this->assertDatabaseHas('payment_webhook_events', [
            'gateway_order_id' => $orderId,
            'header_idempotency_key' => 'cf_idem_valid_01',
            'status' => 'processed',
        ]);
        $this->assertDatabaseCount('financial_ledger_entries', 2);

        // Retired Razorpay webhook endpoint always returns 410 Gone
        $this->post('/webhooks/razorpay', ['event' => 'payment.captured'])->assertStatus(410);
    }

    public function test_cashfree_refund_and_historical_razorpay_isolation(): void
    {
        $admin = Admin::factory()->create([
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 123450);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $cfPayment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_rfnd_01',
            'gateway_payment_id' => 'cf_pay_rfnd_01',
            'idempotency_key' => 'idemp_cf_rfnd_01',
            'amount_minor' => 123450,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now(),
        ]);

        $createdRefundId = '';
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_rfnd_01/refunds' => function (Request $request) use (&$createdRefundId) {
                $this->assertSame(123.45, (float) $request['refund_amount']);
                $createdRefundId = (string) $request['refund_id'];

                return Http::response([
                    'refund_id' => $createdRefundId,
                    'cf_refund_id' => 'cf_rfnd_001',
                    'order_id' => 'mln_ord_rfnd_01',
                    'cf_payment_id' => 'cf_pay_rfnd_01',
                    'refund_amount' => 123.45,
                    'refund_currency' => 'INR',
                    'refund_status' => 'PENDING',
                ]);
            },
            'https://sandbox.cashfree.com/pg/orders/mln_ord_rfnd_01/refunds/*' => function () use (&$createdRefundId) {
                return Http::response([
                    'refund_id' => $createdRefundId,
                    'cf_refund_id' => 'cf_rfnd_001',
                    'order_id' => 'mln_ord_rfnd_01',
                    'cf_payment_id' => 'cf_pay_rfnd_01',
                    'refund_amount' => 123.45,
                    'refund_currency' => 'INR',
                    'refund_status' => 'SUCCESS',
                    'refund_arn' => 'ARN1234567890',
                ]);
            },
        ]);

        $refund = app(InitiateAdminRefund::class)->execute($cfPayment, $admin, 12345, 'Odd-paise partial refund', 'ref_idem_01');
        $this->assertSame(RefundStatus::Processing, $refund->status);
        $this->assertSame(12345, $refund->amount_minor);

        $reconciled = app(ReconcilePaymentRefund::class)->byCashfreeOrderAndRefund('mln_ord_rfnd_01', $refund->gateway_refund_id);
        $this->assertSame(RefundStatus::Processed, $reconciled?->status);
        $this->assertSame('ARN1234567890', $reconciled?->refund_arn);

        // Historical Razorpay payment MUST remain read-only and never call Cashfree APIs
        $histPayment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'razorpay',
            'gateway_mode' => 'test',
            'gateway_order_id' => 'order_hist_001',
            'gateway_payment_id' => 'pay_hist_001',
            'idempotency_key' => 'idemp_hist_001',
            'amount_minor' => 50000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now()->subMonth(),
        ]);

        $blocked = false;
        try {
            app(InitiateAdminRefund::class)->execute($histPayment, $admin, 10000, 'Historical gateway guard', 'ref_hist_01');
        } catch (ValidationException $e) {
            $blocked = true;
            $this->assertNotEmpty($e->errors());
        }
        $this->assertTrue($blocked);
        $this->assertDatabaseMissing('reservation_refunds', ['reservation_payment_id' => $histPayment->id]);
    }

    public function test_easy_split_vendor_sync_conservation_guard_and_reversal_flow(): void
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
            'legal_business_name' => 'Goa Shore Homestays Pvt Ltd',
            'business_constitution' => 'private_limited',
            'pan_number' => 'GOASH1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'linked_account_status' => LinkedAccountStatus::Uncreated,
            'bank_beneficiary_name' => 'Goa Shore Pvt Ltd',
            'bank_account_number_encrypted' => '123456789012',
            'bank_account_number_masked' => '•••• •••• 9012',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/vendors' => Http::response([
                'vendor_id' => CashfreeEasySplitService::vendorIdFor($owner),
                'status' => 'IN_REVIEW',
                'schedule_option' => 1,
            ]),
            'https://sandbox.cashfree.com/pg/easy-split/vendors/'.CashfreeEasySplitService::vendorIdFor($owner) => Http::response([
                'vendor_id' => CashfreeEasySplitService::vendorIdFor($owner),
                'status' => 'ACTIVE',
                'schedule_option' => 1,
            ]),
        ]);

        $syncer = app(SyncCashfreeVendor::class);
        $synced = $syncer->sync($owner, $admin);
        $this->assertSame('IN_REVIEW', $synced->cashfree_vendor_status);
        $this->assertFalse($synced->isCashfreeVendorEligible());

        $refreshed = $syncer->refreshStatus($owner, $admin);
        $this->assertSame('ACTIVE', $refreshed->cashfree_vendor_status);
        $this->assertSame(LinkedAccountStatus::Active, $refreshed->linked_account_status);
        $this->assertTrue($refreshed->isCashfreeVendorEligible());

        // Split conservation positive & negative cases
        CashfreeEasySplitService::validateSplitConservation(
            orderAmountMinor: 100000,
            splits: [['vendor_id' => $refreshed->cashfree_vendor_id, 'amount_minor' => 88100]],
            platformRetainedMinor: 11900,
        );

        $conservationFailed = false;
        try {
            CashfreeEasySplitService::validateSplitConservation(
                orderAmountMinor: 100000,
                splits: [['vendor_id' => $refreshed->cashfree_vendor_id, 'amount_minor' => 88100]],
                platformRetainedMinor: 12000,
            );
        } catch (InvalidArgumentException) {
            $conservationFailed = true;
        }
        $this->assertTrue($conservationFailed);

        // Full settlement reversal webhook keeps balanced debits == credits
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 100000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();
        $resPayload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $resPayload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $resPayload['submission_token'])->firstOrFail();

        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_split_mat_01',
            'gateway_payment_id' => 'cf_pay_split_mat_01',
            'idempotency_key' => 'idemp_split_mat_01',
            'amount_minor' => 100000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now(),
        ]);

        $settlement = PartnerSettlement::create([
            'settlement_reference' => 'TPS-2026-CFMAT01',
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $refreshed->id,
            'period_start' => now()->subDays(2)->toDateString(),
            'period_end' => now()->subDay()->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'statutory_deductions_minor' => 100,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 88100,
            'status' => SettlementStatus::Settled,
            'approved_by_admin_id' => $admin->id,
            'approved_at' => now()->subHour(),
            'settled_at' => now(),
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

        $transfer = $settlement->providerTransfers()->create([
            'transfer_reference' => 'TRN-2026-CFMAT01',
            'reservation_payment_id' => $payment->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_payment_id' => $payment->gateway_payment_id,
            'gateway_transfer_id' => 'cf_split_mat_01',
            'destination_account_id' => $refreshed->cashfree_vendor_id,
            'amount_minor' => 88100,
            'currency' => 'INR',
            'idempotency_key' => 'TRN-2026-CFMAT01',
            'status' => ProviderTransferStatus::Processed,
            'processed_at' => now(),
        ]);

        $revTs = (string) now()->getTimestampMs();
        $revBody = json_encode([
            'type' => 'SETTLEMENT_REVERSED',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'reversal' => [
                    'reversal_id' => 'cf_rvsl_mat_01',
                    'cf_split_id' => 'cf_split_mat_01',
                    'order_id' => 'mln_ord_split_mat_01',
                    'currency' => 'INR',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $revSig = base64_encode(hash_hmac('sha256', $revTs.$revBody, $this->clientSecret, true));

        app(ProcessCashfreeWebhookEvent::class)->execute($revBody, $revSig, $revTs, 'evt_mat_rev_01');

        $this->assertSame(ProviderTransferStatus::Reversed, $transfer->fresh()->status);
        $this->assertSame(SettlementStatus::Reversed, $settlement->fresh()->status);
        $debitSum = (int) DB::table('financial_ledger_entries')->sum('debit_minor');
        $creditSum = (int) DB::table('financial_ledger_entries')->sum('credit_minor');
        $this->assertGreaterThan(0, $debitSum);
        $this->assertSame($debitSum, $creditSum);
    }
}
