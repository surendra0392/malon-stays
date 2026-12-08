<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Actions\Notifications\RecoverInterruptedNotificationDeliveries;
use App\Actions\Protection\CreateRelocationOffer;
use App\Actions\Protection\ProcessRelocationDecision;
use App\Actions\Reservations\CreateReservation;
use App\Enums\AdminRole;
use App\Enums\CaseCategory;
use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Enums\CustomerKycMethod;
use App\Enums\CustomerKycStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Enums\RelocationStatus;
use App\Exceptions\RetryableNotificationException;
use App\Jobs\SendNotificationDeliveryJob;
use App\Models\CustomerIdentityVerification;
use App\Models\CustomerProtectionCase;
use App\Models\MobileDevice;
use App\Models\NotificationDelivery;
use App\Services\Kyc\CustomerKycOrchestrator;
use App\Services\Notifications\Channels\EmailNotificationChannel;
use App\Services\Notifications\Channels\ExpoReceiptService;
use App\Services\Notifications\Channels\InAppDatabaseChannel;
use App\Services\Notifications\Channels\PushNotificationChannel;
use App\Services\Notifications\Channels\SmsGatewayManager;
use App\Services\Notifications\Templates\NotificationTemplateRegistry;
use App\Services\Notifications\Templates\TemplateDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class NotificationDeliveryHardeningTest extends TestCase
{
    use NotificationTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.push.enabled', true);
        Config::set('malon.notifications.channels.sms.enabled', false);
        Config::set('malon.notifications.channels.whatsapp.enabled', false);
    }

    public function test_apply_outcome_rejects_stale_claim_token(): void
    {
        $user = $this->createCustomer();

        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Email->value,
            'template_code' => 'customer.reservation.submitted.email',
            'recipient_destination' => $user->email,
            'status' => NotificationDeliveryStatus::Sending,
            'claim_token' => 'current-worker-token',
            'claimed_at' => now(),
        ]);

        // Simulate stale worker carrying an old claim token
        $staleCopy = $delivery->replicate();
        $staleCopy->id = $delivery->id;
        $staleCopy->exists = true;
        $staleCopy->activeClaimToken = 'stale-old-worker-token';

        $updated = $staleCopy->applyOutcome([
            'status' => NotificationDeliveryStatus::Failed,
            'error_code' => 'STALE_WORKER_OVERWRITE',
        ]);

        $this->assertFalse($updated);
        $this->assertSame(NotificationDeliveryStatus::Sending, $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->error_code);

        (new SendNotificationDeliveryJob($staleCopy))->failed(new \RuntimeException('Old job exhausted.'));
        $this->assertSame(NotificationDeliveryStatus::Sending, $delivery->fresh()->status);
        $this->assertSame('current-worker-token', $delivery->fresh()->claim_token);

        // Current worker holding matching token succeeds
        $delivery->activeClaimToken = 'current-worker-token';
        $this->assertTrue($delivery->applyOutcome([
            'status' => NotificationDeliveryStatus::Delivered,
            'delivered_at' => now(),
        ]));
        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
    }

    public function test_in_app_insert_requires_a_successful_fenced_delivery_update(): void
    {
        $user = $this->createCustomer();
        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional,
            'channel' => NotificationChannel::InApp,
            'template_code' => 'customer.reservation.submitted.in_app',
            'status' => NotificationDeliveryStatus::Sending,
            'claim_token' => 'current-claim',
        ]);
        $rendered = ['title' => 'Booking update', 'body' => 'Check your booking.'];

        $channel = app(InAppDatabaseChannel::class);
        $delivery->activeClaimToken = 'expired-claim';
        $channel->send($delivery, $rendered);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame(NotificationDeliveryStatus::Sending, $delivery->refresh()->status);

        $delivery->activeClaimToken = 'current-claim';
        $channel->send($delivery, $rendered);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->refresh()->status);
    }

    public function test_recover_interrupted_deliveries_resets_stale_sending_retrying_and_exhausted_rows(): void
    {
        Queue::fake();

        $user = $this->createCustomer();

        $staleSending = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Email->value,
            'template_code' => 'customer.reservation.submitted.email',
            'recipient_destination' => $user->email,
            'status' => NotificationDeliveryStatus::Sending,
            'attempts' => 1,
            'claimed_at' => now()->subMinutes(12),
            'claim_token' => 'dead-worker-claim',
        ]);

        $freshSending = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Email->value,
            'template_code' => 'customer.reservation.submitted.email',
            'recipient_destination' => $user->email,
            'status' => NotificationDeliveryStatus::Sending,
            'attempts' => 1,
            'claimed_at' => now()->subMinute(),
            'claim_token' => 'active-worker-claim',
        ]);

        $dueRetrying = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'recipient_destination' => 'device',
            'status' => NotificationDeliveryStatus::Retrying,
            'attempts' => 1,
            'next_retry_at' => now()->subMinutes(5),
        ]);

        $exhaustedSending = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Email->value,
            'template_code' => 'customer.reservation.submitted.email',
            'recipient_destination' => $user->email,
            'status' => NotificationDeliveryStatus::Sending,
            'attempts' => 3,
            'claimed_at' => now()->subMinutes(15),
            'claim_token' => 'exhausted-claim',
        ]);

        $summary = app(RecoverInterruptedNotificationDeliveries::class)->execute(
            sendingLeaseSeconds: 300,
            orphanedQueueSeconds: 300,
            maxAttempts: 3,
        );

        $this->assertSame(1, $summary['requeued']);
        $this->assertSame(1, $summary['orphaned_redispatched']);
        $this->assertSame(1, $summary['failed']);

        $this->assertSame(NotificationDeliveryStatus::Retrying, $staleSending->fresh()->status);
        $this->assertNull($staleSending->fresh()->claim_token);

        $this->assertSame(NotificationDeliveryStatus::Sending, $freshSending->fresh()->status);
        $this->assertSame('active-worker-claim', $freshSending->fresh()->claim_token);

        $this->assertSame(NotificationDeliveryStatus::Retrying, $dueRetrying->fresh()->status);
        $this->assertTrue($dueRetrying->fresh()->next_retry_at->isFuture());

        $this->assertSame(NotificationDeliveryStatus::Failed, $exhaustedSending->fresh()->status);
        $this->assertSame('WORKER_INTERRUPTED_MAX_ATTEMPTS', $exhaustedSending->fresh()->error_code);

        Queue::assertPushed(SendNotificationDeliveryJob::class, 2);
    }

    public function test_push_channel_redacts_sensitive_variables_and_handles_multi_device_revocation(): void
    {
        $user = $this->createCustomer();

        $healthyDevice = MobileDevice::query()->create([
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'device_installation_id' => 'inst-healthy-1',
            'push_token' => 'ExponentPushToken[HealthyDeviceToken1]',
            'platform' => 'android',
            'is_active' => true,
        ]);

        $deadDevice = MobileDevice::query()->create([
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'device_installation_id' => 'inst-dead-2',
            'push_token' => 'ExponentPushToken[DeadDeviceToken2]',
            'platform' => 'ios',
            'is_active' => true,
        ]);

        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => [
                'booking_reference' => 'TIJ-PUSH-1',
                'action_url' => 'https://malonstays.com/reservations/TIJ-PUSH-1',
                'reason' => 'Sensitive medical cancellation reason',
                'resolution_summary' => 'Private admin settlement details',
                'customer_name' => 'Secret Full Name',
                'token' => 'secret-bearer-token',
            ],
        ]);

        $capturedPayload = [];
        Http::fake([
            'https://exp.host/--/api/v2/push/send' => function ($request) use (&$capturedPayload) {
                $capturedPayload = $request->data();

                return Http::response([
                    'data' => [
                        ['status' => 'ok', 'id' => 'ticket-healthy-1'],
                        ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']],
                    ],
                ], 200);
            },
        ]);

        $channel = new PushNotificationChannel;
        $channel->send($delivery, [
            'title' => 'Stay Confirmed',
            'body' => 'Reservation confirmed.',
            'subject' => 'Stay Confirmed',
            'safe_variables' => [
                'booking_reference' => 'TIJ-PUSH-1',
                'reason' => 'Sensitive medical cancellation reason',
                'resolution_summary' => 'Private admin settlement details',
                'customer_name' => 'Secret Full Name',
                'token' => 'secret-bearer-token',
            ],
        ]);

        // Assert sensitive keys were stripped while allowlisted routing metadata remained
        $firstMessage = $capturedPayload[0] ?? [];
        $this->assertSame('TIJ-PUSH-1', $firstMessage['data']['booking_reference'] ?? null);
        $this->assertArrayNotHasKey('reason', $firstMessage['data'] ?? []);
        $this->assertArrayNotHasKey('resolution_summary', $firstMessage['data'] ?? []);
        $this->assertArrayNotHasKey('customer_name', $firstMessage['data'] ?? []);
        $this->assertArrayNotHasKey('token', $firstMessage['data'] ?? []);

        // Healthy device stays active, unregistered device is deactivated, delivery is Accepted
        $this->assertTrue($healthyDevice->fresh()->is_active);
        $this->assertFalse($deadDevice->fresh()->is_active);

        $delivery->refresh();
        $this->assertSame(NotificationDeliveryStatus::Accepted, $delivery->status);
        $this->assertSame('ticket-healthy-1', $delivery->provider_message_id);
        $this->assertSame($healthyDevice->id, $delivery->metadata['expo_tickets']['ticket-healthy-1'] ?? null);
    }

    public function test_expo_receipt_service_revokes_only_matching_device_among_multiple_tickets(): void
    {
        $user = $this->createCustomer();

        $deviceA = MobileDevice::query()->create([
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'device_installation_id' => 'inst-a',
            'push_token' => 'ExponentPushToken[TokenDeviceA]',
            'platform' => 'android',
            'is_active' => true,
        ]);

        $deviceB = MobileDevice::query()->create([
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'device_installation_id' => 'inst-b',
            'push_token' => 'ExponentPushToken[TokenDeviceB]',
            'platform' => 'ios',
            'is_active' => true,
        ]);

        $delivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'status' => NotificationDeliveryStatus::Accepted,
            'provider' => 'expo',
            'provider_message_id' => 'ticket-a',
            'metadata' => [
                'expo_tickets' => [
                    'ticket-a' => $deviceA->id,
                    'ticket-b' => $deviceB->id,
                ],
            ],
        ]);

        Http::fake([
            'https://exp.host/--/api/v2/push/getReceipts' => Http::response([
                'data' => [
                    'ticket-a' => ['status' => 'ok'],
                    'ticket-b' => [
                        'status' => 'error',
                        'message' => 'Device not registered',
                        'details' => ['error' => 'DeviceNotRegistered'],
                    ],
                ],
            ], 200),
        ]);

        $processed = app(ExpoReceiptService::class)->pollReceipts();

        $this->assertSame(1, $processed);
        $this->assertTrue($deviceA->fresh()->is_active);
        $this->assertFalse($deviceB->fresh()->is_active);
        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
    }

    public function test_transient_failures_throw_retryable_exception_for_push_email_and_sms(): void
    {
        $user = $this->createCustomer('+919876543219');

        MobileDevice::query()->create([
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'device_installation_id' => 'inst-retry-1',
            'push_token' => 'ExponentPushToken[RetryPushToken1]',
            'platform' => 'android',
            'is_active' => true,
        ]);

        $pushDelivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Push->value,
            'template_code' => 'customer.reservation.confirmed.push',
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        Http::fake([
            'https://exp.host/--/api/v2/push/send' => Http::response(['error' => 'rate limited'], 429, ['Retry-After' => '30']),
        ]);

        try {
            (new PushNotificationChannel)->send($pushDelivery, [
                'title' => 'T',
                'body' => 'B',
                'subject' => 'T',
                'safe_variables' => [],
            ], true);
            $this->fail('Expected RetryableNotificationException on Expo HTTP 429.');
        } catch (RetryableNotificationException $e) {
            $this->assertSame('EXPO_PUSH_HTTP_429', $e->errorCode);
            $this->assertSame(30, $e->retryAfterSeconds);
        }

        // Email transient error -> RetryableNotificationException
        $emailDelivery = NotificationDelivery::query()->create([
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

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('421 4.3.2 Connection timed out temporarily'));

        $thrownEmail = false;
        try {
            (new EmailNotificationChannel)->send($emailDelivery, [
                'title' => 'T',
                'body' => 'B',
                'subject' => 'T',
                'safe_variables' => [],
            ], true);
        } catch (RetryableNotificationException) {
            $thrownEmail = true;
        }
        $this->assertTrue($thrownEmail);

        // SMS transient HTTP 503 -> RetryableNotificationException
        Config::set('malon.notifications.channels.sms.enabled', true);
        Config::set('malon.notifications.channels.sms.mode', 'live');
        Config::set('malon.notifications.channels.sms.auth_key', 'msg91-test-key');

        $smsDelivery = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'category' => NotificationCategory::EssentialTransactional->value,
            'channel' => NotificationChannel::Sms->value,
            'template_code' => 'customer.auth.otp.sms',
            'recipient_destination' => '+919876543219',
            'status' => NotificationDeliveryStatus::Queued,
        ]);

        Http::fake([
            'https://control.msg91.com/api/v5/flow/' => Http::response(['message' => 'Service Unavailable'], 503),
        ]);

        $template = new TemplateDefinition(
            code: 'customer.auth.otp.sms',
            eventType: 'auth.otp',
            channel: NotificationChannel::Sms,
            category: NotificationCategory::EssentialTransactional,
            title: 'OTP',
            bodyTemplate: 'Code {{otp_code}}',
            dltTemplateId: 'DLT123456',
        );

        $thrownSms = false;
        try {
            (new SmsGatewayManager)->send($smsDelivery, $template, [
                'title' => 'OTP',
                'body' => 'Code 123456',
                'subject' => null,
                'safe_variables' => ['otp_code' => '123456'],
            ], true);
        } catch (RetryableNotificationException) {
            $thrownSms = true;
        }
        $this->assertTrue($thrownSms);
    }

    public function test_relocation_offer_and_kyc_push_templates_dispatch_safely(): void
    {
        $registry = app(NotificationTemplateRegistry::class);
        foreach (['kyc.completed', 'kyc.failed', 'kyc.reverification_requested', 'kyc.revoked'] as $eventType) {
            $template = $registry->findForEventAndChannel($eventType, NotificationChannel::Push);
            $this->assertNotNull($template, "Expected push template registered for {$eventType}");
        }

        // Verify relocation offer dispatches customer & partner alerts inside afterCommit
        $customer = $this->createCustomer();
        $sourceOwner = $this->createPartner('+919811112222');
        $destOwner = $this->createPartner('+919811113333');
        $admin = $this->createAdminUser(AdminRole::SuperAdmin->value);

        $sourceProperty = $this->createBookableProperty($sourceOwner);
        $sourceRoomType = $this->createBookableRoomType($sourceProperty);
        $this->createRoom($sourceProperty, $sourceRoomType, '101');

        $destProperty = $this->createBookableProperty($destOwner);
        $destRoomType = $this->createBookableRoomType($destProperty);
        $this->createRoom($destProperty, $destRoomType, '201');

        $payload = $this->validReservationPayload($sourceProperty, $sourceRoomType);
        $reservation = app(CreateReservation::class)->execute($customer, $payload);
        $this->createCapturedPayment($reservation);
        $reservation = $this->confirmAndPayReservation($reservation);

        $case = CustomerProtectionCase::query()->create([
            'case_reference' => 'CASE-CG09-REL-1',
            'reservation_id' => $reservation->id,
            'user_id' => $customer->id,
            'property_id' => $sourceProperty->id,
            'owner_id' => $sourceOwner->id,
            'category' => CaseCategory::PropertyUnavailable->value,
            'status' => CaseStatus::Acknowledged->value,
            'priority' => CasePriority::High->value,
            'sla_due_at' => now()->addHours(12),
            'description' => 'Testing relocation offer notification reliability.',
        ]);

        Queue::fake();

        $relocation = app(CreateRelocationOffer::class)->execute($reservation, $admin, [
            'destination_property_id' => $destProperty->id,
            'destination_room_type_id' => $destRoomType->id,
            'destination_owner_accepted' => true,
        ], $case);

        $this->assertDatabaseHas('notification_deliveries', [
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'channel' => NotificationChannel::InApp->value,
        ]);

        // Accept relocation
        app(ProcessRelocationDecision::class)->execute($relocation, $customer, 'accepted');

        $this->assertSame(RelocationStatus::Accepted, $relocation->fresh()->status);
        $this->assertDatabaseHas('notification_deliveries', [
            'notifiable_type' => $destOwner->getMorphClass(),
            'notifiable_id' => $destOwner->id,
            'channel' => NotificationChannel::InApp->value,
        ]);

        // Verify KYC orchestrator fallback URL renders and creates delivery record
        $verification = new CustomerIdentityVerification;
        $verification->forceFill([
            'user_id' => $customer->id,
            'verification_reference' => 'KYC-CG09-1',
            'provider' => 'sandbox',
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'status' => CustomerKycStatus::Verified->value,
        ])->save();

        $orchestrator = app(CustomerKycOrchestrator::class);
        $reflection = new \ReflectionMethod($orchestrator, 'dispatchNotification');
        $reflection->setAccessible(true);
        $reflection->invoke($orchestrator, $customer, 'kyc.completed', $verification, [
            'customer_name' => $customer->name,
            'verification_reference' => 'KYC-CG09-1',
            'document_type' => 'Aadhaar (DigiLocker)',
        ], 'kyc_seed_1');

        $this->assertDatabaseHas('notification_deliveries', [
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'template_code' => 'kyc.completed.in_app',
            'related_reference' => 'KYC-CG09-1',
        ]);
    }

    public function test_well_known_app_link_endpoints_fail_closed_when_unconfigured_and_serve_valid_json_when_configured(): void
    {
        Config::set('malon.app_links.apple_app_id', '');
        Config::set('malon.app_links.android_sha256_fingerprints', []);

        $this->getJson('/.well-known/apple-app-site-association')->assertStatus(404);
        $this->getJson('/.well-known/assetlinks.json')->assertStatus(404);

        Config::set('malon.app_links.apple_app_id', 'ABCDE12345.com.malonstays.app');
        Config::set('malon.app_links.android_package', 'com.malonstays.app');
        Config::set('malon.app_links.android_sha256_fingerprints', ['AA:BB:CC:DD']);

        $this->getJson('/.well-known/apple-app-site-association')
            ->assertOk()
            ->assertJsonPath('applinks.details.0.appIDs.0', 'ABCDE12345.com.malonstays.app');

        $this->getJson('/.well-known/assetlinks.json')
            ->assertOk()
            ->assertJsonPath('0.target.package_name', 'com.malonstays.app')
            ->assertJsonPath('0.target.sha256_cert_fingerprints.0', 'AA:BB:CC:DD');
    }

    public function test_admin_can_retry_stale_sending_or_orphaned_queued_delivery_without_incrementing_attempts(): void
    {
        Queue::fake();

        $admin = $this->createAdminUser();
        $customer = $this->createCustomer();

        $staleSending = NotificationDelivery::query()->create([
            'event_id' => (string) str()->uuid(),
            'idempotency_key' => (string) str()->uuid(),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'channel' => NotificationChannel::Email,
            'category' => NotificationCategory::EssentialTransactional,
            'template_code' => 'customer.reservation.submitted.email',
            'recipient_destination' => $customer->email,
            'status' => NotificationDeliveryStatus::Sending,
            'attempts' => 1,
            'claimed_at' => now()->subMinutes(10),
            'claim_token' => 'stale-token',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.notifications.show', $staleSending))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('admin/notifications/show')->where('canRetry', true));
        $this->post(route('admin.notifications.retry', $staleSending))->assertRedirect();

        $fresh = $staleSending->fresh();
        $this->assertSame(NotificationDeliveryStatus::Queued, $fresh->status);
        $this->assertSame(0, (int) $fresh->attempts);
        $this->assertNull($fresh->claim_token);
        $this->get(route('admin.notifications.show', $staleSending))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('canRetry', false));

        Queue::assertPushed(SendNotificationDeliveryJob::class, 1);
    }
}
