<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Exceptions\RetryableNotificationException;
use App\Services\Notifications\Channels\SmsGatewayManager;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\Templates\NotificationTemplateRegistry;
use App\Services\Notifications\Templates\TemplateDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class SmsNotificationTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.sms.enabled', true);
        Config::set('malon.notifications.channels.sms.mode', 'test');
    }

    public function test_sms_delivery_succeeds_in_simulation_mode_with_valid_indian_number(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $dispatcher = app(NotificationDispatcher::class);

        $deliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-SMS-1'],
            idempotencyKey: 'sms_sim_1'
        );

        $delivery = collect($deliveries)->firstWhere('channel', NotificationChannel::Sms);
        $this->assertNotNull($delivery);

        $template = app(NotificationTemplateRegistry::class)->get($delivery->template_code);
        $this->assertNotNull($template);

        app(SmsGatewayManager::class)->send($delivery, $template, [
            'title' => 'Reservation Submitted',
            'body' => 'Your reservation TIJ-SMS-1 is received.',
            'subject' => null,
            'safe_variables' => [],
        ]);

        $this->assertSame(NotificationDeliveryStatus::Accepted, $delivery->fresh()->status);
        $this->assertStringStartsWith('msg91_req_', (string) $delivery->fresh()->provider_message_id);
    }

    public function test_sms_fails_when_destination_phone_is_invalid(): void
    {
        $customer = $this->createCustomer(phone: '+14155552671'); // Non-Indian number
        $dispatcher = app(NotificationDispatcher::class);

        $deliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-SMS-BAD'],
            idempotencyKey: 'sms_bad_1'
        );

        $delivery = collect($deliveries)->firstWhere('channel', NotificationChannel::Sms);
        $this->assertNotNull($delivery);

        $template = app(NotificationTemplateRegistry::class)->get($delivery->template_code);
        $this->assertNotNull($template);

        app(SmsGatewayManager::class)->send($delivery, $template, [
            'title' => 'Test',
            'body' => 'Test Body',
            'subject' => null,
            'safe_variables' => [],
        ]);

        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->fresh()->status);
        $this->assertSame('INVALID_PHONE_DESTINATION', $delivery->fresh()->error_code);
    }

    public function test_sms_fails_when_dlt_template_id_is_missing(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $dispatcher = app(NotificationDispatcher::class);

        $deliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-SMS-NODLT'],
            idempotencyKey: 'sms_nodlt_1'
        );

        $delivery = collect($deliveries)->firstWhere('channel', NotificationChannel::Sms);
        $this->assertNotNull($delivery);

        // Template definition with missing DLT template ID
        $templateWithoutDlt = new TemplateDefinition(
            code: 'test.no.dlt',
            eventType: 'test.event',
            channel: NotificationChannel::Sms,
            category: NotificationCategory::EssentialTransactional,
            title: 'Test',
            bodyTemplate: 'Test Body',
            dltTemplateId: null
        );

        app(SmsGatewayManager::class)->send($delivery, $templateWithoutDlt, [
            'title' => 'Test',
            'body' => 'Test Body',
            'subject' => null,
            'safe_variables' => [],
        ]);

        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->fresh()->status);
        $this->assertSame('DLT_TEMPLATE_MISSING', $delivery->fresh()->error_code);
    }

    public function test_sms_gateway_sends_flow_v5_recipients_payload_and_rejects_http_200_error_json(): void
    {
        Config::set('malon.notifications.channels.sms.mode', 'live');
        Config::set('malon.notifications.channels.sms.auth_key', 'msg91-live-test-key');
        Config::set('malon.notifications.channels.sms.sender_id', 'MALONS');

        Http::fake([
            'https://control.msg91.com/api/v5/flow/' => Http::sequence()
                ->push(['type' => 'success', 'message' => 'req_msg91_ok_001'], 200)
                ->push(['type' => 'error', 'message' => 'DLT template mismatch'], 200)
                ->pushStatus(429),
        ]);

        $customer = $this->createCustomer(phone: '+919876543210');
        $dispatcher = app(NotificationDispatcher::class);
        $registry = app(NotificationTemplateRegistry::class);

        $d1 = collect($dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-SMS-LIVE-1'],
            idempotencyKey: 'sms_live_1',
        ))->firstWhere('channel', NotificationChannel::Sms);
        $this->assertNotNull($d1);
        $template = $registry->get($d1->template_code);
        $this->assertNotNull($template);

        app(SmsGatewayManager::class)->send($d1, $template, [
            'title' => 'Hold Created',
            'body' => 'Hold TIJ-SMS-LIVE-1 created.',
            'subject' => null,
            'safe_variables' => [
                'mobiles' => '910000000000',
                'booking_reference' => 'TIJ-SMS-LIVE-1',
            ],
        ]);

        $this->assertSame(NotificationDeliveryStatus::Accepted, $d1->fresh()->status);
        $this->assertSame('msg91', $d1->fresh()->provider);
        $this->assertSame('req_msg91_ok_001', $d1->fresh()->provider_message_id);

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->url() === 'https://control.msg91.com/api/v5/flow/'
                && $request->hasHeader('authkey', 'msg91-live-test-key')
                && ($request['recipients'][0]['mobiles'] ?? null) === '919876543210'
                && ($request['recipients'][0]['booking_reference'] ?? null) === 'TIJ-SMS-LIVE-1'
                && ! isset($request['mobiles']);
        });

        // HTTP 200 JSON error must fail cleanly with GATEWAY_REJECTED
        $d2 = collect($dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-SMS-LIVE-2'],
            idempotencyKey: 'sms_live_2',
        ))->firstWhere('channel', NotificationChannel::Sms);
        $this->assertNotNull($d2);

        app(SmsGatewayManager::class)->send($d2, $template, [
            'title' => 'Hold Created',
            'body' => 'Hold TIJ-SMS-LIVE-2 created.',
            'subject' => null,
            'safe_variables' => ['booking_reference' => 'TIJ-SMS-LIVE-2'],
        ]);

        $this->assertSame(NotificationDeliveryStatus::Failed, $d2->fresh()->status);
        $this->assertSame('GATEWAY_REJECTED', $d2->fresh()->error_code);

        // HTTP 429 rate-limit must throw RetryableNotificationException when flagged
        $this->expectException(RetryableNotificationException::class);
        app(SmsGatewayManager::class)->send($d2, $template, [
            'title' => 'Hold Created',
            'body' => 'Retry check.',
            'subject' => null,
            'safe_variables' => [],
        ], throwOnRetryable: true);
    }

    public function test_sms_rejects_indian_mobile_not_starting_with_6_to_9(): void
    {
        $customer = $this->createCustomer(phone: '+915551234567');
        $dispatcher = app(NotificationDispatcher::class);

        $delivery = collect($dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-SMS-555'],
            idempotencyKey: 'sms_bad_prefix_1',
        ))->firstWhere('channel', NotificationChannel::Sms);
        $this->assertNotNull($delivery);

        $template = app(NotificationTemplateRegistry::class)->get($delivery->template_code);
        $this->assertNotNull($template);

        app(SmsGatewayManager::class)->send($delivery, $template, [
            'title' => 'Test',
            'body' => 'Test Body',
            'subject' => null,
            'safe_variables' => [],
        ]);

        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->fresh()->status);
        $this->assertSame('INVALID_PHONE_DESTINATION', $delivery->fresh()->error_code);
    }

    public function test_sms_gateway_fails_closed_when_simulated_in_production_environment(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $dispatcher = app(NotificationDispatcher::class);

        $delivery = collect($dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-SMS-PROD'],
            idempotencyKey: 'sms_prod_fail_1',
        ))->firstWhere('channel', NotificationChannel::Sms);
        $this->assertNotNull($delivery);

        $template = app(NotificationTemplateRegistry::class)->get($delivery->template_code);
        $this->assertNotNull($template);

        Http::fake();

        try {
            app()->detectEnvironment(static fn (): string => 'production');
            Config::set('malon.notifications.channels.sms.mode', 'test');

            app(SmsGatewayManager::class)->send($delivery, $template, [
                'title' => 'Production Guard',
                'body' => 'Should never simulate in production.',
                'subject' => null,
                'safe_variables' => [],
            ]);
        } finally {
            app()->detectEnvironment(static fn (): string => 'testing');
        }

        Http::assertNothingSent();
        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->fresh()->status);
        $this->assertSame('GATEWAY_MISCONFIGURED', $delivery->fresh()->error_code);
    }

    public function test_sms_gateway_fails_closed_in_production_without_approved_dlt_entity_id(): void
    {
        $customer = $this->createCustomer(phone: '+919876543210');
        $dispatcher = app(NotificationDispatcher::class);

        $delivery = collect($dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'MLN-SMS-DLT'],
            idempotencyKey: 'sms_prod_dlt_guard',
        ))->firstWhere('channel', NotificationChannel::Sms);
        $this->assertNotNull($delivery);

        $template = app(NotificationTemplateRegistry::class)->get($delivery->template_code);
        $this->assertNotNull($template);

        Http::fake();

        try {
            app()->detectEnvironment(static fn (): string => 'production');
            Config::set('malon.notifications.channels.sms.mode', 'live');
            Config::set('malon.notifications.channels.sms.auth_key', 'live-msg91-key');
            Config::set('malon.notifications.channels.sms.sender_id', 'MALONS');
            Config::set('malon.notifications.channels.sms.dlt_pe_id', '');

            app(SmsGatewayManager::class)->send($delivery, $template, [
                'title' => 'Production DLT Guard',
                'body' => 'Should block provisional header without approved DLT PE ID.',
                'subject' => null,
                'safe_variables' => [],
            ]);
        } finally {
            app()->detectEnvironment(static fn (): string => 'testing');
        }

        Http::assertNothingSent();
        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->fresh()->status);
        $this->assertSame('DLT_CONFIG_MISSING', $delivery->fresh()->error_code);
    }
}
