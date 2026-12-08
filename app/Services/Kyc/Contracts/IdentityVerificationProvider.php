<?php

declare(strict_types=1);

namespace App\Services\Kyc\Contracts;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Models\CustomerVerificationAttempt;
use App\Services\Kyc\DTO\VerificationOutcomeResult;
use App\Services\Kyc\DTO\VerificationSessionRequest;
use App\Services\Kyc\DTO\VerificationSessionResult;
use App\Services\Kyc\DTO\VerifiedWebhookPayload;
use Illuminate\Http\Request;

interface IdentityVerificationProvider
{
    public function identifier(): string;

    public function displayName(): string;

    public function isAvailable(): bool;

    public function isTestOnly(): bool;

    /**
     * @return list<CustomerKycMethod>
     */
    public function supportedMethods(): array;

    /**
     * @return list<CustomerKycDocumentType>
     */
    public function supportedDocuments(CustomerKycMethod $method): array;

    public function createVerificationSession(VerificationSessionRequest $request): VerificationSessionResult;

    public function getVerificationStatus(CustomerVerificationAttempt $attempt): VerificationOutcomeResult;

    public function verifyCallback(Request $request, CustomerVerificationAttempt $attempt): VerificationOutcomeResult;

    public function verifyWebhook(Request $request): VerifiedWebhookPayload;

    public function cancelVerificationSession(CustomerVerificationAttempt $attempt): void;
}
