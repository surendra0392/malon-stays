<?php

declare(strict_types=1);

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kyc\InitiateCustomerKycRequest;
use App\Http\Requests\Kyc\WithdrawKycConsentRequest;
use App\Models\User;
use App\Services\Kyc\CustomerKycEligibilityService;
use App\Services\Kyc\CustomerKycOrchestrator;
use App\Services\Kyc\Exceptions\InvalidProviderConfigurationException;
use App\Services\Kyc\Exceptions\ProviderUnavailableException;
use App\Services\Kyc\IdentityVerificationProviderManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CustomerKycController extends Controller
{
    public function index(
        Request $request,
        CustomerKycEligibilityService $eligibility,
        IdentityVerificationProviderManager $providers,
    ): Response {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);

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
                'has_hosted_url' => is_string($attempt->hosted_url_encrypted) && $attempt->hosted_url_encrypted !== '',
                'hosted_url' => ! $attempt->status->isTerminal() && ! $attempt->isExpired()
                    ? $attempt->hosted_url_encrypted
                    : null,
                'sanitized_error_code' => $attempt->sanitized_error_code,
                'sanitized_error_message' => $attempt->sanitized_error_message,
                'initiated_at' => $attempt->initiated_at->toISOString(),
                'completed_at' => $attempt->completed_at?->toISOString(),
                'expires_at' => $attempt->expires_at->toISOString(),
                'is_expired' => $attempt->isExpired(),
            ])
            ->values()
            ->all();

        $returnUrl = $eligibility->validateSafeReturnUrl(
            is_string($request->query('return_url')) ? $request->query('return_url') : null,
        );

        return Inertia::render('customer/kyc/index', [
            'summary' => $eligibility->customerSummary($user),
            'catalog' => $providers->availableCatalog(),
            'attempts' => $attempts,
            'returnUrl' => $returnUrl,
            'status' => $request->session()->get('status'),
        ]);
    }

    public function storeSession(
        InitiateCustomerKycRequest $request,
        CustomerKycOrchestrator $orchestrator,
    ): RedirectResponse|\Symfony\Component\HttpFoundation\Response {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);

        try {
            $result = $orchestrator->initiateSession(
                $user,
                $request->validated(),
                $request->ip(),
                $request->userAgent(),
            );
        } catch (ProviderUnavailableException|InvalidProviderConfigurationException $e) {
            return back()->withErrors([
                'provider' => $e->getMessage(),
            ]);
        }

        if (is_string($result['hosted_url']) && $result['hosted_url'] !== '') {
            return Inertia::location($result['hosted_url']);
        }

        return to_route('customer.kyc.index', array_filter([
            'return_url' => $request->input('return_url'),
        ]))->with('status', 'Identity verification request submitted.');
    }

    public function showSession(
        Request $request,
        string $reference,
        CustomerKycOrchestrator $orchestrator,
    ): RedirectResponse {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);

        $orchestrator->refreshAttemptStatus($user, $reference);

        return to_route('customer.kyc.index')->with('status', 'Verification status refreshed.');
    }

    public function cancelSession(
        Request $request,
        string $reference,
        CustomerKycOrchestrator $orchestrator,
    ): RedirectResponse {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);

        $orchestrator->cancelAttempt($user, $reference);

        return to_route('customer.kyc.index')->with('status', 'Verification session cancelled.');
    }

    public function withdrawConsent(
        WithdrawKycConsentRequest $request,
        CustomerKycOrchestrator $orchestrator,
    ): RedirectResponse {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);

        $orchestrator->withdrawConsent($user, (string) $request->validated('reason'));

        return to_route('customer.kyc.index')->with('status', 'Identity verification consent withdrawn and verification deactivated.');
    }
}
