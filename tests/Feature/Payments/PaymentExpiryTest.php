<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Services\ReservationAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class PaymentExpiryTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => 'cf_test_expiry',
            'cashfree.client_secret' => 'cf_test_expiry_secret',
            'cashfree.api_version' => '2026-01-01',
            'malon.payments.live_enabled' => false,
        ]);

        $this->app->forgetInstance(PaymentGateway::class);
    }

    public function test_expiry_requires_a_matching_capture_before_confirming_a_paid_order(): void
    {
        $property = $this->createBookableProperty($this->createActiveOwner());
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();
        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();
        $reservation->update(['payment_deadline_at' => now()->subMinute()]);
        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_unmatched_capture',
            'idempotency_key' => 'idemp_unmatched_capture',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Pending,
        ]);

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_unmatched_capture' => Http::response([
                'order_id' => 'mln_ord_unmatched_capture',
                'order_status' => 'PAID',
                'order_amount' => round($payment->amount_minor / 100, 2),
                'order_currency' => 'INR',
            ]),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_unmatched_capture/payments' => Http::response([
                [
                    'cf_payment_id' => 'cf_pay_wrong_amount',
                    'order_id' => 'mln_ord_unmatched_capture',
                    'payment_status' => 'SUCCESS',
                    'payment_amount' => round(($payment->amount_minor - 100) / 100, 2),
                    'payment_currency' => 'INR',
                ],
            ]),
        ]);

        $this->artisan('malon:expire-reservations')->assertSuccessful();

        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->refresh()->status);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertNull($payment->gateway_payment_id);
    }

    public function test_reconcile_expired_expires_unpaid_reservations_past_deadline(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, maxGuests: 1, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $availability = app(ReservationAvailabilityService::class);
        $checkIn = CarbonImmutable::now('Asia/Kolkata')->addDays(3)->toDateString();
        $checkout = CarbonImmutable::now('Asia/Kolkata')->addDays(4)->toDateString();

        $payload = $this->validReservationPayload($property, $roomType, $checkIn);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        $payment = new ReservationPayment;
        $payment->forceFill([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_expiry_001',
            'idempotency_key' => 'idemp_expiry_001',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ])->save();

        // Gateway fetch order returns still unpaid (ACTIVE, no successful payments).
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_expiry_001' => Http::response([
                'order_id' => 'mln_ord_expiry_001',
                'order_amount' => round($reservation->total_amount_minor / 100, 2),
                'order_currency' => 'INR',
                'order_status' => 'ACTIVE',
            ], 200),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_expiry_001/payments' => Http::response([], 200),
        ]);

        $this->assertSame(0, $availability->stayCapacity($roomType, $checkIn, $checkout, 1)['minimum_remaining']);

        $reservation->forceFill([
            'payment_deadline_at' => CarbonImmutable::now()->subMinutes(5),
        ])->save();

        $this->artisan('malon:expire-reservations')
            ->assertSuccessful();

        $reservation->refresh();
        $this->assertSame(ReservationStatus::Expired, $reservation->status);
        $this->assertNotNull($reservation->expired_at);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Cancelled, $payment->status);

        // Capacity is released.
        $this->assertSame(1, $availability->stayCapacity($roomType, $checkIn, $checkout, 1)['minimum_remaining']);
    }

    public function test_reconcile_expired_confirms_if_payment_was_captured_in_flight(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->subMinutes(5),
        ])->save();

        $payment = new ReservationPayment;
        $payment->forceFill([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_inflight_002',
            'idempotency_key' => 'idemp_inflight_002',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ])->save();

        // Gateway reports that the order has a captured payment.
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_inflight_002' => Http::response([
                'order_id' => 'mln_ord_inflight_002',
                'order_amount' => round($reservation->total_amount_minor / 100, 2),
                'order_currency' => 'INR',
                'order_status' => 'PAID',
            ], 200),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_inflight_002/payments' => Http::response([
                [
                    'cf_payment_id' => 'cf_pay_inflight_999',
                    'order_id' => 'mln_ord_inflight_002',
                    'payment_amount' => round($reservation->total_amount_minor / 100, 2),
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ],
            ], 200),
        ]);

        $this->artisan('malon:expire-reservations')
            ->assertSuccessful();

        $reservation->refresh();
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);
        $this->assertNull($reservation->expired_at);
        $this->assertNotNull($reservation->confirmed_at);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Captured, $payment->status);
        $this->assertSame('cf_pay_inflight_999', $payment->gateway_payment_id);
    }

    public function test_reconcile_expired_does_not_hold_database_transaction_during_gateway_lookups(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->subMinutes(5),
        ])->save();

        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_no_tx_lock',
            'idempotency_key' => 'idemp_no_tx_lock',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Pending,
        ]);

        $baselineTransactionLevel = DB::transactionLevel();
        $observedTransactionLevels = [];
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_no_tx_lock' => function () use ($payment, &$observedTransactionLevels) {
                $observedTransactionLevels[] = DB::transactionLevel();

                return Http::response([
                    'order_id' => 'mln_ord_no_tx_lock',
                    'order_amount' => round($payment->amount_minor / 100, 2),
                    'order_currency' => 'INR',
                    'order_status' => 'ACTIVE',
                ]);
            },
        ]);

        $this->artisan('malon:expire-reservations')->assertSuccessful();

        $this->assertSame([$baselineTransactionLevel], $observedTransactionLevels);
        $this->assertSame(ReservationStatus::Expired, $reservation->fresh()->status);
        $this->assertSame(PaymentStatus::Cancelled, $payment->fresh()->status);
    }

    public function test_reconcile_expired_does_not_expire_when_order_payments_lookup_fails(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->subMinutes(5),
        ])->save();

        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_payments_500',
            'idempotency_key' => 'idemp_payments_500',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_payments_500' => Http::response([
                'order_id' => 'mln_ord_payments_500',
                'order_amount' => round($payment->amount_minor / 100, 2),
                'order_currency' => 'INR',
                'order_status' => 'PAID',
            ]),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_payments_500/payments' => Http::response([
                'message' => 'Gateway busy',
            ], 500),
        ]);

        $this->artisan('malon:expire-reservations')
            ->expectsOutputToContain('Errors: 1')
            ->assertSuccessful();

        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->fresh()->status);
        $this->assertSame(PaymentStatus::Created, $payment->fresh()->status);
    }
}
