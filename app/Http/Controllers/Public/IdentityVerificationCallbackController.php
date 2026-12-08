<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Enums\CustomerKycStatus;
use App\Http\Controllers\Controller;
use App\Services\Kyc\CustomerKycEligibilityService;
use App\Services\Kyc\CustomerKycOrchestrator;
use App\Services\Kyc\Exceptions\InvalidCallbackStateException;
use App\Services\Kyc\Exceptions\InvalidProviderConfigurationException;
use App\Services\Kyc\Exceptions\InvalidWebhookSignatureException;
use App\Services\Kyc\Exceptions\ProviderUnavailableException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class IdentityVerificationCallbackController extends Controller
{
    public function callback(
        Request $request,
        string $provider,
        CustomerKycOrchestrator $orchestrator,
        CustomerKycEligibilityService $eligibility,
    ): RedirectResponse {
        try {
            $attempt = $orchestrator->handleCallback($provider, $request);
        } catch (InvalidCallbackStateException|InvalidProviderConfigurationException|ProviderUnavailableException $e) {
            return to_route('customer.kyc.index')->withErrors([
                'callback' => $e->getMessage(),
            ]);
        }

        $safeReturn = $eligibility->validateSafeReturnUrl($attempt->return_url);
        if ($safeReturn !== null && $attempt->status === CustomerKycStatus::Verified) {
            return redirect($safeReturn)->with('status', 'Identity verification complete. You can now review and confirm your booking.');
        }

        $params = $safeReturn !== null ? ['return_url' => $safeReturn] : [];

        return to_route('customer.kyc.index', $params)
            ->with('status', 'Verification callback processed: '.$attempt->status->label());
    }

    public function webhook(
        Request $request,
        string $provider,
        CustomerKycOrchestrator $orchestrator,
    ): JsonResponse {
        try {
            $result = $orchestrator->handleWebhook($provider, $request);

            return response()->json([
                'status' => $result['status'],
                'duplicate' => $result['duplicate'],
                'attempt_reference' => $result['attempt_reference'],
            ]);
        } catch (InvalidWebhookSignatureException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'INVALID_WEBHOOK_SIGNATURE',
            ], 403);
        } catch (InvalidProviderConfigurationException|ProviderUnavailableException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'PROVIDER_UNAVAILABLE',
            ], 503);
        }
    }
}
