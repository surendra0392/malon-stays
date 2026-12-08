<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\MobileDevice;
use App\Models\NotificationWebhookEvent;
use App\Models\WebPushSubscription;
use App\Services\Notifications\Email\SmtpConnectionVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminNotificationProviderController extends Controller
{
    public function index(Request $request, SmtpConnectionVerifier $smtpVerifier): Response
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);

        $whatsappToken = (string) config('malon.notifications.channels.whatsapp.access_token', '');
        $whatsappPhoneId = (string) config('malon.notifications.channels.whatsapp.phone_number_id', '');
        $whatsappWabaId = (string) config('malon.notifications.channels.whatsapp.waba_id', '');
        $whatsappWebhookSecret = (string) config('malon.notifications.channels.whatsapp.app_secret', '');
        $whatsappIsSimulation = (string) config('malon.notifications.channels.whatsapp.mode', 'test') !== 'live';

        $smsAuthKey = (string) config('malon.notifications.channels.sms.auth_key', '');
        $smsSenderId = (string) config('malon.notifications.channels.sms.sender_id', 'MALONS');
        $smsEntityId = (string) config('malon.notifications.channels.sms.dlt_pe_id', '');
        $smsIsSimulation = (string) config('malon.notifications.channels.sms.mode', 'test') !== 'live';

        $smtpHealth = $smtpVerifier->getHealthStatus();
        $lastTestEmail = $smtpVerifier->getLastTestDetails();
        $isEmailEnabled = (bool) config('malon.notifications.channels.email.enabled', false);

        $isPushEnabled = (bool) config('malon.notifications.channels.push.enabled', true);
        $expoEndpoint = (string) config('malon.notifications.channels.push.endpoint', 'https://exp.host/--/api/v2/push/send');
        $activeExpoDevices = MobileDevice::query()->active()->whereNotNull('push_token')->count();

        $isWebPushEnabled = (bool) config('malon.notifications.channels.web_push.enabled', false);
        $hasVapidPublicKey = (string) config('malon.notifications.channels.web_push.vapid_public_key', '') !== '';
        $hasVapidPrivateKey = (string) config('malon.notifications.channels.web_push.vapid_private_key', '') !== '';
        $hasVapidKeys = $hasVapidPublicKey && $hasVapidPrivateKey;
        $vapidSubject = (string) config('malon.notifications.channels.web_push.vapid_subject', 'mailto:notifications@malonstays.com');
        $activeWebPushSubscriptions = WebPushSubscription::query()->active()->count();

        $providers = [
            'in_app' => [
                'name' => 'In-App Database Notifications',
                'channel' => 'in_app',
                'is_enabled' => (bool) config('malon.notifications.channels.in_app.enabled', true),
                'driver' => 'database',
                'status' => 'operational',
                'description' => 'Real-time database-backed notifications delivered instantly to Customer, Partner, and Admin portals.',
                'features' => [
                    'Cross-portal isolation',
                    'Unread badges & live polling endpoint',
                    'Mark as read & batch read operations',
                    'Zero external network dependencies',
                ],
            ],
            'email' => [
                'name' => 'Authenticated Domain SMTP Mail',
                'channel' => 'email',
                'is_enabled' => $isEmailEnabled,
                'driver' => config('mail.default', 'smtp'),
                'host' => (string) config('mail.mailers.smtp.host', 'mail.malonstays.com'),
                'port' => (int) config('mail.mailers.smtp.port', 465),
                'scheme' => (string) config('mail.mailers.smtp.scheme', 'smtps'),
                'from_address' => config('mail.from.address', 'no-reply@malonstays.com'),
                'from_name' => config('mail.from.name', 'MalonStays'),
                'status' => ! $isEmailEnabled
                    ? 'disabled_by_config'
                    : ($smtpHealth['status'] ?? 'untested'),
                'latency_ms' => $smtpHealth['latency_ms'] ?? null,
                'last_connection_at' => $smtpHealth['checked_at'] ?? null,
                'last_test_email' => $lastTestEmail,
                'checks' => $smtpHealth['checks'] ?? [],
                'sanitized_error' => $smtpHealth['sanitized_error'] ?? null,
                'description' => 'Domain SMTP transport with SSL/TLS encryption.',
                'features' => [
                    'Native Symfony SMTP Transport via port 465 (SSL) / 587 (TLS)',
                    'Branded MalonStays HTML + plain-text responsive templates',
                    'Queued asynchronous delivery with exponential retry backoff',
                    'RFC 8058 one-click list unsubscribe header support',
                    'Transactional isolation: mail failure never rolls back DB transactions',
                ],
            ],
            'sms' => [
                'name' => 'Indian Transactional SMS (DLT)',
                'channel' => 'sms',
                'is_enabled' => (bool) config('malon.notifications.channels.sms.enabled', false),
                'driver' => config('malon.notifications.channels.sms.provider', 'msg91'),
                'sender_id' => $smsSenderId,
                'is_simulation' => $smsIsSimulation,
                'has_credentials' => $smsAuthKey !== '',
                'has_dlt_entity' => $smsEntityId !== '',
                'status' => (bool) config('malon.notifications.channels.sms.enabled', false)
                    ? ($smsIsSimulation ? 'simulation' : 'operational')
                    : 'disabled_by_config',
                'description' => 'TRAI / Telecom DLT compliant service SMS with mandatory Entity ID and registered 6-character header.',
                'features' => [
                    'Strict Indian (+91) 10-digit mobile validation',
                    'DLT Template ID mandatory enforcement',
                    "Header ID ({$smsSenderId}) registration verified",
                    'Delivery receipt webhook tracking',
                ],
            ],
            'whatsapp' => [
                'name' => 'Meta WhatsApp Business Cloud API',
                'channel' => 'whatsapp',
                'is_enabled' => (bool) config('malon.notifications.channels.whatsapp.enabled', false),
                'driver' => 'meta_graph_api',
                'phone_number_id' => $whatsappPhoneId !== '' ? substr($whatsappPhoneId, 0, 4).'***'.substr($whatsappPhoneId, -4) : 'Not configured',
                'business_account_id' => $whatsappWabaId !== '' ? substr($whatsappWabaId, 0, 4).'***'.substr($whatsappWabaId, -4) : 'Not configured',
                'is_simulation' => $whatsappIsSimulation,
                'has_access_token' => $whatsappToken !== '',
                'has_webhook_secret' => $whatsappWebhookSecret !== '',
                'status' => (bool) config('malon.notifications.channels.whatsapp.enabled', false)
                    ? ($whatsappIsSimulation ? 'simulation' : 'operational')
                    : 'disabled_by_config',
                'description' => 'Official Meta WhatsApp Business Cloud API with pre-approved Meta Utility templates.',
                'features' => [
                    'Prior explicit opt-in enforcement (Strict)',
                    'Approved Meta Utility templates only',
                    '24-Hour customer service window check',
                    'Inbound STOP / Opt-out automated revocation',
                    'Delivery status reconciliation via signed webhooks',
                ],
            ],
            'push' => [
                'name' => 'Mobile App Push (Expo / FCM / APNs)',
                'channel' => 'push',
                'is_enabled' => $isPushEnabled,
                'driver' => config('malon.notifications.channels.push.provider', 'expo'),
                'endpoint' => $expoEndpoint,
                'active_targets' => $activeExpoDevices,
                'status' => $isPushEnabled ? 'operational' : 'disabled_by_config',
                'description' => 'Mobile push delivery via Expo Push API bridging Android FCM v1 and iOS APNs device tokens.',
                'features' => [
                    'Multi-device token registration & revocation',
                    'Automated DeviceNotRegistered cleanup',
                    'Scheduled Expo push receipt polling',
                    'Strict PII-free lock-screen payloads',
                ],
            ],
            'web_push' => [
                'name' => 'Browser Web Push (VAPID)',
                'channel' => 'web_push',
                'is_enabled' => $isWebPushEnabled,
                'driver' => 'rfc8291_vapid',
                'has_credentials' => $hasVapidKeys,
                'vapid_subject' => $vapidSubject,
                'active_targets' => $activeWebPushSubscriptions,
                'status' => ! $isWebPushEnabled
                    ? 'disabled_by_config'
                    : ($hasVapidKeys ? 'operational' : 'untested'),
                'description' => 'Standards-based RFC 8291 / RFC 8292 encrypted browser push delivery via P-256 VAPID keys.',
                'features' => [
                    'AES-128-GCM RFC 8291 payload encryption',
                    'ES256 VAPID JWT origin signing',
                    'Automatic 404/410 endpoint revocation',
                    'Service Worker rotation resync listener',
                ],
            ],
        ];

        $recentWebhooks = NotificationWebhookEvent::query()
            ->latest('id')
            ->limit(15)
            ->get()
            ->map(fn (NotificationWebhookEvent $w): array => [
                'id' => $w->id,
                'channel' => $w->provider === 'msg91' ? 'sms' : (in_array($w->provider, ['meta_whatsapp', 'meta_cloud_api'], true) ? 'whatsapp' : $w->provider),
                'event_type' => $w->event_type,
                'provider_message_id' => $w->provider_message_id ?? '—',
                'status' => $w->error_message !== null ? 'failed' : ($w->processed ? 'processed' : 'received'),
                'error_message' => $w->error_message,
                'created_at' => $w->created_at?->toISOString(),
                'created_at_human' => $w->created_at?->diffForHumans(),
            ]);

        $webhookStats = [
            'total_24h' => NotificationWebhookEvent::query()->where('created_at', '>=', now()->subDay())->count(),
            'whatsapp_24h' => NotificationWebhookEvent::query()->whereIn('provider', ['whatsapp', 'meta_whatsapp', 'meta_cloud_api'])->where('created_at', '>=', now()->subDay())->count(),
            'sms_24h' => NotificationWebhookEvent::query()->whereIn('provider', ['sms', 'msg91'])->where('created_at', '>=', now()->subDay())->count(),
            'failed_24h' => NotificationWebhookEvent::query()->whereNotNull('error_message')->where('created_at', '>=', now()->subDay())->count(),
        ];

        return Inertia::render('admin/notifications/providers', [
            'providers' => $providers,
            'recentWebhooks' => $recentWebhooks,
            'webhookStats' => $webhookStats,
            'globalEnabled' => (bool) config('malon.notifications.enabled', true),
        ]);
    }

    /**
     * Run real-time SMTP socket & authentication verification.
     */
    public function verifyEmailConnection(Request $request, SmtpConnectionVerifier $smtpVerifier): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);

        $result = $smtpVerifier->checkConnection();

        return response()->json([
            'status' => $result['status'],
            'data' => $result,
            'message' => $result['status'] === 'operational'
                ? "SMTP server {$result['host']}:{$result['port']} verified and authenticated successfully ({$result['latency_ms']}ms)."
                : "SMTP verification failed: {$result['sanitized_error']}",
        ]);
    }

    /**
     * Dispatch an authenticated live test email to an explicitly authorized recipient.
     */
    public function sendTestEmail(Request $request, SmtpConnectionVerifier $smtpVerifier): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);

        $validated = $request->validate([
            'recipient_email' => ['required', 'string', 'email:rfc,dns', 'max:255'],
        ], [
            'recipient_email.required' => 'Please provide an authorized test recipient email address.',
            'recipient_email.email' => 'Please provide a valid recipient email address format.',
        ]);

        $result = $smtpVerifier->sendTestEmail(
            recipientEmail: (string) $validated['recipient_email'],
            triggeredBy: "Admin: {$admin->name} ({$admin->email})"
        );

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
                'error' => $result['error'] ?? 'UNKNOWN_ERROR',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'recipient' => $result['recipient'],
            'sent_at' => $result['sent_at'],
        ]);
    }
}
