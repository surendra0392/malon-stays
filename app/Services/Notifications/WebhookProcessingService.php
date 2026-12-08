<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\ConsentAction;
use App\Enums\ConsentStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Models\NotificationDelivery;
use App\Models\NotificationWebhookEvent;
use App\Models\Owner;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WebhookProcessingService
{
    public function __construct(
        private readonly NotificationPreferenceService $preferenceService
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, message: string}
     */
    public function processWhatsAppWebhook(array $payload, string $rawContent, ?string $signature): array
    {
        // 1. Signature verification. A configured secret makes the signature mandatory.
        $appSecret = (string) (config('malon.notifications.channels.whatsapp.app_secret') ?: config('services.whatsapp.webhook_secret', ''));
        if ($appSecret !== '') {
            if ($signature === null || $signature === '') {
                Log::warning('WhatsApp Webhook rejected because the signature header is missing.');

                return ['success' => false, 'message' => 'Missing webhook signature.'];
            }

            $expected = 'sha256='.hash_hmac('sha256', $rawContent, $appSecret);
            if (! hash_equals($expected, $signature)) {
                Log::warning('WhatsApp Webhook signature mismatch.');

                return ['success' => false, 'message' => 'Invalid webhook signature.'];
            }
        } elseif (! app()->environment(['local', 'testing'])) {
            Log::error('WhatsApp Webhook rejected because the app secret is not configured.');

            return ['success' => false, 'message' => 'Webhook verification is not configured.'];
        }

        // 2. Persist and process Webhook Events atomically
        $entries = $payload['entry'] ?? [];
        foreach ($entries as $entry) {
            $changes = $entry['changes'] ?? [];
            foreach ($changes as $change) {
                $val = $change['value'] ?? [];

                // Status updates (sent, delivered, read, failed)
                $statuses = $val['statuses'] ?? [];
                foreach ($statuses as $st) {
                    $wamid = $st['id'] ?? null;
                    $statusStr = $st['status'] ?? null;
                    $timestamp = isset($st['timestamp']) ? CarbonImmutable::createFromTimestamp((int) $st['timestamp']) : now();

                    if (! is_string($wamid) || ! is_string($statusStr)) {
                        continue;
                    }

                    $providerEventId = Str::limit($wamid.'_'.$statusStr, 120, '');

                    $this->claimAndProcessEvent(
                        provider: 'meta_whatsapp',
                        providerEventId: $providerEventId,
                        providerMessageId: Str::limit($wamid, 120, ''),
                        eventType: Str::limit($statusStr, 64, ''),
                        payload: is_array($st) ? $st : [],
                        processor: function () use ($wamid, $statusStr, $timestamp, $st): void {
                            $this->updateDeliveryFromWhatsAppStatus($wamid, $statusStr, $timestamp, is_array($st) ? $st : []);
                        },
                    );
                }

                // Inbound messages (Opt-out e.g. "STOP", "UNSUBSCRIBE")
                $messages = $val['messages'] ?? [];
                foreach ($messages as $msg) {
                    if (! is_array($msg)) {
                        continue;
                    }

                    $fromPhone = $msg['from'] ?? null;
                    $textBody = strtoupper(trim((string) ($msg['text']['body'] ?? '')));

                    if (is_string($fromPhone) && in_array($textBody, ['STOP', 'UNSUBSCRIBE', 'CANCEL', 'OPT OUT'], true)) {
                        $messageId = is_string($msg['id'] ?? null) && trim($msg['id']) !== ''
                            ? trim($msg['id'])
                            : 'hash_'.hash('sha256', $fromPhone.'|'.(string) ($msg['timestamp'] ?? '').'|'.$textBody);

                        $this->claimAndProcessEvent(
                            provider: 'meta_whatsapp',
                            providerEventId: Str::limit('optout_'.$messageId, 120, ''),
                            providerMessageId: Str::limit($messageId, 120, ''),
                            eventType: 'inbound_opt_out',
                            payload: $msg,
                            processor: function () use ($fromPhone): void {
                                $this->handleInboundOptOut($fromPhone);
                            },
                        );
                    }
                }
            }
        }

        return ['success' => true, 'message' => 'Webhook processed successfully.'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, message: string, duplicate?: bool}
     */
    public function processSmsWebhook(
        array $payload,
        string $rawContent,
        ?string $signature,
        ?string $secretHeader,
    ): array {
        $webhookSecret = (string) (config('services.sms.webhook_secret') ?: config('malon.notifications.channels.sms.webhook_secret', ''));

        if ($webhookSecret !== '') {
            $isValidSecret = $secretHeader !== null && hash_equals($webhookSecret, $secretHeader);
            $isValidSignature = false;

            if (! $isValidSecret && $signature !== null && $signature !== '') {
                $providedSignature = str_starts_with($signature, 'sha256=')
                    ? substr($signature, 7)
                    : $signature;
                $expectedSignature = hash_hmac('sha256', $rawContent, $webhookSecret);
                $isValidSignature = hash_equals($expectedSignature, strtolower($providedSignature));
            }

            if (! $isValidSecret && ! $isValidSignature) {
                Log::warning('SMS Webhook signature mismatch.');

                return ['success' => false, 'message' => 'Invalid webhook signature.'];
            }
        } elseif (! app()->environment(['local', 'testing'])) {
            Log::error('SMS Webhook rejected because the webhook secret is not configured.');

            return ['success' => false, 'message' => 'Webhook verification is not configured.'];
        }

        $requestId = $payload['requestId'] ?? $payload['request_id'] ?? null;
        $statusStr = strtolower((string) ($payload['status'] ?? ''));

        if (! is_string($requestId) || $requestId === '') {
            return ['success' => false, 'message' => 'Missing request ID.'];
        }

        $providerEventId = Str::limit($requestId.'_'.$statusStr, 120, '');
        $outcomeMessage = 'SMS webhook processed successfully.';

        $processed = $this->claimAndProcessEvent(
            provider: 'msg91',
            providerEventId: $providerEventId,
            providerMessageId: Str::limit($requestId, 120, ''),
            eventType: Str::limit($statusStr, 64, ''),
            payload: $payload,
            processor: function () use ($requestId, $statusStr, $payload, &$outcomeMessage): void {
                /** @var NotificationDelivery|null $delivery */
                $delivery = NotificationDelivery::query()
                    ->where('provider_message_id', $requestId)
                    ->lockForUpdate()
                    ->first();

                if ($delivery === null) {
                    return;
                }

                // Monotonic state progression: do not regress from Delivered/Read/Failed.
                $currentStatus = $delivery->status;
                if (in_array($currentStatus->value, ['delivered', 'read', 'failed'], true)) {
                    $outcomeMessage = 'SMS webhook already in terminal state.';

                    return;
                }

                if (in_array($statusStr, ['delivrd', 'delivered', 'success'], true)) {
                    $delivery->applyOutcome([
                        'status' => NotificationDeliveryStatus::Delivered,
                        'delivered_at' => now(),
                    ]);
                } elseif (in_array($statusStr, ['failed', 'undeliv', 'rejected'], true)) {
                    $delivery->applyOutcome([
                        'status' => NotificationDeliveryStatus::Failed,
                        'error_code' => 'SMS_DELIVERY_REJECTED',
                        'error_description' => (string) ($payload['description'] ?? 'SMS undeliverable by carrier'),
                        'failed_at' => now(),
                    ]);
                }
            },
        );

        if (! $processed) {
            return ['success' => true, 'message' => 'Duplicate SMS webhook event ignored.', 'duplicate' => true];
        }

        return ['success' => true, 'message' => $outcomeMessage];
    }

    /**
     * Atomically record, lock, and process a notification webhook event.
     *
     * Concurrent duplicates serialize on the unique (provider, provider_event_id) row lock.
     * If processing fails before commit, processed remains false so legitimate provider retries succeed.
     *
     * @param  array<string, mixed>  $payload
     * @param  callable(): void  $processor
     */
    private function claimAndProcessEvent(
        string $provider,
        string $providerEventId,
        ?string $providerMessageId,
        string $eventType,
        array $payload,
        callable $processor,
    ): bool {
        $event = NotificationWebhookEvent::query()
            ->where('provider', $provider)
            ->where('provider_event_id', $providerEventId)
            ->first();

        if (! $event instanceof NotificationWebhookEvent) {
            try {
                $event = NotificationWebhookEvent::query()->create([
                    'provider' => $provider,
                    'provider_event_id' => $providerEventId,
                    'provider_message_id' => $providerMessageId,
                    'event_type' => $eventType,
                    'payload' => $payload,
                    'processed' => false,
                    'processed_at' => null,
                    'error_message' => null,
                ]);
            } catch (QueryException $exception) {
                $event = NotificationWebhookEvent::query()
                    ->where('provider', $provider)
                    ->where('provider_event_id', $providerEventId)
                    ->first();

                if (! $event instanceof NotificationWebhookEvent) {
                    throw $exception;
                }
            }
        }

        if ($event->processed) {
            return false;
        }

        try {
            return (bool) DB::transaction(function () use ($event, $processor): bool {
                /** @var NotificationWebhookEvent $lockedEvent */
                $lockedEvent = NotificationWebhookEvent::query()
                    ->whereKey($event->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedEvent->processed) {
                    return false;
                }

                $processor();

                $lockedEvent->forceFill([
                    'processed' => true,
                    'processed_at' => CarbonImmutable::now(),
                    'error_message' => null,
                ])->save();

                return true;
            }, 3);
        } catch (Throwable $exception) {
            NotificationWebhookEvent::query()
                ->whereKey($event->id)
                ->where('processed', false)
                ->update([
                    'error_message' => Str::limit($exception->getMessage(), 500),
                ]);

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function updateDeliveryFromWhatsAppStatus(string $wamid, string $statusStr, CarbonInterface $timestamp, array $raw): void
    {
        /** @var NotificationDelivery|null $delivery */
        $delivery = NotificationDelivery::query()
            ->where('provider_message_id', $wamid)
            ->lockForUpdate()
            ->first();
        if ($delivery === null) {
            return;
        }

        // Monotonic state progression: Delivered/Read cannot be regressed
        if ($delivery->status === NotificationDeliveryStatus::Read) {
            return;
        }

        if ($delivery->status === NotificationDeliveryStatus::Delivered && $statusStr === 'sent') {
            return;
        }

        match ($statusStr) {
            'sent' => $delivery->applyOutcome(['submitted_at' => $timestamp]),
            'delivered' => $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Delivered,
                'delivered_at' => $timestamp,
            ]),
            'read' => $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Read,
                'read_at' => $timestamp,
                'delivered_at' => $delivery->delivered_at ?? $timestamp,
            ]),
            'failed' => $delivery->applyOutcome([
                'status' => NotificationDeliveryStatus::Failed,
                'error_code' => (string) ($raw['errors'][0]['code'] ?? 'WHATSAPP_DELIVERY_FAILED'),
                'error_description' => (string) ($raw['errors'][0]['title'] ?? 'Message undelivered'),
                'failed_at' => $timestamp,
            ]),
            default => null,
        };
    }

    private function handleInboundOptOut(string $phone): void
    {
        $cleanPhone = preg_replace('/[^\d]/', '', $phone) ?? '';
        if (preg_match('/^(?:91)?([6-9]\d{9})$/', $cleanPhone, $matches) !== 1) {
            Log::warning('WhatsApp inbound opt-out ignored due to invalid Indian phone format.');

            return;
        }

        $raw10 = $matches[1];
        $candidates = [$raw10, '91'.$raw10, '+91'.$raw10, '+91 '.$raw10, '0'.$raw10];

        // Find matching User or Owner using exact normalized candidates (never broad LIKE wildcards)
        $recipients = collect([
            ...User::query()->whereIn('phone', $candidates)->get()->all(),
            ...Owner::query()->whereIn('phone', $candidates)->get()->all(),
        ]);

        foreach ($recipients as $recipient) {
            $this->preferenceService->recordConsent(
                $recipient,
                NotificationChannel::WhatsApp,
                NotificationCategory::EssentialTransactional,
                ConsentStatus::OptedOut,
                ConsentAction::Withdrawn,
                'whatsapp_inbound_stop',
                null,
                null,
                'Customer replied STOP to WhatsApp business number'
            );
        }
    }
}
