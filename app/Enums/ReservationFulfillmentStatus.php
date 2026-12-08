<?php

declare(strict_types=1);

namespace App\Enums;

enum ReservationFulfillmentStatus: string
{
    case AwaitingArrival = 'awaiting_arrival';
    case CheckedIn = 'checked_in';
    case CheckedOut = 'checked_out';
    case NoShow = 'no_show';
    case ReviewRequired = 'review_required';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingArrival => 'Awaiting Arrival',
            self::CheckedIn => 'Checked In',
            self::CheckedOut => 'Checked Out',
            self::NoShow => 'No-Show Reported',
            self::ReviewRequired => 'Review Required',
        };
    }

    public function semantic(): string
    {
        return match ($this) {
            self::AwaitingArrival => 'info',
            self::CheckedIn => 'active',
            self::CheckedOut => 'completed',
            self::NoShow => 'rejected',
            self::ReviewRequired => 'warning',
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
