<?php

declare(strict_types=1);

namespace App\Services\Kyc\DTO;

use App\Enums\CustomerKycStatus;

readonly class VerificationSessionResult
{
    /**
     * @param  array<string, mixed>  $sanitizedMetadata
     */
    public function __construct(
        public string $providerSessionId,
        public ?string $hostedUrl,
        public CustomerKycStatus $status,
        public ?string $sanitizedErrorCode = null,
        public ?string $sanitizedErrorMessage = null,
        public array $sanitizedMetadata = [],
    ) {}
}
