<?php

declare(strict_types=1);

namespace App\Services\Kyc;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Enums\CustomerKycStatus;
use App\Models\Admin;
use App\Models\CustomerIdentityVerification;
use App\Models\CustomerKycConsent;
use App\Models\CustomerKycEvent;
use App\Models\CustomerKycWebhookEvent;
use App\Models\CustomerVerificationAttempt;
use App\Models\User;
use App\Services\Kyc\DTO\VerificationOutcomeResult;
use App\Services\Kyc\DTO\VerificationSessionRequest;
use App\Services\Kyc\Exceptions\InvalidCallbackStateException;
use App\Services\Kyc\Exceptions\InvalidProviderConfigurationException;
use App\Services\Kyc\Exceptions\ProviderUnavailableException;
use App\Services\Notifications\NotificationDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CustomerKycOrchestrator
{
    private readonly CustomerKycIdentityMatcher $identityMatcher;

    public function __construct(
        private readonly IdentityVerificationProviderManager $providers,
        private readonly CustomerKycMaskingService $masking,
        private readonly CustomerKycEligibilityService $eligibility,
        private readonly NotificationDispatcher $notifications,
        ?CustomerKycIdentityMatcher $identityMatcher = null,
    ) {
        $this->identityMatcher = $identityMatcher ?? app(CustomerKycIdentityMatcher::class);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{attempt: CustomerVerificationAttempt, replayed: bool, hosted_url: string|null}
     */
    public function initiateSession(User $user, array $input, ?string $ipAddress = null, ?string $userAgent = null): array
    {
        if (! $this->eligibility->isEnabled()) {
            throw new ProviderUnavailableException('Customer digital KYC is currently disabled.');
        }

        $consentAccepted = filter_var($input['consent_accepted'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $consentAccepted) {
            throw ValidationException::withMessages([
                'consent_accepted' => 'Explicit privacy and verification consent is required to proceed.',
            ]);
        }

        $documentType = CustomerKycDocumentType::tryFrom((string) ($input['document_type'] ?? ''));
        $method = CustomerKycMethod::tryFrom((string) ($input['verification_method'] ?? ''));

        if ($documentType === null || $method === null) {
            throw ValidationException::withMessages([
                'document_type' => 'Please select a valid verification method and document type.',
            ]);
        }

        if (! $this->providers->supportsDocumentForMethod($method, $documentType)) {
            throw ValidationException::withMessages([
                'document_type' => 'The selected document type is not operational for this verification method.',
            ]);
        }

        $idempotencyKey = is_string($input['idempotency_key'] ?? null) && trim($input['idempotency_key']) !== ''
            ? trim($input['idempotency_key'])
            : (string) Str::uuid();
        $returnUrl = $this->eligibility->validateSafeReturnUrl(
            is_string($input['return_url'] ?? null) ? $input['return_url'] : null,
        );

        $existingByKey = CustomerVerificationAttempt::query()
            ->where('user_id', $user->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existingByKey instanceof CustomerVerificationAttempt) {
            return [
                'attempt' => $existingByKey,
                'replayed' => true,
                'hosted_url' => $existingByKey->hosted_url_encrypted,
            ];
        }

        $maxPerDay = max(1, (int) config('malon.customer_kyc.max_attempts_per_day', 5));
        $recentCount = CustomerVerificationAttempt::query()
            ->where('user_id', $user->id)
            ->where('initiated_at', '>=', CarbonImmutable::now()->subDay())
            ->where('status', '!=', CustomerKycStatus::Cancelled->value)
            ->count();

        if ($recentCount >= $maxPerDay) {
            throw ValidationException::withMessages([
                'verification_method' => 'Daily verification attempt limit reached. Please contact support for assistance.',
            ]);
        }

        $ttlMinutes = max(5, (int) config('malon.customer_kyc.session_ttl_minutes', 15));
        $now = CarbonImmutable::now();

        /** @var array{attempt: CustomerVerificationAttempt, verification: CustomerIdentityVerification, reused: bool, state_token: string|null} $created */
        $created = DB::transaction(function () use (
            $user,
            $documentType,
            $method,
            $idempotencyKey,
            $returnUrl,
            $ipAddress,
            $userAgent,
            $ttlMinutes,
            $now
        ): array {
            $verification = $this->lockOrCreateVerification($user, $method, $documentType);

            $activeAttempt = CustomerVerificationAttempt::query()
                ->where('verification_id', $verification->id)
                ->whereIn('status', [
                    CustomerKycStatus::Initiated->value,
                    CustomerKycStatus::InProgress->value,
                    CustomerKycStatus::PendingVerification->value,
                ])
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($activeAttempt instanceof CustomerVerificationAttempt && ! $activeAttempt->isExpired()) {
                if ($activeAttempt->document_type === $documentType && $activeAttempt->verification_method === $method) {
                    return [
                        'attempt' => $activeAttempt,
                        'verification' => $verification,
                        'reused' => true,
                        'state_token' => null,
                    ];
                }

                $activeAttempt->forceFill([
                    'status' => CustomerKycStatus::Cancelled,
                    'completed_at' => $now,
                    'sanitized_error_code' => 'SUPERSEDED',
                    'sanitized_error_message' => 'Superseded by a newer verification selection.',
                ])->save();
            }

            if ($method === CustomerKycMethod::AlternativeManualReview) {
                $attempt = new CustomerVerificationAttempt;
                $attempt->forceFill([
                    'verification_id' => $verification->id,
                    'user_id' => $user->id,
                    'attempt_reference' => $this->generateAttemptReference(),
                    'idempotency_key' => $idempotencyKey,
                    'provider' => 'malon_manual_review',
                    'verification_method' => $method,
                    'document_type' => $documentType,
                    'return_url' => $returnUrl,
                    'status' => CustomerKycStatus::ManualReview,
                    'initiated_at' => $now,
                    'expires_at' => $now->addDays(7),
                ])->save();

                $this->recordConsent($user, $attempt, $documentType, $method, $ipAddress, $userAgent, $now);

                $prevStatus = $verification->status;
                if (! $verification->isCurrentlyValid()) {
                    $verification->forceFill([
                        'provider' => 'malon_manual_review',
                        'verification_method' => $method,
                        'document_type' => $documentType,
                        'status' => CustomerKycStatus::ManualReview,
                    ])->save();
                }

                CustomerKycEvent::record(
                    verification: $verification,
                    eventType: 'manual_review_requested',
                    previousStatus: $prevStatus,
                    newStatus: $verification->status,
                    actorType: 'customer',
                    actorId: $user->id,
                    actorName: null,
                    reason: 'Customer requested assisted alternative document verification.',
                    metadata: [
                        'document_type' => $documentType->value,
                        'attempt_reference' => $attempt->attempt_reference,
                    ],
                    attemptId: $attempt->id,
                );

                return [
                    'attempt' => $attempt,
                    'verification' => $verification,
                    'reused' => false,
                    'state_token' => null,
                ];
            }

            $provider = $this->providers->activeProvider();
            $stateToken = Str::random(48);

            $attempt = new CustomerVerificationAttempt;
            $attempt->forceFill([
                'verification_id' => $verification->id,
                'user_id' => $user->id,
                'attempt_reference' => $this->generateAttemptReference(),
                'idempotency_key' => $idempotencyKey,
                'callback_state_hash' => $this->masking->hashCallbackState($stateToken),
                'provider' => $provider->identifier(),
                'verification_method' => $method,
                'document_type' => $documentType,
                'return_url' => $returnUrl,
                'status' => CustomerKycStatus::Initiated,
                'initiated_at' => $now,
                'expires_at' => $now->addMinutes($ttlMinutes),
            ])->save();

            $this->recordConsent($user, $attempt, $documentType, $method, $ipAddress, $userAgent, $now);

            $prevStatus = $verification->status;
            if (! $verification->isCurrentlyValid()) {
                $verification->forceFill([
                    'provider' => $provider->identifier(),
                    'verification_method' => $method,
                    'document_type' => $documentType,
                    'status' => CustomerKycStatus::Initiated,
                ])->save();
            }

            CustomerKycEvent::record(
                verification: $verification,
                eventType: 'session_initiated',
                previousStatus: $prevStatus,
                newStatus: $verification->status,
                actorType: 'customer',
                actorId: $user->id,
                actorName: null,
                metadata: [
                    'provider' => $provider->identifier(),
                    'method' => $method->value,
                    'document_type' => $documentType->value,
                    'attempt_reference' => $attempt->attempt_reference,
                ],
                attemptId: $attempt->id,
            );

            return [
                'attempt' => $attempt,
                'verification' => $verification,
                'reused' => false,
                'state_token' => $stateToken,
            ];
        }, 3);

        $attempt = $created['attempt'];
        $verification = $created['verification'];

        if ($created['reused']) {
            return [
                'attempt' => $attempt,
                'replayed' => true,
                'hosted_url' => $attempt->hosted_url_encrypted,
            ];
        }

        if ($method === CustomerKycMethod::AlternativeManualReview) {
            $this->dispatchNotification($user, 'kyc.manual_review_required', $verification, [
                'customer_name' => $user->name,
                'verification_reference' => $verification->verification_reference,
                'document_type' => $documentType->label(),
            ], $attempt->attempt_reference);

            return [
                'attempt' => $attempt,
                'replayed' => false,
                'hosted_url' => null,
            ];
        }

        $stateToken = (string) $created['state_token'];
        $provider = $this->providers->activeProvider();
        $configuredCallback = trim((string) config('malon.customer_kyc.callback_url', ''));
        $callbackUrl = $configuredCallback !== ''
            ? $configuredCallback
            : route('kyc.callback', ['provider' => $provider->identifier()]);

        try {
            $sessionResult = $provider->createVerificationSession(new VerificationSessionRequest(
                userId: $user->id,
                customerName: $user->name,
                customerEmail: $user->email,
                customerPhone: $user->phone,
                attemptReference: $attempt->attempt_reference,
                method: $method,
                documentType: $documentType,
                callbackUrl: $callbackUrl,
                callbackStateToken: $stateToken,
                purpose: 'MalonStays accommodation booking identity verification',
                ttlMinutes: $ttlMinutes,
            ));
        } catch (ProviderUnavailableException|InvalidProviderConfigurationException $e) {
            $this->markAttemptFailure($attempt, $verification, 'PROVIDER_UNAVAILABLE', $e->getMessage());

            throw $e;
        } catch (Throwable $e) {
            Log::error('Unexpected KYC session initiation failure.', [
                'attempt_reference' => $attempt->attempt_reference,
                'error' => $this->masking->redactText($e->getMessage()),
            ]);
            $this->markAttemptFailure($attempt, $verification, 'SESSION_ERROR', 'Unable to start verification session right now.');

            throw new ProviderUnavailableException('Identity verification provider is temporarily unavailable.');
        }

        DB::transaction(function () use ($attempt, $verification, $sessionResult): void {
            $lockedAttempt = CustomerVerificationAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $lockedVerification = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();

            $lockedAttempt->forceFill([
                'provider_session_id' => $sessionResult->providerSessionId,
                'hosted_url_encrypted' => $sessionResult->hostedUrl,
                'status' => $sessionResult->status,
            ])->save();

            if (! $lockedVerification->isCurrentlyValid()) {
                $lockedVerification->forceFill([
                    'status' => $sessionResult->status,
                    'provider_reference' => $sessionResult->providerSessionId,
                ])->save();
            }
        }, 3);

        $attempt->refresh();

        $this->dispatchNotification($user, 'kyc.initiated', $verification, [
            'customer_name' => $user->name,
            'verification_reference' => $verification->verification_reference,
            'document_type' => $documentType->label(),
            'expires_at' => $attempt->expires_at->toIso8601String(),
        ], $attempt->attempt_reference);

        return [
            'attempt' => $attempt,
            'replayed' => false,
            'hosted_url' => $attempt->hosted_url_encrypted,
        ];
    }

    public function handleCallback(string $providerIdentifier, Request $request): CustomerVerificationAttempt
    {
        $state = $request->query('state');
        if (! is_string($state) || trim($state) === '') {
            throw new InvalidCallbackStateException('Missing verification callback state token.');
        }

        $attempt = CustomerVerificationAttempt::query()
            ->with(['verification', 'user'])
            ->where('callback_state_hash', $this->masking->hashCallbackState($state))
            ->where('provider', $providerIdentifier)
            ->first();

        if (! $attempt instanceof CustomerVerificationAttempt) {
            $previousKeys = config('malon.customer_kyc.hmac_previous_keys', []);
            if (is_array($previousKeys) && $previousKeys !== []) {
                $candidateHashes = [];
                foreach ($previousKeys as $prevKey) {
                    if (is_string($prevKey) && trim($prevKey) !== '') {
                        $candidateHashes[] = hash_hmac('sha256', $state, trim($prevKey));
                    }
                }
                if ($candidateHashes !== []) {
                    $attempt = CustomerVerificationAttempt::query()
                        ->with(['verification', 'user'])
                        ->whereIn('callback_state_hash', $candidateHashes)
                        ->where('provider', $providerIdentifier)
                        ->first();
                }
            }
        }

        if (! $attempt instanceof CustomerVerificationAttempt) {
            throw new InvalidCallbackStateException('Unrecognized verification callback state token.');
        }

        if (! $this->masking->matchesCallbackStateHash($state, (string) $attempt->callback_state_hash)) {
            throw new InvalidCallbackStateException('Verification callback state verification failed.');
        }

        // Cross-account callback hijack prevention when a customer session is present.
        $authenticatedCustomer = $request->user('web');
        if ($authenticatedCustomer instanceof User && $authenticatedCustomer->id !== $attempt->user_id) {
            throw new InvalidCallbackStateException('Verification callback does not belong to the signed-in account.');
        }

        if ($attempt->isExpired() && ! $attempt->status->isTerminal()) {
            $this->markAttemptExpired($attempt, $attempt->verification);

            throw new InvalidCallbackStateException('This verification session has expired. Please start a new attempt.');
        }

        $provider = $this->providers->provider($providerIdentifier);
        $outcome = $provider->verifyCallback($request, $attempt);

        $this->applyOutcome($attempt->verification, $attempt, $outcome, 'callback');

        return $attempt->fresh(['verification']) ?? $attempt;
    }

    /**
     * @return array{status: string, duplicate: bool, attempt_reference: string|null}
     */
    public function handleWebhook(string $providerIdentifier, Request $request): array
    {
        $provider = $this->providers->provider($providerIdentifier);
        $verified = $provider->verifyWebhook($request);

        /** @var array{status: string, duplicate: bool, attempt_reference: string|null, verification_id: int|null, outcome_status: string|null} $result */
        $result = DB::transaction(function () use ($verified): array {
            $existingEvent = CustomerKycWebhookEvent::query()
                ->where('provider', $verified->provider)
                ->where('provider_event_id', $verified->providerEventId)
                ->lockForUpdate()
                ->first();

            if ($existingEvent instanceof CustomerKycWebhookEvent) {
                return [
                    'status' => 'duplicate',
                    'duplicate' => true,
                    'attempt_reference' => $existingEvent->attempt_reference,
                    'verification_id' => null,
                    'outcome_status' => null,
                ];
            }

            try {
                $webhookRow = new CustomerKycWebhookEvent;
                $webhookRow->forceFill([
                    'provider' => $verified->provider,
                    'provider_event_id' => $verified->providerEventId,
                    'event_type' => $verified->eventType,
                    'attempt_reference' => $verified->attemptReference,
                    'provider_session_id' => $verified->providerSessionId,
                    'processing_status' => 'received',
                    'sanitized_metadata' => $verified->sanitizedMetadata,
                    'provider_event_at' => $verified->eventTimestamp,
                ])->save();
            } catch (QueryException) {
                return [
                    'status' => 'duplicate',
                    'duplicate' => true,
                    'attempt_reference' => $verified->attemptReference,
                    'verification_id' => null,
                    'outcome_status' => null,
                ];
            }

            $attempt = CustomerVerificationAttempt::query()
                ->when(
                    $verified->attemptReference !== null,
                    fn ($q) => $q->where('attempt_reference', $verified->attemptReference),
                    fn ($q) => $q->where('provider_session_id', $verified->providerSessionId),
                )
                ->lockForUpdate()
                ->first();

            if (! $attempt instanceof CustomerVerificationAttempt) {
                $webhookRow->forceFill([
                    'processing_status' => 'unmatched',
                    'processed_at' => CarbonImmutable::now(),
                    'sanitized_error' => 'No matching verification attempt found.',
                ])->save();

                return [
                    'status' => 'unmatched',
                    'duplicate' => false,
                    'attempt_reference' => $verified->attemptReference,
                    'verification_id' => null,
                    'outcome_status' => null,
                ];
            }

            $verification = CustomerIdentityVerification::query()
                ->whereKey($attempt->verification_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($verification->status === CustomerKycStatus::Revoked && $verification->revoked_at !== null) {
                $webhookRow->forceFill([
                    'attempt_reference' => $attempt->attempt_reference,
                    'processing_status' => 'ignored_revoked',
                    'processed_at' => CarbonImmutable::now(),
                ])->save();

                return [
                    'status' => 'ignored_revoked',
                    'duplicate' => false,
                    'attempt_reference' => $attempt->attempt_reference,
                    'verification_id' => $verification->id,
                    'outcome_status' => null,
                ];
            }

            $applied = $this->applyLockedOutcome($verification, $attempt, $verified->outcome, 'webhook');

            $webhookRow->forceFill([
                'attempt_reference' => $attempt->attempt_reference,
                'processing_status' => $applied ? 'processed' : 'ignored_out_of_order',
                'processed_at' => CarbonImmutable::now(),
            ])->save();

            return [
                'status' => $applied ? 'processed' : 'ignored_out_of_order',
                'duplicate' => false,
                'attempt_reference' => $attempt->attempt_reference,
                'verification_id' => $applied ? $verification->id : null,
                'outcome_status' => $applied ? $verified->outcome->status->value : null,
            ];
        }, 3);

        if ($result['verification_id'] !== null && $result['outcome_status'] !== null) {
            $verification = CustomerIdentityVerification::query()->with('user')->find($result['verification_id']);
            if ($verification instanceof CustomerIdentityVerification) {
                $this->notifyOutcome($verification->user, $verification, $result['outcome_status'], (string) $result['attempt_reference']);
            }
        }

        return [
            'status' => $result['status'],
            'duplicate' => $result['duplicate'],
            'attempt_reference' => $result['attempt_reference'],
        ];
    }

    public function refreshAttemptStatus(User $user, string $attemptReference): CustomerVerificationAttempt
    {
        $attempt = CustomerVerificationAttempt::query()
            ->with('verification')
            ->where('user_id', $user->id)
            ->where('attempt_reference', $attemptReference)
            ->firstOrFail();

        if ($attempt->isExpired() && ! $attempt->status->isTerminal()) {
            $this->markAttemptExpired($attempt, $attempt->verification);

            return $attempt->fresh(['verification']) ?? $attempt;
        }

        if (! $attempt->status->isTerminal() && $attempt->verification_method->isIssuerBacked()) {
            $provider = $this->providers->provider($attempt->provider);
            if ($provider->isAvailable()) {
                $outcome = $provider->getVerificationStatus($attempt);
                $this->applyOutcome($attempt->verification, $attempt, $outcome, 'poll');
            }
        }

        return $attempt->fresh(['verification']) ?? $attempt;
    }

    public function cancelAttempt(User $user, string $attemptReference): CustomerVerificationAttempt
    {
        $attempt = DB::transaction(function () use ($user, $attemptReference): CustomerVerificationAttempt {
            $attempt = CustomerVerificationAttempt::query()
                ->where('user_id', $user->id)
                ->where('attempt_reference', $attemptReference)
                ->lockForUpdate()
                ->firstOrFail();

            $verification = CustomerIdentityVerification::query()
                ->whereKey($attempt->verification_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($attempt->status->isTerminal()) {
                return $attempt;
            }

            $prevStatus = $attempt->status;
            $attempt->forceFill([
                'status' => CustomerKycStatus::Cancelled,
                'completed_at' => CarbonImmutable::now(),
                'sanitized_error_code' => 'CANCELLED_BY_CUSTOMER',
                'sanitized_error_message' => 'Cancelled by customer before completion.',
            ])->save();

            // Preserve any prior valid verification record on the customer account.
            if (! $verification->isCurrentlyValid()) {
                $verification->forceFill([
                    'status' => CustomerKycStatus::Cancelled,
                ])->save();
            }

            CustomerKycEvent::record(
                verification: $verification,
                eventType: 'attempt_cancelled',
                previousStatus: $prevStatus,
                newStatus: CustomerKycStatus::Cancelled,
                actorType: 'customer',
                actorId: $user->id,
                actorName: null,
                attemptId: $attempt->id,
            );

            return $attempt;
        }, 3);

        try {
            $provider = $this->providers->provider($attempt->provider);
            $provider->cancelVerificationSession($attempt);
        } catch (Throwable) {
            // Best-effort remote cancellation; local attempt is already cancelled cleanly.
        }

        return $attempt;
    }

    public function withdrawConsent(User $user, string $reason): CustomerIdentityVerification
    {
        return DB::transaction(function () use ($user, $reason): CustomerIdentityVerification {
            $now = CarbonImmutable::now();

            CustomerKycConsent::query()
                ->where('user_id', $user->id)
                ->whereNull('withdrawn_at')
                ->update([
                    'withdrawn_at' => $now,
                    'withdrawal_reason' => mb_substr(trim($reason), 0, 255),
                ]);

            $verification = $this->lockOrCreateVerification(
                $user,
                CustomerKycMethod::AlternativeManualReview,
                CustomerKycDocumentType::Aadhaar,
            );

            $prevStatus = $verification->status;
            $verification->forceFill([
                'status' => CustomerKycStatus::Revoked,
                'revoked_at' => $now,
                'revocation_reason' => 'Customer withdrew identity verification consent.',
                'provider_reference' => null,
                'verified_name_encrypted' => null,
                'masked_identifier' => null,
                'identifier_hash' => null,
                'evidence_reference' => null,
                'manual_review_notes' => null,
            ])->save();

            $attemptRefs = CustomerVerificationAttempt::query()
                ->where('user_id', $user->id)
                ->pluck('attempt_reference')
                ->all();

            CustomerVerificationAttempt::query()
                ->where('user_id', $user->id)
                ->update([
                    'hosted_url_encrypted' => null,
                    'callback_state_hash' => null,
                    'return_url' => null,
                ]);

            if ($attemptRefs !== []) {
                CustomerKycWebhookEvent::query()
                    ->whereIn('attempt_reference', $attemptRefs)
                    ->update([
                        'provider_session_id' => null,
                        'sanitized_metadata' => json_encode(['redacted_on_consent_withdrawal' => true], JSON_THROW_ON_ERROR),
                        'sanitized_error' => null,
                    ]);
            }

            CustomerKycEvent::record(
                verification: $verification,
                eventType: 'consent_withdrawn',
                previousStatus: $prevStatus,
                newStatus: CustomerKycStatus::Revoked,
                actorType: 'customer',
                actorId: $user->id,
                actorName: null,
                reason: $this->masking->redactText($reason),
            );

            return $verification->fresh() ?? $verification;
        }, 3);
    }

    public function handleAccountDeletion(User $user): void
    {
        $attemptRefs = CustomerVerificationAttempt::query()
            ->where('user_id', $user->id)
            ->pluck('attempt_reference')
            ->all();

        if ($attemptRefs !== []) {
            CustomerKycWebhookEvent::query()
                ->whereIn('attempt_reference', $attemptRefs)
                ->update([
                    'attempt_reference' => null,
                    'provider_session_id' => null,
                    'sanitized_metadata' => json_encode(['redacted_on_account_deletion' => true], JSON_THROW_ON_ERROR),
                    'sanitized_error' => null,
                ]);
        }
    }

    public function handleProfileIdentityChange(User $user, string $reason): void
    {
        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->first();
        if (! $verification instanceof CustomerIdentityVerification) {
            return;
        }

        if ($verification->status !== CustomerKycStatus::Verified) {
            return;
        }

        DB::transaction(function () use ($verification, $user, $reason): void {
            $locked = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== CustomerKycStatus::Verified) {
                return;
            }

            $locked->forceFill([
                'reverification_required' => true,
                'reverification_reason' => $reason,
            ])->save();

            CustomerKycEvent::record(
                verification: $locked,
                eventType: 'reverification_triggered',
                previousStatus: CustomerKycStatus::Verified,
                newStatus: CustomerKycStatus::Verified,
                actorType: 'customer',
                actorId: $user->id,
                actorName: null,
                reason: $this->masking->redactText($reason),
            );
        }, 3);

        $this->dispatchNotification($user, 'kyc.reverification_requested', $verification, [
            'customer_name' => $user->name,
            'verification_reference' => $verification->verification_reference,
            'reason' => $reason,
        ], 'reverify-'.now()->format('YmdHis'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function approveManualReview(Admin $admin, CustomerIdentityVerification $verification, array $data): CustomerIdentityVerification
    {
        $documentType = CustomerKycDocumentType::from((string) $data['document_type']);
        $evidenceReference = $this->masking->sanitizeEvidenceReference((string) $data['evidence_reference']) ?? 'MANUAL-EVIDENCE';
        $reason = trim((string) $data['reason']);
        $verifiedName = trim((string) $data['verified_name']);
        $maskedId = is_string($data['masked_identifier'] ?? null) && trim($data['masked_identifier']) !== ''
            ? $this->masking->maskIdentifier($data['masked_identifier'], $documentType)
            : 'ALT-VERIFIED';
        $issuerName = is_string($data['issuer_name'] ?? null) && trim($data['issuer_name']) !== ''
            ? trim($data['issuer_name'])
            : 'Admin Evidence-Backed Verification';

        $updated = DB::transaction(function () use (
            $admin,
            $verification,
            $documentType,
            $evidenceReference,
            $reason,
            $verifiedName,
            $maskedId,
            $issuerName
        ): CustomerIdentityVerification {
            $locked = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $prevStatus = $locked->status;
            $now = CarbonImmutable::now();
            $validityDays = max(30, (int) config('malon.customer_kyc.verification_validity_days', 365));

            $locked->forceFill([
                'provider' => 'malon_manual_review',
                'verification_method' => CustomerKycMethod::AlternativeManualReview,
                'document_type' => $documentType,
                'status' => CustomerKycStatus::Verified,
                'verified_name_encrypted' => $verifiedName,
                'masked_identifier' => $maskedId,
                'issuer_name' => $issuerName,
                'evidence_reference' => $evidenceReference,
                'verified_at' => $now,
                'expires_at' => $now->addDays($validityDays),
                'reverification_required' => false,
                'reverification_reason' => null,
                'revoked_at' => null,
                'revoked_by_admin_id' => null,
                'revocation_reason' => null,
                'reviewed_by_admin_id' => $admin->id,
                'reviewed_at' => $now,
                'manual_review_notes' => $reason,
                'last_sanitized_error_code' => null,
                'last_sanitized_error_message' => null,
            ])->save();

            CustomerVerificationAttempt::query()
                ->where('verification_id', $locked->id)
                ->whereIn('status', [CustomerKycStatus::ManualReview->value, CustomerKycStatus::PendingVerification->value])
                ->update([
                    'status' => CustomerKycStatus::Verified->value,
                    'completed_at' => $now,
                ]);

            CustomerKycEvent::record(
                verification: $locked,
                eventType: 'manual_verification_approved',
                previousStatus: $prevStatus,
                newStatus: CustomerKycStatus::Verified,
                actorType: 'admin',
                actorId: $admin->id,
                actorName: $admin->name,
                reason: $reason,
                metadata: [
                    'document_type' => $documentType->value,
                    'evidence_reference' => $evidenceReference,
                    'verification_method' => CustomerKycMethod::AlternativeManualReview->value,
                ],
            );

            return $locked->fresh(['user']) ?? $locked;
        }, 3);

        $this->dispatchNotification($updated->user, 'kyc.completed', $updated, [
            'customer_name' => $updated->user->name,
            'verification_reference' => $updated->verification_reference,
            'document_type' => $documentType->label(),
        ], 'manual-approved-'.now()->format('YmdHis'));

        return $updated;
    }

    public function rejectVerification(Admin $admin, CustomerIdentityVerification $verification, string $reason): CustomerIdentityVerification
    {
        $updated = DB::transaction(function () use ($admin, $verification, $reason): CustomerIdentityVerification {
            $locked = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $prevStatus = $locked->status;
            $now = CarbonImmutable::now();

            $locked->forceFill([
                'status' => CustomerKycStatus::Failed,
                'reviewed_by_admin_id' => $admin->id,
                'reviewed_at' => $now,
                'manual_review_notes' => trim($reason),
                'last_sanitized_error_code' => 'ADMIN_REJECTED',
                'last_sanitized_error_message' => $this->masking->redactText($reason),
            ])->save();

            CustomerKycEvent::record(
                verification: $locked,
                eventType: 'verification_rejected',
                previousStatus: $prevStatus,
                newStatus: CustomerKycStatus::Failed,
                actorType: 'admin',
                actorId: $admin->id,
                actorName: $admin->name,
                reason: trim($reason),
            );

            return $locked->fresh(['user']) ?? $locked;
        }, 3);

        $this->dispatchNotification($updated->user, 'kyc.failed', $updated, [
            'customer_name' => $updated->user->name,
            'verification_reference' => $updated->verification_reference,
            'reason' => $this->masking->redactText($reason) ?? 'Verification could not be approved.',
        ], 'rejected-'.now()->format('YmdHis'));

        return $updated;
    }

    public function requestReverification(Admin $admin, CustomerIdentityVerification $verification, string $reason): CustomerIdentityVerification
    {
        $updated = DB::transaction(function () use ($admin, $verification, $reason): CustomerIdentityVerification {
            $locked = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $prevStatus = $locked->status;

            $locked->forceFill([
                'reverification_required' => true,
                'reverification_reason' => mb_substr(trim($reason), 0, 255),
                'reviewed_by_admin_id' => $admin->id,
                'reviewed_at' => CarbonImmutable::now(),
            ])->save();

            CustomerKycEvent::record(
                verification: $locked,
                eventType: 'reverification_requested',
                previousStatus: $prevStatus,
                newStatus: $locked->status,
                actorType: 'admin',
                actorId: $admin->id,
                actorName: $admin->name,
                reason: trim($reason),
            );

            return $locked->fresh(['user']) ?? $locked;
        }, 3);

        $this->dispatchNotification($updated->user, 'kyc.reverification_requested', $updated, [
            'customer_name' => $updated->user->name,
            'verification_reference' => $updated->verification_reference,
            'reason' => $this->masking->redactText($reason) ?? 'Please re-verify your identity.',
        ], 'admin-reverify-'.now()->format('YmdHis'));

        return $updated;
    }

    public function revokeVerification(Admin $admin, CustomerIdentityVerification $verification, string $reason): CustomerIdentityVerification
    {
        $updated = DB::transaction(function () use ($admin, $verification, $reason): CustomerIdentityVerification {
            $locked = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $prevStatus = $locked->status;
            $now = CarbonImmutable::now();

            $locked->forceFill([
                'status' => CustomerKycStatus::Revoked,
                'revoked_at' => $now,
                'revoked_by_admin_id' => $admin->id,
                'revocation_reason' => trim($reason),
            ])->save();

            CustomerKycEvent::record(
                verification: $locked,
                eventType: 'verification_revoked',
                previousStatus: $prevStatus,
                newStatus: CustomerKycStatus::Revoked,
                actorType: 'admin',
                actorId: $admin->id,
                actorName: $admin->name,
                reason: trim($reason),
            );

            return $locked->fresh(['user']) ?? $locked;
        }, 3);

        $this->dispatchNotification($updated->user, 'kyc.revoked', $updated, [
            'customer_name' => $updated->user->name,
            'verification_reference' => $updated->verification_reference,
            'reason' => $this->masking->redactText($reason) ?? 'Verification has been revoked.',
        ], 'revoked-'.now()->format('YmdHis'));

        return $updated;
    }

    private function applyOutcome(
        CustomerIdentityVerification $verification,
        CustomerVerificationAttempt $attempt,
        VerificationOutcomeResult $outcome,
        string $source,
    ): void {
        $applied = DB::transaction(function () use ($verification, $attempt, $outcome, $source): bool {
            $lockedVerification = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $lockedAttempt = CustomerVerificationAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            return $this->applyLockedOutcome($lockedVerification, $lockedAttempt, $outcome, $source);
        }, 3);

        if ($applied) {
            $freshVerification = $verification->fresh(['user']);
            if ($freshVerification instanceof CustomerIdentityVerification) {
                $this->notifyOutcome($freshVerification->user, $freshVerification, $outcome->status->value, $attempt->attempt_reference);
            }
        }
    }

    private function applyLockedOutcome(
        CustomerIdentityVerification $verification,
        CustomerVerificationAttempt $attempt,
        VerificationOutcomeResult $outcome,
        string $source,
    ): bool {
        if ($attempt->status === CustomerKycStatus::Cancelled || $attempt->status === CustomerKycStatus::Verified) {
            return false;
        }

        $now = CarbonImmutable::now();
        $effectiveOutcome = $outcome;
        $user = $attempt->user()->first() ?? User::query()->findOrFail($attempt->user_id);

        if ($outcome->status === CustomerKycStatus::Verified) {
            if ($outcome->documentType !== null && $outcome->documentType !== $attempt->document_type) {
                $effectiveOutcome = new VerificationOutcomeResult(
                    status: CustomerKycStatus::Failed,
                    providerReference: $outcome->providerReference,
                    documentType: $outcome->documentType,
                    verifiedName: null,
                    rawOrPartialIdentifier: null,
                    issuerName: $outcome->issuerName,
                    evidenceReference: $outcome->evidenceReference,
                    sanitizedErrorCode: 'DOCUMENT_TYPE_MISMATCH',
                    sanitizedErrorMessage: 'Provider returned a different identity document than requested.',
                    sanitizedMetadata: $outcome->sanitizedMetadata,
                );
            } else {
                $nameMatch = $this->identityMatcher->match($user->name, $outcome->verifiedName);
                if (! $nameMatch['matched']) {
                    $effectiveOutcome = new VerificationOutcomeResult(
                        status: CustomerKycStatus::ManualReview,
                        providerReference: $outcome->providerReference,
                        documentType: $outcome->documentType ?? $attempt->document_type,
                        verifiedName: $outcome->verifiedName,
                        rawOrPartialIdentifier: $outcome->rawOrPartialIdentifier,
                        issuerName: $outcome->issuerName,
                        evidenceReference: $outcome->evidenceReference,
                        sanitizedErrorCode: 'IDENTITY_NAME_MISMATCH',
                        sanitizedErrorMessage: 'Verified document name differs materially from your profile name; queued for manual review.',
                        sanitizedMetadata: array_merge($outcome->sanitizedMetadata, [
                            'match_score' => $nameMatch['score'],
                            'match_reason' => $nameMatch['reason'],
                        ]),
                    );
                }
            }
        }

        $attempt->forceFill([
            'status' => $effectiveOutcome->status,
            'provider_session_id' => $effectiveOutcome->providerReference ?? $attempt->provider_session_id,
            'hosted_url_encrypted' => $effectiveOutcome->status->isTerminal() ? null : $attempt->hosted_url_encrypted,
            'completed_at' => $effectiveOutcome->status->isTerminal() ? $now : null,
            'sanitized_error_code' => $effectiveOutcome->sanitizedErrorCode,
            'sanitized_error_message' => $this->masking->redactText($effectiveOutcome->sanitizedErrorMessage),
        ])->save();

        $prevStatus = $verification->status;

        if ($effectiveOutcome->status === CustomerKycStatus::Verified) {
            $validityDays = max(30, (int) config('malon.customer_kyc.verification_validity_days', 365));
            $resolvedDocType = $effectiveOutcome->documentType ?? $attempt->document_type;
            $rawEvidenceRef = $effectiveOutcome->evidenceReference ?? $effectiveOutcome->providerReference ?? $attempt->attempt_reference;
            $evidenceRef = $this->masking->sanitizeEvidenceReference($rawEvidenceRef) ?? $attempt->attempt_reference;
            $identifierHash = $this->masking->hashIdentifier(
                $effectiveOutcome->rawOrPartialIdentifier,
                $resolvedDocType,
                $evidenceRef,
            );

            $verification->forceFill([
                'provider' => $attempt->provider,
                'verification_method' => $attempt->verification_method,
                'document_type' => $resolvedDocType,
                'status' => CustomerKycStatus::Verified,
                'provider_reference' => $effectiveOutcome->providerReference ?? $attempt->provider_session_id,
                'verified_name_encrypted' => $effectiveOutcome->verifiedName ?? $verification->verified_name_encrypted,
                'masked_identifier' => $this->masking->maskIdentifier($effectiveOutcome->rawOrPartialIdentifier, $resolvedDocType),
                'identifier_hash' => $identifierHash,
                'issuer_name' => $effectiveOutcome->issuerName ?? 'Issuer Verified',
                'evidence_reference' => $evidenceRef,
                'verified_at' => $effectiveOutcome->verifiedAt ?? $now,
                'expires_at' => $effectiveOutcome->expiresAt ?? $now->addDays($validityDays),
                'reverification_required' => false,
                'reverification_reason' => null,
                'revoked_at' => null,
                'revoked_by_admin_id' => null,
                'revocation_reason' => null,
                'last_sanitized_error_code' => null,
                'last_sanitized_error_message' => null,
            ])->save();

            // Non-blocking duplicate identity signal: never auto-reject, flag for trust review.
            if (is_string($identifierHash) && $identifierHash !== '') {
                $otherVerifiedExists = CustomerIdentityVerification::query()
                    ->where('identifier_hash', $identifierHash)
                    ->where('user_id', '!=', $verification->user_id)
                    ->where('status', CustomerKycStatus::Verified->value)
                    ->exists();

                if ($otherVerifiedExists) {
                    CustomerKycEvent::record(
                        verification: $verification,
                        eventType: 'duplicate_identity_signal',
                        previousStatus: CustomerKycStatus::Verified,
                        newStatus: CustomerKycStatus::Verified,
                        actorType: 'system',
                        reason: 'Correlated verification hash matched another verified customer account; flagged for review without blocking.',
                        metadata: ['attempt_reference' => $attempt->attempt_reference],
                        attemptId: $attempt->id,
                    );
                }
            }
        } elseif (! $verification->isCurrentlyValid()) {
            // Never overwrite an already-valid verification record with a failed/expired/mismatched attempt.
            $verification->forceFill([
                'status' => $effectiveOutcome->status,
                'last_sanitized_error_code' => $effectiveOutcome->sanitizedErrorCode,
                'last_sanitized_error_message' => $this->masking->redactText($effectiveOutcome->sanitizedErrorMessage),
            ])->save();
        }

        $auditMeta = ['attempt_reference' => $attempt->attempt_reference];
        foreach (['stage', 'document_fetch', 'match_score', 'match_reason'] as $allowedMetaKey) {
            if (array_key_exists($allowedMetaKey, $effectiveOutcome->sanitizedMetadata)) {
                $auditMeta[$allowedMetaKey] = $effectiveOutcome->sanitizedMetadata[$allowedMetaKey];
            }
        }

        CustomerKycEvent::record(
            verification: $verification,
            eventType: "outcome_{$effectiveOutcome->status->value}",
            previousStatus: $prevStatus,
            newStatus: $verification->status,
            actorType: $source,
            metadata: $auditMeta,
            attemptId: $attempt->id,
        );

        return true;
    }

    private function markAttemptFailure(
        CustomerVerificationAttempt $attempt,
        CustomerIdentityVerification $verification,
        string $errorCode,
        string $errorMessage,
    ): void {
        DB::transaction(function () use ($attempt, $verification, $errorCode, $errorMessage): void {
            $lockedAttempt = CustomerVerificationAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $lockedVerification = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $prev = $lockedVerification->status;
            $safeMessage = $this->masking->redactText($errorMessage);

            $lockedAttempt->forceFill([
                'status' => CustomerKycStatus::Failed,
                'completed_at' => CarbonImmutable::now(),
                'sanitized_error_code' => $errorCode,
                'sanitized_error_message' => $safeMessage,
            ])->save();

            if (! $lockedVerification->isCurrentlyValid()) {
                $lockedVerification->forceFill([
                    'status' => CustomerKycStatus::Failed,
                    'last_sanitized_error_code' => $errorCode,
                    'last_sanitized_error_message' => $safeMessage,
                ])->save();
            }

            CustomerKycEvent::record(
                verification: $lockedVerification,
                eventType: 'attempt_failed',
                previousStatus: $prev,
                newStatus: $lockedVerification->status,
                actorType: 'system',
                reason: $safeMessage,
                metadata: ['error_code' => $errorCode, 'attempt_reference' => $lockedAttempt->attempt_reference],
                attemptId: $lockedAttempt->id,
            );
        }, 3);
    }

    private function markAttemptExpired(
        CustomerVerificationAttempt $attempt,
        CustomerIdentityVerification $verification,
    ): void {
        DB::transaction(function () use ($attempt, $verification): void {
            $lockedAttempt = CustomerVerificationAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($lockedAttempt->status->isTerminal()) {
                return;
            }

            $lockedVerification = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $prev = $lockedVerification->status;

            $lockedAttempt->forceFill([
                'status' => CustomerKycStatus::Expired,
                'completed_at' => CarbonImmutable::now(),
                'sanitized_error_code' => 'SESSION_EXPIRED',
                'sanitized_error_message' => 'Verification session expired before completion.',
            ])->save();

            if (! $lockedVerification->isCurrentlyValid()) {
                $lockedVerification->forceFill([
                    'status' => CustomerKycStatus::Expired,
                ])->save();
            }

            CustomerKycEvent::record(
                verification: $lockedVerification,
                eventType: 'attempt_expired',
                previousStatus: $prev,
                newStatus: $lockedVerification->status,
                actorType: 'system',
                attemptId: $lockedAttempt->id,
            );
        }, 3);
    }

    private function lockOrCreateVerification(
        User $user,
        CustomerKycMethod $defaultMethod,
        CustomerKycDocumentType $defaultDoc,
    ): CustomerIdentityVerification {
        $existing = CustomerIdentityVerification::query()
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->first();

        if ($existing instanceof CustomerIdentityVerification) {
            return $existing;
        }

        $verification = new CustomerIdentityVerification;
        $verification->forceFill([
            'user_id' => $user->id,
            'verification_reference' => 'KYC-'.now()->format('Y').'-'.strtoupper(Str::random(8)),
            'provider' => 'disabled',
            'verification_method' => $defaultMethod,
            'document_type' => $defaultDoc,
            'status' => CustomerKycStatus::NotStarted,
        ]);

        try {
            $verification->save();

            return $verification;
        } catch (QueryException) {
            return CustomerIdentityVerification::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();
        }
    }

    private function recordConsent(
        User $user,
        CustomerVerificationAttempt $attempt,
        CustomerKycDocumentType $documentType,
        CustomerKycMethod $method,
        ?string $ipAddress,
        ?string $userAgent,
        CarbonImmutable $now,
    ): void {
        $consent = new CustomerKycConsent;
        $consent->forceFill([
            'user_id' => $user->id,
            'attempt_id' => $attempt->id,
            'purpose' => 'Accommodation booking identity verification & guest-host trust management',
            'consent_version' => (string) config('malon.customer_kyc.consent_version', '2026.1'),
            'privacy_notice_version' => (string) config('malon.customer_kyc.privacy_notice_version', '2026.1'),
            'document_type' => $documentType,
            'verification_method' => $method,
            'accepted' => true,
            'ip_address' => $ipAddress,
            'user_agent' => is_string($userAgent) ? mb_substr($userAgent, 0, 500) : null,
            'consented_at' => $now,
        ])->save();
    }

    private function notifyOutcome(User $user, CustomerIdentityVerification $verification, string $statusValue, string $seed): void
    {
        if ($statusValue === CustomerKycStatus::Verified->value) {
            $this->dispatchNotification($user, 'kyc.completed', $verification, [
                'customer_name' => $user->name,
                'verification_reference' => $verification->verification_reference,
                'document_type' => $verification->document_type?->label() ?? 'Identity Document',
            ], $seed);

            return;
        }

        if ($statusValue === CustomerKycStatus::Failed->value) {
            $this->dispatchNotification($user, 'kyc.failed', $verification, [
                'customer_name' => $user->name,
                'verification_reference' => $verification->verification_reference,
                'reason' => $verification->last_sanitized_error_message ?? 'Verification did not succeed.',
            ], $seed);
        }
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function dispatchNotification(
        User $user,
        string $eventType,
        CustomerIdentityVerification $verification,
        array $variables,
        string $seed,
    ): void {
        try {
            $variables['action_url'] ??= route('customer.kyc.index');

            $this->notifications->dispatch(
                eventType: $eventType,
                recipients: $user,
                variables: $variables,
                related: $verification,
                relatedReference: $verification->verification_reference,
                idempotencySeed: $seed,
            );
        } catch (Throwable) {
            // Notifications are non-blocking transactional side effects.
        }
    }

    private function generateAttemptReference(): string
    {
        return 'KYCA-'.now()->format('Ymd').'-'.strtoupper(Str::random(10));
    }
}
