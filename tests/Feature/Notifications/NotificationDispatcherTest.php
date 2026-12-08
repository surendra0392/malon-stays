<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Actions\Notifications\RecoverInterruptedNotificationDeliveries;
use App\Actions\Reservations\ReservationLifecycle;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Jobs\SendNotificationDeliveryJob;
use App\Models\NotificationDelivery;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Reservations\ReservationFulfillmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class NotificationDispatcherTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    public function test_dispatches_notification_across_configured_channels(): void
    {
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.sms.enabled', false);
        Config::set('malon.notifications.channels.whatsapp.enabled', false);

        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        $deliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: [
                'reservation_code' => 'TIJ-HYD-9988',
                'customer_name' => $customer->name,
                'property_name' => 'Green Valley PG',
                'check_in_date' => '20 Nov 2026',
            ],
            idempotencyKey: 'test_sub_1'
        );

        $this->assertNotEmpty($deliveries);
        $this->assertDatabaseHas('notification_deliveries', [
            'channel' => NotificationChannel::InApp->value,
            'template_code' => 'customer.reservation.submitted.in_app',
        ]);
        $this->assertDatabaseHas('notification_deliveries', [
            'channel' => NotificationChannel::Email->value,
            'template_code' => 'customer.reservation.submitted.email',
        ]);
    }

    public function test_idempotent_deduplication_prevents_duplicate_deliveries(): void
    {
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);

        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        // First dispatch
        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-TEST-1'],
            idempotencyKey: 'dup_key'
        );

        $initialCount = NotificationDelivery::query()->count();

        // Second dispatch with same idempotency key
        $secondDeliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-TEST-1'],
            idempotencyKey: 'dup_key'
        );

        $finalCount = NotificationDelivery::query()->count();

        $this->assertSame($initialCount, $finalCount);
    }

    public function test_global_killswitch_suppresses_all_dispatches(): void
    {
        Config::set('malon.notifications.enabled', false);

        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        $deliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-TEST-KILL'],
            idempotencyKey: 'kill_key'
        );

        $this->assertEmpty($deliveries);
        $this->assertDatabaseMissing('notification_deliveries', [
            'template_code' => 'customer.reservation.submitted.in_app',
        ]);
    }

    public function test_commit_keeps_notification_evidence_when_queue_dispatch_fails_and_recovery_requeues_it(): void
    {
        Config::set('malon.notifications.enabled', true);
        $customer = $this->createCustomer();

        $queueObservations = [];
        Bus::shouldReceive('dispatch')->andReturnUsing(function (SendNotificationDeliveryJob $job) use (&$queueObservations): never {
            $queueObservations[$job->delivery->id] = DB::transactionLevel();

            throw new \RuntimeException('Queue unavailable after business commit');
        });

        DB::transaction(function () use ($customer): void {
            $customer->update(['name' => 'Updated Name In Tx']);

            app(NotificationDispatcher::class)->dispatch(
                eventType: 'reservation.submitted',
                notifiable: $customer,
                variables: ['reservation_code' => 'TIJ-TX-SAFE'],
                idempotencyKey: 'tx_safe_key'
            );
            $this->assertDatabaseHas('notification_deliveries', ['template_code' => 'customer.reservation.submitted.in_app']);
        });

        $this->assertSame('Updated Name In Tx', $customer->fresh()->name);
        $delivery = NotificationDelivery::query()->where('template_code', 'customer.reservation.submitted.in_app')->sole();
        $this->assertSame(1, $queueObservations[$delivery->id] ?? null); // RefreshDatabase's outer transaction.
        $this->assertSame(NotificationDeliveryStatus::Queued, $delivery->status);
        $this->assertSame(0, $delivery->attempts);

        Bus::fake();
        $this->travel(6)->minutes();
        $recovery = app(RecoverInterruptedNotificationDeliveries::class);
        $this->assertGreaterThanOrEqual(1, $recovery->execute()['orphaned_redispatched']);
        Bus::assertDispatchedTimes(SendNotificationDeliveryJob::class, NotificationDelivery::query()->where('status', NotificationDeliveryStatus::Queued)->count());
        Bus::assertDispatched(SendNotificationDeliveryJob::class, fn (SendNotificationDeliveryJob $job): bool => $job->delivery->id === $delivery->id);
        $this->assertSame(0, $recovery->execute()['orphaned_redispatched']);
    }

    public function test_business_rollback_discards_deliveries_and_pending_queue_callbacks(): void
    {
        Config::set('malon.notifications.enabled', true);
        Bus::fake();
        $customer = $this->createCustomer();
        $originalName = $customer->name;

        DB::beginTransaction();
        try {
            $customer->update(['name' => 'Pending Change']);
            app(NotificationDispatcher::class)->dispatch('reservation.submitted', $customer, idempotencySeed: 'rolled-back-event');
            $this->assertDatabaseHas('notification_deliveries', ['notifiable_id' => $customer->id]);
            Bus::assertNothingDispatched();
        } finally {
            DB::rollBack();
        }

        $this->assertSame($originalName, $customer->refresh()->name);
        $this->assertDatabaseMissing('notification_deliveries', ['notifiable_id' => $customer->id]);
        Bus::assertNothingDispatched();
    }

    public function test_real_booking_and_fulfillment_workflows_retain_deliveries_when_queue_fails_and_recover(): void
    {
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', false);
        Config::set('malon.notifications.channels.push.enabled', false);
        Config::set('malon.notifications.channels.web_push.enabled', false);
        Config::set('malon.notifications.channels.sms.enabled', false);
        Config::set('malon.notifications.channels.whatsapp.enabled', false);

        Bus::shouldReceive('dispatch')->andThrow(new \RuntimeException('Queue broker offline'));

        $owner = $this->createPartner('+919800001201');
        $customer = $this->createCustomer('+919800001202');
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, earlyCheckIn: true);
        $room = $this->createActiveRoom($property, $roomType);

        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $this->travelTo(CarbonImmutable::parse($today.' 08:00:00', 'Asia/Kolkata'));
        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::AwaitingPayment,
            'check_in_date' => $today,
            'checkout_date' => CarbonImmutable::parse($today, 'Asia/Kolkata')->addDays(2)->toDateString(),
            'early_check_in_requested' => true,
            'requested_arrival_time' => '07:30:00',
            'quantity' => 1,
            'total_amount_minor' => 240000,
        ]);

        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $customer->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_dur_'.$reservation->id,
            'gateway_payment_id' => 'pay_dur_'.$reservation->id,
            'idempotency_key' => 'idem_dur_'.$reservation->id,
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now(),
            'metadata' => ['method' => 'upi'],
        ]);

        $confirmed = app(ReservationLifecycle::class)->confirmPaid($reservation, $payment);
        $this->assertSame(ReservationStatus::Confirmed, $confirmed->status);

        $confirmed->allocations()->create([
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        $fulfillment = app(ReservationFulfillmentService::class);
        $approvedEarly = $fulfillment->approveEarlyCheckIn($confirmed->fresh(), 'owner', $owner->id, 'Room prepared early.');
        $this->assertNotNull($approvedEarly->early_check_in_approved_at);

        $checkedIn = $fulfillment->confirmCheckIn($approvedEarly->fresh(), 'owner', $owner->id, 'Verified arrival.');
        $this->assertSame(ReservationFulfillmentStatus::CheckedIn, $checkedIn['reservation']->fulfillment_status);

        $cancelledRes = Reservation::factory()->create([
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::Confirmed,
            'confirmed_at' => now(),
            'check_in_date' => CarbonImmutable::parse($today, 'Asia/Kolkata')->addDays(5)->toDateString(),
            'checkout_date' => CarbonImmutable::parse($today, 'Asia/Kolkata')->addDays(7)->toDateString(),
            'total_amount_minor' => 180000,
        ]);
        app(ReservationLifecycle::class)->cancel($customer, $cancelledRes, 'Travel plan updated '.Str::random(4));
        $this->assertSame(ReservationStatus::Cancelled, $cancelledRes->fresh()->status);

        $expectedTemplates = [
            ['notifiable_type' => $customer->getMorphClass(), 'notifiable_id' => $customer->id, 'template_code' => 'customer.reservation.confirmed.in_app', 'related_id' => $confirmed->id],
            ['notifiable_type' => $customer->getMorphClass(), 'notifiable_id' => $customer->id, 'template_code' => 'customer.payment.captured.in_app', 'related_id' => $confirmed->id],
            ['notifiable_type' => $owner->getMorphClass(), 'notifiable_id' => $owner->id, 'template_code' => 'partner.reservation_confirmed.in_app', 'related_id' => $confirmed->id],
            ['notifiable_type' => $owner->getMorphClass(), 'notifiable_id' => $owner->id, 'template_code' => 'partner.payment_confirmed.in_app', 'related_id' => $confirmed->id],
            ['notifiable_type' => $customer->getMorphClass(), 'notifiable_id' => $customer->id, 'template_code' => 'customer.reservation.early_check_in_approved.in_app', 'related_id' => $confirmed->id],
            ['notifiable_type' => $customer->getMorphClass(), 'notifiable_id' => $customer->id, 'template_code' => 'customer.reservation.checked_in.in_app', 'related_id' => $confirmed->id],
            ['notifiable_type' => $customer->getMorphClass(), 'notifiable_id' => $customer->id, 'template_code' => 'customer.reservation.cancelled.in_app', 'related_id' => $cancelledRes->id],
            ['notifiable_type' => $owner->getMorphClass(), 'notifiable_id' => $owner->id, 'template_code' => 'partner.reservation_cancelled.in_app', 'related_id' => $cancelledRes->id],
        ];

        foreach ($expectedTemplates as $row) {
            $this->assertDatabaseHas('notification_deliveries', $row + [
                'status' => NotificationDeliveryStatus::Queued->value,
                'attempts' => 0,
            ]);
        }

        Bus::fake();
        $this->travel(6)->minutes();
        $this->artisan('malon:recover-notification-deliveries')->assertExitCode(0);

        $queuedIds = NotificationDelivery::query()
            ->whereIn('related_id', [$confirmed->id, $cancelledRes->id])
            ->where('status', NotificationDeliveryStatus::Queued->value)
            ->pluck('id')
            ->all();

        $this->assertCount(count($expectedTemplates), $queuedIds);
        foreach ($queuedIds as $queuedId) {
            Bus::assertDispatched(SendNotificationDeliveryJob::class, fn (SendNotificationDeliveryJob $job): bool => $job->delivery->id === $queuedId);
        }
    }
}
