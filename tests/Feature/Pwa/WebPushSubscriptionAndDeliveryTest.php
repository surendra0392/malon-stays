<?php

declare(strict_types=1);

namespace Tests\Feature\Pwa;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Jobs\SendNotificationDeliveryJob;
use App\Models\MobileDevice;
use App\Models\NotificationDelivery;
use App\Models\WebPushSubscription;
use App\Services\Notifications\Channels\EmailNotificationChannel;
use App\Services\Notifications\Channels\InAppDatabaseChannel;
use App\Services\Notifications\Channels\PushNotificationChannel;
use App\Services\Notifications\Channels\SmsGatewayManager;
use App\Services\Notifications\Channels\WebPushChannel;
use App\Services\Notifications\Channels\WhatsAppCloudApiChannel;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\Templates\NotificationTemplateRegistry;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class WebPushSubscriptionAndDeliveryTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    /**
     * @return array{public: string, private: string}
     */
    private function generateP256KeyPair(): array
    {
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        $this->assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);

        $ec = $details['ec'] ?? [];
        $x = str_pad((string) $ec['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad((string) $ec['y'], 32, "\x00", STR_PAD_LEFT);
        $d = str_pad((string) $ec['d'], 32, "\x00", STR_PAD_LEFT);

        return [
            'public' => rtrim(strtr(base64_encode("\x04".$x.$y), '+/', '-_'), '='),
            'private' => rtrim(strtr(base64_encode($d), '+/', '-_'), '='),
        ];
    }

    public function test_web_push_rejects_an_unapproved_provider(): void
    {
        $customer = $this->createCustomer();

        $this->actingAs($customer)->postJson('/notifications/push-subscriptions', [
            'endpoint' => 'https://unapproved.example.test/subscription',
            'keys' => [
                'p256dh' => $this->generateP256KeyPair()['public'],
                'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('endpoint');

        $this->assertDatabaseCount('web_push_subscriptions', 0);
    }

    public function test_unauthenticated_requests_cannot_subscribe_to_web_push(): void
    {
        $payload = [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/guest-sub-1',
            'keys' => [
                'p256dh' => $this->generateP256KeyPair()['public'],
                'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            ],
        ];

        $this->postJson('/notifications/push-subscriptions', $payload)->assertUnauthorized();
        $this->postJson('/owner/notifications/push-subscriptions', $payload)->assertUnauthorized();
        $this->postJson('/admin/notifications/push-subscriptions', $payload)->assertUnauthorized();
    }

    public function test_customer_owner_and_admin_subscriptions_are_isolated_from_mobile_devices(): void
    {
        $customer = $this->createCustomer();
        $owner = $this->createPartner();
        $admin = $this->createAdminUser();

        $customerKeys = $this->generateP256KeyPair();
        $ownerKeys = $this->generateP256KeyPair();
        $adminKeys = $this->generateP256KeyPair();

        $customerEndpoint = 'https://fcm.googleapis.com/fcm/send/customer/sub-1';
        $ownerEndpoint = 'https://fcm.googleapis.com/fcm/send/owner/sub-1';
        $adminEndpoint = 'https://fcm.googleapis.com/fcm/send/admin/sub-1';

        $this->actingAs($customer, 'web')
            ->postJson('/notifications/push-subscriptions', [
                'endpoint' => $customerEndpoint,
                'keys' => [
                    'p256dh' => $customerKeys['public'],
                    'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
                ],
                'content_encoding' => 'aes128gcm',
            ])
            ->assertOk()
            ->assertJson(['subscribed' => true]);

        $this->actingAs($owner, 'owner')
            ->postJson('/owner/notifications/push-subscriptions', [
                'endpoint' => $ownerEndpoint,
                'keys' => [
                    'p256dh' => $ownerKeys['public'],
                    'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
                ],
            ])
            ->assertOk()
            ->assertJson(['subscribed' => true]);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/notifications/push-subscriptions', [
                'endpoint' => $adminEndpoint,
                'keys' => [
                    'p256dh' => $adminKeys['public'],
                    'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
                ],
            ])
            ->assertOk()
            ->assertJson(['subscribed' => true]);

        // Subscriptions remain isolated from native Expo mobile_devices
        $this->assertSame(0, MobileDevice::query()->count());
        $this->assertSame(3, WebPushSubscription::query()->active()->count());

        // Cross-actor delete does not revoke another guard's subscription
        $this->actingAs($owner, 'owner')
            ->deleteJson('/owner/notifications/push-subscriptions', [
                'endpoint' => $customerEndpoint,
            ])
            ->assertOk();

        $this->assertTrue(
            WebPushSubscription::query()
                ->where('endpoint_hash', hash('sha256', $customerEndpoint))
                ->value('is_active')
        );

        // Customer unsubscribing their own endpoint revokes only their subscription
        $this->actingAs($customer, 'web')
            ->deleteJson('/notifications/push-subscriptions', [
                'endpoint' => $customerEndpoint,
            ])
            ->assertOk()
            ->assertJson(['subscribed' => false]);

        $this->assertFalse(
            WebPushSubscription::query()
                ->where('endpoint_hash', hash('sha256', $customerEndpoint))
                ->value('is_active')
        );
    }

    public function test_web_push_channel_encrypts_payload_signs_vapid_jwt_and_revokes_gone_subscriptions(): void
    {
        $vapidKeys = $this->generateP256KeyPair();
        $subscriberKeys = $this->generateP256KeyPair();

        Config::set('malon.notifications.channels.web_push.enabled', true);
        Config::set('malon.notifications.channels.web_push.vapid_public_key', $vapidKeys['public']);
        Config::set('malon.notifications.channels.web_push.vapid_private_key', $vapidKeys['private']);
        Config::set('malon.notifications.channels.web_push.vapid_subject', 'mailto:notifications@malonstays.com');

        $customer = $this->createCustomer();
        $subscription = WebPushSubscription::query()->create([
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'endpoint_hash' => hash('sha256', 'https://updates.push.services.mozilla.com/wpush/v2/test-sub-1'),
            'endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/test-sub-1',
            'public_key' => $subscriberKeys['public'],
            'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'content_encoding' => 'aes128gcm',
            'is_active' => true,
        ]);

        Http::fake([
            'https://updates.push.services.mozilla.com/*' => Http::sequence()
                ->push('', 201)
                ->push('', 410),
        ]);

        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => 'wp_test_'.str()->random(8),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'reservation.confirmed.customer',
            'subject' => 'Booking Confirmed',
            'payload' => [
                'action_url' => '/reservations/1',
                'otp_code' => '999999',
                'secret' => 'do-not-ship',
            ],
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        $channel = new WebPushChannel;
        $sent = $channel->send($delivery, [
            'title' => 'Booking Confirmed',
            'body' => 'Your stay at Green Valley is confirmed.',
            'subject' => 'Booking Confirmed',
            'safe_variables' => [],
        ]);

        $this->assertTrue($sent);

        $delivery->refresh();
        $this->assertEquals(NotificationDeliveryStatus::Accepted, $delivery->status);
        $this->assertSame('web_push', $delivery->provider);

        Http::assertSent(function (ClientRequest $request) use ($vapidKeys): bool {
            $authHeader = $request->header('Authorization')[0] ?? '';
            $encodingHeader = $request->header('Content-Encoding')[0] ?? '';

            return $encodingHeader === 'aes128gcm'
                && str_contains($authHeader, 'vapid t=')
                && str_contains($authHeader, ", k={$vapidKeys['public']}")
                && strlen($request->body()) > 65;
        });

        // Second request simulates 410 Gone from push gateway and revokes subscription
        $secondDelivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => 'wp_test_gone_'.str()->random(8),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'reservation.confirmed.customer',
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        $sentAgain = $channel->send($secondDelivery, [
            'title' => 'Booking Update',
            'body' => 'Update for reservation.',
            'subject' => 'Booking Update',
            'safe_variables' => [],
        ]);

        $this->assertFalse($sentAgain);
        $subscription->refresh();
        $this->assertFalse($subscription->is_active);
        $this->assertNotNull($subscription->revoked_at);
    }

    public function test_send_notification_delivery_job_dispatches_web_push_without_breaking_expo_or_disabled_sms_whatsapp(): void
    {
        $vapidKeys = $this->generateP256KeyPair();
        $subscriberKeys = $this->generateP256KeyPair();

        Config::set('malon.notifications.channels.web_push.enabled', true);
        Config::set('malon.notifications.channels.web_push.vapid_public_key', $vapidKeys['public']);
        Config::set('malon.notifications.channels.web_push.vapid_private_key', $vapidKeys['private']);
        Config::set('malon.notifications.channels.sms.enabled', false);
        Config::set('malon.notifications.channels.whatsapp.enabled', false);

        $customer = $this->createCustomer();
        WebPushSubscription::query()->create([
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/job-test-1'),
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/job-test-1',
            'public_key' => $subscriberKeys['public'],
            'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'content_encoding' => 'aes128gcm',
            'is_active' => true,
        ]);

        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response('', 201),
        ]);

        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => 'wp_job_'.str()->random(8),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'payload' => [
                'customer_name' => $customer->name,
                'booking_reference' => 'TIJ-PWA-001',
                'property_name' => 'Palm Stay',
                'room_type' => 'Private Studio',
                'check_in_date' => '25 Nov 2026',
                'checkout_date' => '27 Nov 2026',
                'amount' => '₹4,500.00',
                'action_url' => '/reservations/1',
            ],
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        $job = new SendNotificationDeliveryJob($delivery);
        $job->handle(
            app(NotificationTemplateRegistry::class),
            app(InAppDatabaseChannel::class),
            app(EmailNotificationChannel::class),
            app(SmsGatewayManager::class),
            app(WhatsAppCloudApiChannel::class),
            app(PushNotificationChannel::class),
            app(WebPushChannel::class),
        );

        $delivery->refresh();
        $this->assertEquals(NotificationDeliveryStatus::Accepted, $delivery->status);
        $this->assertSame('web_push', $delivery->provider);
        $this->assertFalse((bool) config('malon.notifications.channels.sms.enabled'));
        $this->assertFalse((bool) config('malon.notifications.channels.whatsapp.enabled'));
    }

    public function test_simultaneous_expo_and_web_push_keep_independent_outcomes_when_expo_unregistered(): void
    {
        $vapidKeys = $this->generateP256KeyPair();
        $subscriberKeys = $this->generateP256KeyPair();

        Config::set('malon.notifications.channels.push.enabled', true);
        Config::set('malon.notifications.channels.web_push.enabled', true);
        Config::set('malon.notifications.channels.web_push.vapid_public_key', $vapidKeys['public']);
        Config::set('malon.notifications.channels.web_push.vapid_private_key', $vapidKeys['private']);

        $customer = $this->createCustomer();
        $mobileDevice = MobileDevice::query()->create([
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'device_installation_id' => 'device-dual-1',
            'push_token' => 'ExponentPushToken[expiredDualToken]',
            'platform' => 'android',
            'app_version' => '1.0.0',
            'is_active' => true,
        ]);

        WebPushSubscription::query()->create([
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/dual-sub-1'),
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/dual-sub-1',
            'public_key' => $subscriberKeys['public'],
            'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'content_encoding' => 'aes128gcm',
            'is_active' => true,
        ]);

        Http::fake([
            'https://exp.host/--/api/v2/push/send' => Http::response([
                'data' => [['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]],
            ], 200),
            'https://fcm.googleapis.com/*' => Http::response('', 201),
        ]);

        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => 'dual_push_'.str()->random(8),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'payload' => [
                'customer_name' => $customer->name,
                'booking_reference' => 'TIJ-DUAL-001',
                'property_name' => 'Palm Stay',
                'room_type' => 'Private Studio',
                'check_in_date' => '25 Nov 2026',
                'checkout_date' => '27 Nov 2026',
                'amount' => '₹4,500.00',
                'action_url' => '/reservations/1',
            ],
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        (new SendNotificationDeliveryJob($delivery))->handle(
            app(NotificationTemplateRegistry::class),
            app(InAppDatabaseChannel::class),
            app(EmailNotificationChannel::class),
            app(SmsGatewayManager::class),
            app(WhatsAppCloudApiChannel::class),
            app(PushNotificationChannel::class),
            app(WebPushChannel::class),
        );

        $this->assertFalse($mobileDevice->fresh()->is_active);
        $delivery->refresh();
        $this->assertSame(NotificationDeliveryStatus::Accepted, $delivery->status);
        $this->assertSame('web_push', $delivery->provider);
        $this->assertSame(['expo' => 'failed', 'web_push' => 'accepted'], $delivery->metadata['push_channels'] ?? null);
    }

    public function test_web_push_delivers_when_expo_push_config_is_disabled_and_vapid_command_generates_valid_keys(): void
    {
        $exitCode = Artisan::call('malon:generate-vapid-keys', ['--json' => true]);
        $this->assertSame(0, $exitCode);
        /** @var array{VAPID_PUBLIC_KEY: string, VAPID_PRIVATE_KEY: string, VAPID_SUBJECT: string} $generated */
        $generated = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $decodeB64Url = static function (string $value): string {
            $rem = strlen($value) % 4;
            if ($rem > 0) {
                $value .= str_repeat('=', 4 - $rem);
            }

            return base64_decode(strtr($value, '-_', '+/'), true) ?: '';
        };

        $rawPub = $decodeB64Url($generated['VAPID_PUBLIC_KEY']);
        $rawPriv = $decodeB64Url($generated['VAPID_PRIVATE_KEY']);
        $this->assertSame(65, strlen($rawPub));
        $this->assertSame("\x04", $rawPub[0]);
        $this->assertSame(32, strlen($rawPriv));

        $subscriberKeys = $this->generateP256KeyPair();

        Config::set('malon.notifications.channels.push.enabled', false);
        Config::set('malon.notifications.channels.web_push.enabled', true);
        Config::set('malon.notifications.channels.web_push.vapid_public_key', $generated['VAPID_PUBLIC_KEY']);
        Config::set('malon.notifications.channels.web_push.vapid_private_key', $generated['VAPID_PRIVATE_KEY']);

        $customer = $this->createCustomer();
        WebPushSubscription::query()->create([
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/web-only-1'),
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/web-only-1',
            'public_key' => $subscriberKeys['public'],
            'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'content_encoding' => 'aes128gcm',
            'is_active' => true,
        ]);

        $capturedJwt = null;
        Http::fake([
            'https://fcm.googleapis.com/*' => function (ClientRequest $request) use (&$capturedJwt) {
                $authHeader = $request->header('Authorization')[0] ?? '';
                if (preg_match('/vapid t=([^,]+),/', $authHeader, $matches) === 1) {
                    $capturedJwt = $matches[1];
                }

                return Http::response('', 201);
            },
        ]);

        $deliveries = app(NotificationDispatcher::class)->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: [
                'booking_reference' => 'TIJ-WP-ONLY',
                'property_name' => 'Palm Stay',
                'payment_deadline' => '11:45 IST',
                'action_url' => '/reservations/1',
            ],
            idempotencyKey: 'wp_only_dispatch_1',
        );

        $pushDelivery = collect($deliveries)->firstWhere('channel', NotificationChannel::Push);
        $this->assertNotNull($pushDelivery);

        $pushDelivery->refresh();
        $this->assertSame(NotificationDeliveryStatus::Accepted, $pushDelivery->status);
        $this->assertSame('web_push', $pushDelivery->provider);

        // Verify signed VAPID JWT cryptographically against the generated uncompressed P-256 public key
        $this->assertIsString($capturedJwt);
        [$jwtHeader, $jwtPayload, $jwtSig] = explode('.', $capturedJwt);
        $rawSig = $decodeB64Url($jwtSig);
        $this->assertSame(64, strlen($rawSig));

        $r = ltrim(substr($rawSig, 0, 32), "\x00");
        $s = ltrim(substr($rawSig, 32, 32), "\x00");
        if (ord($r[0]) > 0x7F) {
            $r = "\x00".$r;
        }
        if (ord($s[0]) > 0x7F) {
            $s = "\x00".$s;
        }
        $derIntR = "\x02".chr(strlen($r)).$r;
        $derIntS = "\x02".chr(strlen($s)).$s;
        $derSig = "\x30".chr(strlen($derIntR.$derIntS)).$derIntR.$derIntS;

        $spkiDer = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$rawPub;
        $spkiPem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spkiDer), 64, "\n")."-----END PUBLIC KEY-----\n";
        $this->assertSame(1, openssl_verify("{$jwtHeader}.{$jwtPayload}", $derSig, $spkiPem, OPENSSL_ALGO_SHA256));
    }

    public function test_partial_push_retry_retries_only_temporarily_failed_transport_in_both_directions(): void
    {
        $vapidKeys = $this->generateP256KeyPair();
        $subscriberKeys = $this->generateP256KeyPair();

        Config::set('queue.default', 'database');
        Config::set('malon.notifications.channels.push.enabled', true);
        Config::set('malon.notifications.channels.web_push.enabled', true);
        Config::set('malon.notifications.channels.web_push.vapid_public_key', $vapidKeys['public']);
        Config::set('malon.notifications.channels.web_push.vapid_private_key', $vapidKeys['private']);

        $customer = $this->createCustomer();
        MobileDevice::query()->create([
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'device_installation_id' => 'device-retry-iso-1',
            'push_token' => 'ExponentPushToken[retryIsoToken1]',
            'platform' => 'android',
            'app_version' => '1.0.0',
            'is_active' => true,
        ]);

        WebPushSubscription::query()->create([
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/retry-iso-1'),
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/retry-iso-1',
            'public_key' => $subscriberKeys['public'],
            'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'content_encoding' => 'aes128gcm',
            'is_active' => true,
        ]);

        $scenario = 'A';
        $expoHits = 0;
        $webPushHits = 0;
        $expoHitsReverse = 0;
        $webPushHitsReverse = 0;

        Http::fake([
            'https://exp.host/--/api/v2/push/send' => function () use (&$scenario, &$expoHits, &$expoHitsReverse) {
                if ($scenario === 'A') {
                    $expoHits++;

                    return Http::response([
                        'data' => [['id' => 'ticket-retry-expo-1', 'status' => 'ok']],
                    ], 200);
                }

                $expoHitsReverse++;

                return $expoHitsReverse === 1
                    ? Http::response('Expo gateway overloaded', 503)
                    : Http::response(['data' => [['id' => 'ticket-retry-expo-2', 'status' => 'ok']]], 200);
            },
            'https://fcm.googleapis.com/*' => function () use (&$scenario, &$webPushHits, &$webPushHitsReverse) {
                if ($scenario === 'A') {
                    $webPushHits++;

                    return $webPushHits === 1 ? Http::response('Temporarily unavailable', 503) : Http::response('', 201);
                }

                $webPushHitsReverse++;

                return Http::response('', 201);
            },
        ]);

        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => 'retry_wp_iso_'.str()->random(8),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'payload' => [
                'customer_name' => $customer->name,
                'booking_reference' => 'TIJ-RETRY-WP',
                'property_name' => 'Palm Stay',
                'room_type' => 'Private Studio',
                'check_in_date' => '25 Nov 2026',
                'checkout_date' => '27 Nov 2026',
                'amount' => '₹4,500.00',
                'action_url' => '/reservations/1',
            ],
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        $mockQueueJob = \Mockery::mock(Job::class);
        $mockQueueJob->shouldReceive('isDeletedOrReleased')->andReturn(false);
        $mockQueueJob->shouldReceive('release')->twice();

        $runJob = function () use ($delivery, $mockQueueJob): void {
            $job = new SendNotificationDeliveryJob($delivery->fresh());
            $job->setJob($mockQueueJob);
            $job->handle(
                app(NotificationTemplateRegistry::class),
                app(InAppDatabaseChannel::class),
                app(EmailNotificationChannel::class),
                app(SmsGatewayManager::class),
                app(WhatsAppCloudApiChannel::class),
                app(PushNotificationChannel::class),
                app(WebPushChannel::class),
            );
        };

        // Scenario A: Expo succeeds, Web Push 503 -> Retrying; Retry skips Expo and retries only Web Push
        $runJob();
        $delivery->refresh();
        $this->assertSame(NotificationDeliveryStatus::Retrying, $delivery->status);
        $this->assertSame(['expo' => 'accepted', 'web_push' => 'retrying'], $delivery->metadata['push_channels'] ?? null);
        $this->assertSame(1, $expoHits);
        $this->assertSame(1, $webPushHits);

        $runJob();
        $delivery->refresh();
        $this->assertSame(NotificationDeliveryStatus::Accepted, $delivery->status);
        $this->assertSame(['expo' => 'accepted', 'web_push' => 'accepted'], $delivery->metadata['push_channels'] ?? null);
        $this->assertSame(1, $expoHits); // Already accepted Expo MUST NOT be resent
        $this->assertSame(2, $webPushHits);

        // Scenario B (reverse): Web Push succeeds, Expo 503 -> Retrying; Retry skips Web Push and retries only Expo
        $scenario = 'B';

        $delivery2 = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => 'retry_expo_iso_'.str()->random(8),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'payload' => $delivery->payload,
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        $runJob2 = function () use ($delivery2, $mockQueueJob): void {
            $job = new SendNotificationDeliveryJob($delivery2->fresh());
            $job->setJob($mockQueueJob);
            $job->handle(
                app(NotificationTemplateRegistry::class),
                app(InAppDatabaseChannel::class),
                app(EmailNotificationChannel::class),
                app(SmsGatewayManager::class),
                app(WhatsAppCloudApiChannel::class),
                app(PushNotificationChannel::class),
                app(WebPushChannel::class),
            );
        };

        $runJob2();
        $delivery2->refresh();
        $this->assertSame(NotificationDeliveryStatus::Retrying, $delivery2->status);
        $this->assertSame(['expo' => 'retrying', 'web_push' => 'accepted'], $delivery2->metadata['push_channels'] ?? null);
        $this->assertSame(1, $expoHitsReverse);
        $this->assertSame(1, $webPushHitsReverse);

        $runJob2();
        $delivery2->refresh();
        $this->assertSame(NotificationDeliveryStatus::Accepted, $delivery2->status);
        $this->assertSame(['expo' => 'accepted', 'web_push' => 'accepted'], $delivery2->metadata['push_channels'] ?? null);
        $this->assertSame(2, $expoHitsReverse);
        $this->assertSame(1, $webPushHitsReverse); // Already accepted Web Push MUST NOT be resent
    }
}
