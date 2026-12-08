<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Models\NotificationDelivery;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Notifications\Channels\ExpoReceiptService;
use App\Services\Settings\PlatformSettingsService;
use Database\Seeders\PlatformSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InfrastructureSecurityConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_cors_config_constrains_allowed_origins_without_wildcard(): void
    {
        $cors = config('cors');

        $this->assertIsArray($cors);
        $this->assertNotContains('*', $cors['allowed_origins'] ?? []);
        $this->assertFalse((bool) ($cors['supports_credentials'] ?? true));
    }

    public function test_platform_setting_seeder_keys_align_with_structured_and_public_settings(): void
    {
        $this->seed(PlatformSettingSeeder::class);

        $structured = PlatformSetting::getStructuredSettings();

        $this->assertSame('09:00', $structured['timings']['check_in_time']);
        $this->assertSame('08:00', $structured['timings']['check_out_time']);
        $this->assertSame('07:00', $structured['timings']['earliest_early_check_in_time']);
        $this->assertSame(15, $structured['timings']['checkout_expiry_minutes']);
        $this->assertSame(1200, $structured['financial']['default_commission_rate_bps']);
        $this->assertSame(48, $structured['grievance']['sla_acknowledgement_hours']);
        $this->assertSame(30, $structured['grievance']['sla_resolution_days']);
        $this->assertTrue($structured['notifications']['in_app']);
        $this->assertTrue($structured['notifications']['email']);
        $this->assertFalse($structured['notifications']['sms']);
        $this->assertFalse($structured['notifications']['whatsapp']);
        $this->assertFalse($structured['notifications']['push']);
        $this->assertSame('Asia/Kolkata', $structured['localization']['timezone']);
        $this->assertSame('+91', $structured['localization']['calling_code']);
        $this->assertSame('12_hour', $structured['localization']['time_format']);
        $this->assertSame('sandbox', $structured['integrations']['cashfree_mode']);
        $this->assertSame('decommissioned', $structured['integrations']['razorpay_mode']);

        $public = PlatformSetting::getPublicConfig();
        $this->assertSame('09:00', $public['timings']['check_in']);
    }

    public function test_platform_settings_service_blocks_live_razorpay_test_when_disabled_and_validates_dlt_sender(): void
    {
        Config::set('malon.payments.live_enabled', false);
        Http::fake();

        $service = app(PlatformSettingsService::class);
        $cashfreeLiveResult = $service->testCashfreeConnection('cf_live_forbidden_key', 'secret_value', 'production');

        $this->assertFalse($cashfreeLiveResult['success']);
        $this->assertStringContainsString('live payments are disabled', $cashfreeLiveResult['message']);

        $razorpayResult = $service->testRazorpayConnection('rzp_live_forbidden_key', 'secret_value');
        $this->assertFalse($razorpayResult['success']);
        $this->assertStringContainsString('decommissioned', $razorpayResult['message']);
        Http::assertNothingSent();

        PlatformSetting::set('integrations.sms_provider', 'msg91', 'integrations');
        PlatformSetting::set('integrations.sms_auth_key', 'msg91-key', 'integrations', isSecret: true, dataType: 'encrypted');
        PlatformSetting::set('integrations.sms_sender_id', 'BAD', 'integrations');

        $invalidSender = $service->testSmsConnection();
        $this->assertFalse($invalidSender['success']);

        PlatformSetting::set('integrations.sms_sender_id', 'MALONS', 'integrations');
        $validSender = $service->testSmsConnection();
        $this->assertTrue($validSender['success']);
    }

    public function test_expo_receipt_service_uses_bearer_token_and_web_push_uses_malon_notification_badge(): void
    {
        Config::set('malon.notifications.channels.push.expo_token', 'expo-receipt-token');

        $user = User::factory()->create();

        NotificationDelivery::query()->create([
            'event_id' => 'evt_receipt_auth_1',
            'idempotency_key' => 'idemp_receipt_auth_1',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'template_code' => 'reservation_confirmed',
            'channel' => NotificationChannel::Push,
            'category' => NotificationCategory::EssentialTransactional,
            'status' => NotificationDeliveryStatus::Accepted,
            'provider' => 'expo',
            'provider_message_id' => 'ticket_auth_001',
            'submitted_at' => now()->subMinutes(10),
        ]);

        Http::fake([
            'https://exp.host/--/api/v2/push/getReceipts' => Http::response([
                'data' => [
                    'ticket_auth_001' => ['status' => 'ok'],
                ],
            ], 200),
        ]);

        $updated = (new ExpoReceiptService)->pollReceipts();
        $this->assertSame(1, $updated);
        Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('Authorization', 'Bearer expo-receipt-token'));

        $webPushChannel = (string) file_get_contents(app_path('Services/Notifications/Channels/WebPushChannel.php'));
        $this->assertStringContainsString('/brand/malon/app/notification-icon.png', $webPushChannel);
        $this->assertStringNotContainsString('/brand/app/notification-icon.png', $webPushChannel);
    }

    public function test_platform_setting_seeder_does_not_overwrite_existing_owner_configured_values(): void
    {
        $this->seed(PlatformSettingSeeder::class);

        PlatformSetting::set('general.support_phone', '+91-9999999999', 'general', isPublic: true);
        PlatformSetting::set('financial.default_commission_rate_bps', 950, 'financial', dataType: 'integer');

        $this->seed(PlatformSettingSeeder::class);

        $this->assertSame('+91-9999999999', PlatformSetting::get('general.support_phone'));
        $this->assertSame(950, PlatformSetting::get('financial.default_commission_rate_bps'));
    }

    public function test_platform_secrets_are_never_exposed_in_public_config_admin_payload_or_public_responses(): void
    {
        $secrets = [
            'integrations.razorpay_key_secret' => 'rzp_secret_audit_value_998877',
            'integrations.razorpay_webhook_secret' => 'whsec_audit_value_665544',
            'integrations.whatsapp_access_token' => 'EAA_whatsapp_secret_token_332211',
            'integrations.sms_auth_key' => 'msg91_secret_auth_key_443322',
            'integrations.google_maps_api_key' => 'AIza_secret_maps_key_776655',
            'integrations.expo_access_token' => 'expo_secret_token_112233',
        ];

        foreach ($secrets as $key => $secretValue) {
            PlatformSetting::set($key, $secretValue, 'integrations', isSecret: true, isPublic: false, dataType: 'encrypted');
        }

        $publicJson = json_encode(PlatformSetting::getPublicConfig(), JSON_THROW_ON_ERROR);
        $structuredJson = json_encode(PlatformSetting::getStructuredSettings(), JSON_THROW_ON_ERROR);

        foreach ($secrets as $secretValue) {
            $this->assertStringNotContainsString($secretValue, $publicJson);
            $this->assertStringNotContainsString($secretValue, $structuredJson);
        }

        $homeResponse = $this->get('/');
        $homeResponse->assertOk();
        $apiCitiesResponse = $this->getJson('/api/v1/public/cities');
        $apiCitiesResponse->assertOk();

        foreach ($secrets as $secretValue) {
            $this->assertStringNotContainsString($secretValue, $homeResponse->getContent() ?: '');
            $this->assertStringNotContainsString($secretValue, $apiCitiesResponse->getContent() ?: '');
        }
    }
}
