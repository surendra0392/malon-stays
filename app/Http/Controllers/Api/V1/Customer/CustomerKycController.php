<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Kyc\InitiateCustomerKycRequest;
use App\Http\Requests\Kyc\WithdrawKycConsentRequest;
use App\Models\User;
use App\Services\Kyc\CustomerKycEligibilityService;
use App\Services\Kyc\CustomerKycOrchestrator;
use App\Services\Kyc\Exceptions\InvalidProviderConfigurationException;
use App\Services\Kyc\Exceptions\ProviderUnavailableException;
use App\Services\Kyc\IdentityVerificationProviderManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerKycController extends ApiController
{
    public function status(
        Request $request,
        CustomerKycEligibilityService $eligibility,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('identityVerification');

        $attempts = $user->verificationAttempts()
            ->limit(10)
            ->get()
            ->map(static fn ($attempt): array => [
                'attempt_reference' => $attempt->attempt_reference,
                'provider' => $attempt->provider,
                'verification_method' => $attempt->verification_method->value,
                'verification_method_label' => $attempt->verification_method->label(),
                'document_type' => $attempt->document_type->value,
                'document_type_label' => $attempt->document_type->label(),
                'status' => $attempt->status->value,
                'status_label' => $attempt->status->label(),
                'status_semantic' => $attempt->status->semantic(),
                'hosted_url' => ! $attempt->status->isTerminal() && ! $attempt->isExpired()
                    ? $attempt->hosted_url_encrypted
                    : null,
                'sanitized_error_code' => $attempt->sanitized_error_code,
                'sanitized_error_message' => $attempt->sanitized_error_message,
                'initiated_at' => $attempt->initiated_at->toIso8601String(),
                'completed_at' => $attempt->completed_at?->toIso8601String(),
                'expires_at' => $attempt->expires_at->toIso8601String(),
                'is_expired' => $attempt->isExpired(),
            ])
            ->values()
            ->all();

        return $this->success([
            'summary' => $eligibility->customerSummary($user),
            'attempts' => $attempts,
        ], 'Customer KYC status retrieved.');
    }

    public function methods(
        Request $request,
        CustomerKycEligibilityService $eligibility,
        IdentityVerificationProviderManager $providers,
    ): JsonResponse {
        return $this->success([
            'kyc_enabled' => $eligibility->isEnabled(),
            'kyc_required_for_booking' => $eligibility->isRequiredForBooking(),
            'provider_available' => $providers->isDigitalProviderAvailable(),
            'consent_version' => (string) config('malon.customer_kyc.consent_version', '2026.1'),
            'privacy_notice_version' => (string) config('malon.customer_kyc.privacy_notice_version', '2026.1'),
            'methods' => $providers->availableCatalog(),
        ], 'Supported identity verification methods retrieved.');
    }

    public function createSession(
        InitiateCustomerKycRequest $request,
        CustomerKycOrchestrator $orchestrator,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validated();
        $rawKey = $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);
        if (is_string($rawKey) && trim($rawKey) !== '') {
            $validated['idempotency_key'] = trim($rawKey);
        }

        try {
            $result = $orchestrator->initiateSession(
                $user,
                $validated,
                $request->ip(),
                $request->userAgent(),
            );
        } catch (ProviderUnavailableException|InvalidProviderConfigurationException $e) {
            return $this->error(
                $e->getMessage(),
                'KYC_PROVIDER_UNAVAILABLE',
                503,
            );
        }

        $attempt = $result['attempt'];

        return $this->success([
            'attempt_reference' => $attempt->attempt_reference,
            'provider' => $attempt->provider,
            'verification_method' => $attempt->verification_method->value,
            'document_type' => $attempt->document_type->value,
            'status' => $attempt->status->value,
            'status_label' => $attempt->status->label(),
            'hosted_url' => $result['hosted_url'],
            'replayed' => $result['replayed'],
            'expires_at' => $attempt->expires_at->toIso8601String(),
        ], 'Verification session initialized.', $result['replayed'] ? 200 : 201);
    }

    public function showSession(
        Request $request,
        string $reference,
        CustomerKycOrchestrator $orchestrator,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $attempt = $orchestrator->refreshAttemptStatus($user, $reference);

        return $this->success([
            'attempt_reference' => $attempt->attempt_reference,
            'status' => $attempt->status->value,
            'status_label' => $attempt->status->label(),
            'status_semantic' => $attempt->status->semantic(),
            'hosted_url' => ! $attempt->status->isTerminal() && ! $attempt->isExpired()
                ? $attempt->hosted_url_encrypted
                : null,
            'sanitized_error_code' => $attempt->sanitized_error_code,
            'sanitized_error_message' => $attempt->sanitized_error_message,
            'initiated_at' => $attempt->initiated_at->toIso8601String(),
            'completed_at' => $attempt->completed_at?->toIso8601String(),
            'expires_at' => $attempt->expires_at->toIso8601String(),
            'is_expired' => $attempt->isExpired(),
        ], 'Verification session status retrieved.');
    }

    public function cancelSession(
        Request $request,
        string $reference,
        CustomerKycOrchestrator $orchestrator,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $attempt = $orchestrator->cancelAttempt($user, $reference);

        return $this->success([
            'attempt_reference' => $attempt->attempt_reference,
            'status' => $attempt->status->value,
            'status_label' => $attempt->status->label(),
        ], 'Verification session cancelled.');
    }

    public function withdrawConsent(
        WithdrawKycConsentRequest $request,
        CustomerKycOrchestrator $orchestrator,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $verification = $orchestrator->withdrawConsent($user, (string) $request->validated('reason'));

        return $this->success([
            'verification_reference' => $verification->verification_reference,
            'status' => $verification->status->value,
            'status_label' => $verification->status->label(),
        ], 'Identity verification consent withdrawn.');
    }
}
