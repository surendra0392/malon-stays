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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $user_id
 * @property string $verification_reference
 * @property string $provider
 * @property CustomerKycMethod $verification_method
 * @property CustomerKycDocumentType|null $document_type
 * @property CustomerKycStatus $status
 * @property string|null $provider_reference
 * @property string|null $verified_name_encrypted
 * @property string|null $masked_identifier
 * @property string|null $identifier_hash
 * @property string|null $issuer_name
 * @property string|null $evidence_reference
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $expires_at
 * @property bool $reverification_required
 * @property string|null $reverification_reason
 * @property CarbonImmutable|null $revoked_at
 * @property int|null $revoked_by_admin_id
 * @property string|null $revocation_reason
 * @property int|null $reviewed_by_admin_id
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $manual_review_notes
 * @property string|null $last_sanitized_error_code
 * @property string|null $last_sanitized_error_message
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Guarded(['*'])]
#[Hidden(['verified_name_encrypted', 'identifier_hash', 'manual_review_notes'])]
class CustomerIdentityVerification extends Model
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
            'verified_name_encrypted' => 'encrypted',
            'verified_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'reverification_required' => 'boolean',
            'revoked_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<CustomerVerificationAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(CustomerVerificationAttempt::class, 'verification_id')
            ->orderByDesc('initiated_at')
            ->orderByDesc('id');
    }

    /**
     * @return HasOne<CustomerVerificationAttempt, $this>
     */
    public function latestAttempt(): HasOne
    {
        return $this->hasOne(CustomerVerificationAttempt::class, 'verification_id')
            ->latestOfMany('id');
    }

    /**
     * @return HasMany<CustomerKycEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(CustomerKycEvent::class, 'verification_id')
            ->orderByDesc('id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function revokedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'revoked_by_admin_id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function reviewedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by_admin_id');
    }

    public function isCurrentlyValid(): bool
    {
        if ($this->status !== CustomerKycStatus::Verified) {
            return false;
        }

        if ($this->revoked_at !== null || $this->reverification_required) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        return true;
    }
}
