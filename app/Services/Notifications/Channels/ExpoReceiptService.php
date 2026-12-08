<?php

declare(strict_types=1);

namespace App\Services\Notifications\Channels;

use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Models\MobileDevice;
use App\Models\NotificationDelivery;
use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ExpoReceiptService
{
    /**
     * Poll Expo Push Receipts for recently accepted deliveries and update delivery records.
     * Supports multi-device ticket maps and targeted per-device revocation on DeviceNotRegistered.
     *
     * @return int Number of deliveries updated
     */
    public function pollReceipts(int $limit = 100): int
    {
        $deliveries = NotificationDelivery::query()
            ->where('channel', NotificationChannel::Push)
            ->where('provider', 'expo')
            ->where('status', NotificationDeliveryStatus::Accepted)
            ->where('created_at', '>=', now()->subHours(24))
            ->where(function ($query): void {
                $query->whereNotNull('provider_message_id')
                    ->orWhereNotNull('metadata');
            })
            ->limit($limit)
            ->get();

        if ($deliveries->isEmpty()) {
            return 0;
        }

        /** @var array<string, array{delivery: NotificationDelivery, device_id: int|null}> $ticketMap */
        $ticketMap = [];

        foreach ($deliveries as $delivery) {
            $metadataTickets = is_array($delivery->metadata['expo_tickets'] ?? null)
                ? $delivery->metadata['expo_tickets']
                : [];

            if ($metadataTickets !== []) {
                foreach ($metadataTickets as $ticketId => $deviceId) {
                    if (is_string($ticketId) && $ticketId !== '') {
                        $ticketMap[$ticketId] = [
                            'delivery' => $delivery,
                            'device_id' => is_numeric($deviceId) ? (int) $deviceId : null,
                        ];
                    }
                }
            } elseif (is_string($delivery->provider_message_id) && $delivery->provider_message_id !== '') {
                $ticketMap[$delivery->provider_message_id] = [
                    'delivery' => $delivery,
                    'device_id' => null,
                ];
            }
        }

        $ticketIds = array_keys($ticketMap);
        if ($ticketIds === []) {
            return 0;
        }

        $endpoint = (string) config('malon.notifications.channels.push.receipts_endpoint', 'https://exp.host/--/api/v2/push/getReceipts');
        $updatedCount = 0;

        try {
            $expoToken = trim((string) (PlatformSetting::get('integrations.expo_access_token') ?: config('malon.notifications.channels.push.expo_token', '')));
            $pendingRequest = Http::timeout(10);
            if ($expoToken !== '') {
                $pendingRequest = $pendingRequest->withToken($expoToken);
            }

            $response = $pendingRequest->post($endpoint, [
                'ids' => $ticketIds,
            ]);

            if (! $response->successful()) {
                Log::warning('Failed to fetch Expo push receipts', [
                    'status' => $response->status(),
                    'body' => Str::limit($response->body(), 500),
                ]);

                return 0;
            }

            $data = is_array($response->json('data')) ? $response->json('data') : [];

            /** @var array<int, array{delivery: NotificationDelivery, ok_count: int, errors: list<array{code: string, message: string, device_id: int|null}>, total_tickets: int}> $byDelivery */
            $byDelivery = [];

            foreach ($ticketMap as $ticketId => $entry) {
                $delivery = $entry['delivery'];
                if (! isset($byDelivery[$delivery->id])) {
                    $byDelivery[$delivery->id] = [
                        'delivery' => $delivery,
                        'ok_count' => 0,
                        'errors' => [],
                        'total_tickets' => 0,
                    ];
                }
                $byDelivery[$delivery->id]['total_tickets']++;

                $receipt = $data[$ticketId] ?? null;
                if (! is_array($receipt)) {
                    continue;
                }

                $receiptStatus = $receipt['status'] ?? null;
                if ($receiptStatus === 'ok') {
                    $byDelivery[$delivery->id]['ok_count']++;
                } elseif ($receiptStatus === 'error') {
                    $errorCode = (string) ($receipt['details']['error'] ?? 'PUSH_RECEIPT_ERROR');
                    $errorDescription = (string) ($receipt['message'] ?? 'Push notification delivery failed at device gateway.');
                    $byDelivery[$delivery->id]['errors'][] = [
                        'code' => $errorCode,
                        'message' => $errorDescription,
                        'device_id' => $entry['device_id'],
                    ];
                }
            }

            foreach ($byDelivery as $summary) {
                $delivery = $summary['delivery'];

                foreach ($summary['errors'] as $error) {
                    if ($error['code'] === 'DeviceNotRegistered') {
                        if ($error['device_id'] !== null) {
                            MobileDevice::query()
                                ->whereKey($error['device_id'])
                                ->where('notifiable_type', $delivery->notifiable_type)
                                ->where('notifiable_id', $delivery->notifiable_id)
                                ->active()
                                ->update([
                                    'is_active' => false,
                                    'revoked_at' => now(),
                                ]);
                        } else {
                            MobileDevice::query()
                                ->where('notifiable_type', $delivery->notifiable_type)
                                ->where('notifiable_id', $delivery->notifiable_id)
                                ->active()
                                ->update([
                                    'is_active' => false,
                                    'revoked_at' => now(),
                                ]);
                        }
                    }
                }

                if ($summary['ok_count'] > 0) {
                    $delivery->applyOutcome([
                        'status' => NotificationDeliveryStatus::Delivered,
                        'delivered_at' => now(),
                        'error_code' => null,
                        'error_description' => null,
                    ]);
                    $updatedCount++;
                } elseif (count($summary['errors']) > 0 && count($summary['errors']) >= $summary['total_tickets']) {
                    $firstError = $summary['errors'][0];
                    $delivery->applyOutcome([
                        'status' => NotificationDeliveryStatus::Failed,
                        'error_code' => $firstError['code'],
                        'error_description' => Str::limit($firstError['message'], 500),
                        'failed_at' => now(),
                    ]);
                    $updatedCount++;
                }
            }
        } catch (Throwable $e) {
            Log::error('Exception polling Expo push receipts', [
                'message' => $e->getMessage(),
            ]);
        }

        return $updatedCount;
    }
}
