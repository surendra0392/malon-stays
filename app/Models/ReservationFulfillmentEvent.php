<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReservationFulfillmentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only immutable audit event trail for reservation stay fulfillment.
 *
 * @property int $id
 * @property int $reservation_id
 * @property string $event_type
 * @property string|null $previous_status
 * @property string|null $new_status
 * @property string $actor_type
 * @property int|null $actor_id
 * @property string|null $reason
 * @property array<string, mixed>|null $metadata
 * @property string|null $idempotency_key
 * @property CarbonImmutable $created_at
 */
#[Guarded(['*'])]
class ReservationFulfillmentEvent extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Reservation fulfillment audit events are immutable and cannot be modified.');
        });

        static::deleting(static function (): void {
            throw new LogicException('Reservation fulfillment audit events are immutable and cannot be deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Reservation, $this>
     */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public static function record(
        Reservation $reservation,
        string $eventType,
        ?ReservationFulfillmentStatus $previousStatus = null,
        ?ReservationFulfillmentStatus $newStatus = null,
        string $actorType = 'system',
        ?int $actorId = null,
        ?string $reason = null,
        ?array $metadata = null,
        ?string $idempotencyKey = null,
    ): self {
        $event = new self;
        $event->forceFill([
            'reservation_id' => $reservation->id,
            'event_type' => $eventType,
            'previous_status' => $previousStatus?->value,
            'new_status' => $newStatus?->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'reason' => $reason,
            'metadata' => $metadata,
            'idempotency_key' => $idempotencyKey,
            'created_at' => CarbonImmutable::now(),
        ])->save();

        return $event;
    }
}
