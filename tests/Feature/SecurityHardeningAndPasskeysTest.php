<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PropertyOperationalStatus;
use App\Models\Admin;
use App\Models\City;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\PlatformSetting;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Settings\PlatformSettingsService;
use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Inertia\DevTools\DevTools;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use Monolog\Handler\TestHandler;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class SecurityHardeningAndPasskeysTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    public function test_sec01_passkey_registration_login_origin_replay_cbor_revocation_and_totp_preservation(): void
    {
        $rpId = 'malon.test';
        $origin = 'https://malon.test';
        Config::set('app.url', $origin);
        Config::set('passkeys.relying_party_id', $rpId);
        Config::set('passkeys.allowed_origins', [$origin]);
        WebAuthn::flush();

        $user = $this->createCustomerUser(['email' => 'passkey-owner@malon.test']);
        $otherUser = $this->createCustomerUser(['email' => 'passkey-other@malon.test']);

        // 1. Unauthenticated access blocked; password confirmation required before registration
        $this->getJson(route('passkey.registration-options'))->assertUnauthorized();

        $this->actingAs($user, 'web')
            ->get(route('passkey.registration-options'))
            ->assertRedirect(route('password.confirm'));

        // Confirm password for WebAuthn management
        $this->actingAs($user, 'web')
            ->withSession(['auth.password_confirmed_at' => time()]);

        // 2. Expired / missing challenge in session fails gracefully
        $this->postJson(route('passkey.store'), [
            'name' => 'No Challenge Key',
            'credential' => [
                'id' => 'cred_missing_challenge',
                'rawId' => 'cred_missing_challenge',
                'type' => 'public-key',
                'response' => [
                    'clientDataJSON' => Base64UrlSafe::encodeUnpadded('{}'),
                    'attestationObject' => Base64UrlSafe::encodeUnpadded(''),
                ],
            ],
        ])->assertStatus(422);

        // 3. Invalid / malformed CBOR input fails cleanly without 500 error
        $this->getJson(route('passkey.registration-options'))->assertOk();
        $this->postJson(route('passkey.store'), [
            'name' => 'Malformed CBOR Key',
            'credential' => [
                'id' => 'cred_bad_cbor',
                'rawId' => 'cred_bad_cbor',
                'type' => 'public-key',
                'response' => [
                    'clientDataJSON' => Base64UrlSafe::encodeUnpadded('not-json'),
                    'attestationObject' => Base64UrlSafe::encodeUnpadded("\xff\xff\xfe"),
                ],
            ],
        ])->assertStatus(422);

        // Single-use challenge was pulled & consumed by that failed attempt, so another POST fails immediately as expired
        $this->postJson(route('passkey.store'), [
            'name' => 'Replayed Session Attempt',
            'credential' => [
                'id' => 'cred_bad_cbor',
                'rawId' => 'cred_bad_cbor',
                'type' => 'public-key',
                'response' => [
                    'clientDataJSON' => Base64UrlSafe::encodeUnpadded('not-json'),
                    'attestationObject' => Base64UrlSafe::encodeUnpadded("\xff"),
                ],
            ],
        ])->assertStatus(422);

        // Generate real ECDSA P-256 keypair + valid WebAuthn registration
        [$privateKey, $x, $y] = $this->generateEcP256KeyPair();
        $credentialId = random_bytes(32);
        $credentialIdB64 = Base64UrlSafe::encodeUnpadded($credentialId);

        // 4. Origin mismatch rejection
        $regOptsMismatch = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');
        $badOriginPayload = $this->buildRegistrationPayload(
            challengeB64: (string) $regOptsMismatch['challenge'],
            origin: 'https://evil.invalid',
            rpId: $rpId,
            credentialId: $credentialId,
            x: $x,
            y: $y,
        );
        $this->postJson(route('passkey.store'), [
            'name' => 'Evil Origin Key',
            'credential' => $badOriginPayload,
        ])->assertStatus(422);

        // 5. RP ID hash mismatch rejection
        $regOptsRpMismatch = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');
        $badRpPayload = $this->buildRegistrationPayload(
            challengeB64: (string) $regOptsRpMismatch['challenge'],
            origin: $origin,
            rpId: 'attacker.test',
            credentialId: $credentialId,
            x: $x,
            y: $y,
        );
        $this->postJson(route('passkey.store'), [
            'name' => 'Wrong RP Key',
            'credential' => $badRpPayload,
        ])->assertStatus(422);

        // 6. Valid WebAuthn ES256 registration succeeds
        $regOpts = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');
        $userHandleB64 = (string) ($regOpts['user']['id'] ?? '');
        $validRegPayload = $this->buildRegistrationPayload(
            challengeB64: (string) $regOpts['challenge'],
            origin: $origin,
            rpId: $rpId,
            credentialId: $credentialId,
            x: $x,
            y: $y,
        );
        $this->postJson(route('passkey.store'), [
            'name' => 'Hardware YubiKey ES256',
            'credential' => $validRegPayload,
        ])->assertSuccessful();

        /** @var Passkey $storedPasskey */
        $storedPasskey = Passkey::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('Hardware YubiKey ES256', $storedPasskey->name);
        $this->assertSame($credentialIdB64, $storedPasskey->credential_id);

        // Replaying the consumed registration payload is rejected (challenge single-use + duplicate guard)
        $this->postJson(route('passkey.store'), [
            'name' => 'Duplicate Replay',
            'credential' => $validRegPayload,
        ])->assertStatus(422);

        // Other user cannot delete someone else's passkey (403)
        $this->actingAs($otherUser, 'web')
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson(route('passkey.destroy', $storedPasskey))
            ->assertForbidden();

        // Logout customer to test passkey login ceremony & replay protections
        $this->actingAs($user, 'web')->post('/logout');
        $this->assertGuest('web');

        // 7. Invalid assertion signature is rejected cleanly
        $loginOptsInvalid = $this->getJson(route('passkey.login-options'))->assertOk()->json('options');
        $forgedAssertion = $this->buildAssertionPayload(
            challengeB64: (string) $loginOptsInvalid['challenge'],
            origin: $origin,
            rpId: $rpId,
            credentialId: $credentialId,
            userHandleB64: $userHandleB64,
            privateKey: $this->generateEcP256KeyPair()[0], // wrong private key
            signCount: 1,
        );
        $this->postJson(route('passkey.login'), [
            'credential' => $forgedAssertion,
        ])->assertStatus(422);
        $this->assertGuest('web');

        // 8. Valid WebAuthn assertion signs user in & increments signCount / updates last_used_at
        $loginOptsValid = $this->getJson(route('passkey.login-options'))->assertOk()->json('options');
        $validAssertion = $this->buildAssertionPayload(
            challengeB64: (string) $loginOptsValid['challenge'],
            origin: $origin,
            rpId: $rpId,
            credentialId: $credentialId,
            userHandleB64: $userHandleB64,
            privateKey: $privateKey,
            signCount: 5,
        );
        $this->postJson(route('passkey.login'), [
            'credential' => $validAssertion,
            'remember' => false,
        ])->assertSuccessful();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($storedPasskey->fresh()->last_used_at);

        // 9. Assertion replay blocked cleanly after session logout & stale signCount rejected
        $this->post('/logout');
        $this->postJson(route('passkey.login'), [
            'credential' => $validAssertion,
        ])->assertStatus(422);
        $this->assertGuest('web');

        // Also test lower/stale signCount (signCount=2 <= stored 5) with fresh challenge
        $loginOptsStale = $this->getJson(route('passkey.login-options'))->assertOk()->json('options');
        $staleCounterAssertion = $this->buildAssertionPayload(
            challengeB64: (string) $loginOptsStale['challenge'],
            origin: $origin,
            rpId: $rpId,
            credentialId: $credentialId,
            userHandleB64: $userHandleB64,
            privateKey: $privateKey,
            signCount: 2,
        );
        $this->postJson(route('passkey.login'), [
            'credential' => $staleCounterAssertion,
        ])->assertStatus(422);
        $this->assertGuest('web');

        // 10. Revoking / deleting passkey removes access immediately
        $this->actingAs($user, 'web')
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson(route('passkey.destroy', $storedPasskey))
            ->assertSuccessful();
        $this->assertDatabaseMissing('passkeys', ['id' => $storedPasskey->id]);

        $this->post('/logout');
        $loginOptsAfterDelete = $this->getJson(route('passkey.login-options'))->assertOk()->json('options');
        $revokedAssertion = $this->buildAssertionPayload(
            challengeB64: (string) $loginOptsAfterDelete['challenge'],
            origin: $origin,
            rpId: $rpId,
            credentialId: $credentialId,
            userHandleB64: $userHandleB64,
            privateKey: $privateKey,
            signCount: 6,
        );
        $this->postJson(route('passkey.login'), [
            'credential' => $revokedAssertion,
        ])->assertStatus(422);
        $this->assertGuest('web');

        // 11. TOTP fallback remains operational alongside Passkeys
        $this->assertTrue(Features::enabled(Features::twoFactorAuthentication()));
        $google2fa = new Google2FA;
        $totpSecret = $google2fa->generateSecretKey();
        $user->forceFill([
            'two_factor_secret' => encrypt($totpSecret),
            'two_factor_recovery_codes' => encrypt(json_encode(['REC-1111', 'REC-2222'], JSON_THROW_ON_ERROR)),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login.store'), [
            'code' => $google2fa->getCurrentOtp($totpSecret),
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_sec02_dev_routes_disabled_outside_local_testing_and_models_block_sensitive_mass_assignment(): void
    {
        // 1. Verify all 93 models have strict protection and zero $guarded = []
        $modelFiles = File::glob(app_path('Models/*.php'));
        $this->assertCount(93, $modelFiles);
        foreach ($modelFiles as $path) {
            $contents = File::get($path);
            $this->assertDoesNotMatchRegularExpression('/\$guarded\s*=\s*\[\s*\]/', $contents, "Model {$path} has open \$guarded = [].");
            $hasProtection = preg_match('/(\$fillable|#\[Fillable|#\[Guarded\(\[\'\*\'\]\)\])/', $contents) === 1;
            $this->assertTrue($hasProtection, "Model {$path} lacks explicit \$fillable or #[Guarded(['*'])].");
        }

        // 2. Verify _dev/design-system and DevTools fail closed in production
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        Config::set('inertia.devtools.enabled', null);
        try {
            $this->get('/_dev/design-system')->assertNotFound();
            $this->assertFalse(DevTools::enabled());
        } finally {
            $this->app['env'] = $originalEnv;
        }

        // 3. HTTP/API mass-assignment probes on customer profile, owner property, financial profile, reservation, support
        $customer = $this->createCustomerUser();
        $originalEmailVerified = $customer->email_verified_at;
        $this->actingAs($customer, 'web')
            ->patch(route('profile.update'), [
                'name' => 'Tamper Probe Customer',
                'email' => $customer->email,
                'email_verified_at' => now()->addYear()->toDateTimeString(),
                'referred_by_user_id' => 999999,
            ])
            ->assertRedirect();
        $this->assertSame($originalEmailVerified?->timestamp, $customer->fresh()->email_verified_at?->timestamp);

        $this->app['auth']->forgetGuards();
        $owner = $this->createActiveOwner();
        $otherOwner = $this->createActiveOwner(['email' => 'victim-owner@malon.test']);
        $city = City::query()->firstOrCreate(
            ['slug' => 'hyderabad'],
            ['name' => 'Hyderabad', 'state' => 'Telangana', 'country_code' => 'IN', 'is_active' => true, 'sort_order' => 1],
        );
        $category = PropertyCategory::query()->firstOrCreate(
            ['slug' => 'hostels-pg'],
            ['name' => 'Hostels & PG', 'code' => 'HOSTEL_PG', 'is_active' => true, 'sort_order' => 1],
        );
        $ownerToken = $owner->createToken('sec02-owner')->plainTextToken;

        $createRes = $this->withToken($ownerToken)->postJson('/api/v1/owner/properties', [
            'name' => 'Secured Owner Property',
            'city_id' => $city->id,
            'category_id' => $category->id,
            'description' => 'Testing mass assignment resistance across owner API.',
            'contact_person_name' => 'Owner Host',
            'contact_phone' => '9876543210',
            'address_line_1' => '12 Banjara Road',
            'locality' => 'Banjara Hills',
            'postal_code' => '500034',
            // Forged privilege fields
            'owner_id' => $otherOwner->id,
            'status' => PropertyOperationalStatus::Active->value,
            'is_verified' => true,
            'booking_eligible' => true,
            'approved_by_admin_id' => 1,
        ])->assertCreated();

        /** @var Property $createdProp */
        $createdProp = Property::query()->findOrFail((int) $createRes->json('data.id'));
        $this->assertSame($owner->id, $createdProp->owner_id);
        $this->assertSame(PropertyOperationalStatus::Draft, $createdProp->status);
        $this->assertFalse($createdProp->is_verified);
        $this->assertFalse($createdProp->booking_eligible);
        $this->assertNull($createdProp->approved_by_admin_id);

        // Tamper financial profile update via API v1
        $this->withToken($ownerToken)->putJson('/api/v1/owner/financial-profile', [
            'legal_business_name' => 'Secured Residency Pvt Ltd',
            'business_constitution' => 'private_limited',
            'pan_number' => 'ABCDE1234F',
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'bank_beneficiary_name' => 'Secured Residency',
            'bank_account_number' => '112233445566',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            // Forged internal vendor & verification fields
            'cashfree_vendor_id' => 'evil_forged_vendor',
            'cashfree_vendor_status' => 'ACTIVE',
            'linked_account_status' => LinkedAccountStatus::Active->value,
            'onboarding_status' => FinancialOnboardingStatus::Active->value,
            'verified_at' => now()->toDateTimeString(),
        ])->assertOk();

        $profile = OwnerFinancialProfile::query()->where('owner_id', $owner->id)->firstOrFail();
        $this->assertNull($profile->cashfree_vendor_id);
        $this->assertNotSame('ACTIVE', $profile->cashfree_vendor_status);
        $this->assertSame(LinkedAccountStatus::UnderReview, $profile->linked_account_status);
        $this->assertSame(FinancialOnboardingStatus::Submitted, $profile->onboarding_status);
        $this->assertNull($profile->verified_at);

        // Tamper customer reservation pricing/commission/status via booking submission
        $bookableProp = $this->createBookableProperty($otherOwner);
        $roomType = $this->createBookableRoomType($bookableProp, dailyRate: 150000);
        $this->createActiveRoom($bookableProp, $roomType);
        $resPayload = array_merge($this->validReservationPayload($bookableProp, $roomType), [
            'user_id' => 999999,
            'status' => 'confirmed',
            'total_amount_minor' => 100,
            'commission_rate_bps' => 0,
            'net_partner_payable_minor' => 100,
        ]);
        $this->submitReservation($customer, $resPayload)->assertRedirect();
        $res = Reservation::query()->where('submission_token', $resPayload['submission_token'])->firstOrFail();
        $this->assertSame($customer->id, $res->user_id);
        $this->assertGreaterThanOrEqual(150000, $res->total_amount_minor);
        $this->assertNotSame('confirmed', $res->status->value);
    }

    public function test_sec03_platform_setting_transaction_rollback_and_worker_memo_reset_consistency(): void
    {
        PlatformSetting::set('integrations.cashfree_mode', 'sandbox', 'integrations');
        PlatformSetting::set('features.instant_booking_enabled', true, 'features', isPublic: true, dataType: 'boolean');
        PlatformSetting::set('financial.default_commission_rate_bps', 1200, 'financial', dataType: 'integer');
        PlatformSetting::set('security.api_rate_limit_per_minute', 60, 'security', dataType: 'integer');

        // Prime shared cache + container memo
        $this->assertSame('sandbox', PlatformSetting::get('integrations.cashfree_mode'));
        $cachedBefore = Cache::get('malon_platform_settings');
        $this->assertIsArray($cachedBefore);

        // Uncommitted transaction must NOT overwrite shared cache and rollback must restore prior committed values
        DB::beginTransaction();
        PlatformSetting::set('integrations.cashfree_mode', 'production', 'integrations');
        PlatformSetting::set('features.instant_booking_enabled', false, 'features', isPublic: true, dataType: 'boolean');
        PlatformSetting::set('financial.default_commission_rate_bps', 2500, 'financial', dataType: 'integer');
        PlatformSetting::set('security.api_rate_limit_per_minute', 120, 'security', dataType: 'integer');

        // Current in-TX reader sees transactional state
        $this->assertSame('production', PlatformSetting::get('integrations.cashfree_mode'));
        $this->assertFalse((bool) PlatformSetting::get('features.instant_booking_enabled'));

        // Shared cache still holds committed baseline before commit
        $this->assertSame('sandbox', Cache::get('malon_platform_settings')['integrations.cashfree_mode']['value']['v']);
        DB::rollBack();

        $this->assertSame('sandbox', PlatformSetting::get('integrations.cashfree_mode'));
        $this->assertTrue((bool) PlatformSetting::get('features.instant_booking_enabled'));
        $this->assertSame(1200, (int) PlatformSetting::get('financial.default_commission_rate_bps'));
        $this->assertSame(60, (int) PlatformSetting::get('security.api_rate_limit_per_minute'));

        // Simulate persistent worker / CLI / Octane memo invalidation across boundaries after direct DB change
        // Prime MEMO_KEY cleanly first
        $this->assertSame(1200, (int) PlatformSetting::get('financial.default_commission_rate_bps'));
        DB::table('platform_settings')->where('key', 'financial.default_commission_rate_bps')->update(['value' => json_encode(['v' => 1500])]);
        Cache::forget('malon_platform_settings');

        // Before boundary hook, in-memory memo still holds 1200
        $this->assertSame(1200, (int) PlatformSetting::get('financial.default_commission_rate_bps'));

        // RequestHandled / CommandStarting / JobProcessing lifecycle resets memo cleanly
        Event::dispatch(new RequestHandled(Request::create('/'), new SymfonyResponse('OK')));
        $this->assertSame(1500, (int) PlatformSetting::get('financial.default_commission_rate_bps'));

        DB::table('platform_settings')->where('key', 'security.api_rate_limit_per_minute')->update(['value' => json_encode(['v' => 90])]);
        Cache::forget('malon_platform_settings');
        Event::dispatch(new CommandStarting('reconcile:transfers', new ArrayInput([]), new NullOutput));
        $this->assertSame(90, (int) PlatformSetting::get('security.api_rate_limit_per_minute'));

        DB::table('platform_settings')->where('key', 'integrations.cashfree_mode')->update(['value' => json_encode(['v' => 'production'])]);
        Cache::forget('malon_platform_settings');
        $dummyJob = \Mockery::mock(Job::class);
        $dummyJob->shouldIgnoreMissing();
        $dummyJob->shouldReceive('payload')->andReturn([]);
        $dummyJob->shouldReceive('resolveName')->andReturn('TestJob');
        Event::dispatch(new JobProcessing('sync', $dummyJob));
        $this->assertSame('production', PlatformSetting::get('integrations.cashfree_mode'));
    }

    public function test_sec04_canary_credential_sweep_across_web_apis_bundles_mobile_config_and_logs(): void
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
            'CASHFREE_SEC_CANARY_06A1' => 'integrations.cashfree_client_secret',
            'WHATSAPP_TOK_CANARY_06A2' => 'integrations.whatsapp_access_token',
            'SMS_KEY_CANARY_06A3' => 'integrations.sms_auth_key',
            'MAPS_KEY_CANARY_06A4' => 'integrations.google_maps_api_key',
            'EXPO_TOK_CANARY_06A5' => 'integrations.expo_access_token',
            'DECENTRO_SEC_CANARY_06A6' => 'integrations.kyc_client_secret',
        ];
        $settings = app(PlatformSettingsService::class);
        foreach ($sentinels as $secret => $key) {
            $settings->set($key, $secret, 'integrations', "Canary {$key}", $admin->id, true, false, 'encrypted');
        }

        Config::set('cashfree.enabled', true);
        Config::set('cashfree.mode', 'sandbox');
        Config::set('cashfree.client_id', 'cf_public_test_client');
        Config::set('cashfree.client_secret', 'CASHFREE_SEC_CANARY_06A1');
        Config::set('webpush.vapid.private_key', 'VAPID_PRIV_CANARY_06A7');
        Config::set('malon.otp.hmac_secret', 'OTP_HMAC_CANARY_06A8');

        $needles = array_merge(array_keys($sentinels), ['VAPID_PRIV_CANARY_06A7', 'OTP_HMAC_CANARY_06A8']);
        $user->refresh();
        $this->app['auth']->forgetGuards();
        $userToken = $user->createToken('sec04-customer')->plainTextToken;
        $ownerToken = $owner->createToken('sec04-owner')->plainTextToken;

        $responses = [
            $this->get('/'),
            $this->get('/search'),
            $this->getJson(route('api.v1.public.config')),
            $this->withToken($userToken)->getJson('/api/v1/customer/profile'),
        ];

        $this->app['auth']->forgetGuards();
        $responses[] = $this->withToken($ownerToken)->getJson('/api/v1/owner/dashboard');

        $this->app['auth']->forgetGuards();
        $responses[] = $this->actingAs($user, 'web')->get(route('reservations.show', $reservation));
        $responses[] = $this->actingAs($owner, 'owner')->get(route('owner.financial-profile.show'));
        $responses[] = $this->actingAs($admin, 'admin')->get(route('admin.system.settings.index'));
        $responses[] = $this->actingAs($admin, 'admin')->get(route('admin.reports.export', ['report' => 'reservations', 'range' => 'last_30_days']));

        foreach ([public_path('sw.js'), public_path('manifest.webmanifest')] as $pwaStaticFile) {
            if (File::exists($pwaStaticFile)) {
                $staticBody = File::get($pwaStaticFile);
                foreach ($needles as $needle) {
                    $this->assertStringNotContainsString($needle, $staticBody, "Canary secret {$needle} leaked in {$pwaStaticFile}.");
                }
            }
        }

        foreach ($responses as $res) {
            $res->assertSuccessful();
            $body = $res->isOk() && method_exists($res, 'streamedContent') && $res->getContent() === false
                ? $res->streamedContent()
                : (string) $res->getContent();
            foreach ($needles as $needle) {
                $this->assertStringNotContainsString($needle, $body, "Canary secret {$needle} leaked in HTTP response.");
            }
        }

        // Built Vite bundles + Mobile Expo config sweep
        $buildJs = File::glob(public_path('build/assets/*.js'));
        foreach ($buildJs as $file) {
            $content = File::get($file);
            foreach (array_merge($needles, ['CASHFREE_CLIENT_SECRET', 'VAPID_PRIVATE_KEY', 'PASSKEYS_USER_HANDLE_SECRET']) as $needle) {
                $this->assertStringNotContainsString($needle, $content, "Secret needle {$needle} leaked in {$file}.");
            }
        }
        $mobileAppJson = File::get(base_path('apps/mobile/app.json'));
        foreach (['CASHFREE_CLIENT_SECRET', 'RAZORPAY_KEY_SECRET', 'VAPID_PRIVATE_KEY'] as $mobileForbidden) {
            $this->assertStringNotContainsString($mobileForbidden, $mobileAppJson);
        }

        // Verify Cashfree failure log output never echoes raw secret keys
        $testHandler = new TestHandler;
        Log::getLogger()->pushHandler($testHandler);
        $settings->testCashfreeConnection('cf_test_client_pub', 'CASHFREE_SEC_CANARY_06A1', 'sandbox');
        foreach ($testHandler->getRecords() as $record) {
            $serializedRecord = json_encode($record->toArray()) ?: '';
            $this->assertStringNotContainsString('CASHFREE_SEC_CANARY_06A1', $serializedRecord);
        }
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string, 2: string}
     */
    private function generateEcP256KeyPair(): array
    {
        $res = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $res);
        $details = openssl_pkey_get_details($res);
        $this->assertIsArray($details);
        $x = str_pad((string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad((string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        return [$res, $x, $y];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRegistrationPayload(
        string $challengeB64,
        string $origin,
        string $rpId,
        string $credentialId,
        string $x,
        string $y,
    ): array {
        $coseKey = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create($x))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create($y));

        $rpIdHash = hash('sha256', $rpId, true);
        $flags = chr(0x45); // UP | UV | AT
        $signCount = pack('N', 0);
        $aaguid = str_repeat("\x00", 16);
        $credLen = pack('n', strlen($credentialId));
        $authData = $rpIdHash.$flags.$signCount.$aaguid.$credLen.$credentialId.(string) $coseKey;

        $attestation = (string) MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authData));

        $clientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challengeB64,
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $credB64 = Base64UrlSafe::encodeUnpadded($credentialId);

        return [
            'id' => $credB64,
            'rawId' => $credB64,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'attestationObject' => Base64UrlSafe::encodeUnpadded($attestation),
                'transports' => ['internal'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAssertionPayload(
        string $challengeB64,
        string $origin,
        string $rpId,
        string $credentialId,
        string $userHandleB64,
        OpenSSLAsymmetricKey $privateKey,
        int $signCount,
    ): array {
        $rpIdHash = hash('sha256', $rpId, true);
        $flags = chr(0x05); // UP | UV
        $authData = $rpIdHash.$flags.pack('N', $signCount);

        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challengeB64,
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $signedData = $authData.hash('sha256', $clientData, true);
        $signature = '';
        openssl_sign($signedData, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        $credB64 = Base64UrlSafe::encodeUnpadded($credentialId);

        return [
            'id' => $credB64,
            'rawId' => $credB64,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => $userHandleB64,
            ],
        ];
    }
}
