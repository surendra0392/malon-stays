<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Lifecycle status of an account deletion request.
 */
enum AccountDeletionStatus: string
{
    case PendingVerification = 'pending_verification';
    case PendingObligations = 'pending_obligations';
    case Completed = 'completed';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::PendingVerification => 'Pending Verification',
            self::PendingObligations => 'Pending Obligations',
            self::Completed => 'Completed',
            self::Expired => 'Expired',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $status): string => $status->value,
            self::cases(),
        );
    }
}
