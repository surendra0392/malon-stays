<?php

declare(strict_types=1);

namespace App\Services\Kyc;

use App\Enums\CustomerKycStatus;
use App\Models\CustomerIdentityVerification;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Kyc\Exceptions\CustomerKycRequiredException;
use Carbon\CarbonImmutable;

class CustomerKycEligibilityService
{
    public function __construct(
        private readonly IdentityVerificationProviderManager $providers,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('malon.customer_kyc.enabled', false);
    }

    public function isRequiredForBooking(): bool
    {
        return $this->isEnabled() && (bool) config('malon.customer_kyc.required_for_booking', false);
    }

    public function effectiveStatus(User $user): CustomerKycStatus
    {
        $verification = $this->resolveVerification($user);
        if (! $verification instanceof CustomerIdentityVerification) {
            return CustomerKycStatus::NotStarted;
        }

        if ($verification->status === CustomerKycStatus::Verified) {
            if ($verification->revoked_at !== null) {
                return CustomerKycStatus::Revoked;
            }

            if ($verification->reverification_required) {
                return CustomerKycStatus::PendingVerification;
            }

            if ($verification->expires_at !== null && $verification->expires_at->isPast()) {
                return CustomerKycStatus::Expired;
            }
        }

        return $verification->status;
    }

    public function canSubmitNewReservation(User $user): bool
    {
        if (! $this->isRequiredForBooking()) {
            return true;
        }

        $verification = $this->resolveVerification($user);

        return $verification instanceof CustomerIdentityVerification && $verification->isCurrentlyValid();
    }

    public function assertEligibleForNewReservation(User $user, ?string $returnUrl = null): void
    {
        if ($this->canSubmitNewReservation($user)) {
            return;
        }

        $this->throwRequiredForStatus($this->effectiveStatus($user), $returnUrl);
    }

    /**
     * Authoritative transaction-locked check inside DB::transaction() to prevent
     * verification revocation or expiry race conditions during booking submission.
     */
    public function assertEligibleForNewReservationLocked(User $user, ?string $returnUrl = null): void
    {
        if (! $this->isRequiredForBooking()) {
            return;
        }

        $verification = CustomerIdentityVerification::query()
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->first();
        $user->setRelation('identityVerification', $verification);

        if ($verification instanceof CustomerIdentityVerification && $verification->isCurrentlyValid()) {
            return;
        }

        $this->throwRequiredForStatus($this->effectiveStatus($user), $returnUrl);
    }

    public function canInitiatePaymentForReservation(User $user, Reservation $reservation): bool
    {
        if (! $this->isRequiredForBooking()) {
            return true;
        }

        if ($this->isLegacyPreEnforcementReservation($reservation)) {
            return true;
        }

        return $this->canSubmitNewReservation($user);
    }

    public function assertEligibleForPaymentInitiation(User $user, Reservation $reservation): void
    {
        if ($this->canInitiatePaymentForReservation($user, $reservation)) {
            return;
        }

        $this->throwRequiredForStatus($this->effectiveStatus($user), "/reservations/{$reservation->booking_reference}");
    }

    /**
     * Authoritative transaction-locked payment eligibility guard inside DB::transaction().
     */
    public function assertEligibleForPaymentInitiationLocked(User $user, Reservation $reservation): void
    {
        if (! $this->isRequiredForBooking()) {
            return;
        }

        if ($this->isLegacyPreEnforcementReservation($reservation)) {
            return;
        }

        $this->assertEligibleForNewReservationLocked($user, "/reservations/{$reservation->booking_reference}");
    }

    private function throwRequiredForStatus(CustomerKycStatus $status, ?string $returnUrl): never
    {
        $actionUrl = '/customer/kyc';
        $safeReturn = $this->validateSafeReturnUrl($returnUrl);
        if ($safeReturn !== null) {
            $actionUrl .= '?return_url='.urlencode($safeReturn);
        }

        $message = match ($status) {
            CustomerKycStatus::Revoked => 'Your previous identity verification was revoked. Please complete identity verification before making a new reservation.',
            CustomerKycStatus::Expired => 'Your identity verification has expired. Please renew verification before making a new reservation.',
            CustomerKycStatus::ManualReview => 'Your identity verification is awaiting manual review. Please check verification status before booking.',
            CustomerKycStatus::PendingVerification, CustomerKycStatus::InProgress, CustomerKycStatus::Initiated => 'Your identity verification is still pending completion. Please finish verification before making a new reservation.',
            CustomerKycStatus::Failed => 'Identity verification could not be completed. Please retry verification or choose an alternative method before booking.',
            default => 'Identity verification is required before making a new reservation.',
        };

        throw new CustomerKycRequiredException(
            message: $message,
            kycStatus: $status,
            actionUrl: $actionUrl,
        );
    }

    public function isLegacyPreEnforcementReservation(Reservation $reservation): bool
    {
        if (! (bool) config('malon.customer_kyc.legacy_reservation_grace_enabled', true)) {
            return false;
        }

        $effectiveAt = config('malon.customer_kyc.enforcement_effective_at');
        if (! is_string($effectiveAt) || trim($effectiveAt) === '') {
            return false;
        }

        if ($reservation->created_at === null) {
            return false;
        }

        $cutoff = CarbonImmutable::parse($effectiveAt);

        return $reservation->created_at->lt($cutoff);
    }

    /**
     * Customer-facing minimized KYC state summary.
     *
     * @return array<string, mixed>
     */
    public function customerSummary(User $user): array
    {
        $verification = $this->resolveVerification($user);
        $status = $this->effectiveStatus($user);

        return [
            'kyc_enabled' => $this->isEnabled(),
            'kyc_required_for_booking' => $this->isRequiredForBooking(),
            'provider_available' => $this->providers->isDigitalProviderAvailable(),
            'status' => $status->value,
            'status_label' => $status->label(),
            'status_semantic' => $status->semantic(),
            'is_verified' => $status === CustomerKycStatus::Verified,
            'can_book' => $this->canSubmitNewReservation($user),
            'document_type' => $verification?->document_type?->value,
            'document_type_label' => $verification?->document_type?->label(),
            'verification_method' => $verification?->verification_method->value,
            'verification_method_label' => $verification?->verification_method->label(),
            'is_issuer_backed' => $verification?->verification_method->isIssuerBacked() ?? false,
            'masked_identifier' => $verification?->masked_identifier,
            'verified_at' => $verification?->verified_at?->toISOString(),
            'expires_at' => $verification?->expires_at?->toISOString(),
            'reverification_required' => $verification?->reverification_required === true,
            'reverification_reason' => $verification?->reverification_reason,
            'revoked_at' => $verification?->revoked_at?->toISOString(),
            'revocation_reason' => $verification?->revocation_reason,
            'last_error_code' => $verification?->last_sanitized_error_code,
            'last_error_message' => $verification?->last_sanitized_error_message,
            'consent_version' => (string) config('malon.customer_kyc.consent_version', '2026.1'),
            'privacy_notice_version' => (string) config('malon.customer_kyc.privacy_notice_version', '2026.1'),
        ];
    }

    /**
     * Strictly minimized owner-facing KYC visibility for authorized reservation management.
     * Never exposes document numbers, masked IDs, addresses, DOB, provider payloads, or biometrics.
     *
     * @return array<string, mixed>
     */
    public function ownerSummary(User $user): array
    {
        $status = $this->effectiveStatus($user);
        $verification = $this->resolveVerification($user);
        $isVerified = $status === CustomerKycStatus::Verified;

        return [
            'status' => $status->value,
            'status_label' => $isVerified ? 'Primary Guest Identity Verified' : 'Identity Verification Pending',
            'status_semantic' => $isVerified ? 'verified' : 'neutral',
            'is_verified' => $isVerified,
            'verified_at' => $isVerified ? $verification?->verified_at?->toISOString() : null,
            'verification_scope_note' => 'Applies only to the primary booking customer account. Accompanying guests remain subject to property check-in ID requirements.',
        ];
    }

    public function validateSafeReturnUrl(?string $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > 480) {
            return null;
        }

        if (! str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//') || str_contains($trimmed, '\\')) {
            return null;
        }

        return $trimmed;
    }

    private function resolveVerification(User $user): ?CustomerIdentityVerification
    {
        if ($user->relationLoaded('identityVerification')) {
            /** @var CustomerIdentityVerification|null $loaded */
            $loaded = $user->getRelation('identityVerification');

            return $loaded;
        }

        return $user->identityVerification()->first();
    }
}
