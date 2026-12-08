<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentPurpose: string
{
    case InitialBooking = 'initial_booking';
    case StayExtension = 'stay_extension';

    public function label(): string
    {
        return match ($this) {
            self::InitialBooking => 'Initial Booking',
            self::StayExtension => 'Stay Extension',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
