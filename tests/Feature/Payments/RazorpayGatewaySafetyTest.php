<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Payments\ReconcilePaymentRefund;
use App\Contracts\PaymentGateway;
use App\Models\PlatformSetting;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Payments\RazorpayGateway;
use App\Services\Payments\RazorpayRouteService;
use App\Services\Settings\PlatformSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class RazorpayGatewaySafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_credentials_are_blocked_when_live_payments_are_disabled(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CRITICAL SAFETY SAFEGUARD: Live Razorpay credentials cannot be used while live payments are disabled.');

        new RazorpayGateway(
            keyId: 'rzp_live_secretkey12345678',
            keySecret: 'secret_123456',
            webhookSecret: 'webhook_secret_123',
            liveEnabled: false,
        );
    }

    public function test_live_credentials_are_allowed_when_explicitly_in_live_mode(): void
    {
        $gateway = new RazorpayGateway(
            keyId: 'rzp_live_secretkey12345678',
            keySecret: 'secret_123456',
            webhookSecret: 'webhook_secret_123',
            liveEnabled: true,
        );

        $this->assertSame('rzp_live_secretkey12345678', $gateway->getPublicKey());
    }

    public function test_test_credentials_are_permitted_in_test_mode(): void
    {
        $gateway = new RazorpayGateway(
            keyId: 'rzp_test_validkey123',
            keySecret: 'secret_123456',
            webhookSecret: 'webhook_secret_123',
            liveEnabled: false,
        );

        $this->assertSame('rzp_test_validkey123', $gateway->getPublicKey());
    }

    public function test_payment_gateway_resolves_from_admin_platform_settings_when_set(): void
    {
        PlatformSetting::set(
            'integrations.cashfree_enabled',
            true,
            'integrations',
            'Cashfree enabled',
            isSecret: false,
            dataType: 'boolean'
        );
        PlatformSetting::set(
            'integrations.cashfree_client_id',
            'cf_test_admin_configured_999',
            'integrations',
            'Cashfree Sandbox Client ID'
        );
        PlatformSetting::set(
            'integrations.cashfree_client_secret',
            'admin_cf_secret_999',
            'integrations',
            'Cashfree Sandbox Secret',
            isSecret: true,
            dataType: 'encrypted'
        );
        PlatformSetting::set(
            'integrations.cashfree_mode',
            'sandbox',
            'integrations',
            'Sandbox mode'
        );

        // Force fresh resolution of singleton
        app()->forgetInstance(PaymentGateway::class);
        /** @var PaymentGateway $gateway */
        $gateway = app(PaymentGateway::class);

        $this->assertSame('cashfree', $gateway->gatewayName());
        $this->assertSame('sandbox', $gateway->getPublicKey());
    }

    public function test_verify_checkout_signature_uses_constant_time_hmac(): void
    {
        $keySecret = 'my_test_secret_123';
        $gateway = new RazorpayGateway('rzp_test_123', $keySecret, 'wh_123');

        $orderId = 'order_test_111';
        $paymentId = 'pay_test_222';
        $expectedSignature = hash_hmac('sha256', "{$orderId}|{$paymentId}", $keySecret);

        $this->assertTrue($gateway->verifyCheckoutSignature($orderId, $paymentId, $expectedSignature));
        $this->assertFalse($gateway->verifyCheckoutSignature($orderId, $paymentId, 'tampered_signature'));
        $this->assertFalse($gateway->verifyCheckoutSignature('', $paymentId, $expectedSignature));
        $this->assertFalse($gateway->verifyCheckoutSignature($orderId, '', $expectedSignature));
        $this->assertFalse($gateway->verifyCheckoutSignature($orderId, $paymentId, ''));
    }

    public function test_verify_webhook_signature_uses_raw_payload(): void
    {
        $webhookSecret = 'whsec_test_abc';
        $gateway = new RazorpayGateway('rzp_test_123', 'sec_123', $webhookSecret);

        $rawPayload = json_encode(['event' => 'payment.captured', 'id' => 'evt_123']);
        $expectedSignature = hash_hmac('sha256', (string) $rawPayload, $webhookSecret);

        $this->assertTrue($gateway->verifyWebhookSignature((string) $rawPayload, $expectedSignature));
        $this->assertFalse($gateway->verifyWebhookSignature((string) $rawPayload, 'tampered_signature'));
        $this->assertFalse($gateway->verifyWebhookSignature('', $expectedSignature));
        $this->assertFalse($gateway->verifyWebhookSignature((string) $rawPayload, ''));
    }

    public function test_checkout_signature_rejects_an_empty_gateway_secret(): void
    {
        $gateway = new RazorpayGateway('rzp_test_checkout', '', 'test-webhook-signature');
        $signature = hash_hmac('sha256', 'order_checkout|pay_checkout', '');

        $this->assertFalse($gateway->verifyCheckoutSignature('order_checkout', 'pay_checkout', $signature));
    }

    public function test_fetch_order_payments_throws_on_gateway_server_error(): void
    {
        Http::fake([
            'https://api.razorpay.com/v1/orders/order_fail_500/payments' => Http::response([
                'error' => ['description' => 'Upstream gateway timeout'],
            ], 500),
        ]);

        $gateway = new RazorpayGateway('rzp_test_123', 'sec_123', 'wh_123');

        $this->expectException(RuntimeException::class);

        $gateway->fetchOrderPayments('order_fail_500');
    }

    public function test_live_payment_mode_rejects_test_credentials_across_gateway_and_route(): void
    {
        $routeService = new RazorpayRouteService(
            keyId: 'rzp_test_mixed_key',
            keySecret: 'sec_test_123',
            routeEnabled: true,
            liveEnabled: true,
        );

        $this->assertNull($routeService->credentialMode());
        $this->assertFalse($routeService->canTransfer());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Test Razorpay credentials cannot be used while live payments are enabled.');

        new RazorpayGateway('rzp_test_mixed_key', 'sec_test_123', 'wh_test_123', liveEnabled: true);
    }

    public function test_environment_specific_payment_safeguards_block_all_unsafe_combinations(): void
    {
        Http::fake();
        $settingsService = app(PlatformSettingsService::class);

        try {
            // 1 & 2. local and staging with live_enabled=true and rzp_live_* MUST be blocked
            foreach (['local', 'staging'] as $nonProdEnv) {
                app()->detectEnvironment(static fn (): string => $nonProdEnv);
                Config::set('malon.payments.live_enabled', true);
                Config::set('malon.payments.razorpay.key_id', 'rzp_live_blocked_key');
                Config::set('malon.payments.razorpay.key_secret', 'live_secret');
                app()->forgetInstance(PaymentGateway::class);

                try {
                    new RazorpayGateway('rzp_live_blocked_key', 'live_secret', 'wh_sec', liveEnabled: true);
                    $this->fail("Expected RazorpayGateway to reject rzp_live_* in {$nonProdEnv}.");
                } catch (RuntimeException $e) {
                    $this->assertStringContainsString('outside production', $e->getMessage());
                }

                $route = new RazorpayRouteService('rzp_live_blocked_key', 'live_secret', true, liveEnabled: true);
                $this->assertNull($route->credentialMode());
                $this->assertFalse($route->canTransfer());

                $probe = $settingsService->testCashfreeConnection('cf_live_blocked_key', 'live_secret', 'production');
                $this->assertFalse($probe['success']);
            }

            // 3. testing with live_enabled=true and cashfree_mode=production or rzp_live_* MUST block container resolution and HTTP calls
            app()->detectEnvironment(static fn (): string => 'testing');
            Config::set('malon.payments.live_enabled', true);
            Config::set('cashfree.live_enabled', true);
            Config::set('cashfree.mode', 'production');
            Config::set('malon.payments.razorpay.key_id', 'rzp_live_testing_blocked');
            Config::set('malon.payments.razorpay.key_secret', 'live_secret');
            app()->forgetInstance(PaymentGateway::class);

            try {
                app(PaymentGateway::class);
                $this->fail('Expected container PaymentGateway resolution to reject Cashfree production mode in testing.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('outside production', $e->getMessage());
            }

            Config::set('cashfree.mode', 'sandbox');
            Config::set('cashfree.live_enabled', false);

            $directLive = new RazorpayGateway('rzp_live_testing_blocked', 'live_secret', 'wh_sec', liveEnabled: true);
            try {
                $directLive->fetchOrder('order_blocked_testing');
                $this->fail('Expected RazorpayGateway HTTP call to reject rzp_live_* in testing.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('outside production', $e->getMessage());
            }

            $reconciler = new ReconcilePaymentRefund(
                $directLive,
                app(FinancialLedgerService::class),
                app(NotificationDispatcher::class),
            );
            $this->assertNull($reconciler->gatewayMode());

            // 4, 5, 6. production blocks live_enabled=false+live key, live_enabled=true+test key, live_enabled=false+test key
            app()->detectEnvironment(static fn (): string => 'production');
            Config::set('malon.payments.live_enabled', false);

            foreach (['rzp_live_prod_disabled', 'rzp_test_prod_disabled'] as $badKey) {
                try {
                    new RazorpayGateway($badKey, 'sec_123', 'wh_123', liveEnabled: false);
                    $this->fail("Expected production with live_enabled=false to reject {$badKey}.");
                } catch (RuntimeException) {
                    // Expected
                }

                $this->assertFalse($settingsService->testRazorpayConnection($badKey, 'sec_123')['success']);
                $this->assertFalse($settingsService->testCashfreeConnection('cf_prod_id', 'cf_prod_sec', 'production')['success']);
            }

            Config::set('malon.payments.live_enabled', true);
            try {
                new RazorpayGateway('rzp_test_prod_enabled', 'sec_123', 'wh_123', liveEnabled: true);
                $this->fail('Expected production with live_enabled=true to reject rzp_test_*.');
            } catch (RuntimeException) {
                // Expected
            }
            $this->assertFalse($settingsService->testRazorpayConnection('rzp_test_prod_enabled', 'sec_123')['success']);
            $this->assertFalse($settingsService->testCashfreeConnection('cf_test_prod', 'sec_123', 'sandbox')['success']);

            // 7. production with live_enabled=true and rzp_live_* / Cashfree production MUST be allowed
            $prodGateway = new RazorpayGateway('rzp_live_prod_valid', 'sec_123', 'wh_123', liveEnabled: true);
            $this->assertSame('rzp_live_prod_valid', $prodGateway->getPublicKey());
            $prodRoute = new RazorpayRouteService('rzp_live_prod_valid', 'sec_123', true, liveEnabled: true);
            $this->assertSame('live', $prodRoute->credentialMode());
            $prodReconciler = new ReconcilePaymentRefund(
                $prodGateway,
                app(FinancialLedgerService::class),
                app(NotificationDispatcher::class),
            );
            $this->assertSame('live', $prodReconciler->gatewayMode());

            // 8. Unrecognized key prefix MUST be rejected everywhere
            app()->detectEnvironment(static fn (): string => 'testing');
            Config::set('malon.payments.live_enabled', false);
            try {
                new RazorpayGateway('pk_invalid_prefix_123', 'sec_123', 'wh_123', liveEnabled: false);
                $this->fail('Expected unrecognized key prefix to be rejected.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Unrecognized Razorpay key prefix', $e->getMessage());
            }

            $razorpayDecommissioned = $settingsService->testRazorpayConnection('pk_invalid_prefix_123', 'sec_123');
            $this->assertFalse($razorpayDecommissioned['success']);
            $this->assertStringContainsString('decommissioned', $razorpayDecommissioned['message']);

            $cashfreeRejectRzp = $settingsService->testCashfreeConnection('rzp_test_legacy_123', 'sec_123', 'sandbox');
            $this->assertFalse($cashfreeRejectRzp['success']);
            $this->assertStringContainsString('legacy Razorpay', $cashfreeRejectRzp['message']);
        } finally {
            app()->detectEnvironment(static fn (): string => 'testing');
        }

        Http::assertNothingSent();
    }
}
