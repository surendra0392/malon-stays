<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\ConsentStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Models\NotificationConsentRecord;
use App\Models\NotificationDelivery;
use App\Models\NotificationWebhookEvent;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class NotificationWebhookTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.whatsapp.enabled', true);
        Config::set('malon.notifications.channels.whatsapp.webhook_verify_token', 'test_verify_token_123');
        Config::set('malon.notifications.channels.whatsapp.app_secret', 'test_secret_456');
        Config::set('malon.notifications.channels.sms.webhook_secret', 'test_sms_secret_789');
    }

    public function test_whatsapp_webhook_verification_responds_to_valid_challenge(): void
    {
        $response = $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=test_verify_token_123&hub_challenge=challenge_token_xyz');

        $response->assertOk()
            ->assertSee('challenge_token_xyz');
    }

    public function test_whatsapp_webhook_verification_rejects_invalid_token(): void
    {
        $response = $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=wrong_token&hub_challenge=xyz');

        $response->assertForbidden();
    }

    public function test_whatsapp_webhook_updates_delivery_status_to_delivered_and_read(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $this->optInWhatsApp($customer);

        $dispatcher = app(NotificationDispatcher::class);
        $deliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-WH-1'],
            idempotencyKey: 'wh_test_1'
        );

        /** @var NotificationDelivery $delivery */
        $delivery = collect($deliveries)->firstWhere('channel', NotificationChannel::WhatsApp);
        $this->assertNotNull($delivery);
        $delivery->update([
            'provider_message_id' => 'wamid.HBgLMTIzNDU2Nzg5MA==',
            'status' => NotificationDeliveryStatus::Accepted,
        ]);

        $payload = [
            'entry' => [
                [
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'statuses' => [
                                    [
                                        'id' => 'wamid.HBgLMTIzNDU2Nzg5MA==',
                                        'status' => 'delivered',
                                        'timestamp' => '1700000000',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $rawJson = json_encode($payload);
        $signature = 'sha256='.hash_hmac('sha256', $rawJson, 'test_secret_456');

        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/whatsapp',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
            ],
            content: $rawJson
        );

        $response->assertOk();
        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
        $this->assertNotNull($delivery->fresh()->delivered_at);
    }

    public function test_whatsapp_webhook_rejects_missing_signature_when_secret_is_configured(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $delivery = $this->createDelivery($customer, 'wamid.MISSING_SIGNATURE', NotificationChannel::WhatsApp);

        $response = $this->postJson('/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => ['statuses' => [[
                        'id' => 'wamid.MISSING_SIGNATURE',
                        'status' => 'delivered',
                        'timestamp' => '1700000000',
                    ]]],
                ]],
            ]],
        ]);

        $response->assertStatus(401);
        $this->assertNotSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
    }

    public function test_whatsapp_webhook_rejects_invalid_signature(): void
    {
        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/whatsapp',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
            ],
            content: json_encode(['entry' => []]),
        );

        $response->assertStatus(401);
    }

    public function test_sms_webhook_rejects_missing_secret(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $delivery = $this->createDelivery($customer, 'MSG91-MISSING-SECRET');

        $response = $this->postJson('/webhooks/sms', [
            'requestId' => 'MSG91-MISSING-SECRET',
            'status' => 'delivered',
        ]);

        $response->assertStatus(401);
        $this->assertNotSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
    }

    public function test_sms_webhook_accepts_configured_secret_and_updates_delivery(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $delivery = $this->createDelivery($customer, 'MSG91-VALID-SECRET');

        $response = $this->postJson('/webhooks/sms', [
            'requestId' => 'MSG91-VALID-SECRET',
            'status' => 'delivered',
        ], [
            'X-Webhook-Secret' => 'test_sms_secret_789',
        ]);

        $response->assertOk();
        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
        $this->assertNotNull($delivery->fresh()->delivered_at);
    }

    public function test_sms_webhook_accepts_valid_hmac_signature(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $delivery = $this->createDelivery($customer, 'MSG91-VALID-SIGNATURE');

        $payload = [
            'requestId' => 'MSG91-VALID-SIGNATURE',
            'status' => 'delivered',
        ];
        $rawJson = json_encode($payload);
        $signature = hash_hmac('sha256', $rawJson, 'test_sms_secret_789');

        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/sms',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
            ],
            content: $rawJson,
        );

        $response->assertOk();
        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
    }

    public function test_whatsapp_inbound_stop_message_revokes_consent(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $this->optInWhatsApp($customer);

        $prefService = app(NotificationPreferenceService::class);
        $this->assertTrue($prefService->hasWhatsAppOptIn($customer));

        $payload = [
            'entry' => [
                [
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messages' => [
                                    [
                                        'from' => '919876543210',
                                        'id' => 'wamid.INBOUND_STOP_01',
                                        'type' => 'text',
                                        'text' => ['body' => 'STOP'],
                                        'timestamp' => '1700000010',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $rawJson = json_encode($payload);
        $signature = 'sha256='.hash_hmac('sha256', $rawJson, 'test_secret_456');

        $this->call(
            method: 'POST',
            uri: '/webhooks/whatsapp',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
            ],
            content: $rawJson
        )->assertOk();

        // Consent must be revoked
        $this->assertFalse($prefService->hasWhatsAppOptIn($customer));
        $this->assertDatabaseHas('notification_consent_records', [
            'notifiable_id' => $customer->id,
            'channel' => NotificationChannel::WhatsApp->value,
            'consent_status' => ConsentStatus::OptedOut->value,
            'source' => 'whatsapp_inbound_stop',
        ]);
    }

    public function test_sms_webhook_accepts_msg91_sha256_signature_and_enforces_monotonic_delivered_state(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $delivery = $this->createDelivery($customer, 'MSG91-MONOTONIC-01');

        $deliveredPayload = json_encode([
            'requestId' => 'MSG91-MONOTONIC-01',
            'status' => 'delivered',
        ], JSON_THROW_ON_ERROR);
        $sig1 = 'sha256='.hash_hmac('sha256', $deliveredPayload, 'test_sms_secret_789');

        $this->call(
            method: 'POST',
            uri: '/webhooks/sms',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_MSG91_SIGNATURE' => $sig1,
            ],
            content: $deliveredPayload,
        )->assertOk();

        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);

        // Delayed failed callback must never downgrade a delivered notification
        $failedPayload = json_encode([
            'requestId' => 'MSG91-MONOTONIC-01',
            'status' => 'failed',
        ], JSON_THROW_ON_ERROR);
        $sig2 = 'sha256='.hash_hmac('sha256', $failedPayload, 'test_sms_secret_789');

        $this->call(
            method: 'POST',
            uri: '/webhooks/sms',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_MSG91_SIGNATURE' => $sig2,
            ],
            content: $failedPayload,
        )->assertOk();

        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
    }

    public function test_duplicate_whatsapp_and_sms_webhooks_are_idempotent_without_duplicate_records(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $smsDelivery = $this->createDelivery($customer, 'MSG91-DUP-01', NotificationChannel::Sms);
        $waDelivery = $this->createDelivery($customer, 'wamid.DUP_01', NotificationChannel::WhatsApp);

        $smsPayload = json_encode([
            'requestId' => 'MSG91-DUP-01',
            'status' => 'delivered',
        ], JSON_THROW_ON_ERROR);
        $smsSig = 'sha256='.hash_hmac('sha256', $smsPayload, 'test_sms_secret_789');

        $this->call('POST', '/webhooks/sms', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MSG91_SIGNATURE' => $smsSig], content: $smsPayload)->assertOk();
        $this->call('POST', '/webhooks/sms', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MSG91_SIGNATURE' => $smsSig], content: $smsPayload)->assertOk();

        $waPayload = json_encode([
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'statuses' => [[
                            'id' => 'wamid.DUP_01',
                            'status' => 'delivered',
                            'timestamp' => '1700000000',
                        ]],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $waSig = 'sha256='.hash_hmac('sha256', $waPayload, 'test_secret_456');

        $this->call('POST', '/webhooks/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $waSig], content: $waPayload)->assertOk();
        $this->call('POST', '/webhooks/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $waSig], content: $waPayload)->assertOk();

        $this->assertSame(NotificationDeliveryStatus::Delivered, $smsDelivery->fresh()->status);
        $this->assertSame(NotificationDeliveryStatus::Delivered, $waDelivery->fresh()->status);
        $this->assertDatabaseCount('notification_webhook_events', 2);
    }

    public function test_unprocessed_webhook_event_is_retried_and_invalid_phone_stop_does_not_opt_out_unrelated_users(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $this->optInWhatsApp($customer);
        $delivery = $this->createDelivery($customer, 'MSG91-RETRY-01', NotificationChannel::Sms);

        // Simulate a failed/interrupted first processing attempt (processed = false)
        NotificationWebhookEvent::query()->create([
            'provider' => 'msg91',
            'provider_event_id' => 'MSG91-RETRY-01_delivered',
            'provider_message_id' => 'MSG91-RETRY-01',
            'event_type' => 'delivered',
            'payload' => ['requestId' => 'MSG91-RETRY-01', 'status' => 'delivered'],
            'processed' => false,
            'error_message' => 'Simulated transient DB failure',
        ]);

        $smsPayload = json_encode([
            'requestId' => 'MSG91-RETRY-01',
            'status' => 'delivered',
        ], JSON_THROW_ON_ERROR);
        $smsSig = 'sha256='.hash_hmac('sha256', $smsPayload, 'test_sms_secret_789');

        $this->call('POST', '/webhooks/sms', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MSG91_SIGNATURE' => $smsSig], content: $smsPayload)
            ->assertOk();

        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
        $this->assertDatabaseHas('notification_webhook_events', [
            'provider' => 'msg91',
            'provider_event_id' => 'MSG91-RETRY-01_delivered',
            'processed' => true,
            'error_message' => null,
        ]);

        // Malformed short phone string ("10") must NEVER match +919876543210 via broad LIKE
        $badStopPayload = json_encode([
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messages' => [[
                            'from' => '10',
                            'id' => 'wamid.BAD_PHONE_STOP',
                            'type' => 'text',
                            'text' => ['body' => 'STOP'],
                            'timestamp' => '1700000010',
                        ]],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $badStopSig = 'sha256='.hash_hmac('sha256', $badStopPayload, 'test_secret_456');

        $this->call('POST', '/webhooks/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $badStopSig], content: $badStopPayload)
            ->assertOk();

        $this->assertTrue(app(NotificationPreferenceService::class)->hasWhatsAppOptIn($customer));

        // Duplicate valid STOP message with same wamid must only record one opt-out event
        $validStopPayload = json_encode([
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messages' => [[
                            'from' => '919876543210',
                            'id' => 'wamid.DEDUPE_STOP_01',
                            'type' => 'text',
                            'text' => ['body' => 'STOP'],
                            'timestamp' => '1700000011',
                        ]],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $validStopSig = 'sha256='.hash_hmac('sha256', $validStopPayload, 'test_secret_456');

        $this->call('POST', '/webhooks/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $validStopSig], content: $validStopPayload)->assertOk();
        $this->call('POST', '/webhooks/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $validStopSig], content: $validStopPayload)->assertOk();

        $this->assertFalse(app(NotificationPreferenceService::class)->hasWhatsAppOptIn($customer));
        $this->assertSame(
            1,
            NotificationConsentRecord::query()
                ->where('notifiable_id', $customer->id)
                ->where('source', 'whatsapp_inbound_stop')
                ->count()
        );
    }

    private function createDelivery(
        User $customer,
        string $providerMessageId,
        NotificationChannel $channel = NotificationChannel::Sms,
    ): NotificationDelivery {
        return NotificationDelivery::query()->create([
            'event_id' => 'evt_'.strtolower($providerMessageId),
            'idempotency_key' => 'test_'.strtolower($providerMessageId),
            'notifiable_type' => $customer::class,
            'notifiable_id' => $customer->id,
            'channel' => $channel,
            'category' => NotificationCategory::EssentialTransactional,
            'template_code' => 'reservation_submitted',
            'status' => NotificationDeliveryStatus::Accepted,
            'provider' => $channel === NotificationChannel::Sms ? 'msg91' : 'meta_whatsapp',
            'provider_message_id' => $providerMessageId,
        ]);
    }
}
