<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Enums\CustomerKycStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $verification_id
 * @property int $user_id
 * @property string $attempt_reference
 * @property string $idempotency_key
 * @property string|null $callback_state_hash
 * @property string $provider
 * @property CustomerKycMethod $verification_method
 * @property CustomerKycDocumentType $document_type
 * @property string|null $provider_session_id
 * @property string|null $hosted_url_encrypted
 * @property string|null $return_url
 * @property CustomerKycStatus $status
 * @property string|null $sanitized_error_code
 * @property string|null $sanitized_error_message
 * @property int $retry_count
 * @property CarbonImmutable $initiated_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Guarded(['*'])]
#[Hidden(['callback_state_hash', 'hosted_url_encrypted'])]
class CustomerVerificationAttempt extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'verification_method' => CustomerKycMethod::class,
            'document_type' => CustomerKycDocumentType::class,
            'status' => CustomerKycStatus::class,
            'hosted_url_encrypted' => 'encrypted',
            'retry_count' => 'integer',
            'initiated_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasOne<CustomerKycConsent, $this>
     */
    public function consent(): HasOne
    {
        return $this->hasOne(CustomerKycConsent::class, 'attempt_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
