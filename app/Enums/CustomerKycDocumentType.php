<?php

declare(strict_types=1);

namespace App\Enums;

enum CustomerKycDocumentType: string
{
    case Aadhaar = 'aadhaar';
    case DrivingLicence = 'driving_licence';
    case VoterId = 'voter_id';
    case IndianPassport = 'indian_passport';
    case ForeignPassport = 'foreign_passport';

    public function label(): string
    {
        return match ($this) {
            self::Aadhaar => 'Aadhaar (via DigiLocker / Offline)',
            self::DrivingLicence => 'Driving Licence',
            self::VoterId => 'Voter ID (EPIC)',
            self::IndianPassport => 'Indian Passport',
            self::ForeignPassport => 'Foreign Passport',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Aadhaar => 'Voluntary digital verification via DigiLocker. Full Aadhaar numbers and biometrics are never stored.',
            self::DrivingLicence => 'Verify using a valid government-issued Driving Licence.',
            self::VoterId => 'Verify using a valid Elector Photo Identity Card (Voter ID).',
            self::IndianPassport => 'Verify using a valid Indian Passport.',
            self::ForeignPassport => 'Verify using a valid foreign passport (subject to Form C / stay check-in requirements).',
        };
    }

    public function supportsAlternativeReview(): bool
    {
        return true;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $type): string => $type->value,
            self::cases(),
        );
    }
}
