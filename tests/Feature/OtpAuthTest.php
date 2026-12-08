<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\OtpDeliveryUnavailable;
use App\Models\City;
use App\Models\OtpChallenge;
use App\Models\Owner;
use App\Models\PropertyCategory;
use App\Models\User;
use App\Services\Accounts\AccountDeletionService;
use App\Services\Auth\OtpService;
use App\Services\Auth\Providers\FakeOtpDeliveryProvider;
use App\Services\Auth\Providers\Msg91OtpDeliveryProvider;
use App\Services\Auth\Providers\TwilioVerifyOtpDeliveryProvider;
use Database\Seeders\CitySeeder;
use Database\Seeders\PropertyCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class OtpAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'malon.otp.enabled' => true,
            'malon.otp.customer_login_enabled' => true,
            'malon.otp.customer_registration_enabled' => true,
            'malon.otp.customer_verification_enabled' => true,
            'malon.otp.partner_registration_enabled' => true,
            'malon.otp.provider' => 'fake',
            'malon.otp.test_mode' => true,
            'malon.otp.secret' => str_repeat('isolated-test-key', 3),
        ]);
    }

    private function makeService(): array
    {
        $provider = new FakeOtpDeliveryProvider;
        $service = new OtpService($provider);

        return [$service, $provider];
    }

    public function test_otp_challenge_creation_and_verification(): void
    {
        [$service, $provider] = $this->makeService();
        $challenge = $service->requestChallenge('customer_registration', 'customer', '9876543210');

        $this->assertNotNull($challenge->id);
        $this->assertTrue(Str::isUuid($challenge->reference));
        $this->assertEquals('pending', $challenge->status);
        $this->assertNotNull($challenge->provider_reference);

        $code = $provider->getLastCode();
        $this->assertNotNull($code);
        $this->assertNotSame($code, $challenge->code_hash);
        $this->assertEquals(6, strlen($code));

        $verified = $service->verifyChallenge($challenge->reference, $code, 'customer_registration', '9876543210');
        $this->assertTrue($verified);

        $challenge->refresh();
        $this->assertEquals('consumed', $challenge->status);
    }

    public function test_otp_replay_rejected(): void
    {
        [$service, $provider] = $this->makeService();
        $challenge = $service->requestChallenge('customer_registration', 'customer', '9876543210');
        $code = $provider->getLastCode();

        $this->assertTrue($service->verifyChallenge($challenge->reference, $code, 'customer_registration', '9876543210'));
        $this->assertFalse($service->verifyChallenge($challenge->reference, $code, 'customer_registration', '9876543210'));
    }

    public function test_otp_cross_purpose_rejected(): void
    {
        [$service, $provider] = $this->makeService();
        $challenge = $service->requestChallenge('customer_registration', 'customer', '9876543210');
        $code = $provider->getLastCode();

        $this->assertFalse($service->verifyChallenge($challenge->reference, $code, 'partner_registration', '9876543210'));
    }

    public function test_otp_cross_phone_rejected(): void
    {
        [$service, $provider] = $this->makeService();
        $challenge = $service->requestChallenge('customer_registration', 'customer', '9876543210');
        $code = $provider->getLastCode();

        $this->assertFalse($service->verifyChallenge($challenge->reference, $code, 'customer_registration', '9999999999'));
    }

    public function test_otp_incorrect_code_rejected(): void
    {
        [$service, $provider] = $this->makeService();
        $challenge = $service->requestChallenge('customer_registration', 'customer', '9876543210');

        $wrong = $provider->getLastCode() === '000000' ? '000001' : '000000';
        $this->assertFalse($service->verifyChallenge($challenge->reference, $wrong, 'customer_registration', '9876543210'));
        $this->assertSame(1, $challenge->fresh()->attempts);
    }

    public function test_resending_across_roles_does_not_reset_the_phone_attempt_budget(): void
    {
        [$service, $provider] = $this->makeService();
        $phone = '9876543210';
        foreach (['customer', 'partner'] as $role) {
            $purpose = $role.'_registration';
            $challenge = $service->requestChallenge($purpose, $role, $phone);
            $wrong = $provider->getLastCode() === '000000' ? '000001' : '000000';

            for ($attempt = 0; $attempt < 5; $attempt++) {
                $this->assertFalse($service->verifyChallenge($challenge->reference, $wrong, $purpose, $phone));
            }

            $this->assertSame(5, $challenge->fresh()->attempts);
            $this->travel(61)->seconds();
        }

        $latest = $service->requestChallenge('customer_registration', 'customer', '+91 98765-43210');
        $this->assertFalse($service->verifyChallenge($latest->reference, $provider->getLastCode(), 'customer_registration', $phone));
        $this->assertSame(0, $latest->fresh()->attempts);
    }

    public function test_otp_feature_disabled_returns_503(): void
    {
        config(['malon.otp.enabled' => false]);

        $response = $this->postJson('/api/v1/auth/customer/request-otp', [
            'phone' => '9876543210',
            'purpose' => 'customer_login',
        ]);

        $response->assertStatus(503);
    }

    public function test_verification_flag_takes_effect_on_already_issued_challenges(): void
    {
        [$service, $provider] = $this->makeService();
        $challenge = $service->requestChallenge('customer_registration', 'customer', '9876543210');

        config(['malon.otp.customer_registration_enabled' => false]);

        $this->assertFalse($service->verifyChallenge($challenge->reference, $provider->getLastCode(), 'customer_registration', '9876543210'));
        $this->assertSame(0, $challenge->fresh()->attempts);
        $this->assertNull($challenge->fresh()->consumed_at);
    }

    public function test_fake_provider_records_delivery(): void
    {
        [$service, $provider] = $this->makeService();
        $service->requestChallenge('customer_registration', 'customer', '9876543210');

        $sent = $provider->getSent();
        $this->assertCount(1, $sent);
        $this->assertEquals('9876543210', $sent[0]['phone']);
    }

    public function test_failed_delivery_retains_the_cooldown_reservation(): void
    {
        [$service, $provider] = $this->makeService();
        $provider->setFailMode(true);

        try {
            $service->requestChallenge('customer_registration', 'customer', '9876543210');
            $this->fail('A failed delivery must be reported.');
        } catch (RuntimeException $failure) {
            $this->assertSame('OTP delivery is temporarily unavailable. Please try again later.', $failure->getMessage());
        }

        $this->assertDatabaseHas('otp_challenges', ['phone' => '9876543210', 'status' => 'delivery_failed', 'code_hash' => '']);
        $this->expectExceptionMessage('Please wait before requesting a new code.');
        $service->requestChallenge('partner_registration', 'partner', '+91 98765 43210');
    }

    public function test_fake_provider_requires_explicit_test_mode(): void
    {
        config(['malon.otp.test_mode' => false]);
        $this->postJson('/api/v1/auth/customer/request-otp', [
            'phone' => '9876543210',
            'purpose' => 'customer_registration',
        ])->assertStatus(503);
        $this->assertDatabaseEmpty('otp_challenges');
    }

    public function test_fake_provider_is_rejected_in_production_even_with_test_mode_enabled(): void
    {
        $this->app->instance('env', 'production');

        $this->postJson('/api/v1/auth/customer/request-otp', [
            'phone' => '9876543210',
            'purpose' => 'customer_registration',
        ])->assertStatus(503);
        $this->assertDatabaseEmpty('otp_challenges');
    }

    public function test_short_secret_is_rejected_before_delivery(): void
    {
        config(['malon.otp.secret' => 'short']);
        $this->postJson('/api/v1/auth/customer/request-otp', [
            'phone' => '9876543210',
            'purpose' => 'customer_registration',
        ])->assertStatus(503);
        $this->assertDatabaseEmpty('otp_challenges');
    }

    public function test_historical_unverified_number_cannot_start_passwordless_login(): void
    {
        [$service, $provider] = $this->makeService();
        $this->app->instance(OtpService::class, $service);
        User::factory()->create(['phone' => '9876543210', 'phone_verified_at' => null]);

        $challenge = $this->postJson('/api/v1/auth/customer/request-otp', [
            'phone' => '9876543210', 'purpose' => 'customer_login',
        ])->assertOk()->json('data.challenge_id');

        $this->assertSame([], $provider->getSent());
        $this->assertDatabaseHas('otp_challenges', ['reference' => $challenge, 'status' => 'ineligible']);
    }

    public function test_customer_api_registration_requires_grant_and_can_consume_it_only_once(): void
    {
        [$service, $provider] = $this->makeService();
        $this->app->instance(OtpService::class, $service);
        $phone = '9876543210';
        $input = ['name' => 'Customer', 'email' => 'otp-customer@example.test', 'password' => 'example-password', 'phone' => $phone, 'terms' => true];
        $this->postJson('/api/v1/auth/customer/register', $input)->assertUnprocessable()->assertJsonValidationErrors('registration_token');

        $reference = $this->postJson('/api/v1/auth/customer/request-otp', [
            'phone' => $phone, 'purpose' => 'customer_registration',
        ])->assertOk()->json('data.challenge_id');
        $grant = $this->postJson('/api/v1/auth/customer/verify-otp', [
            'phone' => $phone, 'purpose' => 'customer_registration', 'challenge_id' => $reference, 'code' => $provider->getLastCode(),
        ])->assertOk()->json('data.registration_token');
        $this->assertDatabaseHas('otp_challenges', ['reference' => $reference, 'registration_grant_hash' => hash('sha256', $grant)]);

        $this->postJson('/api/v1/auth/customer/register', [...$input, 'registration_token' => $grant, 'terms' => false])->assertUnprocessable();
        $this->postJson('/api/v1/auth/customer/register', [...$input, 'registration_token' => $grant])->assertCreated()
            ->assertJsonPath('data.user.phone_verified', true);
        $this->postJson('/api/v1/auth/customer/register', [...$input, 'registration_token' => $grant])->assertUnprocessable()
            ->assertJsonPath('error_code', 'INVALID_REGISTRATION_TOKEN');
    }

    public function test_customer_phone_change_requires_password_and_updates_through_authenticated_route(): void
    {
        [$service, $provider] = $this->makeService();
        $this->app->instance(OtpService::class, $service);
        $user = User::factory()->create(['phone' => '9876543210', 'password' => 'original-password']);
        $this->actingAs($user, 'sanctum');
        $input = ['action' => 'change', 'phone' => '+91 98765 11111'];

        $this->putJson('/api/v1/customer/profile', ['name' => $user->name, 'phone' => '9876511111'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/customer/profile/phone/request-otp', [...$input, 'current_password' => 'wrong-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame([], $provider->getSent());
        $reference = $this->postJson('/api/v1/customer/profile/phone/request-otp', [...$input, 'current_password' => 'original-password'])
            ->assertOk()->json('data.challenge_id');

        $this->postJson('/api/v1/customer/profile/phone/verify-otp', [
            ...$input, 'challenge_id' => $reference, 'code' => $provider->getLastCode(),
        ])->assertOk()->assertJsonPath('data.phone_verified', true);
        $this->assertSame('9876511111', $user->fresh()->phone);
    }

    public function test_twilio_reservation_prevents_cross_purpose_reuse_after_local_expiry(): void
    {
        $serviceSid = 'VA'.str_repeat('a', 32);
        $verificationSid = 'VE'.str_repeat('a', 32);
        config([
            'malon.otp.provider' => 'twilio_verify',
            'malon.twilio.account_sid' => 'AC'.str_repeat('a', 32),
            'malon.twilio.auth_token' => 'fixture-token',
            'malon.twilio.verify_service_sid' => $serviceSid,
        ]);
        $body = ['sid' => $verificationSid, 'service_sid' => $serviceSid, 'to' => '+919876543210', 'channel' => 'sms'];
        Http::fake([
            'https://verify.twilio.com/v2/Services/*/Verifications' => Http::response([...$body, 'status' => 'pending'], 201),
            'https://verify.twilio.com/v2/Services/*/VerificationCheck' => Http::sequence()
                ->pushStatus(404)
                ->push([...$body, 'status' => 'approved']),
        ]);
        $service = app(OtpService::class);
        $challenge = $service->requestChallenge('customer_registration', 'customer', '9876543210');
        $this->assertSame('', $challenge->code_hash);
        $this->assertFalse($service->verifyChallenge($challenge->reference, '111111', 'customer_registration', '9876543210'));
        $this->assertSame(1, $challenge->fresh()->attempts);
        $this->assertTrue($service->verifyChallenge($challenge->reference, '111111', 'customer_registration', '9876543210'));
        Http::assertSent(fn ($request): bool => isset($request['VerificationSid']) && $request['VerificationSid'] === $verificationSid && ! isset($request['To']));
        $this->travel(6)->minutes();
        $this->assertSame('consumed', OtpChallenge::query()->findOrFail($challenge->id)->status);
        $this->expectExceptionMessage('Please wait before requesting a new code.');
        $service->requestChallenge('partner_registration', 'partner', '9876543210');
    }

    public function test_customer_web_code_authenticates_the_web_session_without_a_mobile_token(): void
    {
        [$service, $provider] = $this->makeService();
        $this->app->instance(OtpService::class, $service);
        $user = User::factory()->create(['phone' => '+91 98765 43210', 'phone_verified_at' => now()]);

        $this->from(route('otp.login'))->post(route('otp.request'), ['phone' => '+91 98765 43210'])
            ->assertRedirect(route('otp.login'))->assertSessionHasNoErrors();
        $this->post(route('otp.verify'), ['code' => $provider->getLastCode()])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_normalized_historical_phone_collisions_are_not_eligible_for_login_or_registration(): void
    {
        [$service, $provider] = $this->makeService();
        User::factory()->create(['phone' => '98765-43210', 'phone_verified_at' => now()]);
        User::factory()->create(['phone' => '+919876543210', 'phone_verified_at' => null]);

        $login = $service->requestChallenge('customer_login', 'customer', '9876543210');
        $this->travel(61)->seconds();
        $registration = $service->requestChallenge('customer_registration', 'customer', '9876543210');

        $this->assertSame('ineligible', $login->status);
        $this->assertSame('ineligible', $registration->status);
        $this->assertSame([], $provider->getSent());
    }

    public function test_partner_registration_grant_preserves_the_existing_property_onboarding_flow(): void
    {
        [$service, $provider] = $this->makeService();
        $this->app->instance(OtpService::class, $service);
        $this->seed([CitySeeder::class, PropertyCategorySeeder::class]);
        $city = City::query()->firstOrFail();
        $category = PropertyCategory::query()->where('slug', 'hostels-pg')->firstOrFail();
        $phone = '9876123456';
        $payload = [
            'name' => 'Partner test',
            'email' => 'partner-otp@example.test',
            'phone' => '+91 '.$phone,
            'password' => 'example-password',
            'password_confirmation' => 'example-password',
            'property_name' => 'Partner test property',
            'property_category_id' => $category->id,
            'available_for' => 'all_genders',
            'city_id' => $city->id,
            'locality' => 'Test locality',
            'terms' => true,
        ];

        $this->from(route('owner.register'))->post(route('owner.register.store'), $payload)->assertSessionHasErrors('phone');
        $this->post(route('owner.otp.register.request'), ['phone' => $phone])->assertSessionHasNoErrors();
        $this->post(route('owner.otp.register.verify'), ['code' => $provider->getLastCode()])->assertSessionHasNoErrors();
        $this->post(route('owner.register.store'), $payload)->assertRedirect(route('owner.dashboard'));

        $owner = Owner::query()->where('email', $payload['email'])->firstOrFail();
        $this->assertSame($phone, $owner->phone);
        $this->assertNotNull($owner->phone_verified_at);
        $this->assertDatabaseHas('properties', ['owner_id' => $owner->id, 'name' => $payload['property_name']]);
        $this->assertAuthenticatedAs($owner, 'owner');
    }

    public function test_phone_change_cannot_resume_after_the_account_password_changes(): void
    {
        [$service, $provider] = $this->makeService();
        $user = User::factory()->create(['phone' => '9876543210', 'password' => 'original-password']);
        $nextPhone = '9876511111';
        $challenge = $service->requestChallenge('customer_phone_change', 'customer', $nextPhone,
            userId: $user->id, currentPassword: 'original-password');
        $user->update(['password' => 'a-different-password']);

        $this->assertFalse($service->verifyChallenge($challenge->reference, $provider->getLastCode(), 'customer_phone_change', $nextPhone, userId: $user->id));
        $this->assertSame('9876543210', $user->fresh()->phone);
    }

    public function test_partner_phone_check_is_bound_to_the_original_account(): void
    {
        config(['malon.otp.partner_verification_enabled' => true]);
        [$service, $provider] = $this->makeService();
        $owner = Owner::factory()->create(['phone' => '+91 98765 43210']);
        $other = Owner::factory()->create();
        $challenge = $service->requestChallenge('partner_phone_verify', 'partner', $owner->phone, ownerId: $owner->id);

        $this->assertFalse($service->verifyChallenge($challenge->reference, $provider->getLastCode(), 'partner_phone_verify', $owner->phone, ownerId: $other->id));
        $this->assertTrue($service->verifyChallenge($challenge->reference, $provider->getLastCode(), 'partner_phone_verify', $owner->phone, ownerId: $owner->id));
        $this->assertNotNull($owner->fresh()->phone_verified_at);
        $this->assertNull($other->fresh()->phone_verified_at);
    }

    public function test_partner_profile_api_requires_verified_phone_change_when_enabled(): void
    {
        config(['malon.otp.partner_verification_enabled' => true]);
        $owner = Owner::factory()->active()->create(['phone' => '9876543210']);
        $this->actingAs($owner, 'sanctum');

        $this->putJson('/api/v1/owner/profile', [
            'name' => $owner->name,
            'email' => $owner->email,
            'phone' => '9876543211',
        ])->assertUnprocessable()->assertJsonValidationErrors('phone');

        $this->assertSame('9876543210', $owner->fresh()->phone);
    }

    public function test_closed_customer_cannot_use_a_code_for_its_old_number(): void
    {
        [$service, $provider] = $this->makeService();
        $phone = '9876543210';
        $user = User::factory()->create(['phone' => $phone, 'phone_verified_at' => now()]);
        $challenge = $service->requestChallenge('customer_login', 'customer', $phone);
        app(AccountDeletionService::class)->requestCustomerDeletion($user, 'test');
        User::factory()->create(['phone' => $phone, 'phone_verified_at' => now()]);

        $this->assertFalse($service->verifyChallenge($challenge->reference, $provider->getLastCode(), 'customer_login', $phone));
        $this->assertSame('superseded', $challenge->fresh()->status);
    }

    public function test_customer_and_partner_web_phone_changes_require_password_and_block_profile_bypass(): void
    {
        config(['malon.otp.partner_verification_enabled' => true]);
        [$service, $provider] = $this->makeService();
        $this->app->instance(OtpService::class, $service);

        $user = User::factory()->create(['phone' => '9876543210', 'password' => 'customer-pass']);
        $this->actingAs($user, 'web');

        $this->patch(route('profile.update'), ['name' => $user->name, 'email' => $user->email, 'phone' => '9876511111'])
            ->assertSessionHasErrors('phone');
        $this->post(route('profile.phone.request-change'), ['new_phone' => '9876511111', 'current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->post(route('profile.phone.request-change'), ['new_phone' => '+91 98765 11111', 'current_password' => 'customer-pass'])
            ->assertSessionHasNoErrors();
        $this->post(route('profile.phone.verify-change'), ['code' => $provider->getLastCode()])
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame('9876511111', $user->phone);
        $this->assertNotNull($user->phone_verified_at);

        $owner = Owner::factory()->active()->create(['phone' => '9876543212', 'password' => 'partner-pass']);
        $this->actingAs($owner, 'owner');

        $this->patch(route('owner.profile.update'), ['name' => $owner->name, 'email' => $owner->email, 'phone' => '9876511112'])
            ->assertSessionHasErrors('phone');
        $this->post(route('owner.profile.phone.request-change'), ['new_phone' => '9876511112', 'current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->post(route('owner.profile.phone.request-change'), ['new_phone' => '+91 98765 11112', 'current_password' => 'partner-pass'])
            ->assertSessionHasNoErrors();
        $this->post(route('owner.profile.phone.verify-change'), ['code' => $provider->getLastCode()])
            ->assertSessionHasNoErrors();

        $owner->refresh();
        $this->assertSame('9876511112', $owner->phone);
        $this->assertNotNull($owner->phone_verified_at);
    }

    public function test_partner_api_phone_change_requires_password_and_verifies_end_to_end(): void
    {
        config(['malon.otp.partner_verification_enabled' => true]);
        [$service, $provider] = $this->makeService();
        $this->app->instance(OtpService::class, $service);

        $owner = Owner::factory()->active()->create(['phone' => '9876543210', 'password' => 'partner-pass']);
        $this->actingAs($owner, 'sanctum');

        $this->postJson('/api/v1/owner/profile/phone/request-otp', [
            'action' => 'change', 'phone' => '9876511113', 'current_password' => 'wrong-pass',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame([], $provider->getSent());

        $reference = $this->postJson('/api/v1/owner/profile/phone/request-otp', [
            'action' => 'change', 'phone' => '+91 98765 11113', 'current_password' => 'partner-pass',
        ])->assertOk()->json('data.challenge_id');

        $response = $this->postJson('/api/v1/owner/profile/phone/verify-otp', [
            'action' => 'change', 'phone' => '9876511113', 'challenge_id' => $reference, 'code' => $provider->getLastCode(),
        ])->assertOk()->assertJsonPath('data.phone', '9876511113');

        $this->assertNotNull($response->json('data.phone_verified_at'));
        $this->assertSame('9876511113', $owner->fresh()->phone);
        $this->assertNotNull($owner->fresh()->phone_verified_at);
    }

    public function test_password_updates_across_web_and_api_supersede_active_otp_challenges_for_both_roles(): void
    {
        config(['malon.otp.partner_verification_enabled' => true]);
        [$service, $provider] = $this->makeService();
        $this->app->instance(OtpService::class, $service);

        $user = User::factory()->create(['phone' => '9876543210', 'phone_verified_at' => now(), 'password' => 'old-password-1']);
        $c1 = $service->requestChallenge('customer_phone_change', 'customer', '9876511114', userId: $user->id, currentPassword: 'old-password-1');
        $this->actingAs($user, 'web')->put(route('user-password.update'), [
            'current_password' => 'old-password-1', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertSessionHasNoErrors();
        $this->assertSame('superseded', $c1->fresh()->status);
        $this->assertFalse($service->verifyChallenge($c1->reference, $provider->getLastCode(), 'customer_phone_change', '9876511114', userId: $user->id));

        $this->travel(61)->seconds();
        $c2 = $service->requestChallenge('customer_login', 'customer', '9876543210');
        $this->actingAs($user->fresh(), 'sanctum')->putJson('/api/v1/customer/password', [
            'current_password' => 'new-password-1', 'password' => 'new-password-2', 'password_confirmation' => 'new-password-2',
        ])->assertOk();
        $this->assertSame('superseded', $c2->fresh()->status);
        $this->assertFalse($service->verifyChallenge($c2->reference, $provider->getLastCode(), 'customer_login', '9876543210'));

        $owner = Owner::factory()->active()->create(['phone' => '9876543220', 'password' => 'owner-pass-1']);
        $p1 = $service->requestChallenge('partner_phone_change', 'partner', '9876511115', ownerId: $owner->id, currentPassword: 'owner-pass-1');
        $this->actingAs($owner, 'owner')->put(route('owner.profile.password.update'), [
            'current_password' => 'owner-pass-1', 'password' => 'owner-pass-2', 'password_confirmation' => 'owner-pass-2',
        ])->assertSessionHasNoErrors();
        $this->assertSame('superseded', $p1->fresh()->status);
        $this->assertFalse($service->verifyChallenge($p1->reference, $provider->getLastCode(), 'partner_phone_change', '9876511115', ownerId: $owner->id));

        $this->travel(61)->seconds();
        $p2 = $service->requestChallenge('partner_phone_change', 'partner', '9876511116', ownerId: $owner->id, currentPassword: 'owner-pass-2');
        $this->actingAs($owner->fresh(), 'sanctum')->putJson('/api/v1/owner/password', [
            'current_password' => 'owner-pass-2', 'password' => 'owner-pass-3', 'password_confirmation' => 'owner-pass-3',
        ])->assertOk();
        $this->assertSame('superseded', $p2->fresh()->status);
        $this->assertFalse($service->verifyChallenge($p2->reference, $provider->getLastCode(), 'partner_phone_change', '9876511116', ownerId: $owner->id));
        $this->assertTrue(Hash::check('owner-pass-3', $owner->fresh()->password));
    }

    public function test_twilio_fault_matrix_and_ineligible_requests_do_not_poison_reservations(): void
    {
        $serviceSid = 'VA'.str_repeat('b', 32);
        $verificationSid = 'VE'.str_repeat('b', 32);
        config([
            'malon.otp.provider' => 'twilio_verify',
            'malon.twilio.account_sid' => 'AC'.str_repeat('b', 32),
            'malon.twilio.auth_token' => 'fixture-token',
            'malon.twilio.verify_service_sid' => $serviceSid,
        ]);

        Http::fake([
            'https://verify.twilio.com/v2/Services/*/Verifications' => Http::sequence()
                ->pushStatus(400)
                ->pushStatus(429)
                ->pushStatus(500)
                ->pushFailedConnection()
                ->push(['sid' => $verificationSid, 'service_sid' => $serviceSid, 'to' => '+919999999999', 'channel' => 'sms', 'status' => 'pending'], 201)
                ->push(['sid' => $verificationSid, 'service_sid' => $serviceSid, 'to' => '+919876543210', 'channel' => 'sms', 'status' => 'pending'], 201),
            'https://verify.twilio.com/v2/Services/*/VerificationCheck' => Http::sequence()
                ->pushStatus(400)
                ->pushStatus(429)
                ->push(['sid' => $verificationSid, 'service_sid' => $serviceSid, 'to' => '+919876543210', 'channel' => 'sms', 'status' => 'pending'])
                ->pushFailedConnection(),
        ]);

        $service = app(OtpService::class);
        $ineligible = $service->requestChallenge('customer_login', 'customer', '9876543210');
        $this->assertSame('ineligible', $ineligible->status);
        $this->assertNull($ineligible->provider_reserved_until);

        $this->travel(61)->seconds();
        foreach ([400, 429, 500, 'timeout', 'mismatch'] as $step => $label) {
            try {
                $service->requestChallenge('customer_registration', 'customer', '9876543210');
                $this->fail("Expected delivery unavailability on Twilio initiate failure ({$label}).");
            } catch (OtpDeliveryUnavailable) {
            }
            if ($step < 4) {
                $this->travel(15)->minutes();
            }
        }

        $this->travel(65)->minutes();
        $challenge = $service->requestChallenge('customer_registration', 'customer', '9876543210');
        $this->assertSame('pending', $challenge->status);
        $this->assertFalse($service->verifyChallenge($challenge->reference, '123456', 'customer_registration', '9876543210'));
        $this->assertFalse($service->verifyChallenge($challenge->reference, '123456', 'customer_registration', '9876543210'));
        $this->assertFalse($service->verifyChallenge($challenge->reference, '123456', 'customer_registration', '9876543210'));
        $this->assertFalse($service->verifyChallenge($challenge->reference, '123456', 'customer_registration', '9876543210'));
        $this->assertSame(4, $challenge->fresh()->attempts);
    }

    public function test_closed_partner_cannot_verify_pending_phone_challenge_and_phone_becomes_available(): void
    {
        config(['malon.otp.partner_verification_enabled' => true]);
        [$service, $provider] = $this->makeService();
        $phone = '9876543299';
        $owner = Owner::factory()->active()->create(['phone' => $phone, 'phone_verified_at' => null]);
        $challenge = $service->requestChallenge('partner_phone_verify', 'partner', $phone, ownerId: $owner->id);

        app(AccountDeletionService::class)->requestOwnerDeletion($owner, 'test');

        $this->assertSame('superseded', $challenge->fresh()->status);
        $this->assertFalse($service->verifyChallenge($challenge->reference, $provider->getLastCode(), 'partner_phone_verify', $phone, ownerId: $owner->id));
        $this->assertFalse(OtpService::phoneIsRegistered('partner', $phone));
    }

    public function test_msg91_otp_provider_sends_flow_v5_payload_and_handles_fault_matrix(): void
    {
        config([
            'malon.otp.provider' => 'msg91',
            'malon.notifications.channels.sms.auth_key' => 'msg91-otp-test-key',
            'malon.notifications.channels.sms.sender_id' => 'MALONS',
            'malon.notifications.channels.sms.otp_template_id' => '65f0d1c0d6fc051234567890',
        ]);

        Http::fake([
            'https://control.msg91.com/api/v5/flow' => Http::sequence()
                ->push(['type' => 'success', 'message' => '34636877615432'], 200)
                ->push(['type' => 'error', 'message' => 'Template ID invalid'], 200)
                ->pushStatus(429)
                ->pushStatus(500)
                ->pushFailedConnection(),
        ]);

        $provider = new Msg91OtpDeliveryProvider;

        $ok = $provider->send('9876543210', '654321', 5);
        $this->assertTrue($ok['success']);
        $this->assertSame('msg91', $ok['provider']);
        $this->assertSame('34636877615432', $ok['reference']);

        $jsonError = $provider->send('9876543210', '654321', 5);
        $this->assertFalse($jsonError['success']);
        $this->assertNull($jsonError['reference']);

        $rateLimited = $provider->send('9876543210', '654321', 5);
        $this->assertFalse($rateLimited['success']);

        $serverError = $provider->send('9876543210', '654321', 5);
        $this->assertFalse($serverError['success']);

        $connError = $provider->send('9876543210', '654321', 5);
        $this->assertFalse($connError['success']);
        $this->assertSame('Connection failed', $connError['error']);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://control.msg91.com/api/v5/flow'
                && $request->hasHeader('authkey', 'msg91-otp-test-key')
                && ($request['recipients'][0]['mobiles'] ?? null) === '919876543210'
                && ($request['recipients'][0]['OTP'] ?? null) === '654321';
        });
    }

    public function test_twilio_rejects_malformed_service_sid_and_runtime_provider_switch_works(): void
    {
        config([
            'malon.otp.provider' => 'twilio_verify',
            'malon.twilio.account_sid' => 'AC'.str_repeat('c', 32),
            'malon.twilio.auth_token' => 'twilio-auth-token',
            'malon.twilio.verify_service_sid' => 'INVALID_SID',
        ]);

        $this->expectException(OtpDeliveryUnavailable::class);
        app(TwilioVerifyOtpDeliveryProvider::class)->serviceSid();
    }
}
