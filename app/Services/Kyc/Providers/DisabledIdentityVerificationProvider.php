<?php

declare(strict_types=1);

namespace App\Services\Kyc\Providers;

use App\Enums\CustomerKycMethod;
use App\Models\CustomerVerificationAttempt;
use App\Services\Kyc\Contracts\IdentityVerificationProvider;
use App\Services\Kyc\DTO\VerificationOutcomeResult;
use App\Services\Kyc\DTO\VerificationSessionRequest;
use App\Services\Kyc\DTO\VerificationSessionResult;
use App\Services\Kyc\DTO\VerifiedWebhookPayload;
use App\Services\Kyc\Exceptions\ProviderUnavailableException;
use Illuminate\Http\Request;

class DisabledIdentityVerificationProvider implements IdentityVerificationProvider
{
    public function identifier(): string
    {
        return 'disabled';
    }

    public function displayName(): string
    {
        return 'Not Configured';
    }

    public function isAvailable(): bool
    {
        return false;
    }

    public function isTestOnly(): bool
    {
        return false;
    }

    public function supportedMethods(): array
    {
        return [];
    }

    public function supportedDocuments(CustomerKycMethod $method): array
    {
        return [];
    }

    public function createVerificationSession(VerificationSessionRequest $request): VerificationSessionResult
    {
        throw new ProviderUnavailableException('Digital identity verification provider is currently unavailable.');
    }

    public function getVerificationStatus(CustomerVerificationAttempt $attempt): VerificationOutcomeResult
    {
        throw new ProviderUnavailableException('Digital identity verification provider is currently unavailable.');
    }

    public function verifyCallback(Request $request, CustomerVerificationAttempt $attempt): VerificationOutcomeResult
    {
        throw new ProviderUnavailableException('Digital identity verification provider is currently unavailable.');
    }

    public function verifyWebhook(Request $request): VerifiedWebhookPayload
    {
        throw new ProviderUnavailableException('Digital identity verification provider is currently unavailable.');
    }

    public function cancelVerificationSession(CustomerVerificationAttempt $attempt): void
    {
        // Local attempt cancellation only when provider is disabled.
    }
}
