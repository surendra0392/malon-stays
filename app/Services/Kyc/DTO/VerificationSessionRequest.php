<?php

declare(strict_types=1);

namespace App\Services\Kyc\DTO;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;

readonly class VerificationSessionRequest
{
    public function __construct(
        public int $userId,
        public string $customerName,
        public string $customerEmail,
        public ?string $customerPhone,
        public string $attemptReference,
        public CustomerKycMethod $method,
        public CustomerKycDocumentType $documentType,
        public string $callbackUrl,
        public string $callbackStateToken,
        public string $purpose,
        public int $ttlMinutes,
    ) {}
}
