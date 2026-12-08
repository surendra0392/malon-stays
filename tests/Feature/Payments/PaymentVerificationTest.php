<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Reservations\ReservationLifecycle;
use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class PaymentVerificationTest extends TestCase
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
            'cashfree.client_id' => 'cf_test_verification',
            'cashfree.client_secret' => 'cf_test_verification_secret',
            'cashfree.api_version' => '2026-01-01',
            'malon.payments.live_enabled' => false,
        ]);
    }

    public function test_checkout_rejects_a_different_provider_payment_identity(): void
    {
        [$reservation, $payment] = $this->createCheckout();
        $this->fakeCapturedPayment($payment, returnedPaymentOrderId: 'mln_ord_other_identity');

        $this->verifyCheckout($reservation, $payment)->assertSessionHasErrors('payment');

        $this->assertNull($payment->refresh()->gateway_payment_id);
        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->refresh()->status);
    }

    #[DataProvider('elapsedCheckoutStates')]
    public function test_late_checkout_capture_cannot_take_a_room_rebooked_after_the_hold_elapsed(bool $wasExpired): void
    {
        [$reservation, $payment] = $this->createCheckout();
        $reservation->update(['payment_deadline_at' => now()->subMinute()]);
        if ($wasExpired) {
            app(ReservationLifecycle::class)->expire($reservation);
        }
        $replacement = $this->validReservationPayload($reservation->property, $reservation->roomType, $reservation->check_in_date->toDateString());
        $this->submitReservation($this->createCustomerUser(), $replacement)->assertRedirect();
        $other = Reservation::query()->where('submission_token', $replacement['submission_token'])->firstOrFail();
        $this->fakeCapturedPayment($payment);

        $this->verifyCheckout($reservation, $payment)->assertSessionHas('status', 'Payment received. Your reservation requires manual review.');

        $this->assertSame(ReservationStatus::Expired, $reservation->refresh()->status);
        $this->assertTrue($reservation->requires_refund_review);
        $this->assertSame(ReservationStatus::AwaitingPayment, $other->refresh()->status);
        $this->assertSame(PaymentStatus::Captured, $payment->refresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    /** @return array<string, array{bool}> */
    public static function elapsedCheckoutStates(): array
    {
        return ['awaiting expiry job' => [false], 'already expired' => [true]];
    }

    public function test_checkout_replay_preserves_a_partially_refunded_payment(): void
    {
        [$reservation, $payment] = $this->createCheckout();
        $this->fakeCapturedPayment($payment);
        $this->verifyCheckout($reservation, $payment)->assertRedirect();
        $payment->update(['status' => PaymentStatus::PartiallyRefunded]);

        $this->verifyCheckout($reservation, $payment)->assertRedirect();

        $this->assertSame(PaymentStatus::PartiallyRefunded, $payment->refresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    /** @return array{Reservation, ReservationPayment} */
    private function createCheckout(): array
    {
        $property = $this->createBookableProperty($this->createActiveOwner());
        $roomType = $this->createBookableRoomType($property, maxGuests: 1, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();
        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();
        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_verify_identity',
            'idempotency_key' => 'idemp_verify_identity',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Pending,
        ]);

        return [$reservation, $payment];
    }

    private function fakeCapturedPayment(
        ReservationPayment $payment,
        string $providerPaymentId = 'cf_pay_verified',
        ?string $returnedPaymentOrderId = null,
    ): void {
        $amountMajor = round($payment->amount_minor / 100, 2);
        Http::fake([
            "https://sandbox.cashfree.com/pg/orders/{$payment->gateway_order_id}" => Http::response([
                'order_id' => $payment->gateway_order_id,
                'cf_order_id' => 'cf_ord_'.$payment->id,
                'order_amount' => $amountMajor,
                'order_currency' => $payment->currency,
                'order_status' => 'PAID',
            ]),
            "https://sandbox.cashfree.com/pg/orders/{$payment->gateway_order_id}/payments" => Http::response([
                [
                    'cf_payment_id' => $providerPaymentId,
                    'order_id' => $returnedPaymentOrderId ?? $payment->gateway_order_id,
                    'payment_amount' => $amountMajor,
                    'payment_currency' => $payment->currency,
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ],
            ]),
        ]);
    }

    private function verifyCheckout(Reservation $reservation, ReservationPayment $payment): TestResponse
    {
        return $this->actingAs($reservation->user, 'web')
            ->post(route('reservations.verify-payment', $reservation->booking_reference), [
                'cashfree_order_id' => $payment->gateway_order_id,
            ]);
    }

    public function test_valid_checkout_signature_and_server_capture_confirms_reservation(): void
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
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        $payment = new ReservationPayment;
        $payment->forceFill([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_verify_123',
            'idempotency_key' => 'idemp_verify_123',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ])->save();

        $amountMajor = round($reservation->total_amount_minor / 100, 2);

        // Fake Cashfree Get Order + Get Order Payments server-to-server verification endpoints.
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_verify_123' => Http::response([
                'order_id' => 'mln_ord_verify_123',
                'cf_order_id' => 'cf_ord_verify_123',
                'order_amount' => $amountMajor,
                'order_currency' => 'INR',
                'order_status' => 'PAID',
            ], 200),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_verify_123/payments' => Http::response([
                [
                    'cf_payment_id' => 'cf_pay_capture_456',
                    'order_id' => 'mln_ord_verify_123',
                    'payment_amount' => $amountMajor,
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user, 'web')
            ->post(route('reservations.verify-payment', $reservation->booking_reference), [
                'cashfree_order_id' => 'mln_ord_verify_123',
            ]);

        $response->assertRedirect(route('reservations.show', $reservation->booking_reference));
        $response->assertSessionHas('status', 'Payment successful! Your stay reservation is confirmed.');

        $reservation->refresh();
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);
        $this->assertNotNull($reservation->confirmed_at);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Captured, $payment->status);
        $this->assertSame('cf_pay_capture_456', $payment->gateway_payment_id);
        $this->assertSame('upi', $payment->payment_method);
        $this->assertNotNull($payment->captured_at);
    }

    public function test_invalid_signature_rejects_verification_and_does_not_confirm(): void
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
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ])->save();

        ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_unpaid_fake',
            'idempotency_key' => 'idemp_unpaid_fake',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Pending,
        ]);

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_unpaid_fake' => Http::response([
                'order_id' => 'mln_ord_unpaid_fake',
                'order_amount' => round($reservation->total_amount_minor / 100, 2),
                'order_currency' => 'INR',
                'order_status' => 'ACTIVE',
            ], 200),
            'https://sandbox.cashfree.com/pg/orders/mln_ord_unpaid_fake/payments' => Http::response([], 200),
        ]);

        // Unpaid Cashfree order cannot be confirmed even if forged signature fields are supplied.
        $response = $this->actingAs($user, 'web')
            ->post(route('reservations.verify-payment', $reservation->booking_reference), [
                'cashfree_order_id' => 'mln_ord_unpaid_fake',
                'razorpay_payment_id' => 'pay_fake_456',
                'razorpay_signature' => 'invalid_tampered_signature',
            ]);

        $response->assertSessionHasErrors('payment');

        // Unrecognized/non-Cashfree order ID format is rejected cleanly.
        $this->actingAs($user, 'web')
            ->post(route('reservations.verify-payment', $reservation->booking_reference), [
                'order_id' => 'bad!order#id',
            ])
            ->assertSessionHasErrors(['order_id' => 'Invalid Cashfree order reference format.']);

        $reservation->refresh();
        $this->assertSame(ReservationStatus::AwaitingPayment, $reservation->status);
    }
}
