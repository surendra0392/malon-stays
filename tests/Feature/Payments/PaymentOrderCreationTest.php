<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class PaymentOrderCreationTest extends TestCase
{
    use ReservationTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        config([
            'malon.payments.live_enabled' => false,
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => 'cf_test_checkout',
            'cashfree.client_secret' => 'cf_test_checkout_secret',
            'cashfree.api_version' => '2026-01-01',
        ]);
    }

    public function test_customer_can_initiate_payment_order_for_awaiting_payment_reservation(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();

        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->status);

        // Fake Cashfree PG orders API.
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders' => fn (Request $request) => Http::response([
                'order_id' => $request['order_id'],
                'cf_order_id' => 'cf_ord_test_123456',
                'payment_session_id' => 'session_test_123456',
                'order_amount' => $request['order_amount'],
                'order_currency' => 'INR',
                'order_status' => 'ACTIVE',
            ], 200),
        ]);

        $response = $this->actingAs($user, 'web')
            ->postJson(route('reservations.pay', $reservation->booking_reference));

        $response->assertOk()
            ->assertJson([
                'gateway' => 'cashfree',
                'mode' => 'sandbox',
                'amount_minor' => $reservation->total_amount_minor,
                'currency' => 'INR',
                'payment_session_id' => 'session_test_123456',
            ]);

        $orderId = (string) $response->json('gateway_order_id');
        $this->assertStringStartsWith('mln_ord_', $orderId);

        $this->assertDatabaseHas('reservation_payments', [
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_order_id' => $orderId,
            'payment_session_id' => 'session_test_123456',
            'amount_minor' => $reservation->total_amount_minor,
            'status' => PaymentStatus::Pending->value,
        ]);
    }

    public function test_existing_order_is_reused_if_valid_and_unpaid(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        // Create an initial Cashfree payment attempt.
        $payment = new ReservationPayment;
        $payment->forceFill([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_existing_999',
            'payment_session_id' => 'session_existing_999',
            'idempotency_key' => 'idemp_existing_999',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
            'metadata' => ['gateway_order_receipt' => 'mln_ord_existing_999'],
        ])->save();

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_existing_999' => Http::response([
                'order_id' => $payment->gateway_order_id,
                'cf_order_id' => 'cf_ord_existing_999',
                'payment_session_id' => 'session_existing_999',
                'order_amount' => round($payment->amount_minor / 100, 2),
                'order_currency' => $payment->currency,
                'order_status' => 'ACTIVE',
            ]),
        ]);

        $response = $this->actingAs($user, 'web')
            ->postJson(route('reservations.pay', $reservation->booking_reference));

        $response->assertOk()
            ->assertJson([
                'gateway_order_id' => 'mln_ord_existing_999',
                'payment_session_id' => 'session_existing_999',
                'amount_minor' => $reservation->total_amount_minor,
            ]);

        $this->assertSame(1, ReservationPayment::query()->where('reservation_id', $reservation->id)->count());
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET');
    }

    public function test_prevents_payment_initiation_if_reservation_is_not_awaiting_payment(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        // Put reservation into a non-awaiting-payment status (e.g. Confirmed).
        $reservation->forceFill([
            'status' => ReservationStatus::Confirmed,
        ])->save();

        $response = $this->actingAs($user, 'web')
            ->postJson(route('reservations.pay', $reservation->booking_reference));

        $response->assertStatus(422)
            ->assertJson(['message' => 'This reservation is not awaiting payment.']);
    }

    public function test_prevents_payment_initiation_if_deadline_is_expired(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->subMinute(),
        ])->save();

        $response = $this->actingAs($user, 'web')
            ->postJson(route('reservations.pay', $reservation->booking_reference));

        $response->assertStatus(422)
            ->assertJson(['message' => 'The payment window for this reservation has expired.']);
    }

    public function test_other_customer_cannot_initiate_payment(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();
        $otherUser = $this->createCustomerUser(['email' => 'intruder@example.test']);

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        $this->actingAs($otherUser, 'web')
            ->postJson(route('reservations.pay', $reservation->booking_reference))
            ->assertForbidden();
    }

    public function test_returns_401_and_500_cleanly_when_razorpay_order_api_fails(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders' => Http::sequence()
                ->push(['message' => 'Authentication failed'], 401)
                ->push(['message' => 'Gateway internal error'], 500),
            'https://sandbox.cashfree.com/pg/orders/*' => Http::response(['message' => 'Order not found'], 404),
        ]);

        $this->actingAs($user, 'web')
            ->postJson(route('reservations.pay', $reservation->booking_reference))
            ->assertStatus(401);

        $this->actingAs($user, 'web')
            ->postJson(route('reservations.pay', $reservation->booking_reference))
            ->assertStatus(500);

        Http::assertSentCount(3);
        $this->assertSame([PaymentStatus::Failed, PaymentStatus::Failed], $reservation->payments()->reorder('id')->get()->pluck('status')->all());
    }

    public function test_rejects_razorpay_order_below_minimum_100_paise(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill(['total_amount_minor' => 50])->save();

        $this->actingAs($user, 'web')
            ->postJson(route('reservations.pay', $reservation->booking_reference))
            ->assertStatus(422)
            ->assertJson(['message' => 'Minimum payment order amount is 100 paise.']);
    }

    public function test_order_timeout_preserves_the_attempt_and_reconciles_without_a_second_post(): void
    {
        [$reservation, $user] = $this->createPayableReservation();
        $orderId = '';
        $orderAmountMajor = 0.0;
        $postCount = 0;
        $lookupCount = 0;
        Http::fake(function (Request $request) use (&$orderId, &$orderAmountMajor, &$postCount, &$lookupCount) {
            if ($request->method() === 'POST') {
                $postCount++;
                $this->assertSame(0, DB::transactionLevel());
                $orderId = (string) $request['order_id'];
                $orderAmountMajor = (float) $request['order_amount'];
                $this->assertDatabaseHas('reservation_payments', [
                    'gateway_order_id' => 'temp_'.$orderId,
                    'status' => PaymentStatus::Created->value,
                ]);

                return Http::failedConnection();
            }

            $this->assertStringEndsWith('/pg/orders/'.$orderId, $request->url());
            if (++$lookupCount === 1) {
                return Http::response(['message' => 'Order not found'], 404);
            }

            return Http::response([
                'order_id' => $orderId,
                'cf_order_id' => 'cf_ord_after_timeout',
                'payment_session_id' => 'session_after_timeout',
                'order_amount' => $orderAmountMajor,
                'order_currency' => 'INR',
                'order_status' => 'ACTIVE',
            ], 200);
        });

        $url = route('reservations.pay', $reservation->booking_reference);
        $this->actingAs($user, 'web')->postJson($url)->assertStatus(500);

        $attempt = $reservation->payments()->sole();
        $this->assertSame(PaymentStatus::Created, $attempt->status);
        $this->assertSame('temp_'.$orderId, $attempt->gateway_order_id);
        $this->assertSame($orderId, $attempt->metadata['gateway_order_receipt']);

        $this->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('payment');
        $this->postJson($url)->assertOk()->assertJsonPath('order_id', $orderId);

        $this->assertSame(1, $postCount);
        $this->assertSame($orderId, $attempt->fresh()->gateway_order_id);
        $this->assertSame(1, $reservation->payments()->count());
    }

    public function test_an_already_paid_provider_order_is_not_reused_for_checkout(): void
    {
        [$reservation, $user] = $this->createPayableReservation();
        $reservation->payments()->create([
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_already_paid',
            'idempotency_key' => 'idemp_already_paid',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => $reservation->currency_code,
            'status' => PaymentStatus::Pending,
        ]);

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_already_paid' => Http::response([
                'order_id' => 'mln_ord_already_paid',
                'cf_order_id' => 'cf_ord_paid',
                'order_amount' => round($reservation->total_amount_minor / 100, 2),
                'order_currency' => $reservation->currency_code,
                'order_status' => 'PAID',
            ]),
        ]);

        $this->actingAs($user, 'web')->postJson(route('reservations.pay', $reservation->booking_reference))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        Http::assertSentCount(1);
        $this->assertSame(1, $reservation->payments()->count());
    }

    public function test_order_is_linked_for_recovery_when_checkout_expires_during_dispatch(): void
    {
        [$reservation, $user] = $this->createPayableReservation();
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders' => function (Request $request) use ($reservation) {
                $reservation->forceFill(['status' => ReservationStatus::Expired])->save();

                return Http::response([
                    'order_id' => $request['order_id'],
                    'cf_order_id' => 'cf_ord_late_checkout',
                    'payment_session_id' => 'session_late_checkout',
                    'order_amount' => $request['order_amount'],
                    'order_currency' => $request['order_currency'],
                    'order_status' => 'ACTIVE',
                ]);
            },
        ]);

        $this->actingAs($user, 'web')->postJson(route('reservations.pay', $reservation->booking_reference))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reservation');

        $storedOrderId = $reservation->payments()->sole()->gateway_order_id;
        $this->assertStringStartsWith('mln_ord_', (string) $storedOrderId);
        Http::assertSentCount(1);
    }

    public function test_multiple_unresolved_order_records_block_checkout_until_reconciled(): void
    {
        [$reservation, $user] = $this->createPayableReservation();

        foreach (['earlier', 'latest'] as $attempt) {
            $reservation->payments()->create([
                'user_id' => $user->id,
                'gateway' => 'cashfree',
                'gateway_mode' => 'sandbox',
                'gateway_order_id' => 'mln_ord_'.$attempt,
                'idempotency_key' => 'idemp_'.$attempt,
                'amount_minor' => $reservation->total_amount_minor,
                'currency' => $reservation->currency_code,
                'status' => $attempt === 'earlier' ? PaymentStatus::Failed : PaymentStatus::Pending,
            ]);
        }

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_latest' => Http::response([
                'order_id' => 'mln_ord_latest',
                'order_amount' => round($reservation->total_amount_minor / 100, 2),
                'order_currency' => $reservation->currency_code,
                'order_status' => 'ACTIVE',
            ]),
        ]);

        $this->actingAs($user, 'web')->postJson(route('reservations.pay', $reservation->booking_reference))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        Http::assertNothingSent();
        $this->assertSame(2, $reservation->payments()->count());
    }

    /** @return array{Reservation, User} */
    private function createPayableReservation(): array
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();

        return [Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail(), $user];
    }
}
