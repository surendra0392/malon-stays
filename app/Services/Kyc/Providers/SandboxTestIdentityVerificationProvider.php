<?php

declare(strict_types=1);

namespace App\Services\Kyc\Providers;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Enums\CustomerKycStatus;
use App\Models\CustomerVerificationAttempt;
use App\Services\Kyc\Contracts\IdentityVerificationProvider;
use App\Services\Kyc\CustomerKycMaskingService;
use App\Services\Kyc\DTO\VerificationOutcomeResult;
use App\Services\Kyc\DTO\VerificationSessionRequest;
use App\Services\Kyc\DTO\VerificationSessionResult;
use App\Services\Kyc\DTO\VerifiedWebhookPayload;
use App\Services\Kyc\Exceptions\InvalidCallbackStateException;
use App\Services\Kyc\Exceptions\InvalidProviderConfigurationException;
use App\Services\Kyc\Exceptions\InvalidWebhookSignatureException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Isolated test-only verification provider strictly blocked in production.
 * Requires cryptographic HMAC signatures for callbacks and webhooks.
 */
class SandboxTestIdentityVerificationProvider implements IdentityVerificationProvider
{
    public function __construct(
        private readonly CustomerKycMaskingService $masking,
    ) {}

    public function identifier(): string
    {
        return 'sandbox';
    }

    public function displayName(): string
    {
        return 'Sandbox Test Verification';
    }

    public function isAvailable(): bool
    {
        if (app()->isProduction()) {
            return false;
        }

        return (bool) config('malon.customer_kyc.test_mode', false);
    }

    public function isTestOnly(): bool
    {
        return true;
    }

    public function supportedMethods(): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        return [
            CustomerKycMethod::DigiLocker,
            CustomerKycMethod::ProviderHosted,
        ];
    }

    public function supportedDocuments(CustomerKycMethod $method): array
    {
        if (! $this->isAvailable() || ! $method->isIssuerBacked()) {
            return [];
        }

        return CustomerKycDocumentType::cases();
    }

    public function createVerificationSession(VerificationSessionRequest $request): VerificationSessionResult
    {
        $this->assertAllowed();

        $sessionId = 'SBX-'.strtoupper(Str::random(12));
        $hostedUrl = $request->callbackUrl
            .(str_contains($request->callbackUrl, '?') ? '&' : '?')
            .'state='.urlencode($request->callbackStateToken);

        return new VerificationSessionResult(
            providerSessionId: $sessionId,
            hostedUrl: $hostedUrl,
            status: CustomerKycStatus::InProgress,
            sanitizedMetadata: ['sandbox_session' => $sessionId],
        );
    }

    public function getVerificationStatus(CustomerVerificationAttempt $attempt): VerificationOutcomeResult
    {
        $this->assertAllowed();

        return new VerificationOutcomeResult(
            status: $attempt->status->isTerminal()
                ? $attempt->status
                : CustomerKycStatus::PendingVerification,
            providerReference: $attempt->provider_session_id,
        );
    }

    public function verifyCallback(Request $request, CustomerVerificationAttempt $attempt): VerificationOutcomeResult
    {
        $this->assertAllowed();

        $state = $request->query('state');
        if (! is_string($state) || $state === '' || $attempt->callback_state_hash === null) {
            throw new InvalidCallbackStateException('Missing or invalid verification callback state.');
        }

        if (! $this->masking->matchesCallbackStateHash($state, $attempt->callback_state_hash)) {
            throw new InvalidCallbackStateException('Verification callback state mismatch.');
        }

        // Reject unsigned outcomes; callers cannot forge ?outcome=verified via query parameters alone.
        $signedOutcome = $request->query('outcome');
        $signature = $request->query('sig');

        if (! is_string($signedOutcome) || ! is_string($signature)) {
            return new VerificationOutcomeResult(
                status: CustomerKycStatus::PendingVerification,
                providerReference: $attempt->provider_session_id,
            );
        }

        $expectedSig = $this->signCallbackOutcome($attempt->attempt_reference, $state, $signedOutcome);
        if (! hash_equals($expectedSig, $signature)) {
            throw new InvalidCallbackStateException('Signed callback outcome verification failed.');
        }

        $now = CarbonImmutable::now();
        $validityDays = max(30, (int) config('malon.customer_kyc.verification_validity_days', 365));

        return match ($signedOutcome) {
            'verified' => new VerificationOutcomeResult(
                status: CustomerKycStatus::Verified,
                providerReference: $attempt->provider_session_id ?? ('SBX-REF-'.$attempt->attempt_reference),
                documentType: $attempt->document_type,
                verifiedName: $attempt->user->name,
                rawOrPartialIdentifier: '9999',
                issuerName: 'Sandbox Issuer Verified',
                evidenceReference: 'SBX-EVIDENCE-'.$attempt->attempt_reference,
                verifiedAt: $now,
                expiresAt: $now->addDays($validityDays),
            ),
            'cancelled' => new VerificationOutcomeResult(
                status: CustomerKycStatus::Cancelled,
                providerReference: $attempt->provider_session_id,
                sanitizedErrorCode: 'USER_CANCELLED',
                sanitizedErrorMessage: 'Verification session was cancelled before completion.',
            ),
            'failed' => new VerificationOutcomeResult(
                status: CustomerKycStatus::Failed,
                providerReference: $attempt->provider_session_id,
                sanitizedErrorCode: 'SANDBOX_FAILED',
                sanitizedErrorMessage: 'Identity verification could not be completed.',
            ),
            default => new VerificationOutcomeResult(
                status: CustomerKycStatus::PendingVerification,
                providerReference: $attempt->provider_session_id,
            ),
        };
    }

    public function verifyWebhook(Request $request): VerifiedWebhookPayload
    {
        $this->assertAllowed();

        $rawBody = $request->getContent();
        $providedSig = (string) $request->header('X-Sandbox-Kyc-Signature', '');
        $expectedSig = $this->signWebhookBody($rawBody);

        if ($providedSig === '' || ! hash_equals($expectedSig, $providedSig)) {
            throw new InvalidWebhookSignatureException('Invalid sandbox webhook signature.');
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            throw new InvalidWebhookSignatureException('Malformed sandbox webhook JSON.');
        }

        $status = CustomerKycStatus::tryFrom((string) ($payload['status'] ?? 'pending_verification'))
            ?? CustomerKycStatus::PendingVerification;
        $now = CarbonImmutable::now();
        $validityDays = max(30, (int) config('malon.customer_kyc.verification_validity_days', 365));

        $eventTime = is_string($payload['event_timestamp'] ?? null)
            ? CarbonImmutable::parse($payload['event_timestamp'])
            : $now;

        $outcome = new VerificationOutcomeResult(
            status: $status,
            providerReference: is_string($payload['provider_session_id'] ?? null) ? $payload['provider_session_id'] : null,
            documentType: CustomerKycDocumentType::tryFrom((string) ($payload['document_type'] ?? '')),
            verifiedName: is_string($payload['verified_name'] ?? null) ? $payload['verified_name'] : null,
            rawOrPartialIdentifier: is_string($payload['identifier'] ?? null) ? $payload['identifier'] : null,
            issuerName: is_string($payload['issuer_name'] ?? null) ? $payload['issuer_name'] : 'Sandbox Issuer Verified',
            evidenceReference: is_string($payload['evidence_reference'] ?? null) ? $payload['evidence_reference'] : null,
            verifiedAt: $status === CustomerKycStatus::Verified ? $now : null,
            expiresAt: $status === CustomerKycStatus::Verified ? $now->addDays($validityDays) : null,
            sanitizedErrorCode: is_string($payload['error_code'] ?? null) ? $payload['error_code'] : null,
            sanitizedErrorMessage: is_string($payload['error_message'] ?? null)
                ? $this->masking->redactText($payload['error_message'])
                : null,
            sanitizedMetadata: $this->masking->sanitizeArray($payload),
        );

        return new VerifiedWebhookPayload(
            provider: $this->identifier(),
            providerEventId: (string) ($payload['event_id'] ?? hash('sha256', $rawBody)),
            eventType: (string) ($payload['event_type'] ?? 'verification.updated'),
            attemptReference: is_string($payload['attempt_reference'] ?? null) ? $payload['attempt_reference'] : null,
            providerSessionId: is_string($payload['provider_session_id'] ?? null) ? $payload['provider_session_id'] : null,
            outcome: $outcome,
            eventTimestamp: $eventTime,
            sanitizedMetadata: $this->masking->sanitizeArray($payload),
        );
    }

    public function cancelVerificationSession(CustomerVerificationAttempt $attempt): void
    {
        // Local session cancellation handled by orchestrator.
    }

    public function signCallbackOutcome(string $attemptReference, string $state, string $outcome): string
    {
        $key = (string) config('app.key', 'malon-sandbox-kyc-key');

        return hash_hmac('sha256', "{$attemptReference}|{$state}|{$outcome}", $key);
    }

    public function signWebhookBody(string $rawBody): string
    {
        $key = (string) config('app.key', 'malon-sandbox-kyc-key');

        return hash_hmac('sha256', $rawBody, $key);
    }

    private function assertAllowed(): void
    {
        if (! $this->isAvailable()) {
            throw new InvalidProviderConfigurationException('Test-only KYC providers are disabled in this environment.');
        }
    }
}
