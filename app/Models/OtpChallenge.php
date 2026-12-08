<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $expires_at
 * @property Carbon|null $provider_reserved_until
 * @property array{phone?: string, password?: string}|null $metadata
 */
class OtpChallenge extends Model
{
    protected $fillable = [
        'reference',
        'purpose',
        'role',
        'phone',
        'code_hash',
        'status',
        'attempts',
        'max_attempts',
        'ip_address',
        'device_id',
        'user_id',
        'owner_id',
        'expires_at',
        'consumed_at',
        'submitted_at',
        'provider_accepted_at',
        'provider_reference',
        'provider',
        'provider_service',
        'provider_reserved_until',
        'metadata',
    ];

    protected $hidden = ['code_hash', 'registration_grant_hash', 'metadata'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'provider_accepted_at' => 'datetime',
            'provider_reserved_until' => 'datetime',
            'registration_grant_expires_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === 'pending' && ! $this->isExpired();
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }
}
