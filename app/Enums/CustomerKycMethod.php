<?php

declare(strict_types=1);

namespace App\Enums;

enum CustomerKycMethod: string
{
    case DigiLocker = 'digilocker';
    case ProviderHosted = 'provider_hosted';
    case AlternativeManualReview = 'alternative_manual_review';

    public function label(): string
    {
        return match ($this) {
            self::DigiLocker => 'DigiLocker (Issuer-Backed)',
            self::ProviderHosted => 'Hosted Document Verification',
            self::AlternativeManualReview => 'Alternative Assisted Verification',
        };
    }

    public function isIssuerBacked(): bool
    {
        return match ($this) {
            self::DigiLocker, self::ProviderHosted => true,
            self::AlternativeManualReview => false,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $method): string => $method->value,
            self::cases(),
        );
    }
}
