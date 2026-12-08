<?php

declare(strict_types=1);

namespace App\Enums;

enum CaseFaultAttribution: string
{
    case Unassessed = 'unassessed';
    case PartnerConfirmed = 'partner_confirmed';
    case CustomerCaused = 'customer_caused';
    case PlatformOrPayment = 'platform_or_payment';
    case Unsubstantiated = 'unsubstantiated';
    case MutuallyResolved = 'mutually_resolved';

    public function label(): string
    {
        return match ($this) {
            self::Unassessed => 'Unassessed / Under Review',
            self::PartnerConfirmed => 'Confirmed Partner-Caused Failure',
            self::CustomerCaused => 'Customer-Caused / Guest Error',
            self::PlatformOrPayment => 'Platform / Payment Issue',
            self::Unsubstantiated => 'Unsubstantiated / No Partner Fault',
            self::MutuallyResolved => 'Mutually Resolved',
        };
    }

    public function isPartnerFault(): bool
    {
        return $this === self::PartnerConfirmed;
    }

    public function isNonPartnerFault(): bool
    {
        return in_array($this, [
            self::CustomerCaused,
            self::PlatformOrPayment,
            self::Unsubstantiated,
            self::MutuallyResolved,
        ], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
