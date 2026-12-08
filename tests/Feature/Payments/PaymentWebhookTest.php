<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\PaymentWebhookEvent;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class PaymentWebhookTest extends TestCase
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
            'cashfree.client_id' => 'cf_test_webhook',
            'cashfree.client_secret' => 'cf_test_webhook_secret',
            'cashfree.api_version' => '2026-01-01',
            'malon.payments.live_enabled' => false,
        ]);
    }

    public function test_webhook_requires_signature_and_payload(): void
    {
        $response = $this->postJson(route('webhooks.cashfree'), []);
        $response->assertBadRequest();

        // Retired legacy Razorpay webhook endpoint must always return 410 Gone
        $this->postJson(route('webhooks.razorpay'), [])->assertStatus(410);
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $payload = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [],
        ]);

        $response = $this->call(
            'POST',
            route('webhooks.cashfree'),
            [],
            [],
            [],
            [
                'HTTP_X_WEBHOOK_SIGNATURE' => 'invalid_base64_hmac_signature',
                'HTTP_X_WEBHOOK_TIMESTAMP' => (string) now()->getTimestampMs(),
                'CONTENT_TYPE' => 'application/json',
            ],
            (string) $payload,
        );

        $response->assertBadRequest();
    }

    public function test_unmatched_capture_can_be_replayed_after_the_order_is_available(): void
    {
        $payment = $this->createAwaitingPayment('mln_ord_not_synced_yet');

        $this->deliverCapture('mln_ord_replay', $payment->amount_minor)->assertOk();
        $this->assertDatabaseHas('payment_webhook_events', [
            'gateway_order_id' => 'mln_ord_replay',
            'status' => 'unresolved',
        ]);

        $payment->update(['gateway_order_id' => 'mln_ord_replay']);
        $this->deliverCapture('mln_ord_replay', $payment->amount_minor)->assertOk();

        $this->assertSame(PaymentStatus::Captured, $payment->fresh()->status);
        $this->assertSame(ReservationStatus::Confirmed, $payment->reservation->fresh()->status);
        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_capture_amount_mismatch_cannot_confirm_a_booking(): void
    {
        $payment = $this->createAwaitingPayment('mln_ord_incorrect_amount');

        $this->deliverCapture('mln_ord_incorrect_amount', $payment->amount_minor - 100)->assertUnprocessable();

        $this->assertSame(PaymentStatus::Created, $payment->fresh()->status);
        $this->assertSame(ReservationStatus::AwaitingPayment, $payment->reservation->fresh()->status);
        $this->assertDatabaseHas('payment_webhook_events', ['gateway_order_id' => 'mln_ord_incorrect_amount', 'status' => 'failed']);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
    }

    public function test_later_duplicate_capture_does_not_overwrite_a_refund_state(): void
    {
        $payment = $this->createAwaitingPayment('mln_ord_refund_state');

        $this->deliverCapture('mln_ord_refund_state', $payment->amount_minor)->assertOk();
        $payment->update(['status' => PaymentStatus::PartiallyRefunded]);
        $this->deliverCapture('mln_ord_refund_state', $payment->amount_minor, 'evt_duplicate_capture')->assertOk();

        $this->assertSame(PaymentStatus::PartiallyRefunded, $payment->fresh()->status);
        $this->assertSame(ReservationStatus::Confirmed, $payment->reservation->fresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_reconcile_payment_events_command_replays_unresolved_capture_including_temp_order(): void
    {
        $this->app->forgetInstance(PaymentGateway::class);

        $payment = $this->createAwaitingPayment('mln_ord_placeholder_pending_sync');

        $this->deliverCapture('mln_ord_recovered_cmd', $payment->amount_minor, 'evt_cmd_temp_recover')->assertOk();
        $this->assertDatabaseHas('payment_webhook_events', [
            'gateway_order_id' => 'mln_ord_recovered_cmd',
            'header_idempotency_key' => 'evt_cmd_temp_recover',
            'status' => 'unresolved',
        ]);

        $receipt = 'mln_ord_recovered_cmd';
        $payment->update([
            'gateway_order_id' => 'temp_'.$receipt,
            'metadata' => ['gateway_order_receipt' => $receipt],
        ]);

        $this->artisan('malon:reconcile-payment-events')->assertSuccessful();

        $freshPayment = $payment->fresh();
        $this->assertSame('mln_ord_recovered_cmd', $freshPayment->gateway_order_id);
        $this->assertSame(PaymentStatus::Captured, $freshPayment->status);
        $this->assertSame(ReservationStatus::Confirmed, $payment->reservation->fresh()->status);
        $this->assertDatabaseHas('payment_webhook_events', [
            'gateway_order_id' => 'mln_ord_recovered_cmd',
            'header_idempotency_key' => 'evt_cmd_temp_recover',
            'status' => 'processed',
        ]);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_order_paid_webhook_validates_order_and_confirms_booking_idempotently(): void
    {
        $this->app->forgetInstance(PaymentGateway::class);

        $payment = $this->createAwaitingPayment('mln_ord_paid_hook_1');
        $ts = (string) now()->getTimestampMs();
        $secret = 'cf_test_webhook_secret';

        $tamperedPayload = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => 'mln_ord_paid_hook_1',
                    'order_amount' => round(($payment->amount_minor - 100) / 100, 2),
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_paid_hook_1',
                    'payment_amount' => round(($payment->amount_minor - 100) / 100, 2),
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', route('webhooks.cashfree'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$tamperedPayload, $secret, true)),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'evt_order_paid_bad_amount',
        ], content: $tamperedPayload)->assertUnprocessable();

        $this->assertSame(PaymentStatus::Created, $payment->fresh()->status);
        $this->assertSame(ReservationStatus::AwaitingPayment, $payment->reservation->fresh()->status);

        $validPayload = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => 'mln_ord_paid_hook_1',
                    'order_amount' => round($payment->amount_minor / 100, 2),
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_paid_hook_1',
                    'payment_amount' => round($payment->amount_minor / 100, 2),
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', route('webhooks.cashfree'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$validPayload, $secret, true)),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'evt_order_paid_ok_1',
        ], content: $validPayload)->assertOk();

        $freshPayment = $payment->fresh();
        $this->assertSame(PaymentStatus::Captured, $freshPayment->status);
        $this->assertSame('cf_pay_paid_hook_1', $freshPayment->gateway_payment_id);
        $this->assertSame(ReservationStatus::Confirmed, $payment->reservation->fresh()->status);

        // Duplicate delivery with new idempotency key remains idempotent
        $this->call('POST', route('webhooks.cashfree'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$validPayload, $secret, true)),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'evt_order_paid_ok_dup',
        ], content: $validPayload)->assertOk();
        $this->deliverCapture('mln_ord_paid_hook_1', $payment->amount_minor, 'evt_order_paid_follow_capture', 'cf_pay_paid_hook_1')->assertOk();

        $this->assertSame(PaymentStatus::Captured, $payment->fresh()->status);
        $this->assertSame(ReservationStatus::Confirmed, $payment->reservation->fresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_capture_after_failed_attempt_clears_stale_failure_fields(): void
    {
        $payment = $this->createAwaitingPayment('mln_ord_retry_after_fail');
        $ts = (string) now()->getTimestampMs();

        $failedPayload = json_encode([
            'type' => 'PAYMENT_FAILED_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => 'mln_ord_retry_after_fail',
                    'order_amount' => round($payment->amount_minor / 100, 2),
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_failed_first',
                    'payment_amount' => round($payment->amount_minor / 100, 2),
                    'payment_currency' => 'INR',
                    'payment_status' => 'FAILED',
                    'payment_message' => 'Card declined by issuer',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', route('webhooks.cashfree'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$failedPayload, 'cf_test_webhook_secret', true)),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'evt_failed_first',
        ], content: $failedPayload)->assertOk();

        $failedPayment = $payment->fresh();
        $this->assertSame(PaymentStatus::Failed, $failedPayment->status);
        $this->assertSame('FAILED', $failedPayment->failure_code);
        $this->assertSame('Card declined by issuer', $failedPayment->failure_description);

        $this->deliverCapture('mln_ord_retry_after_fail', $payment->amount_minor, 'evt_capture_retry_ok')->assertOk();

        $recoveredPayment = $payment->fresh();
        $this->assertSame(PaymentStatus::Captured, $recoveredPayment->status);
        $this->assertNull($recoveredPayment->failure_code);
        $this->assertNull($recoveredPayment->failure_description);
        $this->assertSame(ReservationStatus::Confirmed, $payment->reservation->fresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    private function createAwaitingPayment(string $orderId): ReservationPayment
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();
        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        return $reservation->payments()->create([
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'idempotency_key' => 'idemp_'.$orderId,
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);
    }

    private function deliverCapture(string $orderId, int $amount, ?string $eventId = null, ?string $cfPaymentId = null): TestResponse
    {
        $ts = (string) now()->getTimestampMs();
        $amountMajor = round($amount / 100, 2);
        $payload = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => $orderId,
                    'order_amount' => $amountMajor,
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => $cfPaymentId ?? 'cf_pay_'.$orderId,
                    'payment_amount' => $amountMajor,
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        return $this->call('POST', route('webhooks.cashfree'), server: array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$payload, 'cf_test_webhook_secret', true)),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => $eventId,
        ]), content: $payload);
    }

    public function test_webhook_processes_payment_captured_and_deduplicates(): void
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
            'gateway_order_id' => 'mln_ord_hook_111',
            'idempotency_key' => 'idemp_hook_111',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ])->save();

        $ts = (string) now()->getTimestampMs();
        $amountMajor = round($reservation->total_amount_minor / 100, 2);
        $body = [
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => '2026-12-07T10:00:00+05:30',
            'data' => [
                'order' => [
                    'order_id' => 'mln_ord_hook_111',
                    'order_amount' => $amountMajor,
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_hook_999',
                    'payment_amount' => $amountMajor,
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'card',
                ],
            ],
        ];

        $rawBody = (string) json_encode($body, JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $ts.$rawBody, 'cf_test_webhook_secret', true));

        // First delivery: processes successfully.
        $response1 = $this->call(
            'POST',
            route('webhooks.cashfree'),
            [],
            [],
            [],
            [
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
                'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                'HTTP_X_IDEMPOTENCY_KEY' => 'evt_hook_111',
                'CONTENT_TYPE' => 'application/json',
            ],
            $rawBody,
        );

        $response1->assertOk()
            ->assertJson(['status' => 'ok', 'processing_status' => 'success']);

        $reservation->refresh();
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Captured, $payment->status);
        $this->assertSame('cf_pay_hook_999', $payment->gateway_payment_id);
        $this->assertSame('card', $payment->payment_method);

        // Second delivery with identical idempotency key: deduplicated, returns OK.
        $response2 = $this->call(
            'POST',
            route('webhooks.cashfree'),
            [],
            [],
            [],
            [
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
                'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                'HTTP_X_IDEMPOTENCY_KEY' => 'evt_hook_111',
                'CONTENT_TYPE' => 'application/json',
            ],
            $rawBody,
        );

        $response2->assertOk()
            ->assertJson(['status' => 'ok', 'processing_status' => 'ignored']);

        $this->assertSame(1, PaymentWebhookEvent::query()->count());
    }

    public function test_webhook_processes_payment_failed(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $payment = new ReservationPayment;
        $payment->forceFill([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_fail_222',
            'idempotency_key' => 'idemp_fail_222',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ])->save();

        $ts = (string) now()->getTimestampMs();
        $amountMajor = round($reservation->total_amount_minor / 100, 2);
        $body = [
            'type' => 'PAYMENT_FAILED_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => 'mln_ord_fail_222',
                    'order_amount' => $amountMajor,
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_fail_222',
                    'payment_amount' => $amountMajor,
                    'payment_currency' => 'INR',
                    'payment_status' => 'FAILED',
                    'payment_message' => 'Card expired',
                ],
            ],
        ];

        $rawBody = (string) json_encode($body, JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $ts.$rawBody, 'cf_test_webhook_secret', true));

        $this->call(
            'POST',
            route('webhooks.cashfree'),
            [],
            [],
            [],
            [
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
                'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                'HTTP_X_IDEMPOTENCY_KEY' => 'evt_fail_222',
                'CONTENT_TYPE' => 'application/json',
            ],
            $rawBody,
        )->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertSame('Card expired', $payment->failure_description);
    }

    public function test_web_payment_verification_handles_gateway_connection_failure_gracefully(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 50000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        ReservationPayment::forceCreate([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_timeout_502',
            'idempotency_key' => 'idemp_timeout_502',
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        app()->forgetInstance(PaymentGateway::class);

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/*' => function (): never {
                throw new ConnectionException('Cashfree timeout during verify.');
            },
        ]);

        $this->actingAs($user)
            ->post(route('reservations.verify-payment', $reservation), [
                'cashfree_order_id' => 'mln_ord_timeout_502',
            ])
            ->assertRedirect(route('reservations.show', $reservation))
            ->assertSessionHasErrors('payment');
    }
}
