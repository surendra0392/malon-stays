<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Models\PlatformSetting;
use App\Services\Payments\CashfreeGateway;
use Illuminate\Support\Facades\Http;
use Throwable;

class PlatformSettingsService
{
    public function get(string $key, mixed $default = null): mixed
    {
        return PlatformSetting::get($key, $default);
    }

    public function set(
        string $key,
        mixed $value,
        string $group = 'general',
        ?string $description = null,
        ?int $adminId = null,
        bool $isSecret = false,
        bool $isPublic = false,
        string $dataType = 'string',
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): PlatformSetting {
        return PlatformSetting::set(
            $key,
            $value,
            $group,
            $description,
            $adminId,
            $isSecret,
            $isPublic,
            $dataType,
            $ipAddress,
            $userAgent
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getPublicConfig(): array
    {
        return PlatformSetting::getPublicConfig();
    }

    /**
     * @return array<string, mixed>
     */
    public function getAllForAdmin(): array
    {
        return PlatformSetting::getStructuredSettings();
    }

    /**
     * Verify Cashfree Payments connectivity with provided or configured credentials.
     *
     * @return array{success: bool, message: string, details?: mixed}
     */
    public function testCashfreeConnection(?string $clientId = null, ?string $clientSecret = null, ?string $mode = null): array
    {
        $id = trim((string) ($clientId ?: $this->get('integrations.cashfree_client_id', config('cashfree.client_id', ''))));
        $secret = trim((string) ($clientSecret ?: $this->get('integrations.cashfree_client_secret', config('cashfree.client_secret', ''))));
        $resolvedMode = strtolower(trim((string) ($mode ?: $this->get('integrations.cashfree_mode', config('cashfree.mode', 'sandbox')))));
        $apiVersion = (string) $this->get('integrations.cashfree_api_version', config('cashfree.api_version', CashfreeGateway::DEFAULT_API_VERSION));
        $liveEnabled = (bool) config('malon.payments.live_enabled', false);

        if ($id === '' || $secret === '') {
            return [
                'success' => false,
                'message' => 'Cashfree credentials missing. Please provide Client ID (App ID) and Client Secret.',
            ];
        }

        if (str_starts_with(strtolower($id), 'rzp_') || str_contains(strtolower($id), 'placeholder') || str_contains(strtolower($secret), 'placeholder')) {
            return [
                'success' => false,
                'message' => 'Blocked: Invalid or legacy Razorpay/placeholder credentials rejected for Cashfree.',
            ];
        }

        if (! in_array($resolvedMode, ['sandbox', 'production'], true)) {
            return [
                'success' => false,
                'message' => "Blocked: Unsupported Cashfree mode '{$resolvedMode}'. Expected sandbox or production.",
            ];
        }

        if ($resolvedMode === 'production' && ! $liveEnabled) {
            return [
                'success' => false,
                'message' => 'Blocked: Cashfree production credentials cannot be tested while live payments are disabled.',
            ];
        }

        if ($resolvedMode === 'production' && ! app()->isProduction()) {
            return [
                'success' => false,
                'message' => 'Blocked: Cashfree production mode cannot be tested outside production.',
            ];
        }

        if ($resolvedMode === 'sandbox' && ($liveEnabled || app()->isProduction())) {
            return [
                'success' => false,
                'message' => 'Blocked: Cashfree sandbox credentials cannot be tested in production or while live payments are enabled.',
            ];
        }

        try {
            $gateway = new CashfreeGateway(
                clientId: $id,
                clientSecret: $secret,
                mode: $resolvedMode,
                apiVersion: $apiVersion,
                enabled: true,
                liveEnabled: $liveEnabled,
            );

            $probe = $gateway->testConnection();

            return [
                'success' => $probe['ok'],
                'message' => $probe['message'],
                'details' => [
                    'mode' => $probe['mode'],
                    'api_version' => $probe['api_version'],
                    'endpoint' => $probe['endpoint'],
                ],
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'message' => 'Connection to Cashfree failed: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Deprecated: Razorpay has been decommissioned for new MalonStays transactions.
     *
     * @return array{success: bool, message: string, details?: mixed}
     */
    public function testRazorpayConnection(?string $keyId = null, ?string $keySecret = null): array
    {
        return [
            'success' => false,
            'message' => 'Razorpay has been decommissioned for new MalonStays transactions. Configure and test Cashfree Payments instead.',
        ];
    }

    /**
     * Test SMS Provider configuration completeness.
     *
     * @return array{success: bool, message: string}
     */
    public function testSmsConnection(): array
    {
        $provider = (string) $this->get('integrations.sms_provider', 'msg91');
        $authKey = (string) $this->get('integrations.sms_auth_key', '');
        $senderId = trim((string) $this->get('integrations.sms_sender_id', ''));

        if (! $authKey) {
            return [
                'success' => false,
                'message' => 'SMS Auth Key not configured.',
            ];
        }

        if (preg_match('/^[A-Z0-9]{6}$/', strtoupper($senderId)) !== 1) {
            return [
                'success' => false,
                'message' => 'Invalid DLT Sender ID format. Expected a 6-character alphanumeric header (e.g., MALONS).',
            ];
        }

        $dltEntityId = trim((string) ($this->get('integrations.sms_dlt_pe_id') ?: config('malon.notifications.channels.sms.dlt_pe_id', '')));
        if (app()->isProduction() && $dltEntityId === '') {
            return [
                'success' => false,
                'message' => 'Blocked: Production SMS requires an approved TRAI DLT Principal Entity ID (MALON_SMS_DLT_PE_ID).',
            ];
        }

        return [
            'success' => true,
            'message' => "Configuration fields valid for [{$provider}] (header ".strtoupper($senderId).'). External DLT/carrier delivery requires a real sandbox dispatch test.',
        ];
    }

    /**
     * Test WhatsApp Cloud API connection.
     *
     * @return array{success: bool, message: string}
     */
    public function testWhatsappConnection(): array
    {
        $phoneId = (string) $this->get('integrations.whatsapp_phone_number_id', '');
        $token = (string) $this->get('integrations.whatsapp_access_token', '');

        if (! $phoneId || ! $token) {
            return [
                'success' => false,
                'message' => 'WhatsApp Phone Number ID and Access Token are required.',
            ];
        }

        try {
            $response = Http::withToken($token)
                ->timeout(5)
                ->get("https://graph.facebook.com/v21.0/{$phoneId}");

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message' => 'Meta WhatsApp Business Cloud API successfully verified.',
                ];
            }

            return [
                'success' => false,
                'message' => 'Meta API response: '.($response->json('error.message') ?? 'Verification failed.'),
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'message' => 'Meta API connection failed: '.$e->getMessage(),
            ];
        }
    }
}
