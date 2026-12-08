<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Jobs\SendNotificationDeliveryJob;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @property int $id
 * @property string $event_id
 * @property string $idempotency_key
 * @property string $notifiable_type
 * @property int $notifiable_id
 * @property NotificationChannel $channel
 * @property NotificationCategory $category
 * @property string $template_code
 * @property string|null $template_version
 * @property string|null $recipient_destination
 * @property NotificationDeliveryStatus $status
 * @property string|null $provider
 * @property string|null $provider_message_id
 * @property int $attempts
 * @property CarbonImmutable|null $claimed_at
 * @property string|null $claim_token
 * @property CarbonImmutable|null $next_retry_at
 * @property string|null $subject
 * @property array<string, mixed> $payload
 * @property array<string, mixed>|null $metadata
 * @property string|null $error_code
 * @property string|null $error_description
 * @property string|null $related_type
 * @property int|null $related_id
 * @property string|null $related_reference
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Model|null $notifiable
 * @property-read Model|null $related
 */
class NotificationDelivery extends Model
{
    public ?string $activeClaimToken = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_id',
        'idempotency_key',
        'notifiable_type',
        'notifiable_id',
        'channel',
        'category',
        'template_code',
        'template_version',
        'recipient_destination',
        'status',
        'provider',
        'provider_message_id',
        'attempts',
        'claimed_at',
        'claim_token',
        'next_retry_at',
        'subject',
        'payload',
        'metadata',
        'error_code',
        'error_description',
        'related_type',
        'related_id',
        'related_reference',
        'submitted_at',
        'delivered_at',
        'read_at',
        'failed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => NotificationChannel::class,
            'category' => NotificationCategory::class,
            'status' => NotificationDeliveryStatus::class,
            'attempts' => 'integer',
            'claimed_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'payload' => 'array',
            'metadata' => 'array',
            'submitted_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function enqueueAfterCommit(): void
    {
        $enqueue = function (): void {
            try {
                Bus::dispatch((new SendNotificationDeliveryJob($this))->beforeCommit());
            } catch (Throwable $exception) {
                Log::warning('Notification could not be queued and remains eligible for recovery.', [
                    'delivery_id' => $this->id,
                    'exception_type' => $exception::class,
                ]);
            }
        };

        $connection = $this->getConnection();
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($enqueue);
        } else {
            $enqueue();
        }
    }

    /**
     * Persist a delivery outcome atomically when executing under a leased worker claim.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function applyOutcome(array $attributes): bool
    {
        $normalized = [];
        foreach ($attributes as $key => $value) {
            if ($value instanceof \BackedEnum) {
                $normalized[$key] = $value->value;
            } elseif ($key === 'metadata' && is_array($value)) {
                $normalized[$key] = json_encode($value, JSON_THROW_ON_ERROR);
            } elseif ($key === 'payload' && is_array($value)) {
                $normalized[$key] = json_encode($value, JSON_THROW_ON_ERROR);
            } else {
                $normalized[$key] = $value;
            }
        }

        if ($this->activeClaimToken === null) {
            return $this->update($attributes);
        }

        $normalized = array_merge([
            'claim_token' => null,
            'claimed_at' => null,
            'next_retry_at' => null,
        ], $normalized);

        $affected = static::query()
            ->whereKey($this->id)
            ->where('status', NotificationDeliveryStatus::Sending->value)
            ->where('claim_token', $this->activeClaimToken)
            ->update($normalized);

        if ($affected > 0) {
            $this->refresh();

            return true;
        }

        return false;
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function related(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeFailed(Builder $query): void
    {
        $query->where('status', NotificationDeliveryStatus::Failed->value);
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereIn('status', [
            NotificationDeliveryStatus::Queued->value,
            NotificationDeliveryStatus::Sending->value,
            NotificationDeliveryStatus::Retrying->value,
        ]);
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeForChannel(Builder $query, NotificationChannel|string $channel): void
    {
        $value = $channel instanceof NotificationChannel ? $channel->value : $channel;
        $query->where('channel', $value);
    }

    public function maskedDestination(): string
    {
        $dest = $this->recipient_destination ?? '';
        if ($dest === '') {
            return '—';
        }

        if (str_contains($dest, '@')) {
            $parts = explode('@', $dest, 2);
            $name = $parts[0];
            $domain = $parts[1] ?? '';
            $maskedName = strlen($name) > 2 ? substr($name, 0, 2).str_repeat('*', max(1, strlen($name) - 2)) : $name.'*';

            return "{$maskedName}@{$domain}";
        }

        // Phone number
        $clean = preg_replace('/[^\d+]/', '', $dest) ?? '';
        if (strlen($clean) >= 8) {
            return substr($clean, 0, 3).'*****'.substr($clean, -3);
        }

        return '******';
    }
}
