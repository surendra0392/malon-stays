<?php

declare(strict_types=1);

namespace App\Actions\Notifications;

use App\Enums\NotificationDeliveryStatus;
use App\Models\NotificationDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RecoverInterruptedNotificationDeliveries
{
    /**
     * Recover interrupted Sending leases and orphaned Queued/Retrying deliveries without disrupting active workers.
     *
     * @return array{requeued: int, failed: int, orphaned_redispatched: int}
     */
    public function execute(
        int $sendingLeaseSeconds = 300,
        int $orphanedQueueSeconds = 300,
        int $maxAttempts = 3,
        int $batchLimit = 100,
    ): array {
        $now = CarbonImmutable::now();
        $staleSendingCutoff = $now->subSeconds(max(60, $sendingLeaseSeconds));
        $orphanCutoff = $now->subSeconds(max(60, $orphanedQueueSeconds));

        $requeued = 0;
        $failed = 0;
        $orphanedRedispatched = 0;

        /** @var list<NotificationDelivery> $toDispatch */
        $toDispatch = [];

        DB::transaction(function () use (
            $now,
            $staleSendingCutoff,
            $orphanCutoff,
            $maxAttempts,
            $batchLimit,
            &$requeued,
            &$failed,
            &$orphanedRedispatched,
            &$toDispatch,
        ): void {
            // 1. Recover deliveries stranded in Sending past the worker lease horizon.
            $staleSending = NotificationDelivery::query()
                ->where('status', NotificationDeliveryStatus::Sending->value)
                ->where(function (Builder $query) use ($staleSendingCutoff): void {
                    $query->where('claimed_at', '<=', $staleSendingCutoff)
                        ->orWhere(function (Builder $legacy) use ($staleSendingCutoff): void {
                            $legacy->whereNull('claimed_at')
                                ->where('updated_at', '<=', $staleSendingCutoff);
                        });
                })
                ->orderBy('id')
                ->limit($batchLimit)
                ->lockForUpdate()
                ->get();

            foreach ($staleSending as $delivery) {
                // If Expo already stored push tickets prior to status persistence, treat as Accepted for receipt polling.
                $hasStoredExpoTickets = $delivery->provider === 'expo'
                    && is_array($delivery->metadata['expo_tickets'] ?? null)
                    && $delivery->metadata['expo_tickets'] !== [];

                if ($hasStoredExpoTickets) {
                    $delivery->forceFill([
                        'status' => NotificationDeliveryStatus::Accepted,
                        'claimed_at' => null,
                        'claim_token' => null,
                        'next_retry_at' => null,
                        'submitted_at' => $delivery->submitted_at ?? $now,
                    ])->save();

                    continue;
                }

                if ($delivery->attempts >= $maxAttempts) {
                    $pushChannels = is_array($delivery->metadata['push_channels'] ?? null) ? $delivery->metadata['push_channels'] : [];
                    $hasPartialPushAcceptance = ($pushChannels['expo'] ?? null) === 'accepted'
                        || ($pushChannels['web_push'] ?? null) === 'accepted';

                    if ($hasPartialPushAcceptance) {
                        $delivery->forceFill([
                            'status' => NotificationDeliveryStatus::Accepted,
                            'provider' => ($pushChannels['expo'] ?? null) === 'accepted' ? 'expo' : 'web_push',
                            'error_code' => null,
                            'error_description' => null,
                            'submitted_at' => $delivery->submitted_at ?? $now,
                            'claimed_at' => null,
                            'claim_token' => null,
                            'next_retry_at' => null,
                        ])->save();

                        continue;
                    }

                    $delivery->forceFill([
                        'status' => NotificationDeliveryStatus::Failed,
                        'error_code' => 'WORKER_INTERRUPTED_MAX_ATTEMPTS',
                        'error_description' => 'Notification worker stopped or timed out while processing delivery after maximum attempts.',
                        'failed_at' => $now,
                        'claimed_at' => null,
                        'claim_token' => null,
                        'next_retry_at' => null,
                    ])->save();
                    $failed++;

                    continue;
                }

                $delivery->forceFill([
                    'status' => NotificationDeliveryStatus::Retrying,
                    'error_code' => 'WORKER_INTERRUPTED_RECOVERED',
                    'error_description' => 'Previous worker lease expired prior to completion; re-queued safely.',
                    'claimed_at' => null,
                    'claim_token' => null,
                    'next_retry_at' => $now->addMinutes(5),
                ])->save();

                $toDispatch[] = $delivery;
                $requeued++;
            }

            // 2. Re-dispatch orphaned Queued or overdue Retrying deliveries whose queue job was dropped.
            $orphaned = NotificationDelivery::query()
                ->where(function (Builder $query) use ($now, $orphanCutoff): void {
                    $query->where(function (Builder $queued) use ($now, $orphanCutoff): void {
                        $queued->where('status', NotificationDeliveryStatus::Queued->value)
                            ->where('created_at', '<=', $orphanCutoff)
                            ->where(function (Builder $retryWindow) use ($now): void {
                                $retryWindow->whereNull('next_retry_at')
                                    ->orWhere('next_retry_at', '<=', $now);
                            });
                    })->orWhere(function (Builder $retrying) use ($now): void {
                        $retrying->where('status', NotificationDeliveryStatus::Retrying->value)
                            ->whereNotNull('next_retry_at')
                            ->where('next_retry_at', '<=', $now->subMinutes(2));
                    });
                })
                ->orderBy('id')
                ->limit($batchLimit)
                ->lockForUpdate()
                ->get();

            foreach ($orphaned as $delivery) {
                $delivery->forceFill([
                    'next_retry_at' => $now->addMinutes(5),
                ])->save();
                $toDispatch[] = $delivery;
                $orphanedRedispatched++;
            }
        }, 3);

        foreach ($toDispatch as $delivery) {
            $delivery->enqueueAfterCommit();
        }

        return [
            'requeued' => $requeued,
            'failed' => $failed,
            'orphaned_redispatched' => $orphanedRedispatched,
        ];
    }
}
