<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc;

use App\Enums\AdminRole;
use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Enums\CustomerKycStatus;
use App\Models\Admin;
use App\Models\CustomerIdentityVerification;
use App\Models\CustomerKycConsent;
use App\Models\CustomerKycEvent;
use App\Models\CustomerKycWebhookEvent;
use App\Models\CustomerVerificationAttempt;
use App\Models\Reservation;
use App\Services\Kyc\CustomerKycEligibilityService;
use App\Services\Kyc\CustomerKycIdentityMatcher;
use App\Services\Kyc\CustomerKycMaskingService;
use App\Services\Kyc\CustomerKycOrchestrator;
use App\Services\Kyc\Exceptions\InvalidProviderConfigurationException;
use App\Services\Kyc\IdentityVerificationProviderManager;
use App\Services\Kyc\Providers\SandboxTestIdentityVerificationProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class CustomerKycTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    private function enableSandboxKyc(bool $requiredForBooking = true): void
    {
        config([
            'malon.customer_kyc.enabled' => true,
            'malon.customer_kyc.required_for_booking' => $requiredForBooking,
            'malon.customer_kyc.provider' => 'sandbox',
            'malon.customer_kyc.test_mode' => true,
        ]);
    }

    public function test_default_disabled_kyc_allows_booking_and_does_not_advertise_unavailable_digital_methods(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $catalog = app(IdentityVerificationProviderManager::class)->availableCatalog();
        $methods = array_column($catalog, 'method');

        $this->assertNotContains(CustomerKycMethod::DigiLocker->value, $methods);
        $this->assertContains(CustomerKycMethod::AlternativeManualReview->value, $methods);

        $payload = $this->validReservationPayload($property, $roomType);
        $response = $this->submitReservation($user, $payload);
        $response->assertRedirect();

        $this->assertPendingReservation($user, $payload['submission_token'], $property, $roomType);
    }

    public function test_enforced_kyc_permits_browse_register_login_and_profile_but_blocks_unverified_new_reservation_on_web_and_api(): void
    {
        $this->enableSandboxKyc(true);

        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);

        // Browse & property details remain public without KYC
        $this->get(route('home'))->assertOk();
        $this->get(route('public.properties.show', $property->slug))->assertOk();

        // API Registration succeeds without KYC
        $registerResponse = $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'New Unverified Customer',
            'email' => 'unverified-kyc@example.test',
            'phone' => '9876501234',
            'password' => 'SecurePass#2026',
            'terms' => true,
        ]);
        $registerResponse->assertCreated()
            ->assertJsonPath('data.user.kyc_status', CustomerKycStatus::NotStarted->value)
            ->assertJsonPath('data.user.kyc_verified', false);

        $user = $this->createCustomerUser(['name' => 'Kyc Gated Guest']);
        $token = $user->createToken('mobile-app')->plainTextToken;

        // Profile view & KYC page remain accessible
        $this->actingAs($user, 'web')->get(route('customer.kyc.index'))->assertOk();
        $this->actingAs($user, 'web')->get('/settings/profile')->assertOk();

        // Web booking attempt blocked with structured KYC error and input preserved
        $payload = $this->validReservationPayload($property, $roomType);
        $webReserve = $this->actingAs($user, 'web')
            ->from(route('reservations.create', $property->slug))
            ->post(route('reservations.store'), $payload);

        $webReserve->assertSessionHasErrors(['kyc', 'kyc_action_url']);
        $this->assertDatabaseMissing('reservations', ['submission_token' => $payload['submission_token']]);

        // API booking attempt blocked with structured CUSTOMER_KYC_REQUIRED 422 response
        $this->app['auth']->forgetGuards();
        $apiPayload = $this->validReservationPayload($property, $roomType);
        $apiReserve = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/customer/reservations', $apiPayload);

        $apiReserve->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'CUSTOMER_KYC_REQUIRED')
            ->assertJsonPath('error_code', 'CUSTOMER_KYC_REQUIRED')
            ->assertJsonPath('errors.kyc_status.0', CustomerKycStatus::NotStarted->value);
    }

    public function test_enforced_kyc_blocks_post_enforcement_payment_while_preserving_legacy_grace_and_existing_booking_rights(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();
        $token = $user->createToken('mobile')->plainTextToken;

        // Create reservation BEFORE KYC enforcement
        $prePayload = $this->validReservationPayload($property, $roomType);
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/customer/reservations', $prePayload)
            ->assertCreated();

        /** @var Reservation $legacyReservation */
        $legacyReservation = Reservation::query()->where('submission_token', $prePayload['submission_token'])->firstOrFail();

        // Backdate created_at before enforcement cutoff
        DB::table('reservations')->where('id', $legacyReservation->id)->update([
            'created_at' => CarbonImmutable::now()->subDays(5),
        ]);
        $legacyReservation->refresh();

        $this->enableSandboxKyc(true);
        config([
            'malon.customer_kyc.legacy_reservation_grace_enabled' => true,
            'malon.customer_kyc.enforcement_effective_at' => CarbonImmutable::now()->subDay()->toIso8601String(),
        ]);

        // Eligibility service permits legacy pre-enforcement reservation while rejecting post-enforcement reservation
        $eligibility = app(CustomerKycEligibilityService::class);
        $this->assertTrue($eligibility->canInitiatePaymentForReservation($user, $legacyReservation));

        // Legacy reservation passes KYC check (only rejected downstream by RefreshDatabase active-transaction guard, never CUSTOMER_KYC_REQUIRED)
        $legacyPay = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/customer/reservations/{$legacyReservation->booking_reference}/payment/initiate");
        $legacyPay->assertStatus(422)
            ->assertJsonPath('error_code', 'PAYMENT_INITIATION_FAILED');

        // Post-enforcement awaiting_payment reservation payment initiation is blocked by KYC gate BEFORE reaching payment creation
        $postReservation = $legacyReservation->replicate();
        $postReservation->forceFill([
            'booking_reference' => 'TJ-POST-'.strtoupper(Str::random(6)),
            'submission_token' => (string) Str::uuid(),
            'created_at' => CarbonImmutable::now(),
            'updated_at' => CarbonImmutable::now(),
        ])->save();

        $this->assertFalse($eligibility->canInitiatePaymentForReservation($user, $postReservation));

        $postPay = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/customer/reservations/{$postReservation->booking_reference}/payment/initiate");
        $postPay->assertStatus(422)
            ->assertJsonPath('code', 'CUSTOMER_KYC_REQUIRED')
            ->assertJsonPath('error_code', 'CUSTOMER_KYC_REQUIRED');

        // Existing reservation read & cancellation remain permitted without KYC
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/customer/reservations/{$legacyReservation->booking_reference}")
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/customer/reservations/{$legacyReservation->booking_reference}/cancel", [
                'reason' => 'Legitimate customer cancellation regardless of KYC state',
            ])
            ->assertOk();
    }

    public function test_session_creation_requires_consent_supports_idempotency_and_verifies_signed_callback_to_unlock_booking(): void
    {
        $this->enableSandboxKyc(true);

        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser(['name' => 'Aarav Sharma']);
        $token = $user->createToken('mobile')->plainTextToken;

        // Consent required
        $missingConsent = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/customer/kyc/sessions', [
                'verification_method' => CustomerKycMethod::DigiLocker->value,
                'document_type' => CustomerKycDocumentType::Aadhaar->value,
                'consent_accepted' => false,
            ]);
        $missingConsent->assertStatus(422);

        $idempotencyKey = (string) Str::uuid();

        $firstCreate = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Idempotency-Key' => $idempotencyKey,
        ])->postJson('/api/v1/customer/kyc/sessions', [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
            'consent_version' => '2026.1',
            'privacy_notice_version' => '2026.1',
            'return_url' => "/properties/{$property->slug}/reserve",
        ]);

        $firstCreate->assertCreated()
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.status', CustomerKycStatus::InProgress->value);

        $attemptReference = (string) $firstCreate->json('data.attempt_reference');
        $hostedUrl = (string) $firstCreate->json('data.hosted_url');
        $this->assertNotEmpty($hostedUrl);

        // Idempotent replay returns same session cleanly
        $replay = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Idempotency-Key' => $idempotencyKey,
        ])->postJson('/api/v1/customer/kyc/sessions', [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
        ]);
        $replay->assertOk()
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.attempt_reference', $attemptReference);

        $this->assertSame(1, CustomerVerificationAttempt::query()->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('customer_kyc_consents', [
            'user_id' => $user->id,
            'accepted' => true,
            'consent_version' => '2026.1',
        ]);

        // Extract state token from sandbox hosted URL & test tampered callback signature rejection
        parse_str((string) parse_url($hostedUrl, PHP_URL_QUERY), $queryParams);
        $state = (string) ($queryParams['state'] ?? '');
        $this->assertNotEmpty($state);

        $tamperedCallback = $this->actingAs($user, 'web')->get(route('kyc.callback', [
            'provider' => 'sandbox',
            'state' => $state,
            'outcome' => 'verified',
            'sig' => 'tampered-signature',
        ]));
        $tamperedCallback->assertRedirect(route('customer.kyc.index'));
        $tamperedCallback->assertSessionHasErrors('callback');

        $user->refresh();
        $this->assertSame(CustomerKycStatus::InProgress, $user->identityVerification->status);

        // Signed callback verifies customer and redirects safely back to preserved reservation return_url
        $sandbox = app(SandboxTestIdentityVerificationProvider::class);
        $validSig = $sandbox->signCallbackOutcome($attemptReference, $state, 'verified');

        $validCallback = $this->actingAs($user, 'web')->get(route('kyc.callback', [
            'provider' => 'sandbox',
            'state' => $state,
            'outcome' => 'verified',
            'sig' => $validSig,
        ]));
        $validCallback->assertRedirect("/properties/{$property->slug}/reserve");

        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(CustomerKycStatus::Verified, $verification->status);
        $this->assertSame('XXXX-XXXX-9999', $verification->masked_identifier);
        $this->assertSame('Aarav Sharma', $verification->verified_name_encrypted);

        // Raw database value must be ciphertext, never plaintext
        $rawEncrypted = DB::table('customer_identity_verifications')->where('id', $verification->id)->value('verified_name_encrypted');
        $this->assertNotSame('Aarav Sharma', $rawEncrypted);

        // Booking succeeds now that KYC is verified
        $this->app['auth']->forgetGuards();
        $bookingPayload = $this->validReservationPayload($property, $roomType);
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/customer/reservations', $bookingPayload)
            ->assertCreated();

        // Owner sees ONLY minimized verification badge, zero PII or masked numbers
        $this->app['auth']->forgetGuards();
        $ownerToken = $owner->createToken('owner')->plainTextToken;
        $reservation = Reservation::query()->where('submission_token', $bookingPayload['submission_token'])->firstOrFail();
        $ownerRes = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->getJson("/api/v1/owner/reservations/{$reservation->booking_reference}");

        $ownerRes->assertOk()
            ->assertJsonPath('data.customer_kyc.status', 'verified')
            ->assertJsonPath('data.customer_kyc.is_verified', true)
            ->assertJsonPath('data.customer_kyc.status_label', 'Primary Guest Identity Verified')
            ->assertJsonMissingPath('data.customer_kyc.masked_identifier')
            ->assertJsonMissingPath('data.customer_kyc.identifier_hash')
            ->assertJsonMissingPath('data.customer_kyc.verified_name');
    }

    public function test_webhook_signature_verification_deduplication_and_out_of_order_protection(): void
    {
        $this->enableSandboxKyc(true);

        $user = $this->createCustomerUser();
        $orchestrator = app(CustomerKycOrchestrator::class);
        $sandbox = app(SandboxTestIdentityVerificationProvider::class);

        $session = $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::DrivingLicence->value,
            'consent_accepted' => true,
        ]);
        $attemptRef = $session['attempt']->attempt_reference;

        $verifiedPayload = json_encode([
            'event_id' => 'EVT-KYC-2001',
            'event_type' => 'verification.completed',
            'attempt_reference' => $attemptRef,
            'status' => CustomerKycStatus::Verified->value,
            'document_type' => CustomerKycDocumentType::DrivingLicence->value,
            'verified_name' => $user->name,
            'identifier' => 'DL1420110099123',
            'event_timestamp' => CarbonImmutable::now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        // Invalid signature rejected with 403
        $this->postJson('/webhooks/identity-verification/sandbox', json_decode($verifiedPayload, true))
            ->assertStatus(403)
            ->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');

        $sig = $sandbox->signWebhookBody($verifiedPayload);

        // Valid webhook verifies record and masks DL suffix cleanly
        $this->call(
            'POST',
            '/webhooks/identity-verification/sandbox',
            [],
            [],
            [],
            ['HTTP_X_SANDBOX_KYC_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'],
            $verifiedPayload,
        )->assertOk()
            ->assertJsonPath('status', 'processed')
            ->assertJsonPath('duplicate', false);

        // Replay of exact same event_id deduplicated
        $this->call(
            'POST',
            '/webhooks/identity-verification/sandbox',
            [],
            [],
            [],
            ['HTTP_X_SANDBOX_KYC_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'],
            $verifiedPayload,
        )->assertOk()
            ->assertJsonPath('status', 'duplicate')
            ->assertJsonPath('duplicate', true);

        $this->assertSame(1, CustomerKycWebhookEvent::query()->where('provider_event_id', 'EVT-KYC-2001')->count());

        // Stale failed webhook for same already-verified attempt cannot downgrade status
        $staleFailed = json_encode([
            'event_id' => 'EVT-KYC-2002-STALE',
            'event_type' => 'verification.failed',
            'attempt_reference' => $attemptRef,
            'status' => CustomerKycStatus::Failed->value,
            'error_code' => 'TIMEOUT',
            'error_message' => 'Stale failure event',
            'event_timestamp' => CarbonImmutable::now()->subMinute()->toIso8601String(),
        ], JSON_THROW_ON_ERROR);
        $staleSig = $sandbox->signWebhookBody($staleFailed);

        $this->call(
            'POST',
            '/webhooks/identity-verification/sandbox',
            [],
            [],
            [],
            ['HTTP_X_SANDBOX_KYC_SIGNATURE' => $staleSig, 'CONTENT_TYPE' => 'application/json'],
            $staleFailed,
        )->assertOk()
            ->assertJsonPath('status', 'ignored_out_of_order');

        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(CustomerKycStatus::Verified, $verification->status);
        $this->assertSame('XXXX-9123', $verification->masked_identifier);
    }

    public function test_cross_customer_idor_guard_isolation_and_production_sandbox_rejection(): void
    {
        $this->enableSandboxKyc(true);

        $customerA = $this->createCustomerUser();
        $customerB = $this->createCustomerUser();
        $owner = $this->createActiveOwner();

        $session = app(CustomerKycOrchestrator::class)->initiateSession($customerA, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::VoterId->value,
            'consent_accepted' => true,
        ]);
        $ref = $session['attempt']->attempt_reference;

        // Customer B cannot inspect or cancel Customer A's attempt
        $tokenB = $customerB->createToken('mobile-b')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson("/api/v1/customer/kyc/sessions/{$ref}")
            ->assertNotFound();
        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson("/api/v1/customer/kyc/sessions/{$ref}/cancel")
            ->assertNotFound();

        // Owner token cannot call customer KYC endpoints
        $this->app['auth']->forgetGuards();
        $ownerToken = $owner->createToken('owner')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->getJson('/api/v1/customer/kyc/status')
            ->assertForbidden();

        // Customer cannot reach Admin KYC console
        $this->app['auth']->forgetGuards();
        $this->actingAs($customerA, 'web')
            ->get(route('admin.customer-kyc.index'))
            ->assertRedirect(route('admin.login'));

        // Production environment strictly blocks sandbox provider
        $originalEnv = app()->environment();
        $this->app->detectEnvironment(fn (): string => 'production');
        try {
            $this->expectException(InvalidProviderConfigurationException::class);
            app(IdentityVerificationProviderManager::class)->provider('sandbox');
        } finally {
            $this->app->detectEnvironment(fn (): string => $originalEnv);
        }
    }

    public function test_decentro_provider_handles_session_creation_unavailability_and_hmac_webhooks(): void
    {
        config([
            'malon.customer_kyc.enabled' => true,
            'malon.customer_kyc.required_for_booking' => true,
            'malon.customer_kyc.provider' => 'decentro',
            'malon.customer_kyc.providers.decentro.base_url' => 'https://in.staging.decentro.tech',
            'malon.customer_kyc.providers.decentro.client_id' => 'client_123',
            'malon.customer_kyc.providers.decentro.client_secret' => 'secret_123',
            'malon.customer_kyc.providers.decentro.module_secret' => 'module_123',
            'malon.customer_kyc.providers.decentro.webhook_secret' => 'whsec_test_decentro',
        ]);

        $user = $this->createCustomerUser();
        $token = $user->createToken('mobile')->plainTextToken;

        // First call fails after Http retry(2, 200) (3 attempts returning 503), next calls succeed (200)
        Http::fake([
            'https://in.staging.decentro.tech/v2/kyc/workflows/uistream' => Http::sequence()
                ->push(['message' => 'downstream busy'], 503)
                ->push(['message' => 'downstream busy'], 503)
                ->push(['message' => 'downstream busy'], 503)
                ->push([
                    'decentroTxnId' => 'DC_TXN_9988',
                    'responseCode' => 'S00000',
                    'data' => [
                        'url' => 'https://digilocker.staging.decentro.tech/session/abc',
                    ],
                ], 200)
                ->push([
                    'decentroTxnId' => 'DC_TXN_9990',
                    'responseCode' => 'S00000',
                    'data' => [
                        'url' => 'https://digilocker.staging.decentro.tech/session/def',
                    ],
                ], 200),
        ]);

        // Provider 503 maps gracefully to 503 KYC_PROVIDER_UNAVAILABLE without throwing 500
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/customer/kyc/sessions', [
                'verification_method' => CustomerKycMethod::DigiLocker->value,
                'document_type' => CustomerKycDocumentType::Aadhaar->value,
                'consent_accepted' => true,
            ])
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'KYC_PROVIDER_UNAVAILABLE');

        // Subsequent Decentro UIStream call succeeds cleanly with mapped DIGILOCKER_AADHAAR UIStream
        $create = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/customer/kyc/sessions', [
                'verification_method' => CustomerKycMethod::DigiLocker->value,
                'document_type' => CustomerKycDocumentType::Aadhaar->value,
                'consent_accepted' => true,
            ]);
        $create->assertCreated()
            ->assertJsonPath('data.provider', 'decentro_digilocker')
            ->assertJsonPath('data.hosted_url', 'https://digilocker.staging.decentro.tech/session/abc');

        Http::assertSent(static function ($request): bool {
            return $request->url() === 'https://in.staging.decentro.tech/v2/kyc/workflows/uistream'
                && $request->hasHeader('client_id', 'client_123')
                && $request->hasHeader('client_secret', 'secret_123')
                && $request->hasHeader('module_secret', 'module_123')
                && ($request->data()['uistream'] ?? null) === 'DIGILOCKER_AADHAAR';
        });

        $attemptRef = (string) $create->json('data.attempt_reference');

        // Hex signature or invalid X-Signature must be rejected (Decentro sends Base64 HMAC on X-Signature)
        $webhookBody = json_encode([
            'initialDecentroTxnId' => 'DC_TXN_9988',
            'decentroTxnId' => 'DC_TXN_9988',
            'referenceId' => $attemptRef,
            'callback_transaction_id' => 'CB_TXN_001',
            'uiStream' => 'DIGILOCKER_AADHAAR',
            'stage' => 'DIGILOCKER_SESSION_COMPLETED',
            'isTerminal' => true,
            'consentGiven' => true,
            'responseKey' => 'success_uistream_documents_fetch',
            'documents' => [
                [
                    'docType' => 'ADHAR',
                    'fetchStatus' => 'SUCCESS',
                    'fetchedOn' => '2026-12-04T00:00:00Z',
                ],
            ],
            'data' => [
                'name' => $user->name,
                'aadhaar' => '123456789012',
                'issuer' => 'UIDAI DigiLocker',
            ],
        ], JSON_THROW_ON_ERROR);
        $hexSig = hash_hmac('sha256', $webhookBody, 'whsec_test_decentro');
        $base64Sig = base64_encode(hash_hmac('sha256', $webhookBody, 'whsec_test_decentro', true));

        $this->call(
            'POST',
            '/webhooks/identity-verification/decentro_digilocker',
            [],
            [],
            [],
            ['HTTP_X_SIGNATURE' => $hexSig, 'CONTENT_TYPE' => 'application/json'],
            $webhookBody,
        )->assertStatus(403);

        // Valid Decentro webhook signed with Base64 X-Signature verifies customer with UIDAI XXXX-XXXX-last4 mask
        $this->call(
            'POST',
            '/webhooks/identity-verification/decentro_digilocker',
            [],
            [],
            [],
            ['HTTP_X_SIGNATURE' => $base64Sig, 'CONTENT_TYPE' => 'application/json'],
            $webhookBody,
        )->assertOk()->assertJsonPath('status', 'processed');

        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(CustomerKycStatus::Verified, $verification->status);
        $this->assertSame('XXXX-XXXX-9012', $verification->masked_identifier);

        // Ensure webhook metadata stored in DB NEVER kept raw Aadhaar 12-digit number
        $webhookRecord = CustomerKycWebhookEvent::query()->where('provider', 'decentro_digilocker')->firstOrFail();
        $this->assertStringNotContainsString('123456789012', json_encode($webhookRecord->sanitized_metadata, JSON_THROW_ON_ERROR));

        // Partial document retrieval (fetchStatus != SUCCESS), consentGiven=false, isTerminal=false, incomplete evidence
        $partialUser = $this->createCustomerUser(['name' => 'Partial Guest']);
        $partialToken = $partialUser->createToken('mobile-partial')->plainTextToken;
        $partialCreate = $this->withHeader('Authorization', 'Bearer '.$partialToken)
            ->postJson('/api/v1/customer/kyc/sessions', [
                'verification_method' => CustomerKycMethod::DigiLocker->value,
                'document_type' => CustomerKycDocumentType::Aadhaar->value,
                'consent_accepted' => true,
            ])->assertCreated();
        $partialRef = (string) $partialCreate->json('data.attempt_reference');

        // 1) Non-terminal intermediate callback -> PendingVerification
        $nonTerminalBody = json_encode([
            'initialDecentroTxnId' => 'DC_TXN_9990',
            'referenceId' => $partialRef,
            'callback_transaction_id' => 'CB_TXN_NONTERM',
            'stage' => 'DIGILOCKER_CONSENT_PENDING',
            'isTerminal' => false,
            'consentGiven' => true,
        ], JSON_THROW_ON_ERROR);
        $this->call(
            'POST',
            '/webhooks/identity-verification/decentro_digilocker',
            [],
            [],
            [],
            ['HTTP_X_SIGNATURE' => base64_encode(hash_hmac('sha256', $nonTerminalBody, 'whsec_test_decentro', true)), 'CONTENT_TYPE' => 'application/json'],
            $nonTerminalBody,
        )->assertOk()->assertJsonPath('status', 'processed');
        $this->assertSame(
            CustomerKycStatus::PendingVerification,
            CustomerVerificationAttempt::query()->where('attempt_reference', $partialRef)->firstOrFail()->status,
        );

        // 2) Partial document fetch failure -> Failed with PARTIAL_DOCUMENT_RETRIEVAL
        $partialFailBody = json_encode([
            'initialDecentroTxnId' => 'DC_TXN_9990',
            'referenceId' => $partialRef,
            'callback_transaction_id' => 'CB_TXN_PARTIAL_FAIL',
            'stage' => 'DIGILOCKER_SESSION_COMPLETED',
            'isTerminal' => true,
            'consentGiven' => true,
            'responseKey' => 'success_uistream_documents_fetch',
            'documents' => [
                ['docType' => 'ADHAR', 'fetchStatus' => 'FAILED'],
            ],
            'data' => ['name' => $partialUser->name],
        ], JSON_THROW_ON_ERROR);
        $this->call(
            'POST',
            '/webhooks/identity-verification/decentro_digilocker',
            [],
            [],
            [],
            ['HTTP_X_SIGNATURE' => base64_encode(hash_hmac('sha256', $partialFailBody, 'whsec_test_decentro', true)), 'CONTENT_TYPE' => 'application/json'],
            $partialFailBody,
        )->assertOk()->assertJsonPath('status', 'processed');
        $partialAttempt = CustomerVerificationAttempt::query()->where('attempt_reference', $partialRef)->firstOrFail();
        $this->assertSame(CustomerKycStatus::Failed, $partialAttempt->status);
        $this->assertSame('PARTIAL_DOCUMENT_RETRIEVAL', $partialAttempt->sanitized_error_code);
    }

    public function test_admin_roles_manual_review_revocation_audit_immutability_and_consent_withdrawal(): void
    {
        $this->enableSandboxKyc(true);

        $user = $this->createCustomerUser(['name' => 'Manual Review Guest']);
        $orchestrator = app(CustomerKycOrchestrator::class);

        $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::AlternativeManualReview->value,
            'document_type' => CustomerKycDocumentType::IndianPassport->value,
            'consent_accepted' => true,
        ]);

        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(CustomerKycStatus::ManualReview, $verification->status);

        // Finance admin is forbidden; PropertyVerification can view/approve (no revoke); SuperAdmin can revoke
        $financeAdmin = Admin::factory()->role(AdminRole::Finance)->withTwoFactor()->create();
        $verifierAdmin = Admin::factory()->role(AdminRole::PropertyVerification)->withTwoFactor()->create();
        $superAdmin = Admin::factory()->role(AdminRole::SuperAdmin)->withTwoFactor()->create();

        $this->actingAs($financeAdmin, 'admin')
            ->get(route('admin.customer-kyc.index'))
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($verifierAdmin, 'admin')
            ->get(route('admin.customer-kyc.show', $verification))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/kyc/show')
                ->where('verification.verification_reference', $verification->verification_reference)
                ->where('capabilities.canReview', true)
                ->where('capabilities.canRevoke', false),
            );

        // Evidence-backed manual approval works for PropertyVerification admin
        $this->actingAs($verifierAdmin, 'admin')
            ->post(route('admin.customer-kyc.approve-manual', $verification), [
                'document_type' => CustomerKycDocumentType::IndianPassport->value,
                'verified_name' => 'Manual Review Guest',
                'masked_identifier' => 'Z9988776',
                'evidence_reference' => 'DIGILOCKER-FALLBACK-TICKET-404',
                'reason' => 'Verified original passport details against signed inspection checklist.',
            ])
            ->assertRedirect();

        $verification->refresh();
        $this->assertSame(CustomerKycStatus::Verified, $verification->status);
        $this->assertSame('XXXX-8776', $verification->masked_identifier);

        // PropertyVerification cannot revoke; SuperAdmin can revoke
        $this->actingAs($verifierAdmin, 'admin')
            ->post(route('admin.customer-kyc.revoke', $verification), [
                'reason' => 'Unauthorized attempt to revoke',
            ])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($superAdmin, 'admin')
            ->post(route('admin.customer-kyc.revoke', $verification), [
                'reason' => 'Suspected impersonation claim requires fresh verification',
            ])
            ->assertRedirect();

        $verification->refresh();
        $this->assertSame(CustomerKycStatus::Revoked, $verification->status);

        // Immutable audit trail blocks updates and deletes
        $event = CustomerKycEvent::query()->where('verification_id', $verification->id)->firstOrFail();
        $updated = false;
        try {
            $event->forceFill(['reason' => 'tampered'])->save();
        } catch (LogicException) {
            $updated = true;
        }
        $this->assertTrue($updated);

        $deleted = false;
        try {
            $event->delete();
        } catch (LogicException) {
            $deleted = true;
        }
        $this->assertTrue($deleted);

        // Consent withdrawal cleans verified attributes while retaining consent audit history
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('mobile')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/customer/kyc/consent/withdraw', [
                'reason' => 'Customer exercises privacy right to withdraw KYC consent',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', CustomerKycStatus::Revoked->value);

        $verification->refresh();
        $this->assertNull($verification->verified_name_encrypted);
        $this->assertNull($verification->masked_identifier);
        $this->assertDatabaseMissing('customer_kyc_consents', [
            'user_id' => $user->id,
            'withdrawn_at' => null,
        ]);
    }

    public function test_masking_service_profile_name_change_reverification_and_scheduler_expiry(): void
    {
        $this->enableSandboxKyc(true);

        /** @var CustomerKycMaskingService $masking */
        $masking = app(CustomerKycMaskingService::class);
        $sanitized = $masking->sanitizeArray([
            'aadhaar_number' => '999988887777',
            'nested' => ['client_secret' => 'topsecret', 'note' => 'User entered 9999 8888 7777 in note'],
        ]);
        $this->assertSame('[REDACTED]', $sanitized['aadhaar_number']);
        $this->assertSame('[REDACTED]', $sanitized['nested']['client_secret']);
        $this->assertStringNotContainsString('9999 8888 7777', $sanitized['nested']['note']);

        // Verified customer changing profile legal name triggers reverification_required
        $user = $this->createCustomerUser(['name' => 'Original Name']);
        $orchestrator = app(CustomerKycOrchestrator::class);
        $admin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();

        $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::AlternativeManualReview->value,
            'document_type' => CustomerKycDocumentType::DrivingLicence->value,
            'consent_accepted' => true,
        ]);
        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->firstOrFail();
        $orchestrator->approveManualReview($admin, $verification, [
            'document_type' => CustomerKycDocumentType::DrivingLicence->value,
            'verified_name' => 'Original Name',
            'masked_identifier' => '4321',
            'evidence_reference' => 'EV-001',
            'reason' => 'Approved manual review for legal name test',
        ]);

        $token = $user->createToken('mobile')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/customer/profile', ['name' => 'Updated Legal Name'])
            ->assertOk();

        $verification->refresh();
        $this->assertTrue($verification->reverification_required);

        // Maintenance command expires overdue attempts and expired verifications
        $expiredAttemptUser = $this->createCustomerUser();
        $session = $orchestrator->initiateSession($expiredAttemptUser, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
        ]);
        CustomerVerificationAttempt::query()
            ->whereKey($session['attempt']->id)
            ->update(['expires_at' => CarbonImmutable::now()->subMinutes(5)]);

        $expiredVerifUser = $this->createCustomerUser();
        $vExpired = new CustomerIdentityVerification;
        $vExpired->forceFill([
            'user_id' => $expiredVerifUser->id,
            'verification_reference' => 'KYC-EXP-001',
            'provider' => 'sandbox',
            'verification_method' => CustomerKycMethod::DigiLocker,
            'document_type' => CustomerKycDocumentType::Aadhaar,
            'status' => CustomerKycStatus::Verified,
            'verified_at' => CarbonImmutable::now()->subYear(),
            'expires_at' => CarbonImmutable::now()->subHour(),
        ])->save();

        $this->artisan('malon:kyc:maintain')->assertExitCode(0);

        $this->assertSame(CustomerKycStatus::Expired, $session['attempt']->fresh()->status);
        $this->assertSame(CustomerKycStatus::Expired, $vExpired->fresh()->status);
    }

    public function test_identity_matching_document_mismatch_and_non_blocking_duplicate_signal(): void
    {
        $this->enableSandboxKyc(true);

        $matcher = app(CustomerKycIdentityMatcher::class);
        $this->assertTrue($matcher->match('Dr. Priya R. Nair', 'PRIYA R NAIR')['matched']);
        $this->assertTrue($matcher->match('Suresh Kumar', 'Suresh Kmr')['matched']);
        $this->assertFalse($matcher->match('Priya Nair', 'Ramesh Verma')['matched']);

        $orchestrator = app(CustomerKycOrchestrator::class);
        $sandbox = app(SandboxTestIdentityVerificationProvider::class);

        // 1) Material name mismatch routes cleanly to ManualReview rather than rejecting minor spelling or auto-verifying mismatch
        $userMismatch = $this->createCustomerUser(['name' => 'Priya Nair']);
        $mismatchSession = $orchestrator->initiateSession($userMismatch, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
        ]);
        $mismatchBody = json_encode([
            'event_id' => 'EVT-NAME-MISMATCH-1',
            'event_type' => 'verification.completed',
            'attempt_reference' => $mismatchSession['attempt']->attempt_reference,
            'status' => CustomerKycStatus::Verified->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'verified_name' => 'Completely Different Stranger',
            'identifier' => '123456788821',
            'issuer_name' => 'UIDAI DigiLocker',
            'evidence_reference' => 'EVD-MISMATCH-1',
        ], JSON_THROW_ON_ERROR);
        $this->call(
            'POST',
            '/webhooks/identity-verification/sandbox',
            [],
            [],
            [],
            ['HTTP_X_SANDBOX_KYC_SIGNATURE' => $sandbox->signWebhookBody($mismatchBody), 'CONTENT_TYPE' => 'application/json'],
            $mismatchBody,
        )->assertOk()->assertJsonPath('status', 'processed');

        $mismatchVerif = CustomerIdentityVerification::query()->where('user_id', $userMismatch->id)->firstOrFail();
        $this->assertSame(CustomerKycStatus::ManualReview, $mismatchVerif->status);
        $this->assertSame('IDENTITY_NAME_MISMATCH', $mismatchVerif->last_sanitized_error_code);

        // 2) Document type mismatch rejects outcome with DOCUMENT_TYPE_MISMATCH
        $userDocMismatch = $this->createCustomerUser(['name' => 'Kiran Patel']);
        $dlSession = $orchestrator->initiateSession($userDocMismatch, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::DrivingLicence->value,
            'consent_accepted' => true,
        ]);
        $wrongDocBody = json_encode([
            'event_id' => 'EVT-DOC-MISMATCH-1',
            'event_type' => 'verification.completed',
            'attempt_reference' => $dlSession['attempt']->attempt_reference,
            'status' => CustomerKycStatus::Verified->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'verified_name' => 'Kiran Patel',
            'identifier' => '123456787733',
            'issuer_name' => 'UIDAI DigiLocker',
            'evidence_reference' => 'EVD-DOC-1',
        ], JSON_THROW_ON_ERROR);
        $this->call(
            'POST',
            '/webhooks/identity-verification/sandbox',
            [],
            [],
            [],
            ['HTTP_X_SANDBOX_KYC_SIGNATURE' => $sandbox->signWebhookBody($wrongDocBody), 'CONTENT_TYPE' => 'application/json'],
            $wrongDocBody,
        )->assertOk()->assertJsonPath('status', 'processed');

        $wrongDocVerif = CustomerIdentityVerification::query()->where('user_id', $userDocMismatch->id)->firstOrFail();
        $this->assertSame(CustomerKycStatus::Failed, $wrongDocVerif->status);
        $this->assertSame('DOCUMENT_TYPE_MISMATCH', $wrongDocVerif->last_sanitized_error_code);

        // 3) Aadhaar non-raw-UID hashing incorporates evidence reference; shared hash emits non-blocking duplicate_identity_signal
        $masking = app(CustomerKycMaskingService::class);
        $hashA = $masking->hashIdentifier('123456789012', CustomerKycDocumentType::Aadhaar, 'EVID-1');
        $hashB = $masking->hashIdentifier('123456789012', CustomerKycDocumentType::Aadhaar, 'EVID-2');
        $this->assertNotNull($hashA);
        $this->assertNotSame($hashA, $hashB);
        $this->assertSame('XXXX-XXXX-9012', $masking->maskIdentifier('123456789012', CustomerKycDocumentType::Aadhaar));

        $cust1 = $this->createCustomerUser(['name' => 'Ananya Sharma']);
        $cust2 = $this->createCustomerUser(['name' => 'Ananya Sharma']);
        foreach ([[$cust1, 'EVT-DUP-1'], [$cust2, 'EVT-DUP-2']] as [$cust, $evt]) {
            $s = $orchestrator->initiateSession($cust, [
                'verification_method' => CustomerKycMethod::DigiLocker->value,
                'document_type' => CustomerKycDocumentType::Aadhaar->value,
                'consent_accepted' => true,
            ]);
            $dupBody = json_encode([
                'event_id' => $evt,
                'event_type' => 'verification.completed',
                'attempt_reference' => $s['attempt']->attempt_reference,
                'status' => CustomerKycStatus::Verified->value,
                'document_type' => CustomerKycDocumentType::Aadhaar->value,
                'verified_name' => 'Ananya Sharma',
                'identifier' => 'XXXX-XXXX-5544',
                'issuer_name' => 'UIDAI DigiLocker',
                'evidence_reference' => 'SHARED-TXN-EVIDENCE',
            ], JSON_THROW_ON_ERROR);
            $this->call(
                'POST',
                '/webhooks/identity-verification/sandbox',
                [],
                [],
                [],
                ['HTTP_X_SANDBOX_KYC_SIGNATURE' => $sandbox->signWebhookBody($dupBody), 'CONTENT_TYPE' => 'application/json'],
                $dupBody,
            )->assertOk();
        }

        $verif2 = CustomerIdentityVerification::query()->where('user_id', $cust2->id)->firstOrFail();
        $this->assertSame(CustomerKycStatus::Verified, $verif2->status);
        $this->assertTrue(
            CustomerKycEvent::query()
                ->where('verification_id', $verif2->id)
                ->where('event_type', 'duplicate_identity_signal')
                ->exists(),
        );
    }

    public function test_hmac_key_rotation_cross_account_callback_block_and_account_deletion_scrubs_webhook_metadata(): void
    {
        $this->enableSandboxKyc(true);

        // Configure primary key plus rotated previous key
        config([
            'malon.customer_kyc.hmac_key' => 'primary-hmac-secret-2026',
            'malon.customer_kyc.hmac_previous_keys' => ['legacy-hmac-secret-2025'],
        ]);

        $masking = app(CustomerKycMaskingService::class);
        $rawState = 'state-token-rotation-abc123';
        $legacyHash = hash_hmac('sha256', $rawState, 'legacy-hmac-secret-2025');
        $this->assertTrue($masking->matchesCallbackStateHash($rawState, $legacyHash));

        $customerA = $this->createCustomerUser(['name' => 'Owner Callback Customer']);
        $customerB = $this->createCustomerUser(['name' => 'Other Signed In Customer']);

        // Store attempt signed under previous rotated key
        $orchestrator = app(CustomerKycOrchestrator::class);
        $session = $orchestrator->initiateSession($customerA, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::IndianPassport->value,
            'consent_accepted' => true,
        ]);
        $attempt = $session['attempt'];
        CustomerVerificationAttempt::query()
            ->whereKey($attempt->id)
            ->update(['callback_state_hash' => $legacyHash]);

        $sandbox = app(SandboxTestIdentityVerificationProvider::class);
        $validSig = $sandbox->signCallbackOutcome($attempt->attempt_reference, $rawState, 'verified');

        // Cross-account logged-in customer visiting Customer A's callback URL must be rejected cleanly
        $this->actingAs($customerB, 'web')
            ->get(route('kyc.callback', [
                'provider' => 'sandbox',
                'state' => $rawState,
                'outcome' => 'verified',
                'sig' => $validSig,
            ]))
            ->assertRedirect(route('customer.kyc.index'));
        $this->assertSame(CustomerKycStatus::InProgress, $attempt->fresh()->status);

        // Original Customer A completing callback with legacy-key state succeeds seamlessly
        $this->actingAs($customerA, 'web')
            ->get(route('kyc.callback', [
                'provider' => 'sandbox',
                'state' => $rawState,
                'outcome' => 'verified',
                'sig' => $validSig,
            ]))
            ->assertRedirect(route('customer.kyc.index'));
        $this->assertSame(CustomerKycStatus::Verified, $attempt->fresh()->status);

        // Customer KYC Appeal support route & category are available on web and mobile API
        $this->actingAs($customerA, 'web')
            ->get('/support/tickets?category=kyc_verification_appeal&subject=Identity+Verification+Appeal')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('prefill.category', 'kyc_verification_appeal')
                ->where('prefill.subject', 'Identity Verification Appeal'));

        $tokenA = $customerA->createToken('mobile-appeal')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/v1/customer/support-tickets', [
                'subject' => 'Request manual name check',
                'category' => 'kyc_verification_appeal',
                'priority' => 'standard',
                'message' => 'My DigiLocker name uses an initial extension and needs Trust review.',
            ])
            ->assertCreated();

        // Account deletion scrubs customer_kyc_webhook_events metadata cleanly
        $deleteUser = $this->createCustomerUser(['name' => 'Delete Account Guest', 'password' => bcrypt('SecretPass#2026')]);
        $deleteSession = $orchestrator->initiateSession($deleteUser, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
        ]);
        $deleteWebhook = json_encode([
            'event_id' => 'EVT-DELETE-SCRUB-1',
            'event_type' => 'verification.completed',
            'attempt_reference' => $deleteSession['attempt']->attempt_reference,
            'status' => CustomerKycStatus::Verified->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'verified_name' => 'Delete Account Guest',
            'identifier' => 'XXXX-XXXX-4411',
            'issuer_name' => 'UIDAI DigiLocker',
        ], JSON_THROW_ON_ERROR);
        $this->call(
            'POST',
            '/webhooks/identity-verification/sandbox',
            [],
            [],
            [],
            ['HTTP_X_SANDBOX_KYC_SIGNATURE' => $sandbox->signWebhookBody($deleteWebhook), 'CONTENT_TYPE' => 'application/json'],
            $deleteWebhook,
        )->assertOk();

        $this->actingAs($deleteUser, 'web')
            ->delete('/settings/profile', ['password' => 'SecretPass#2026'])
            ->assertRedirect('/');

        $scrubbedEvent = CustomerKycWebhookEvent::query()->where('provider_event_id', 'EVT-DELETE-SCRUB-1')->firstOrFail();
        $this->assertNull($scrubbedEvent->attempt_reference);
        $this->assertSame(['redacted_on_account_deletion' => true], $scrubbedEvent->sanitized_metadata);
    }

    public function test_privacy_retention_evidence_guard_audit_minimization_and_production_sandbox_isolation(): void
    {
        $this->enableSandboxKyc(true);

        /** @var CustomerKycMaskingService $masking */
        $masking = app(CustomerKycMaskingService::class);

        // 1) aadhaar:{last4}:{evidence} never accepts a raw 12-digit Aadhaar sequence inside evidenceReference
        $this->assertNull($masking->sanitizeEvidenceReference('123456789012'));
        $this->assertNull($masking->sanitizeEvidenceReference('UID-1234-5678-9012'));
        $this->assertNull($masking->hashIdentifier('123456789012', CustomerKycDocumentType::Aadhaar, '1234-5678-9012'));
        $this->assertNotNull($masking->hashIdentifier('123456789012', CustomerKycDocumentType::Aadhaar, 'DC_TXN_998877'));

        // 2) Manual approval rejects 12-digit Aadhaar numbers entered into evidence_reference or reason
        $admin = Admin::factory()->role(AdminRole::PropertyVerification)->withTwoFactor()->create();
        $manualUser = $this->createCustomerUser(['name' => 'Manual Evidence User']);
        $orchestrator = app(CustomerKycOrchestrator::class);
        $manualSession = $orchestrator->initiateSession($manualUser, [
            'verification_method' => CustomerKycMethod::AlternativeManualReview->value,
            'document_type' => CustomerKycDocumentType::VoterId->value,
            'consent_accepted' => true,
        ]);

        $manualVerification = CustomerIdentityVerification::query()->findOrFail($manualSession['attempt']->verification_id);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.customer-kyc.approve-manual', $manualVerification), [
                'document_type' => CustomerKycDocumentType::VoterId->value,
                'verified_name' => 'Manual Evidence User',
                'evidence_reference' => 'AADHAAR-123456789012',
                'reason' => 'Checked card cleanly.',
            ])
            ->assertSessionHasErrors('evidence_reference');

        // 3) Append-only audit events omit plaintext customer actor names & PII, and webhook metadata strips PII keys
        $custEvent = CustomerKycEvent::query()->where('verification_id', $manualSession['attempt']->verification_id)->firstOrFail();
        $this->assertNull($custEvent->actor_name);

        $digitalUser = $this->createCustomerUser(['name' => 'Privacy Sensitive Guest', 'email' => 'privacy.guest@example.test', 'phone' => '9876500112']);
        $digitalSession = $orchestrator->initiateSession($digitalUser, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
        ], '203.0.113.10', 'MalonStays-QA/1.0');

        $sandbox = app(SandboxTestIdentityVerificationProvider::class);
        $webhookPayload = json_encode([
            'event_id' => 'EVT-PRIVACY-CHECK-1',
            'event_type' => 'verification.completed',
            'attempt_reference' => $digitalSession['attempt']->attempt_reference,
            'status' => CustomerKycStatus::Verified->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'verified_name' => 'Privacy Sensitive Guest',
            'name' => 'Privacy Sensitive Guest',
            'email' => 'privacy.guest@example.test',
            'phone' => '9876500112',
            'identifier' => '998877665544',
            'issuer_name' => 'UIDAI DigiLocker',
            'evidence_reference' => 'EVT-REF-PRIVACY-1',
        ], JSON_THROW_ON_ERROR);

        $this->call(
            'POST',
            '/webhooks/identity-verification/sandbox',
            [],
            [],
            [],
            ['HTTP_X_SANDBOX_KYC_SIGNATURE' => $sandbox->signWebhookBody($webhookPayload), 'CONTENT_TYPE' => 'application/json'],
            $webhookPayload,
        )->assertOk();

        $webhookRow = CustomerKycWebhookEvent::query()->where('provider_event_id', 'EVT-PRIVACY-CHECK-1')->firstOrFail();
        $webhookJson = json_encode($webhookRow->sanitized_metadata, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Privacy Sensitive Guest', $webhookJson);
        $this->assertStringNotContainsString('privacy.guest@example.test', $webhookJson);
        $this->assertStringNotContainsString('9876500112', $webhookJson);
        $this->assertStringNotContainsString('998877665544', $webhookJson);

        $outcomeEvent = CustomerKycEvent::query()
            ->where('verification_id', $digitalSession['attempt']->verification_id)
            ->where('event_type', 'outcome_verified')
            ->firstOrFail();
        $outcomeJson = json_encode($outcomeEvent->metadata, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Privacy Sensitive Guest', $outcomeJson);
        $this->assertArrayNotHasKey('verified_name', $outcomeEvent->metadata ?? []);

        // 4) Consent withdrawal scrubs verifications, attempts, and webhook metadata across tables
        $orchestrator->withdrawConsent($digitalUser, 'Customer wants identity records scrubbed cleanly');
        $verif = CustomerIdentityVerification::query()->where('user_id', $digitalUser->id)->firstOrFail();
        $attempt = CustomerVerificationAttempt::query()->where('user_id', $digitalUser->id)->firstOrFail();
        $webhookAfterWithdraw = $webhookRow->fresh();

        $this->assertNull($verif->verified_name_encrypted);
        $this->assertNull($verif->masked_identifier);
        $this->assertNull($verif->identifier_hash);
        $this->assertNull($verif->evidence_reference);
        $this->assertNull($verif->provider_reference);
        $this->assertNull($attempt->hosted_url_encrypted);
        $this->assertNull($attempt->callback_state_hash);
        $this->assertNull($attempt->return_url);
        $this->assertSame(['redacted_on_consent_withdrawal' => true], $webhookAfterWithdraw->sanitized_metadata);
        $this->assertNull($webhookAfterWithdraw->provider_session_id);

        // 5) Retention maintenance clears expired/revoked verification attributes and old withdrawn consent IP/UA
        $oldCut = CarbonImmutable::now()->subDays(400);
        CustomerIdentityVerification::query()->whereKey($verif->id)->update([
            'manual_review_notes' => 'Old internal note',
            'updated_at' => $oldCut,
        ]);
        CustomerKycConsent::query()->where('user_id', $digitalUser->id)->update([
            'consented_at' => $oldCut,
        ]);

        $this->artisan('malon:kyc:maintain')->assertExitCode(0);

        $this->assertNull($verif->fresh()->manual_review_notes);
        $consentRow = CustomerKycConsent::query()->where('user_id', $digitalUser->id)->firstOrFail();
        $this->assertNull($consentRow->ip_address);
        $this->assertNull($consentRow->user_agent);

        // 6) Production environment strictly blocks synthetic sandbox & test_mode=true
        $originalEnv = app()->environment();
        $this->app->detectEnvironment(fn (): string => 'production');
        try {
            config([
                'malon.customer_kyc.enabled' => true,
                'malon.customer_kyc.test_mode' => true,
                'malon.customer_kyc.provider' => 'sandbox',
            ]);
            $this->assertFalse($sandbox->isAvailable());
            $this->assertFalse(app(IdentityVerificationProviderManager::class)->isDigitalProviderAvailable());
        } finally {
            $this->app->detectEnvironment(fn (): string => $originalEnv);
        }
    }
}
