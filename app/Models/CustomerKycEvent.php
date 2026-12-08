<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CustomerKycStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $id
 * @property int $verification_id
 * @property int|null $attempt_id
 * @property string $event_type
 * @property string|null $previous_status
 * @property string|null $new_status
 * @property string $actor_type
 * @property int|null $actor_id
 * @property string|null $actor_name
 * @property string|null $reason
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 */
#[Guarded(['*'])]
class CustomerKycEvent extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Customer KYC audit events are immutable and cannot be modified.');
        });

        static::deleting(static function (): void {
            throw new LogicException('Customer KYC audit events are immutable and cannot be deleted.');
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
     * @return BelongsTo<CustomerIdentityVerification, $this>
     */
    public function verification(): BelongsTo
    {
        return $this->belongsTo(CustomerIdentityVerification::class, 'verification_id');
    }

    /**
     * @return BelongsTo<CustomerVerificationAttempt, $this>
     */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(CustomerVerificationAttempt::class, 'attempt_id');
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public static function record(
        CustomerIdentityVerification $verification,
        string $eventType,
        ?CustomerKycStatus $previousStatus = null,
        ?CustomerKycStatus $newStatus = null,
        string $actorType = 'system',
        ?int $actorId = null,
        ?string $actorName = null,
        ?string $reason = null,
        ?array $metadata = null,
        ?int $attemptId = null,
    ): self {
        $event = new self;
        $event->forceFill([
            'verification_id' => $verification->id,
            'attempt_id' => $attemptId,
            'event_type' => $eventType,
            'previous_status' => $previousStatus?->value,
            'new_status' => $newStatus?->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'reason' => $reason,
            'metadata' => $metadata,
            'created_at' => CarbonImmutable::now(),
        ])->save();

        return $event;
    }
}
