<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AccountDeletionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $request_reference
 * @property string $account_type
 * @property int|null $account_id
 * @property string|null $requester_email
 * @property string $source
 * @property AccountDeletionStatus $status
 * @property array<string, mixed>|null $blocking_reasons
 * @property string|null $verification_token_hash
 * @property CarbonImmutable|null $verification_expires_at
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class AccountDeletionRequest extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'request_reference',
        'account_type',
        'account_id',
        'requester_email',
        'source',
        'status',
        'blocking_reasons',
        'verification_token_hash',
        'verification_expires_at',
        'verified_at',
        'requested_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => AccountDeletionStatus::class,
            'blocking_reasons' => 'array',
            'verification_expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'requested_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function isPendingVerification(): bool
    {
        return $this->status === AccountDeletionStatus::PendingVerification;
    }

    public function isPendingObligations(): bool
    {
        return $this->status === AccountDeletionStatus::PendingObligations;
    }

    public function isCompleted(): bool
    {
        return $this->status === AccountDeletionStatus::Completed;
    }

    public function isExpired(): bool
    {
        return $this->status === AccountDeletionStatus::Expired;
    }

    public function tokenExpired(): bool
    {
        return $this->verification_expires_at === null
            || $this->verification_expires_at->isPast();
    }
}
