<?php

declare(strict_types=1);

namespace App\Services\Kyc\DTO;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycStatus;
use Carbon\CarbonImmutable;

readonly class VerificationOutcomeResult
{
    /**
     * @param  array<string, mixed>  $sanitizedMetadata
     */
    public function __construct(
        public CustomerKycStatus $status,
        public ?string $providerReference = null,
        public ?CustomerKycDocumentType $documentType = null,
        public ?string $verifiedName = null,
        public ?string $rawOrPartialIdentifier = null,
        public ?string $issuerName = null,
        public ?string $evidenceReference = null,
        public ?CarbonImmutable $verifiedAt = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $sanitizedErrorCode = null,
        public ?string $sanitizedErrorMessage = null,
        public array $sanitizedMetadata = [],
    ) {}
}
