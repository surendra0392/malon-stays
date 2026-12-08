<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Actions\Financial\SyncCashfreeVendor;
use App\Actions\Reservations\CreateReservation;
use App\Enums\AdminRole;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Enums\SettlementStatus;
use App\Jobs\DispatchDelayedCashfreeSplitJob;
use App\Jobs\SendNotificationDeliveryJob;
use App\Models\Admin;
use App\Models\NotificationDelivery;
use App\Models\OwnerFinancialProfile;
use App\Models\OwnerVerificationApplication;
use App\Models\OwnerVerificationDocument;
use App\Models\PartnerSettlement;
use App\Models\PlatformSetting;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Services\Kyc\Exceptions\InvalidProviderConfigurationException;
use App\Services\Kyc\IdentityVerificationProviderManager;
use App\Services\Notifications\Channels\EmailNotificationChannel;
use App\Services\Notifications\Channels\PushNotificationChannel;
use App\Services\Notifications\Channels\SmsGatewayManager;
use App\Services\Notifications\Channels\WhatsAppCloudApiChannel;
use App\Services\Notifications\Templates\TemplateDefinition;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use App\Services\Settings\PlatformSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class CredentialExposureAndFailClosedAuditTest extends TestCase
{
    use ReservationTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    public function test_sensitive_secrets_never_leak_in_public_html_inertia_props_api_config_or_vite_assets(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 150000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $admin = Admin::factory()->create([
            'role' => AdminRole::SuperAdmin,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);

        $sentinels = [
            'CASHFREE_SEC_CANARY_9821F0' => 'integrations.cashfree_client_secret',
            'WHATSAPP_TOK_CANARY_4190AB' => 'integrations.whatsapp_access_token',
            'SMS_KEY_CANARY_7731DE' => 'integrations.sms_auth_key',
            'MAPS_KEY_CANARY_5512BC' => 'integrations.google_maps_api_key',
            'EXPO_TOK_CANARY_3308FF' => 'integrations.expo_access_token',
        ];

        $settings = app(PlatformSettingsService::class);
        foreach ($sentinels as $secretValue => $key) {
            $settings->set($key, $secretValue, 'integrations', "Secret {$key}", $admin->id, true, false, 'encrypted');
        }

        $vapidPrivateCanary = 'VAPID_PRIV_CANARY_6619CC';
        $otpSecretCanary = 'OTP_HMAC_CANARY_8842AA';
        Config::set('cashfree.enabled', true);
        Config::set('cashfree.mode', 'sandbox');
        Config::set('cashfree.live_enabled', false);
        Config::set('cashfree.client_id', 'cf_public_canary_client_id');
        Config::set('cashfree.client_secret', 'CASHFREE_SEC_CANARY_9821F0');
        Config::set('webpush.vapid.private_key', $vapidPrivateCanary);
        Config::set('malon.otp.hmac_secret', $otpSecretCanary);

        $allSecretNeedles = array_merge(array_keys($sentinels), [$vapidPrivateCanary, $otpSecretCanary]);

        // Public SSR pages, authenticated reservation checkout page, public REST endpoints, and admin login
        $responses = [
            $this->get('/'),
            $this->get('/search'),
            $this->get('/admin/login'),
            $this->getJson(route('api.v1.public.config')),
            $this->getJson(route('api.v1.auth.features')),
            $this->actingAs($user, 'web')->get(route('reservations.show', $reservation)),
        ];

        foreach ($responses as $response) {
            $response->assertSuccessful();
            $body = (string) $response->getContent();
            foreach ($allSecretNeedles as $needle) {
                $this->assertStringNotContainsString($needle, $body, 'Secret sentinel leaked in HTTP response.');
            }
        }

        // Verify Admin Settings Inertia payload masks secrets with sentinel markers instead of returning raw plaintext
        $adminSettingsResponse = $this->actingAs($admin, 'admin')->get(route('admin.system.settings.index'));
        $adminSettingsResponse->assertOk();
        $adminBody = (string) $adminSettingsResponse->getContent();
        foreach ($allSecretNeedles as $needle) {
            $this->assertStringNotContainsString($needle, $adminBody, 'Plaintext secret leaked in admin settings UI response.');
        }

        // Verify built Vite frontend bundles contain zero backend secret key constants or client secrets
        $buildDir = public_path('build/assets');
        if (File::isDirectory($buildDir)) {
            $forbiddenBundleTokens = [
                'CASHFREE_CLIENT_SECRET',
                'CASHFREE_WEBHOOK_SECRET',
                'VAPID_PRIVATE_KEY',
                'RAZORPAY_KEY_SECRET',
                'RAZORPAY_WEBHOOK_SECRET',
            ];
            foreach (File::glob($buildDir.'/*.js') as $jsFile) {
                $jsContents = File::get($jsFile);
                foreach ($forbiddenBundleTokens as $token) {
                    $this->assertStringNotContainsString($token, $jsContents, "Forbidden secret identifier found in built asset {$jsFile}.");
                }
            }
        }
    }

    public function test_external_payment_communication_kyc_and_push_channels_fail_closed(): void
    {
        Http::preventStrayRequests();
        Mail::fake();

        $owner = $this->createActiveOwner();
        $user = $this->createCustomerUser();

        // 1. Cashfree Gateway disabled / missing credentials / placeholder / live outside production
        $disabledGateway = new CashfreeGateway('cf_test_id', 'cf_test_secret', 'sandbox', '2026-01-01', enabled: false, liveEnabled: false);
        $this->assertNull($disabledGateway->operationalMode());
        $this->assertSame('', $disabledGateway->getPublicKey());

        $placeholderGateway = new CashfreeGateway('cf_placeholder_id', 'cf_placeholder_secret', 'sandbox', '2026-01-01', enabled: true, liveEnabled: false);
        $this->assertNull($placeholderGateway->operationalMode());

        // 2. Cashfree Easy Split disabled / missing credentials fail closed before HTTP
        Config::set('cashfree.easy_split.enabled', false);
        $this->app->forgetInstance(CashfreeEasySplitService::class);
        $this->assertFalse(app(CashfreeEasySplitService::class)->canSplit());

        $admin = Admin::factory()->create(['role' => AdminRole::Finance, 'is_active' => true, 'two_factor_confirmed_at' => now(), 'two_factor_secret' => 'sec']);
        $vendorSyncFailed = false;
        try {
            app(SyncCashfreeVendor::class)->sync($owner, $admin);
        } catch (ValidationException $e) {
            $vendorSyncFailed = array_key_exists('cashfree_vendor', $e->errors());
        }
        $this->assertTrue($vendorSyncFailed);

        // 3. Production fails closed when email is log/array, SMS is test/empty, WhatsApp missing creds, KYC is sandbox
        app()->detectEnvironment(static fn (): string => 'production');
        Config::set('mail.default', 'log');
        Config::set('malon.notifications.channels.sms.enabled', true);
        Config::set('malon.notifications.channels.sms.mode', 'test');
        Config::set('malon.notifications.channels.whatsapp.enabled', false);
        Config::set('malon.otp.enabled', false);
        Config::set('malon.customer_kyc.provider', 'sandbox');

        $emailDelivery = NotificationDelivery::create([
            'event_id' => 'evt_fail_email_01',
            'idempotency_key' => 'idem_fail_email_01',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'channel' => NotificationChannel::Email,
            'category' => NotificationCategory::EssentialTransactional,
            'template_code' => 'customer.reservation.confirmed.email',
            'recipient_destination' => $user->email,
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => ['title' => 'Test', 'body' => 'Test body'],
        ]);
        app(EmailNotificationChannel::class)->send($emailDelivery, [
            'title' => 'Test',
            'body' => 'Test body',
            'subject' => 'Test subject',
            'safe_variables' => [],
        ]);
        $this->assertSame(NotificationDeliveryStatus::Failed, $emailDelivery->fresh()->status);
        $this->assertSame('MAILER_MISCONFIGURED', $emailDelivery->fresh()->error_code);

        $smsDelivery = NotificationDelivery::create([
            'event_id' => 'evt_fail_sms_01',
            'idempotency_key' => 'idem_fail_sms_01',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'channel' => NotificationChannel::Sms,
            'category' => NotificationCategory::EssentialTransactional,
            'template_code' => 'customer.reservation.confirmed.sms',
            'recipient_destination' => '+919876543210',
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => ['title' => 'Test', 'body' => 'SMS body'],
        ]);
        $smsTemplate = new TemplateDefinition(
            code: 'customer.reservation.confirmed.sms',
            eventType: 'reservation.confirmed',
            channel: NotificationChannel::Sms,
            category: NotificationCategory::EssentialTransactional,
            title: 'Booking Confirmed',
            bodyTemplate: 'Confirmed',
            dltTemplateId: '1107170000000000001',
        );
        app(SmsGatewayManager::class)->send($smsDelivery, $smsTemplate, [
            'title' => 'Confirmed',
            'body' => 'Confirmed',
            'subject' => null,
            'safe_variables' => [],
        ]);
        $this->assertSame(NotificationDeliveryStatus::Failed, $smsDelivery->fresh()->status);
        $this->assertSame('GATEWAY_MISCONFIGURED', $smsDelivery->fresh()->error_code);

        $waDelivery = NotificationDelivery::create([
            'event_id' => 'evt_fail_wa_01',
            'idempotency_key' => 'idem_fail_wa_01',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'channel' => NotificationChannel::WhatsApp,
            'category' => NotificationCategory::EssentialTransactional,
            'template_code' => 'customer.reservation.confirmed.whatsapp',
            'recipient_destination' => '+919876543210',
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => ['title' => 'Test', 'body' => 'WA body'],
        ]);
        app(WhatsAppCloudApiChannel::class)->send($waDelivery, $smsTemplate, [
            'title' => 'Confirmed',
            'body' => 'Confirmed',
            'subject' => null,
            'safe_variables' => [],
        ]);
        $this->assertSame(NotificationDeliveryStatus::Suppressed, $waDelivery->fresh()->status);

        $pushDelivery = NotificationDelivery::create([
            'event_id' => 'evt_fail_push_01',
            'idempotency_key' => 'idem_fail_push_01',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'channel' => NotificationChannel::Push,
            'category' => NotificationCategory::EssentialTransactional,
            'template_code' => 'customer.reservation.confirmed.push',
            'recipient_destination' => null,
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => ['title' => 'Confirmed', 'body' => 'Push body'],
        ]);
        $this->assertFalse(app(PushNotificationChannel::class)->send($pushDelivery, [
            'title' => 'Confirmed',
            'body' => 'Push body',
            'subject' => null,
            'safe_variables' => [],
        ]));
        $this->assertSame(NotificationDeliveryStatus::Suppressed, $pushDelivery->fresh()->status);

        $otpBlocked = false;
        try {
            app(OtpService::class)->requestChallenge('customer_login', 'customer', '+919876543210');
        } catch (RuntimeException) {
            $otpBlocked = true;
        }
        $this->assertTrue($otpBlocked);

        $kycBlocked = false;
        try {
            app(IdentityVerificationProviderManager::class)->activeProvider();
        } catch (InvalidProviderConfigurationException) {
            $kycBlocked = true;
        }
        $this->assertTrue($kycBlocked);

        Config::set('malon.customer_kyc.provider', 'disabled');
        $this->assertFalse(app(IdentityVerificationProviderManager::class)->isDigitalProviderAvailable());
        Http::assertNothingSent();

        app()->detectEnvironment(static fn (): string => 'testing');
    }

    public function test_obs_002_runtime_security_policies_enforce_rate_limits_lockout_verification_and_admin_2fa(): void
    {
        $superAdmin = Admin::factory()->create([
            'role' => AdminRole::SuperAdmin,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
        $settings = app(PlatformSettingsService::class);

        // 1. Admin 2FA policy cannot be disabled via settings endpoint and unconfirmed admins cannot access dashboard
        $this->actingAs($superAdmin, 'admin')
            ->from(route('admin.system.settings.index'))
            ->post(route('admin.system.settings.update'), [
                'section' => 'security',
                'session_timeout_minutes' => 60,
                'max_login_attempts' => 3,
                'lockout_duration_minutes' => 15,
                'enforce_admin_2fa' => false,
                'require_customer_email_verification' => true,
                'require_partner_email_verification' => true,
                'api_rate_limit_per_minute' => 10,
            ])
            ->assertSessionHasErrors('enforce_admin_2fa');

        $unconfirmedAdmin = Admin::factory()->create([
            'role' => AdminRole::Operations,
            'is_active' => true,
            'two_factor_confirmed_at' => null,
            'two_factor_secret' => null,
        ]);
        $this->actingAs($unconfirmedAdmin, 'admin')
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.two-factor.setup'));

        // Apply strict valid security settings (10 API req/min, 3 login attempts, customer email verification required)
        $this->actingAs($superAdmin, 'admin')
            ->from(route('admin.system.settings.index'))
            ->post(route('admin.system.settings.update'), [
                'section' => 'security',
                'session_timeout_minutes' => 60,
                'max_login_attempts' => 3,
                'lockout_duration_minutes' => 15,
                'enforce_admin_2fa' => true,
                'require_customer_email_verification' => true,
                'require_partner_email_verification' => true,
                'api_rate_limit_per_minute' => 10,
            ])
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) PlatformSetting::get('security.enforce_admin_2fa', false));

        // 2. Dynamic security.require_customer_email_verification blocks unverified customer booking
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 100000);
        $this->createActiveRoom($property, $roomType);
        $unverifiedUser = $this->createCustomerUser(['email_verified_at' => null]);

        $unverifiedBlocked = false;
        try {
            app(CreateReservation::class)->execute($unverifiedUser, $this->validReservationPayload($property, $roomType));
        } catch (ValidationException $e) {
            $unverifiedBlocked = ! empty($e->errors());
        }
        $this->assertTrue($unverifiedBlocked, 'Expected unverified customer booking to be blocked when policy is enabled.');

        // 3. Dynamic security.max_login_attempts (3) triggers 429 on 4th failed customer API login attempt
        $victim = $this->createCustomerUser(['email' => 'lockout_probe_01@example.test']);
        for ($i = 1; $i <= 3; $i++) {
            $this->postJson(route('api.v1.auth.customer.login'), [
                'email' => $victim->email,
                'password' => 'WrongPassword#'.$i,
            ])->assertStatus(401);
        }
        $this->postJson(route('api.v1.auth.customer.login'), [
            'email' => $victim->email,
            'password' => 'WrongPassword#4',
        ])->assertStatus(429);

        // 4. Dynamic security.api_rate_limit_per_minute (10) enforces 429 on 11th request for a distinct client IP on real /api/v1 endpoints
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
                ->getJson(route('api.v1.auth.features'))
                ->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
            ->getJson(route('api.v1.auth.features'))
            ->assertStatus(429);
    }

    public function test_secrets_never_leak_in_queue_serialization_failed_jobs_exception_responses_financial_apis_private_files_or_exports(): void
    {
        $secretCanaries = [
            'CASHFREE_QUEUE_CANARY_9911AA',
            'WHATSAPP_QUEUE_CANARY_8822BB',
            'SMS_QUEUE_CANARY_7733CC',
            'KYC_SECRET_CANARY_6644DD',
        ];

        $admin = Admin::factory()->create([
            'role' => AdminRole::SuperAdmin,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'canary-admin-2fa',
        ]);
        $owner = $this->createActiveOwner();
        $user = $this->createCustomerUser();

        PlatformSetting::set('integrations.cashfree_client_id', 'cf_canary_client_id', 'integrations');
        PlatformSetting::set('integrations.cashfree_client_secret', $secretCanaries[0], 'integrations', isSecret: true, dataType: 'encrypted');
        PlatformSetting::set('integrations.whatsapp_access_token', $secretCanaries[1], 'integrations', isSecret: true, dataType: 'encrypted');
        PlatformSetting::set('integrations.sms_auth_key', $secretCanaries[2], 'integrations', isSecret: true, dataType: 'encrypted');
        Config::set('cashfree.client_secret', $secretCanaries[0]);
        Config::set('malon.customer_kyc.providers.decentro.client_secret', $secretCanaries[3]);

        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Canary Privacy Homes',
            'business_constitution' => 'individual',
            'pan_number' => 'CANAR1234F',
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'bank_beneficiary_name' => 'Canary Host',
            'bank_account_number_masked' => '•••• •••• 1122',
            'bank_ifsc' => 'SBIN0001122',
            'bank_name' => 'SBI',
        ]);

        $settlement = PartnerSettlement::create([
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $profile->id,
            'settlement_reference' => 'STL-CANARY-'.strtoupper(Str::random(6)),
            'period_start' => CarbonImmutable::today()->subDays(10),
            'period_end' => CarbonImmutable::today()->subDays(3),
            'currency' => 'INR',
            'gross_booking_value_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'statutory_deductions_minor' => 100,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 88100,
            'status' => SettlementStatus::Settled,
            'settled_at' => now(),
        ]);

        // 1. Queue serialization payloads must never embed runtime credentials
        $delivery = NotificationDelivery::create([
            'event_id' => 'evt_canary_queue_01',
            'idempotency_key' => 'idem_canary_queue_01',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'channel' => NotificationChannel::Email,
            'category' => NotificationCategory::EssentialTransactional,
            'template_code' => 'customer.reservation.confirmed.email',
            'recipient_destination' => $user->email,
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => ['title' => 'Confirmed', 'body' => 'Your stay is confirmed.'],
        ]);

        $serializedJobs = [
            serialize(new SendNotificationDeliveryJob($delivery)),
            serialize(new DispatchDelayedCashfreeSplitJob($settlement->id, $admin->id)),
        ];
        foreach ($serializedJobs as $serialized) {
            foreach ($secretCanaries as $canary) {
                $this->assertStringNotContainsString($canary, $serialized, 'Secret canary leaked into serialized queue job.');
            }
        }

        // 2. Failed-job table payloads & sanitized Cashfree connection error traces must never leak raw secrets
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/*' => Http::response([
                'message' => 'Authentication failed',
                'code' => 'authentication_error',
            ], 401),
        ]);
        $probeResponse = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.system.settings.test-integration'), ['provider' => 'cashfree']);
        $probeResponse->assertOk();
        foreach ($secretCanaries as $canary) {
            $this->assertStringNotContainsString($canary, (string) $probeResponse->getContent(), 'Secret canary leaked in integration test failure response.');
        }

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => DispatchDelayedCashfreeSplitJob::class, 'data' => ['command' => $serializedJobs[1]]]),
            'exception' => 'RuntimeException: Simulated provider timeout for settlement '.$settlement->settlement_reference,
            'failed_at' => now(),
        ]);
        $failedDump = json_encode(DB::table('failed_jobs')->get()->toArray());
        foreach ($secretCanaries as $canary) {
            $this->assertStringNotContainsString($canary, (string) $failedDump, 'Secret canary leaked in failed_jobs.');
        }

        // 3. Authenticated financial APIs, payment pages, private document downloads, and financial exports
        // must never leak secrets and must carry non-cacheable Cache-Control headers.
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 100000);
        $this->createActiveRoom($property, $roomType);
        $reservationPayload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $reservationPayload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $reservationPayload['submission_token'])->firstOrFail();

        Storage::fake('owner_verification');
        Storage::disk('owner_verification')->put('canary-private/doc.pdf', '%PDF-1.4 synthetic private document');
        $application = new OwnerVerificationApplication;
        $application->forceFill([
            'owner_id' => $owner->id,
            'application_number' => 'OVA-CANARY-001',
            'status' => 'submitted',
            'declaration_version' => '2026.1',
            'submitted_at' => now(),
        ])->save();

        $document = new OwnerVerificationDocument;
        $document->forceFill([
            'application_id' => $application->id,
            'document_type' => 'identity_proof',
            'storage_path' => 'canary-private/doc.pdf',
            'original_filename' => 'pan.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 35,
            'checksum' => hash('sha256', '%PDF-1.4 synthetic private document'),
            'status' => 'uploaded',
        ])->save();

        $ownerToken = $owner->createToken('canary-owner')->plainTextToken;
        app('auth')->forgetGuards();

        $apiProtectedResponses = [
            $this->withHeader('Authorization', 'Bearer '.$ownerToken)->getJson('/api/v1/owner/financial-profile'),
            $this->withHeader('Authorization', 'Bearer '.$ownerToken)->getJson('/api/v1/owner/financial/summary'),
            $this->withHeader('Authorization', 'Bearer '.$ownerToken)->getJson("/api/v1/owner/settlements/{$settlement->settlement_reference}"),
        ];

        $webProtectedResponses = [
            $this->actingAs($user, 'web')->get(route('reservations.show', $reservation)),
            $this->actingAs($owner, 'owner')->get(route('owner.onboarding.documents.show', $document)),
            $this->actingAs($owner, 'owner')->get(route('owner.settlements.export-csv', $settlement->settlement_reference)),
            $this->actingAs($admin, 'admin')->get(route('admin.financial-reconciliation.export')),
            $this->actingAs($admin, 'admin')->get(route('admin.reports.export', ['report' => 'payments'])),
        ];

        $protectedResponses = array_merge($apiProtectedResponses, $webProtectedResponses);

        foreach ($protectedResponses as $response) {
            $response->assertOk();
            $cacheControl = strtolower((string) $response->headers->get('Cache-Control', ''));
            $this->assertTrue(
                str_contains($cacheControl, 'no-store') || str_contains($cacheControl, 'private'),
                "Expected non-public Cache-Control header, got: {$cacheControl}"
            );
            $content = (string) $response->getContent();
            foreach ($secretCanaries as $canary) {
                $this->assertStringNotContainsString($canary, $content, 'Secret canary leaked into protected response.');
            }
        }
    }
}
