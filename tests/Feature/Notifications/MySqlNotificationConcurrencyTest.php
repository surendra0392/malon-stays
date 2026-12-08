<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Actions\Notifications\RecoverInterruptedNotificationDeliveries;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Jobs\SendNotificationDeliveryJob;
use App\Models\MobileDevice;
use App\Models\NotificationDelivery;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class MySqlNotificationConcurrencyTest extends TestCase
{
    use NotificationTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql'
            || ! str_ends_with((string) DB::getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires an isolated MySQL database ending in _test.');
        }

        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.push.enabled', true);
    }

    private function withSecondaryConnection(): string
    {
        $connName = 'mysql_notify_conc_conn';
        Config::set(
            'database.connections.'.$connName,
            Config::get('database.connections.'.DB::getDefaultConnection()),
        );

        return $connName;
    }

    public function test_mysql_notification_visibility_and_queue_failure_follow_the_business_commit(): void
    {
        config([
            'malon.notifications.channels.email.enabled' => false,
            'malon.notifications.channels.push.enabled' => false,
            'malon.notifications.channels.web_push.enabled' => false,
            'malon.notifications.channels.sms.enabled' => false,
            'malon.notifications.channels.whatsapp.enabled' => false,
        ]);
        $customer = $this->createCustomer('+919'.random_int(100000000, 999999999));
        $observer = DB::connection($this->withSecondaryConnection());
        $deliveryId = null;
        $queueObservations = [];

        Bus::shouldReceive('dispatch')->andReturnUsing(function (SendNotificationDeliveryJob $job) use ($observer, &$queueObservations): never {
            $queueObservations[] = [
                DB::transactionLevel(),
                $observer->table('notification_deliveries')->where('id', $job->delivery->id)->exists(),
            ];

            throw new \RuntimeException('Queue unavailable immediately after commit');
        });

        DB::transaction(function () use ($customer, $observer, &$deliveryId): void {
            $customer->update(['name' => 'Committed Customer']);
            $deliveries = app(NotificationDispatcher::class)->dispatch('reservation.submitted', $customer, idempotencySeed: 'mysql-durable-'.Str::uuid());
            $deliveryId = collect($deliveries)->firstWhere('channel', NotificationChannel::InApp)->id;
            $this->assertFalse($observer->table('notification_deliveries')->where('id', $deliveryId)->exists());
            $this->assertNotSame('Committed Customer', $observer->table('users')->where('id', $customer->id)->value('name'));
        });

        $this->assertSame([[0, true]], $queueObservations);
        $this->assertSame('Committed Customer', $customer->refresh()->name);
        $this->assertDatabaseHas('notification_deliveries', ['id' => $deliveryId, 'status' => 'queued', 'attempts' => 0]);
    }

    public function test_mysql_device_uniqueness_constraints_enforce_single_active_installation_and_token(): void
    {
        $customer = $this->createCustomer('+919'.random_int(100000000, 999999999));
        $owner = $this->createPartner('+919'.random_int(100000000, 999999999));
        $installation = (string) Str::uuid();
        $tokenHash = hash('sha256', (string) Str::uuid());
        $binding = [
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'device_installation_id' => $installation,
            'platform' => 'ios',
            'is_active' => true,
            'push_token_hash' => $tokenHash,
        ];
        $devices = DB::table('mobile_devices');
        $current = $devices->insertGetId($binding + ['last_used_at' => now()]);

        // Duplicate (installation, account) violates mobile_devices_unique_installation_account
        $duplicateAccountRejected = false;
        try {
            $devices->insert($binding + ['last_used_at' => now()->subMinute()]);
        } catch (QueryException) {
            $duplicateAccountRejected = true;
        }
        $this->assertTrue($duplicateAccountRejected);

        // Second active account claiming same installation violates mobile_devices_active_installation_unique
        $duplicateActiveInstallRejected = false;
        try {
            $devices->insert(array_replace($binding, [
                'notifiable_type' => $owner->getMorphClass(),
                'notifiable_id' => $owner->id,
                'push_token_hash' => hash('sha256', (string) Str::uuid()),
            ]));
        } catch (QueryException) {
            $duplicateActiveInstallRejected = true;
        }
        $this->assertTrue($duplicateActiveInstallRejected);

        // Second active installation claiming same push token violates mobile_devices_active_push_token_unique
        $duplicateActiveTokenRejected = false;
        try {
            $devices->insert(array_replace($binding, [
                'device_installation_id' => (string) Str::uuid(),
            ]));
        } catch (QueryException) {
            $duplicateActiveTokenRejected = true;
        }
        $this->assertTrue($duplicateActiveTokenRejected);

        // Once original device is revoked (is_active = false), virtual generated keys become NULL so a new owner can activate cleanly
        $devices->where('id', $current)->update(['is_active' => false, 'revoked_at' => now()]);
        $newActiveId = $devices->insertGetId(array_replace($binding, [
            'notifiable_type' => $owner->getMorphClass(),
            'notifiable_id' => $owner->id,
            'last_used_at' => now(),
        ]));

        $this->assertDatabaseHas('mobile_devices', ['id' => $current, 'is_active' => false]);
        $this->assertDatabaseHas('mobile_devices', ['id' => $newActiveId, 'is_active' => true]);
    }

    public function test_mysql_single_winner_claim_token_and_stale_worker_fence(): void
    {
        $user = $this->createCustomer('+919'.random_int(100000000, 999999999));

        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Email->value,
            'template_code' => 'customer.reservation.submitted.email',
            'recipient_destination' => $user->email,
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        $tokenWorkerA = 'worker-a-uuid';
        $claimedA = NotificationDelivery::query()
            ->where('id', $delivery->id)
            ->whereIn('status', [
                NotificationDeliveryStatus::Queued->value,
                NotificationDeliveryStatus::Retrying->value,
            ])
            ->update([
                'status' => NotificationDeliveryStatus::Sending->value,
                'attempts' => 1,
                'claimed_at' => now(),
                'claim_token' => $tokenWorkerA,
            ]);

        $secondaryConn = $this->withSecondaryConnection();
        $claimedB = DB::connection($secondaryConn)
            ->table('notification_deliveries')
            ->where('id', $delivery->id)
            ->whereIn('status', [
                NotificationDeliveryStatus::Queued->value,
                NotificationDeliveryStatus::Retrying->value,
            ])
            ->update([
                'status' => NotificationDeliveryStatus::Sending->value,
                'attempts' => 2,
                'claimed_at' => now(),
                'claim_token' => 'worker-b-uuid',
            ]);

        $this->assertSame(1, $claimedA);
        $this->assertSame(0, $claimedB);

        // Simulate stale worker B attempting to overwrite worker A's active lease
        $staleModel = $delivery->fresh();
        $staleModel->activeClaimToken = 'worker-b-uuid';
        $this->assertFalse($staleModel->applyOutcome([
            'status' => NotificationDeliveryStatus::Failed,
            'error_code' => 'SHOULD_NOT_OVERWRITE',
        ]));

        // Worker A completes legitimately
        $freshA = $delivery->fresh();
        $freshA->activeClaimToken = $tokenWorkerA;
        $this->assertTrue($freshA->applyOutcome([
            'status' => NotificationDeliveryStatus::Delivered,
            'delivered_at' => now(),
        ]));
        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
    }

    public function test_mysql_recovery_and_mobile_device_reassignment_remain_consistent(): void
    {
        Queue::fake();

        $customer = $this->createCustomer('+919'.random_int(100000000, 999999999));
        $owner = $this->createPartner('+919'.random_int(100000000, 999999999));
        $installationId = 'shared-device-mysql-'.Str::lower(Str::random(8));

        // Register installation on owner first, then reassign to customer on same device installation ID
        $ownerToken = $owner->createToken('partner-app')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->postJson('/api/v1/owner/devices/register', [
                'device_installation_id' => $installationId,
                'push_token' => 'ExponentPushToken[SharedTokenMySql'.Str::random(8).']',
                'platform' => 'android',
            ])
            ->assertOk();

        $customerToken = $customer->createToken('customer-app')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$customerToken)
            ->postJson('/api/v1/customer/devices/register', [
                'device_installation_id' => $installationId,
                'push_token' => 'ExponentPushToken[SharedTokenMySql'.Str::random(8).']',
                'platform' => 'android',
            ])
            ->assertOk();

        $activeBindings = MobileDevice::query()
            ->where('device_installation_id', $installationId)
            ->where('is_active', true)
            ->get();

        $this->assertCount(1, $activeBindings);
        $this->assertSame($customer->getMorphClass(), $activeBindings->first()->notifiable_type);
        $this->assertSame($customer->id, $activeBindings->first()->notifiable_id);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->deleteJson('/api/v1/owner/devices/unregister', ['device_installation_id' => $installationId])
            ->assertOk();
        $this->assertDatabaseHas('mobile_devices', ['id' => $activeBindings->first()->id, 'is_active' => true]);

        $beforeCount = NotificationDelivery::query()
            ->where('status', NotificationDeliveryStatus::Sending->value)
            ->count();

        // Concurrent recovery idempotency check
        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'status' => NotificationDeliveryStatus::Sending,
            'attempts' => 1,
            'claimed_at' => now()->subMinutes(10),
            'claim_token' => 'abandoned-lease-'.Str::random(6),
        ]);

        $firstRecovery = app(RecoverInterruptedNotificationDeliveries::class)->execute(5, 3);
        $secondRecovery = app(RecoverInterruptedNotificationDeliveries::class)->execute(5, 3);

        $this->assertSame($beforeCount + 1, $firstRecovery['requeued']);
        $this->assertSame(0, $secondRecovery['requeued']);
        $this->assertSame(NotificationDeliveryStatus::Retrying, $delivery->fresh()->status);

        $this->assertCount(1, Queue::pushed(
            SendNotificationDeliveryJob::class,
            fn (SendNotificationDeliveryJob $job): bool => $job->delivery->id === $delivery->id,
        ));
    }

    public function test_mysql_dispatcher_idempotency_and_delivered_unread_count_accuracy(): void
    {
        $customer = $this->createCustomer('+919'.random_int(100000000, 999999999));
        $dispatcher = app(NotificationDispatcher::class);
        $idemKey = 'mysql_idem_'.Str::lower(Str::random(8));

        $variables = [
            'customer_name' => $customer->name,
            'booking_reference' => 'TIJ-MYS-1',
            'property_name' => 'MalonStays Residency',
            'room_type' => 'Shared Standard',
            'check_in_date' => '2026-12-10',
            'checkout_date' => '2026-12-11',
            'amount' => '₹1,000',
            'payment_deadline' => '15 minutes',
            'action_url' => 'https://malonstays.com/reservations/TIJ-MYS-1',
        ];

        $first = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $variables,
            idempotencyKey: $idemKey,
        );

        $second = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $variables,
            idempotencyKey: $idemKey,
        );

        $this->assertNotEmpty($first);
        $this->assertCount(count($first), $second);

        // Create one Queued push delivery that must NOT inflate unread count
        NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::InApp->value,
            'template_code' => 'customer.reservation.submitted.in_app',
            'status' => NotificationDeliveryStatus::Queued,
            'subject' => 'Not delivered yet',
        ]);

        $token = $customer->createToken('customer-unread')->plainTextToken;
        $unreadRes = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/customer/notifications/unread-count')
            ->assertOk();

        $this->assertSame(1, $unreadRes->json('data.unread_count'));
    }

    public function test_mysql_notification_webhook_unique_constraint_prevents_concurrent_duplicate_processing(): void
    {
        $provider = 'msg91';
        $eventId = 'mysql_dup_evt_'.Str::lower(Str::random(10));

        $secondary = DB::connection($this->withSecondaryConnection());

        DB::table('notification_webhook_events')->insert([
            'provider' => $provider,
            'provider_event_id' => $eventId,
            'provider_message_id' => 'req_'.$eventId,
            'event_type' => 'delivered',
            'payload' => json_encode(['requestId' => 'req_'.$eventId, 'status' => 'delivered'], JSON_THROW_ON_ERROR),
            'processed' => true,
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $duplicateRejected = false;
        try {
            $secondary->table('notification_webhook_events')->insert([
                'provider' => $provider,
                'provider_event_id' => $eventId,
                'provider_message_id' => 'req_'.$eventId,
                'event_type' => 'delivered',
                'payload' => json_encode(['requestId' => 'req_'.$eventId, 'status' => 'delivered'], JSON_THROW_ON_ERROR),
                'processed' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            $duplicateRejected = true;
            $this->assertSame('23000', $e->getCode());
        }

        $this->assertTrue($duplicateRejected, 'Expected MySQL unique constraint nwe_provider_event_unique to reject duplicate webhook row.');
        $this->assertSame(
            1,
            DB::table('notification_webhook_events')
                ->where('provider', $provider)
                ->where('provider_event_id', $eventId)
                ->count()
        );
    }
}
