<?php

declare(strict_types=1);

namespace App\Services\Notifications\Channels;

use App\Enums\NotificationDeliveryStatus;
use App\Exceptions\RetryableNotificationException;
use App\Models\MobileDevice;
use App\Models\NotificationDelivery;
use App\Models\PlatformSetting;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class PushNotificationChannel
{
    /**
     * Dispatch mobile push notification via Expo Push API with multi-device ticket tracking,
     * lock-screen data minimization, and retry classification.
     *
     * @param  array{title: string, body: string, subject: ?string, safe_variables: array<string, string>}  $rendered
     */
    public function send(
        NotificationDelivery $delivery,
        array $rendered,
        bool $throwOnRetryable = false,
        bool $updateDeliveryStatus = true,
    ): bool {
        /** @var Collection<int, MobileDevice> $devices */
        $devices = MobileDevice::query()
            ->where('notifiable_type', $delivery->notifiable_type)
            ->where('notifiable_id', $delivery->notifiable_id)
            ->active()
            ->whereNotNull('push_token')
            ->get();

        if ($devices->isEmpty()) {
            if ($updateDeliveryStatus) {
                $delivery->applyOutcome([
                    'status' => NotificationDeliveryStatus::Suppressed,
                    'error_code' => 'NO_ACTIVE_MOBILE_DEVICES',
                    'error_description' => 'Recipient has no active registered mobile devices with push tokens.',
                ]);
            }

            return false;
        }

        $endpoint = (string) config('malon.notifications.channels.push.endpoint', 'https://exp.host/--/api/v2/push/send');
        $safePushData = $this->sanitizePushData($delivery);
        $messages = [];
        $deviceMap = [];

        foreach ($devices as $index => $device) {
            $messages[] = [
                'to' => $device->push_token,
                'title' => $rendered['title'],
                'body' => $rendered['body'],
                'data' => $safePushData,
                'sound' => 'default',
            ];
            $deviceMap[$index] = $device;
            $device->touchLastUsed();
        }

        try {
            $expoToken = trim((string) (PlatformSetting::get('integrations.expo_access_token') ?: config('malon.notifications.channels.push.expo_token', '')));
            $pendingRequest = Http::timeout(8);
            if ($expoToken !== '') {
                $pendingRequest = $pendingRequest->withToken($expoToken);
            }

            $response = $pendingRequest->post($endpoint, $messages);

            if ($response->successful()) {
                $responseData = $response->json();
                $tickets = is_array($responseData['data'] ?? null) ? $responseData['data'] : [];
                $expoTickets = [];
                $firstTicketId = null;
                $allTokensInvalid = true;

                foreach ($tickets as $idx => $ticket) {
                    if (! is_array($ticket)) {
                        continue;
                    }

                    $status = $ticket['status'] ?? 'ok';
                    $device = $deviceMap[$idx] ?? null;

                    if ($status === 'ok') {
                        $allTokensInvalid = false;
                        $ticketId = $ticket['id'] ?? null;
                        if (is_string($ticketId) && $ticketId !== '') {
                            $firstTicketId ??= $ticketId;
                            if ($device instanceof MobileDevice) {
                                $expoTickets[$ticketId] = $device->id;
                            }
                        }
                    } elseif ($status === 'error') {
                        $errorDetail = $ticket['details']['error'] ?? $ticket['message'] ?? 'UNKNOWN_ERROR';
                        if ($errorDetail === 'DeviceNotRegistered' && $device instanceof MobileDevice) {
                            $device->revoke();
                        } else {
                            $allTokensInvalid = false;
                        }
                    }
                }

                if ($allTokensInvalid && ! empty($tickets)) {
                    if ($updateDeliveryStatus) {
                        $delivery->applyOutcome([
                            'status' => NotificationDeliveryStatus::Failed,
                            'provider' => 'expo',
                            'error_code' => 'DEVICE_NOT_REGISTERED',
                            'error_description' => 'All targeted devices have revoked or unregistered push tokens.',
                            'failed_at' => now(),
                        ]);
                    }

                    return false;
                }

                $metadata = is_array($delivery->metadata) ? $delivery->metadata : [];
                if ($expoTickets !== []) {
                    $metadata['expo_tickets'] = $expoTickets;
                }

                if ($updateDeliveryStatus) {
                    $delivery->applyOutcome([
                        'status' => NotificationDeliveryStatus::Accepted,
                        'provider' => 'expo',
                        'provider_message_id' => $firstTicketId,
                        'metadata' => $metadata,
                        'error_code' => null,
                        'error_description' => null,
                        'submitted_at' => now(),
                    ]);
                } else {
                    $delivery->forceFill([
                        'provider_message_id' => $firstTicketId ?? $delivery->provider_message_id,
                        'metadata' => $metadata,
                    ])->save();
                }

                return true;
            }

            $status = $response->status();
            $bodySummary = Str::limit($response->body(), 500);

            if ($throwOnRetryable && ($status === 429 || $status >= 500)) {
                $retryAfter = $response->header('Retry-After');
                $retrySeconds = is_numeric($retryAfter) ? max(5, min(600, (int) $retryAfter)) : null;

                throw new RetryableNotificationException(
                    errorCode: 'EXPO_PUSH_HTTP_'.$status,
                    errorDescription: $bodySummary !== '' ? $bodySummary : "Expo Push API temporary error HTTP {$status}.",
                    provider: 'expo',
                    retryAfterSeconds: $retrySeconds,
                );
            }

            if ($updateDeliveryStatus) {
                $delivery->applyOutcome([
                    'status' => NotificationDeliveryStatus::Failed,
                    'provider' => 'expo',
                    'error_code' => $status >= 400 && $status < 500 ? 'EXPO_PUSH_CLIENT_ERROR' : 'EXPO_PUSH_API_ERROR',
                    'error_description' => $bodySummary,
                    'failed_at' => now(),
                ]);
            }

            return false;
        } catch (RetryableNotificationException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            if ($throwOnRetryable) {
                throw new RetryableNotificationException(
                    errorCode: 'PUSH_CONNECTION_ERROR',
                    errorDescription: Str::limit($e->getMessage(), 500),
                    provider: 'expo',
                );
            }

            if ($updateDeliveryStatus) {
                $delivery->applyOutcome([
                    'status' => NotificationDeliveryStatus::Failed,
                    'provider' => 'expo',
                    'error_code' => 'PUSH_TRANSPORT_EXCEPTION',
                    'error_description' => Str::limit($e->getMessage(), 500),
                    'failed_at' => now(),
                ]);
            }

            return false;
        } catch (Throwable $e) {
            if ($updateDeliveryStatus) {
                $delivery->applyOutcome([
                    'status' => NotificationDeliveryStatus::Failed,
                    'provider' => 'expo',
                    'error_code' => 'PUSH_TRANSPORT_EXCEPTION',
                    'error_description' => Str::limit($e->getMessage(), 500),
                    'failed_at' => now(),
                ]);
            }

            return false;
        }
    }

    /**
     * Restrict push payload data strictly to safe navigation identifiers and references.
     *
     * @return array<string, int|string>
     */
    private function sanitizePushData(NotificationDelivery $delivery): array
    {
        $payload = $delivery->payload;
        $bookingRef = $payload['booking_reference']
            ?? $payload['reservation_code']
            ?? ($delivery->related_reference ?: null);

        $raw = [
            'delivery_id' => $delivery->id,
            'event_id' => $delivery->event_id,
            'template_code' => $delivery->template_code,
            'action_url' => $payload['action_url'] ?? null,
            'booking_reference' => $bookingRef,
            'extension_reference' => $payload['extension_reference'] ?? null,
            'case_reference' => $payload['case_reference'] ?? null,
            'ticket_reference' => $payload['ticket_reference'] ?? null,
            'settlement_reference' => $payload['settlement_reference'] ?? null,
            'review_id' => $payload['review_id'] ?? null,
        ];

        $safe = [];
        foreach ($raw as $key => $value) {
            if ((is_string($value) && $value !== '') || is_int($value)) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }
}
