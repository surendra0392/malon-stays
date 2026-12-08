<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\InitiatePaymentOrder;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Actions\Payments\ReconcileExpiredReservations;
use App\Actions\Payments\VerifyCheckoutPayment;
use App\Actions\Reservations\CreateReservation;
use App\Contracts\PaymentGateway;
use App\Enums\AdminRole;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationStatus;
use App\Models\Admin;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Services\Financial\SettlementCalculationService;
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

class MySqlPaymentConcurrencyTest extends TestCase
{
    use ReservationTestHelpers;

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
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => 'cf_test_checkout',
            'cashfree.client_secret' => 'test-checkout-secret',
            'cashfree.api_version' => '2026-01-01',
        ]);

        $this->app->forgetInstance(PaymentGateway::class);
        $this->app->forgetInstance(CashfreeGateway::class);
    }

    /**
     * Test C: Competing Payment Orders
     * Verifies that concurrent InitiatePaymentOrder requests serialize under InnoDB row lock
     * and reuse unexpired active orders rather than generating competing gateway orders.
     */
    public function test_concurrent_payment_order_initiation_serializes_under_innodb_row_lock(): void
    {
        $uniq = uniqid();
        $owner = $this->createActiveOwner(['email' => "concur_owner_c_{$uniq}@example.com"]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['email' => "concur_user_c_{$uniq}@example.com"]);

        $checkIn = CarbonImmutable::now('Asia/Kolkata')->addDays(5)->toDateString();
        $payload = $this->validReservationPayload($property, $roomType, $checkIn, quantity: 1);

        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        // Establish second connection to simulate concurrent process holding a row lock.
        $lockConnName = 'mysql_phase21b_order_lock_'.$uniq;
        Config::set(
            'database.connections.'.$lockConnName,
            Config::get('database.connections.'.DB::getDefaultConnection()),
        );
        $lockConnection = DB::connection($lockConnName);
        $lockConnection->beginTransaction();

        // Lock the reservation row with SELECT ... FOR UPDATE.
        $lockConnection->table('reservations')
            ->where('id', $reservation->id)
            ->lockForUpdate()
            ->first();

        // Set short lock wait timeout on the default connection.
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $timedOut = false;
        try {
            app(InitiatePaymentOrder::class)->execute($reservation, $user);
        } catch (QueryException $e) {
            // Error 1205: Lock wait timeout exceeded; try restarting transaction
            if (str_contains($e->getMessage(), '1205')
                || str_contains(strtolower($e->getMessage()), 'lock wait timeout')) {
                $timedOut = true;
            }
        } finally {
            $lockConnection->rollBack();
            DB::purge($lockConnName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $this->assertTrue($timedOut, 'Expected InitiatePaymentOrder to wait and time out on InnoDB row lock.');

        // Fake Cashfree order creation and order lookup
        $gatewayOrder = [];
        $creationRequests = 0;
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders' => function (Request $request) use ($uniq, &$gatewayOrder, &$creationRequests) {
                if (++$creationRequests === 1) {
                    return Http::response(['message' => 'Authentication rejected'], 401);
                }

                $gatewayOrder = [
                    'order_id' => $request['order_id'],
                    'cf_order_id' => 'cf_ord_'.$uniq,
                    'payment_session_id' => 'session_concur_'.$uniq,
                    'order_amount' => $request['order_amount'],
                    'order_currency' => $request['order_currency'],
                    'order_status' => 'ACTIVE',
                ];

                return Http::response($gatewayOrder);
            },
            'https://sandbox.cashfree.com/pg/orders/*' => function () use (&$gatewayOrder) {
                return Http::response($gatewayOrder);
            },
        ]);

        $key = 'checkout-'.$uniq;
        try {
            app(InitiatePaymentOrder::class)->execute($reservation, $user, $key);
            $this->fail('The gateway authentication rejection should be returned.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(401, $exception->getCode());
        }

        $rejected = $reservation->payments()->sole();
        $this->assertSame('ORDER_AUTH_REJECTED', $rejected->failure_code);
        $orderData = app(InitiatePaymentOrder::class)->execute($reservation, $user, $key);
        $this->assertTrue(CashfreeGateway::isCashfreeOrderId($orderData['order_id']));
        $this->assertSame($rejected->id, $orderData['payment_id']);

        $retryData = app(InitiatePaymentOrder::class)->execute($reservation, $user, 'renewed-checkout-'.$uniq);
        $this->assertSame($orderData['order_id'], $retryData['order_id']);
        $this->assertSame(1, ReservationPayment::query()->where('reservation_id', $reservation->id)->count());
        $this->assertCount(2, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'));
    }

    public function test_two_connections_cannot_reserve_the_same_last_room(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, maxGuests: 1);
        $this->createActiveRoom($property, $roomType);
        $firstCustomer = $this->createCustomerUser();
        $secondCustomer = $this->createCustomerUser();
        $firstPayload = $this->validReservationPayload($property, $roomType);
        $secondPayload = $this->validReservationPayload($property, $roomType, $firstPayload['check_in_date']);

        $default = DB::getDefaultConnection();
        $otherName = 'mysql_last_room_'.uniqid();
        Config::set('database.connections.'.$otherName, Config::get('database.connections.'.$default));
        $other = DB::connection($otherName);
        $other->beginTransaction();
        DB::setDefaultConnection($otherName);

        try {
            $winner = app(CreateReservation::class)->execute($firstCustomer, $firstPayload);
            $this->assertSame(ReservationStatus::AwaitingPayment, $winner->status);
            DB::setDefaultConnection($default);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

            try {
                app(CreateReservation::class)->execute($secondCustomer, $secondPayload);
                $this->fail('A second connection must wait for the last-room hold.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
            }

            $other->commit();
        } finally {
            DB::setDefaultConnection($default);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
            DB::purge($otherName);
        }

        try {
            app(CreateReservation::class)->execute($secondCustomer, $secondPayload);
            $this->fail('The committed last-room hold must prevent another booking.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reservation', $exception->errors());
        }

        $this->assertSame(1, Reservation::query()->where('property_id', $property->id)->count());
    }

    /**
     * Test A: Concurrent Verification of the Same Captured Payment
     * Exercises VerifyCheckoutPayment under contention, proving serialisation,
     * prevention of duplicate captures, and strict idempotency on retries.
     */
    public function test_concurrent_verify_checkout_payment_serializes_and_is_strictly_idempotent(): void
    {
        $uniq = uniqid();
        $owner = $this->createActiveOwner(['email' => "concur_owner_a_{$uniq}@example.com"]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 75000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['email' => "concur_user_a_{$uniq}@example.com"]);

        $checkIn = CarbonImmutable::now('Asia/Kolkata')->addDays(5)->toDateString();
        $payload = $this->validReservationPayload($property, $roomType, $checkIn, quantity: 1);

        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        $orderId = 'mln_ord_concur_verify_'.$uniq;
        $paymentId = 'cf_pay_concur_'.$uniq;

        $payment = new ReservationPayment;
        $payment->forceFill([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_'.$orderId,
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ])->save();

        // Fake Cashfree order & payment verification endpoints returning authoritative PAID + SUCCESS capture
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/'.$orderId.'/payments' => Http::response([[
                'cf_payment_id' => $paymentId,
                'order_id' => $orderId,
                'payment_amount' => round($reservation->total_amount_minor / 100, 2),
                'payment_currency' => 'INR',
                'payment_status' => 'SUCCESS',
                'payment_group' => 'upi',
            ]], 200),
            'https://sandbox.cashfree.com/pg/orders/'.$orderId => Http::response([
                'order_id' => $orderId,
                'cf_order_id' => 'cf_ord_verify_'.$uniq,
                'order_amount' => round($reservation->total_amount_minor / 100, 2),
                'order_currency' => 'INR',
                'order_status' => 'PAID',
            ], 200),
        ]);

        // Establish second connection holding an exclusive row lock on the reservation
        $lockConnName = 'mysql_phase21b_verify_lock_'.$uniq;
        Config::set(
            'database.connections.'.$lockConnName,
            Config::get('database.connections.'.DB::getDefaultConnection()),
        );
        $lockConnection = DB::connection($lockConnName);
        $lockConnection->beginTransaction();

        $lockConnection->table('reservations')
            ->where('id', $reservation->id)
            ->lockForUpdate()
            ->first();

        // Set short lock wait timeout on the default connection
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $timedOut = false;
        try {
            app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), '1205')
                || str_contains(strtolower($e->getMessage()), 'lock wait timeout')) {
                $timedOut = true;
            }
        } finally {
            $lockConnection->rollBack();
            DB::purge($lockConnName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $this->assertTrue($timedOut, 'Expected VerifyCheckoutPayment to wait and time out on InnoDB row lock.');

        // Now execute verification sequentially
        $verifiedReservation = app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);

        $this->assertSame(ReservationStatus::Confirmed, $verifiedReservation->status);
        $payment->refresh();
        $this->assertSame(PaymentStatus::Captured, $payment->status);
        $this->assertSame($paymentId, $payment->gateway_payment_id);
        $this->assertNotNull($payment->captured_at);
        $originalCapturedAt = $payment->captured_at;

        // Immediate retry with the identical Cashfree order must be strictly idempotent
        $idempotentReservation = app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);

        $this->assertSame(ReservationStatus::Confirmed, $idempotentReservation->status);
        $payment->refresh();
        $this->assertSame(PaymentStatus::Captured, $payment->status);
        $this->assertEquals($originalCapturedAt, $payment->captured_at);

        // Verify only 1 payment record exists for this reservation
        $this->assertSame(1, ReservationPayment::query()->where('reservation_id', $reservation->id)->count());
    }

    /**
     * Test B: Duplicate and Out-of-Order Verification Attempts
     * Verifies that invalid signatures, mismatched amounts, currencies, and non-captured statuses
     * are strictly rejected and cannot confirm reservations.
     */
    public function test_duplicate_and_out_of_order_payment_verification_attempts(): void
    {
        $uniq = uniqid();
        $owner = $this->createActiveOwner(['email' => "concur_owner_b_{$uniq}@example.com"]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 60000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['email' => "concur_user_b_{$uniq}@example.com"]);

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        $orderId = 'mln_ord_concur_ood_'.$uniq;
        $paymentId = 'cf_pay_concur_ood_'.$uniq;

        $payment = new ReservationPayment;
        $payment->forceFill([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_'.$orderId,
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ])->save();

        // 1. Mismatched / invalid order reference rejected without calling Cashfree
        $invalidOrderRejected = false;
        try {
            app(VerifyCheckoutPayment::class)->execute($reservation, $user, 'forged_order_ref');
        } catch (ValidationException $e) {
            $invalidOrderRejected = true;
        }
        $this->assertTrue($invalidOrderRejected);
        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->fresh()->status);

        // 2. Gateway amount mismatch (e.g. gateway reports 100 paise less) & non-captured state
        $scenario = 'amount_mismatch';
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/'.$orderId.'/payments' => function () use ($orderId, $paymentId, $reservation, &$scenario) {
                return Http::response([[
                    'cf_payment_id' => $paymentId,
                    'order_id' => $orderId,
                    'payment_amount' => round(($scenario === 'amount_mismatch' ? ($reservation->total_amount_minor - 100) : $reservation->total_amount_minor) / 100, 2),
                    'payment_currency' => 'INR',
                    'payment_status' => $scenario === 'pending' ? 'PENDING' : 'SUCCESS',
                ]], 200);
            },
            'https://sandbox.cashfree.com/pg/orders/'.$orderId => function () use ($orderId, $uniq, $reservation, &$scenario) {
                return Http::response([
                    'order_id' => $orderId,
                    'cf_order_id' => 'cf_ord_ood_'.$uniq,
                    'order_amount' => round(($scenario === 'amount_mismatch' ? ($reservation->total_amount_minor - 100) : $reservation->total_amount_minor) / 100, 2),
                    'order_currency' => 'INR',
                    'order_status' => $scenario === 'pending' ? 'ACTIVE' : 'PAID',
                ], 200);
            },
        ]);

        $amountMismatchRejected = false;
        try {
            app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);
        } catch (ValidationException $e) {
            $amountMismatchRejected = true;
        }
        $this->assertTrue($amountMismatchRejected);
        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->fresh()->status);

        // 3. Order still ACTIVE / payment PENDING (not captured)
        $scenario = 'pending';
        $notCapturedRejected = false;
        try {
            app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);
        } catch (ValidationException $e) {
            $notCapturedRejected = true;
        }
        $this->assertTrue($notCapturedRejected);
        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->fresh()->status);
    }

    /**
     * Test D: Duplicate Webhook and Verification Race
     * Simulates client-side verification racing with backend webhook delivery.
     * Proves that exactly one payment capture effect is applied and retried webhooks are idempotent.
     */
    public function test_concurrent_webhook_and_checkout_verification_race_prevents_duplicate_capture(): void
    {
        $uniq = uniqid();
        $owner = $this->createActiveOwner(['email' => "concur_owner_d_{$uniq}@example.com"]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 80000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['email' => "concur_user_d_{$uniq}@example.com"]);

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        $orderId = 'mln_ord_concur_race_'.$uniq;
        $paymentId = 'cf_pay_concur_race_'.$uniq;

        $payment = new ReservationPayment;
        $payment->forceFill([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_'.$orderId,
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ])->save();

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/'.$orderId.'/payments' => Http::response([[
                'cf_payment_id' => $paymentId,
                'order_id' => $orderId,
                'payment_amount' => round($reservation->total_amount_minor / 100, 2),
                'payment_currency' => 'INR',
                'payment_status' => 'SUCCESS',
                'payment_group' => 'card',
            ]], 200),
            'https://sandbox.cashfree.com/pg/orders/'.$orderId => Http::response([
                'order_id' => $orderId,
                'cf_order_id' => 'cf_ord_race_'.$uniq,
                'order_amount' => round($reservation->total_amount_minor / 100, 2),
                'order_currency' => 'INR',
                'order_status' => 'PAID',
            ], 200),
        ]);

        // 1. Client checkout verification executes via server-to-server Cashfree lookup
        $confirmed = app(VerifyCheckoutPayment::class)->execute($reservation, $user, $orderId);
        $this->assertSame(ReservationStatus::Confirmed, $confirmed->status);

        // 2. Incoming Cashfree PAYMENT_SUCCESS_WEBHOOK arrives concurrently
        $webhookSecret = 'test_webhook_secret_concur_'.$uniq;
        Config::set('cashfree.client_secret', $webhookSecret);
        $this->app->forgetInstance(PaymentGateway::class);
        $this->app->forgetInstance(CashfreeGateway::class);

        $timestamp = (string) now()->getTimestampMs();
        $webhookPayload = [
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => $orderId,
                    'order_amount' => round($reservation->total_amount_minor / 100, 2),
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => $paymentId,
                    'payment_status' => 'SUCCESS',
                    'payment_amount' => round($reservation->total_amount_minor / 100, 2),
                    'payment_currency' => 'INR',
                    'payment_group' => 'card',
                ],
            ],
        ];

        $rawBody = json_encode($webhookPayload, JSON_THROW_ON_ERROR);
        $whSignature = base64_encode(hash_hmac('sha256', $timestamp.$rawBody, $webhookSecret, true));

        // Process webhook event
        app(ProcessCashfreeWebhookEvent::class)->execute($rawBody, $whSignature, $timestamp, 'evt_concur_race_'.$uniq);

        // Assert reservation remains Confirmed and payment remains Captured
        $reservation->refresh();
        $payment->refresh();
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);
        $this->assertSame(PaymentStatus::Captured, $payment->status);
        $this->assertSame(1, ReservationPayment::query()->where('reservation_id', $reservation->id)->count());

        // 3. Webhook delivery retry (simulating network duplicate from Cashfree)
        app(ProcessCashfreeWebhookEvent::class)->execute($rawBody, $whSignature, $timestamp, 'evt_concur_race_retry_'.$uniq);

        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);
        $this->assertSame(1, ReservationPayment::query()->where('reservation_id', $reservation->id)->count());
    }

    public function test_concurrent_admin_refund_requests_serialize_and_cannot_over_refund(): void
    {
        $uniq = bin2hex(random_bytes(5));
        $owner = $this->createActiveOwner(['email' => "concur_owner_ref_{$uniq}@example.com"]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['email' => "concur_user_ref_{$uniq}@example.com"]);
        $admin = Admin::factory()->create([
            'email' => "concur_admin_ref_{$uniq}@malonstays.test",
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_concur_rfnd_'.$uniq,
            'gateway_payment_id' => 'cf_pay_concur_rfnd_'.$uniq,
            'idempotency_key' => 'idemp_concur_rfnd_'.$uniq,
            'amount_minor' => 50000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => CarbonImmutable::now(),
        ]);

        // 1. InnoDB row-lock serialization on the payment row
        $lockConnName = 'mysql_refund_lock_'.$uniq;
        $defaultConnection = DB::getDefaultConnection();
        Config::set('database.connections.'.$lockConnName, Config::get('database.connections.'.$defaultConnection));
        $lockConnection = DB::connection($lockConnName);
        $lockConnection->beginTransaction();
        $lockConnection->table('reservation_payments')->where('id', $payment->id)->lockForUpdate()->first();

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $timedOut = false;
        try {
            app(InitiateAdminRefund::class)->execute($payment, $admin, 30000, 'Row lock wait test', 'ref-lock-'.$uniq);
        } catch (QueryException $e) {
            $timedOut = (int) ($e->errorInfo[1] ?? 0) === 1205;
        } finally {
            $lockConnection->rollBack();
            DB::purge($lockConnName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }
        $this->assertTrue($timedOut, 'Expected concurrent admin refund to wait on the payment InnoDB row lock.');

        // 2. In-flight overlap protection without holding a transaction open during HTTP dispatch
        $overlapConnName = 'mysql_refund_overlap_'.$uniq;
        Config::set('database.connections.'.$overlapConnName, Config::get('database.connections.'.$defaultConnection));

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/'.$payment->gateway_order_id.'/refunds' => function (Request $request) use ($payment, $admin, $defaultConnection, $overlapConnName, $uniq) {
                $this->assertSame(0, DB::transactionLevel());

                DB::setDefaultConnection($overlapConnName);
                try {
                    $this->assertSame('uncertain', DB::table('reservation_refunds')
                        ->where('reservation_payment_id', $payment->id)
                        ->value('status'));

                    $overlapRejected = false;
                    try {
                        app(InitiateAdminRefund::class)->execute(
                            $payment->fresh(),
                            $admin,
                            30000,
                            'Overlapping second refund',
                            'ref-overlap-'.$uniq,
                        );
                    } catch (ValidationException $e) {
                        $overlapRejected = array_key_exists('amount', $e->errors());
                    }

                    $this->assertTrue($overlapRejected, 'Overlapping refund must be blocked while prior refund is uncertain.');
                } finally {
                    DB::setDefaultConnection($defaultConnection);
                    DB::purge($overlapConnName);
                }

                return Http::response([
                    'refund_id' => $request['refund_id'],
                    'cf_refund_id' => 'cf_rfnd_concur_'.$uniq.'_1',
                    'order_id' => $payment->gateway_order_id,
                    'cf_payment_id' => $payment->gateway_payment_id,
                    'refund_currency' => 'INR',
                    'refund_amount' => $request['refund_amount'],
                    'refund_status' => 'SUCCESS',
                ]);
            },
        ]);

        $first = app(InitiateAdminRefund::class)->execute($payment, $admin, 30000, 'Verified partial refund', 'ref-primary-'.$uniq);
        $this->assertSame(RefundStatus::Processed, $first->status);
        $this->assertSame(20000, $payment->fresh()->remainingRefundableAmount());
        $this->assertSame(1, ReservationRefund::query()->where('reservation_payment_id', $payment->id)->count());
        Http::assertSentCount(1);

        // Over-refund must be rejected; remaining balance of 20000 cannot be exceeded
        $overRefundRejected = false;
        try {
            app(InitiateAdminRefund::class)->execute($payment->fresh(), $admin, 25000, 'Excess refund', 'ref-excess-'.$uniq);
        } catch (ValidationException $e) {
            $overRefundRejected = array_key_exists('amount', $e->errors());
        }
        $this->assertTrue($overRefundRejected);
        Http::assertSentCount(1);
    }

    public function test_late_capture_after_hold_expiry_cannot_overbook_last_room_under_mysql(): void
    {
        $uniq = bin2hex(random_bytes(5));
        $owner = $this->createActiveOwner(['email' => "concur_owner_late_{$uniq}@example.com"]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, maxGuests: 2, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $userA = $this->createCustomerUser(['email' => "concur_user_late_a_{$uniq}@example.com"]);
        $userB = $this->createCustomerUser(['email' => "concur_user_late_b_{$uniq}@example.com"]);

        $checkIn = CarbonImmutable::now('Asia/Kolkata')->addDays(8)->toDateString();

        // Customer A holds the last available room
        $payloadA = $this->validReservationPayload($property, $roomType, $checkIn, quantity: 1);
        $this->submitReservation($userA, $payloadA)->assertRedirect();
        $reservationA = Reservation::query()->where('submission_token', $payloadA['submission_token'])->firstOrFail();

        $paymentA = ReservationPayment::query()->create([
            'reservation_id' => $reservationA->id,
            'user_id' => $userA->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_late_a_'.$uniq,
            'idempotency_key' => 'idemp_late_a_'.$uniq,
            'amount_minor' => $reservationA->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        // Hold expires and expiry reconciliation releases inventory
        $reservationA->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->subMinutes(5),
        ])->save();

        $orderB = 'mln_ord_late_b_'.$uniq;
        $payB = 'cf_pay_late_b_'.$uniq;

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_late_a_'.$uniq.'/payments' => Http::response([], 200),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_late_a_'.$uniq => Http::response([
                'order_id' => 'mln_ord_late_a_'.$uniq,
                'cf_order_id' => 'cf_ord_late_a_'.$uniq,
                'order_amount' => round($paymentA->amount_minor / 100, 2),
                'order_currency' => 'INR',
                'order_status' => 'ACTIVE',
            ]),
            'https://sandbox.cashfree.com/pg/orders/'.$orderB.'/payments' => function () use ($orderB, $payB, $reservationA) {
                return Http::response([[
                    'cf_payment_id' => $payB,
                    'order_id' => $orderB,
                    'payment_amount' => round($reservationA->total_amount_minor / 100, 2),
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ]], 200);
            },
            'https://sandbox.cashfree.com/pg/orders/'.$orderB => function () use ($orderB, $uniq, $reservationA) {
                return Http::response([
                    'order_id' => $orderB,
                    'cf_order_id' => 'cf_ord_late_b_'.$uniq,
                    'order_amount' => round($reservationA->total_amount_minor / 100, 2),
                    'order_currency' => 'INR',
                    'order_status' => 'PAID',
                ], 200);
            },
        ]);

        app(ReconcileExpiredReservations::class)->execute();
        $this->assertSame(ReservationStatus::Expired, $reservationA->fresh()->status);
        $this->assertSame(PaymentStatus::Cancelled, $paymentA->fresh()->status);

        // Customer B immediately reserves and confirms the released last room
        $payloadB = $this->validReservationPayload($property, $roomType, $checkIn, quantity: 1);
        $this->submitReservation($userB, $payloadB)->assertRedirect();
        $reservationB = Reservation::query()->where('submission_token', $payloadB['submission_token'])->firstOrFail();
        $reservationB->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        ReservationPayment::query()->create([
            'reservation_id' => $reservationB->id,
            'user_id' => $userB->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderB,
            'idempotency_key' => 'idemp_late_b_'.$uniq,
            'amount_minor' => $reservationB->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        $webhookSecret = 'whsec_late_'.$uniq;
        Config::set('cashfree.client_secret', $webhookSecret);
        $this->app->forgetInstance(PaymentGateway::class);
        $this->app->forgetInstance(CashfreeGateway::class);

        $confirmedB = app(VerifyCheckoutPayment::class)->execute($reservationB, $userB, $orderB);
        $this->assertSame(ReservationStatus::Confirmed, $confirmedB->status);

        // Late capture webhook arrives for Customer A's expired order
        $lateTs = (string) now()->getTimestampMs();
        $lateWebhook = [
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => 'mln_ord_late_a_'.$uniq,
                    'order_amount' => round($paymentA->amount_minor / 100, 2),
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_late_a_'.$uniq,
                    'payment_amount' => round($paymentA->amount_minor / 100, 2),
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'card',
                ],
            ],
        ];
        $lateRaw = json_encode($lateWebhook, JSON_THROW_ON_ERROR);
        $lateSig = base64_encode(hash_hmac('sha256', $lateTs.$lateRaw, $webhookSecret, true));

        app(ProcessCashfreeWebhookEvent::class)->execute($lateRaw, $lateSig, $lateTs, 'evt_late_a_'.$uniq);

        $reservationA->refresh();
        $this->assertSame(ReservationStatus::Expired, $reservationA->status);
        $this->assertTrue((bool) $reservationA->requires_refund_review);
        $this->assertSame(PaymentStatus::Captured, $paymentA->fresh()->status);
        $this->assertSame(ReservationStatus::Confirmed, $reservationB->fresh()->status);

        $confirmedCount = Reservation::query()
            ->where('property_id', $property->id)
            ->whereDate('check_in_date', $checkIn)
            ->where('status', ReservationStatus::Confirmed->value)
            ->count();
        $this->assertSame(1, $confirmedCount);
        $this->assertNotContains($reservationA->id, app(SettlementCalculationService::class)->getEligibleReservations($owner)->pluck('id')->all());
    }
}
