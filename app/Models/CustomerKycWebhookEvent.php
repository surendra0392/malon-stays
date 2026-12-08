<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $provider
 * @property string $provider_event_id
 * @property string $event_type
 * @property string|null $attempt_reference
 * @property string|null $provider_session_id
 * @property string $processing_status
 * @property array<string, mixed>|null $sanitized_metadata
 * @property string|null $sanitized_error
 * @property CarbonImmutable|null $provider_event_at
 * @property CarbonImmutable|null $processed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Guarded(['*'])]
class CustomerKycWebhookEvent extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sanitized_metadata' => 'array',
            'provider_event_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }
}
