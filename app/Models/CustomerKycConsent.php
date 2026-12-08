<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $attempt_id
 * @property string $purpose
 * @property string $consent_version
 * @property string $privacy_notice_version
 * @property CustomerKycDocumentType $document_type
 * @property CustomerKycMethod $verification_method
 * @property bool $accepted
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property CarbonImmutable $consented_at
 * @property CarbonImmutable|null $withdrawn_at
 * @property string|null $withdrawal_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Guarded(['*'])]
class CustomerKycConsent extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document_type' => CustomerKycDocumentType::class,
            'verification_method' => CustomerKycMethod::class,
            'accepted' => 'boolean',
            'consented_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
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
     * @return BelongsTo<CustomerVerificationAttempt, $this>
     */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(CustomerVerificationAttempt::class, 'attempt_id');
    }
}
