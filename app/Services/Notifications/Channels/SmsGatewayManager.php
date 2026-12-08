<?php

declare(strict_types=1);

namespace App\Services\Notifications\Channels;

use App\Enums\NotificationDeliveryStatus;
use App\Exceptions\RetryableNotificationException;
use App\Models\NotificationDelivery;
use App\Models\PlatformSetting;
use App\Services\Notifications\Templates\TemplateDefinition;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class SmsGatewayManager
{
    /**
     * @param  array{title: string, body: string, subject: ?string, safe_variables: array<string, string>}  $rendered
     */
    public function send(NotificationDelivery $delivery, TemplateDefinition $template, array $rendered, bool $throwOnRetryable = false): void
    {
        if (! (bool) config('malon.notifications.channels.sms.enabled', false)) {
            $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Suppressed,
                'error_code' => 'CHANNEL_DISABLED',
                'error_description' => 'SMS notification channel is disabled.',
            ]);

            return;
        }

        // 1. DLT Template Check
        if (empty($template->dltTemplateId)) {
            $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Failed,
                'error_code' => 'DLT_TEMPLATE_MISSING',
                'error_description' => 'SMS sending blocked: no registered DLT Content Template ID mapped for this notification.',
                'failed_at' => now(),
            ]);

            return;
        }

        // 2. Validate Indian phone destination
        $phone = $delivery->recipient_destination;
        if (! is_string($phone) || ! $this->isValidIndianPhone($phone)) {
            $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Failed,
                'error_code' => 'INVALID_PHONE_DESTINATION',
                'error_description' => 'Recipient phone number is invalid or not in valid Indian format.',
                'failed_at' => now(),
            ]);

            return;
        }

        $formattedPhone = $this->formatIndianPhone($phone);
        $mode = (string) config('malon.notifications.channels.sms.mode', 'test');
        $authKey = (string) (PlatformSetting::get('integrations.sms_auth_key') ?: config('malon.notifications.channels.sms.auth_key', ''));

        // 3. Test or simulated mode (never silently simulated in production)
        if ($mode === 'test' || empty($authKey)) {
            if (app()->isProduction()) {
                $delivery->applyOutcome([
                    'status' => NotificationDeliveryStatus::Failed,
                    'provider' => 'msg91',
                    'error_code' => 'GATEWAY_MISCONFIGURED',
                    'error_description' => 'SMS simulation/unconfigured delivery is blocked in production.',
                    'failed_at' => now(),
                ]);

                return;
            }

            $providerMsgId = 'msg91_req_'.strtolower(Str::random(16));
            $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Accepted,
                'provider' => 'msg91_simulated',
                'provider_message_id' => $providerMsgId,
                'error_code' => null,
                'error_description' => null,
                'submitted_at' => now(),
            ]);

            return;
        }

        // 4. Live MSG91 Flow v5 API call
        $configuredSenderId = strtoupper(trim((string) (PlatformSetting::get('integrations.sms_sender_id') ?: config('malon.notifications.channels.sms.sender_id', ''))));
        $dltEntityId = trim((string) (PlatformSetting::get('integrations.sms_dlt_pe_id') ?: config('malon.notifications.channels.sms.dlt_pe_id', '')));

        if (app()->isProduction() && ($dltEntityId === '' || preg_match('/^[A-Z0-9]{6}$/', $configuredSenderId) !== 1)) {
            $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Failed,
                'provider' => 'msg91',
                'error_code' => 'DLT_CONFIG_MISSING',
                'error_description' => 'Production SMS sending requires an approved TRAI DLT Principal Entity ID and a registered 6-character DLT sender header.',
                'failed_at' => now(),
            ]);

            return;
        }

        $senderId = $configuredSenderId !== '' ? $configuredSenderId : 'MALONS';

        try {
            $response = Http::withHeaders([
                'authkey' => $authKey,
                'accept' => 'application/json',
                'content-type' => 'application/json',
            ])->withoutRedirecting()->connectTimeout(3)->timeout(10)->post('https://control.msg91.com/api/v5/flow/', [
                'template_id' => $template->dltTemplateId,
                'sender' => $senderId,
                'short_url' => 0,
                'recipients' => [
                    Arr::except($rendered['safe_variables'], ['mobiles']) + ['mobiles' => $formattedPhone],
                ],
            ]);

            if ($response->successful()) {
                $data = $response->json();
                $msgType = is_array($data) ? strtolower((string) ($data['type'] ?? '')) : '';
                $requestId = is_array($data) ? ($data['message'] ?? $data['request_id'] ?? null) : null;

                if ($msgType === 'success'
                    && is_string($requestId)
                    && trim($requestId) !== ''
                    && preg_match('/^[a-zA-Z0-9_-]{1,120}$/D', trim($requestId)) === 1) {
                    $delivery->applyOutcome([
                        'status' => NotificationDeliveryStatus::Accepted,
                        'provider' => 'msg91',
                        'provider_message_id' => trim($requestId),
                        'error_code' => null,
                        'error_description' => null,
                        'submitted_at' => now(),
                    ]);

                    return;
                }

                $errorDetail = is_array($data)
                    ? (string) ($data['message'] ?? $data['error'] ?? $response->body())
                    : $response->body();

                $delivery->applyOutcome([
                    'status' => NotificationDeliveryStatus::Failed,
                    'provider' => 'msg91',
                    'error_code' => 'GATEWAY_REJECTED',
                    'error_description' => Str::limit($errorDetail !== '' ? $errorDetail : 'MSG91 rejected Flow API request.', 500),
                    'failed_at' => now(),
                ]);

                return;
            }

            $status = $response->status();
            $bodySummary = Str::limit($response->body(), 500);

            if ($throwOnRetryable && ($status === 429 || $status >= 500)) {
                throw new RetryableNotificationException(
                    errorCode: 'GATEWAY_HTTP_'.$status,
                    errorDescription: $bodySummary !== '' ? $bodySummary : "SMS gateway temporary HTTP {$status}.",
                    provider: 'msg91',
                );
            }

            $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Failed,
                'provider' => 'msg91',
                'error_code' => 'GATEWAY_HTTP_'.$status,
                'error_description' => $bodySummary,
                'failed_at' => now(),
            ]);
        } catch (RetryableNotificationException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            if ($throwOnRetryable) {
                throw new RetryableNotificationException(
                    errorCode: 'SMS_CONNECTION_ERROR',
                    errorDescription: Str::limit($e->getMessage(), 500),
                    provider: 'msg91',
                );
            }

            $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Failed,
                'provider' => 'msg91',
                'error_code' => 'SMS_GATEWAY_EXCEPTION',
                'error_description' => Str::limit($e->getMessage(), 500),
                'failed_at' => now(),
            ]);
        } catch (Throwable $e) {
            $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Failed,
                'provider' => 'msg91',
                'error_code' => 'SMS_GATEWAY_EXCEPTION',
                'error_description' => Str::limit($e->getMessage(), 500),
                'failed_at' => now(),
            ]);
        }
    }

    private function isValidIndianPhone(string $phone): bool
    {
        $clean = preg_replace('/[^\d]/', '', $phone) ?? '';

        return preg_match('/^(?:91)?[6-9]\d{9}$/', $clean) === 1;
    }

    private function formatIndianPhone(string $phone): string
    {
        $clean = preg_replace('/[^\d]/', '', $phone) ?? '';
        if (str_starts_with($clean, '91') && strlen($clean) === 12) {
            return $clean;
        }

        return '91'.$clean;
    }
}
