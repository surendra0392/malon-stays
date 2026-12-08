<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Contracts\PaymentGateway;
use App\Models\Admin;
use App\Models\PlatformSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminPaymentPlatformSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function createSuperAdmin(): Admin
    {
        $admin = new Admin;
        $admin->forceFill([
            'name' => 'Super Administrator',
            'email' => 'superadmin_test@malon.test',
            'password' => bcrypt('SuperAdminSecret123!'),
            'role' => 'super_admin',
            'is_active' => true,
            'two_factor_secret' => 'test-2fa-secret',
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $admin;
    }

    public function test_super_admin_can_update_cashfree_integration_settings(): void
    {
        $admin = $this->createSuperAdmin();

        $response = $this->actingAs($admin, 'admin')
            ->post(route('admin.system.settings.update'), [
                'section' => 'integrations',
                'cashfree_enabled' => true,
                'cashfree_mode' => 'sandbox',
                'cashfree_api_version' => '2026-01-01',
                'cashfree_client_id' => 'CF_TEST_CLIENT_123',
                'cashfree_client_secret' => 'cfsk_test_secret_xyz',
                'cashfree_easy_split_enabled' => true,
                'cashfree_easy_split_schedule_option' => 2,
                'sms_provider' => 'msg91',
                'sms_sender_id' => 'MALONS',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('status', 'API integration credentials securely updated and encrypted.');

        // 1. Verify stored in platform_settings
        $this->assertTrue((bool) PlatformSetting::get('integrations.cashfree_enabled'));
        $this->assertSame('sandbox', PlatformSetting::get('integrations.cashfree_mode'));
        $this->assertSame('2026-01-01', PlatformSetting::get('integrations.cashfree_api_version'));
        $this->assertSame('CF_TEST_CLIENT_123', PlatformSetting::get('integrations.cashfree_client_id'));
        $this->assertSame('cfsk_test_secret_xyz', PlatformSetting::get('integrations.cashfree_client_secret'));
        $this->assertSame(2, (int) PlatformSetting::get('integrations.cashfree_easy_split_schedule_option'));

        // 2. Verify encrypted at rest in raw DB column
        $rawRecord = PlatformSetting::query()->where('key', 'integrations.cashfree_client_secret')->firstOrFail();
        $this->assertNotSame('cfsk_test_secret_xyz', $rawRecord->value['v']);
        $this->assertSame('cfsk_test_secret_xyz', Crypt::decryptString($rawRecord->value['v']));

        // 3. Verify PaymentGateway resolves Cashfree mode with the newly configured admin credentials
        app()->forgetInstance(PaymentGateway::class);
        /** @var PaymentGateway $gateway */
        $gateway = app(PaymentGateway::class);
        $this->assertSame('cashfree', $gateway->gatewayName());
        $this->assertSame('sandbox', $gateway->getPublicKey());
    }

    public function test_admin_settings_preserves_secret_when_masked_value_provided(): void
    {
        $admin = $this->createSuperAdmin();

        // Seed initial secret
        PlatformSetting::set(
            'integrations.cashfree_client_secret',
            'original_cf_secret_12345',
            'integrations',
            'Cashfree Client Secret',
            isSecret: true,
            dataType: 'encrypted'
        );

        // Submit update with masked bullets
        $response = $this->actingAs($admin, 'admin')
            ->post(route('admin.system.settings.update'), [
                'section' => 'integrations',
                'cashfree_enabled' => true,
                'cashfree_mode' => 'sandbox',
                'cashfree_api_version' => '2026-01-01',
                'cashfree_client_id' => 'CF_TEST_CLIENT_123',
                'cashfree_client_secret' => '••••••••••••••••',
                'sms_provider' => 'msg91',
                'sms_sender_id' => 'MALONS',
            ]);

        $response->assertRedirect();
        $this->assertSame('original_cf_secret_12345', PlatformSetting::get('integrations.cashfree_client_secret'));

        // Reject legacy rzp_* prefixes pasted into Cashfree Client ID
        $this->actingAs($admin, 'admin')
            ->post(route('admin.system.settings.update'), [
                'section' => 'integrations',
                'cashfree_mode' => 'sandbox',
                'cashfree_client_id' => 'rzp_test_legacy_id',
                'sms_provider' => 'msg91',
                'sms_sender_id' => 'MALONS',
            ])
            ->assertSessionHasErrors('cashfree_client_id');
    }

    public function test_admin_can_test_cashfree_connection_and_reject_decommissioned_razorpay(): void
    {
        $admin = $this->createSuperAdmin();

        PlatformSetting::set('integrations.cashfree_mode', 'sandbox', 'integrations');
        PlatformSetting::set('integrations.cashfree_client_id', 'cf_test_valid_id', 'integrations');
        PlatformSetting::set('integrations.cashfree_client_secret', 'cf_valid_secret', 'integrations', isSecret: true, dataType: 'encrypted');

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/*' => Http::response([
                'message' => 'Order Id does not exist',
                'code' => 'order_not_found',
            ], 404),
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.system.settings.test-integration'), [
                'provider' => 'cashfree',
            ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'message' => 'Cashfree sandbox credentials authenticated successfully (API 2026-01-01).',
        ]);

        // Decommissioned Razorpay test connection endpoint must return HTTP 422
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.system.settings.test-integration'), [
                'provider' => 'razorpay',
            ])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_admin_receives_sanitized_error_when_test_connection_fails(): void
    {
        $admin = $this->createSuperAdmin();

        PlatformSetting::set('integrations.cashfree_mode', 'sandbox', 'integrations');
        PlatformSetting::set('integrations.cashfree_client_id', 'cf_test_invalid_id', 'integrations');
        PlatformSetting::set('integrations.cashfree_client_secret', 'cf_invalid_secret', 'integrations', isSecret: true, dataType: 'encrypted');

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/*' => Http::response([
                'message' => 'Authentication failed',
                'code' => 'authentication_error',
                'type' => 'authentication_error',
            ], 401),
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.system.settings.test-integration'), [
                'provider' => 'cashfree',
            ]);

        $response->assertOk();
        $response->assertJson([
            'success' => false,
            'message' => 'Authentication failed',
        ]);
    }
}
