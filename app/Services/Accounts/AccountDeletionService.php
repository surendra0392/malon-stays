<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Enums\AccountDeletionStatus;
use App\Enums\OwnerStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Enums\SubscriberStatus;
use App\Enums\SupportTicketStatus;
use App\Mail\MalonTransactionalMail;
use App\Models\AccountDeletionRequest;
use App\Models\CustomerIdentityVerification;
use App\Models\CustomerKycConsent;
use App\Models\CustomerProtectionCase;
use App\Models\CustomerReferralProfile;
use App\Models\CustomerVerificationAttempt;
use App\Models\CustomerWishlist;
use App\Models\MarketingSubscriber;
use App\Models\MobileDevice;
use App\Models\Owner;
use App\Models\PartnerSettlement;
use App\Models\Property;
use App\Models\PropertyReview;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\Auth\OtpService;
use App\Services\Kyc\CustomerKycOrchestrator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AccountDeletionService
{
    public function __construct(
        private readonly CustomerKycOrchestrator $kycOrchestrator,
    ) {}

    /**
     * Request customer account deletion. Returns a result that is either:
     *  - deleted: immediate hard delete (no history)
     *  - anonymized: PII redacted, financial records retained
     *  - deferred: active obligations block, durable request created
     */
    public function requestCustomerDeletion(User $user, string $source): AccountDeletionResult
    {
        $blockers = $this->activeCustomerBlockers($user);

        if ($blockers !== []) {
            $request = AccountDeletionRequest::create([
                'request_reference' => 'adr_'.Str::random(24),
                'account_type' => 'customer',
                'account_id' => $user->id,
                'requester_email' => $user->email,
                'source' => $source,
                'status' => AccountDeletionStatus::PendingObligations,
                'blocking_reasons' => $blockers,
                'requested_at' => CarbonImmutable::now(),
            ]);

            return new AccountDeletionResult(
                status: 'deferred',
                message: 'Account deletion is deferred until active obligations are resolved.',
                requestReference: $request->request_reference,
                blockers: $blockers,
                isTerminal: false,
            );
        }

        $result = $this->closeCustomer($user);

        AccountDeletionRequest::create([
            'request_reference' => $result->requestReference ?? 'adr_'.Str::random(24),
            'account_type' => 'customer',
            'account_id' => $user->id,
            'requester_email' => $user->email,
            'source' => $source,
            'status' => AccountDeletionStatus::Completed,
            'completed_at' => CarbonImmutable::now(),
        ]);

        return $result;
    }

    /**
     * Request partner/owner account deletion. Same semantics as customer.
     */
    public function requestOwnerDeletion(Owner $owner, string $source): AccountDeletionResult
    {
        $blockers = $this->activeOwnerBlockers($owner);

        if ($blockers !== []) {
            $request = AccountDeletionRequest::create([
                'request_reference' => 'adr_'.Str::random(24),
                'account_type' => 'partner',
                'account_id' => $owner->id,
                'requester_email' => $owner->email,
                'source' => $source,
                'status' => AccountDeletionStatus::PendingObligations,
                'blocking_reasons' => $blockers,
                'requested_at' => CarbonImmutable::now(),
            ]);

            return new AccountDeletionResult(
                status: 'deferred',
                message: 'Partner account deletion is deferred until active obligations are resolved.',
                requestReference: $request->request_reference,
                blockers: $blockers,
                isTerminal: false,
            );
        }

        $result = $this->closeOwner($owner);

        AccountDeletionRequest::create([
            'request_reference' => $result->requestReference ?? 'adr_'.Str::random(24),
            'account_type' => 'partner',
            'account_id' => $owner->id,
            'requester_email' => $owner->email,
            'source' => $source,
            'status' => AccountDeletionStatus::Completed,
            'completed_at' => CarbonImmutable::now(),
        ]);

        return $result;
    }

    /**
     * Create an external web deletion request (Google Play requirement).
     * Emails a signed verification link to the account's registered address.
     * Returns a generic result to avoid account enumeration.
     *
     * @return array{
     *     0: AccountDeletionResult,
     *     1: string|null, // plain verification token (for email URL)
     *     2: string|null, // request reference
     * }
     */
    public function requestWebDeletion(string $accountType, string $requesterEmail, string $source): array
    {
        $accountType = strtolower((string) $accountType);
        if (! in_array($accountType, ['customer', 'partner'], true)) {
            return [
                new AccountDeletionResult(
                    status: 'deferred',
                    message: 'If the account exists, a verification link has been sent to the registered email address.',
                    isTerminal: false,
                ),
                null,
                null,
            ];
        }

        $modelClass = $accountType === 'customer' ? User::class : Owner::class;
        $account = $modelClass::query()->where('email', $requesterEmail)->first();

        if (! $account instanceof User && ! $account instanceof Owner) {
            return [
                new AccountDeletionResult(
                    status: 'deferred',
                    message: 'If the account exists, a verification link has been sent to the registered email address.',
                    isTerminal: false,
                ),
                null,
                null,
            ];
        }

        if ($accountType === 'customer') {
            /** @var User $account */
            $blockers = $this->activeCustomerBlockers($account);
        } else {
            /** @var Owner $account */
            $blockers = $this->activeOwnerBlockers($account);
        }

        $plainToken = Str::random(48);
        $tokenHash = hash('sha256', $plainToken);

        $request = AccountDeletionRequest::create([
            'request_reference' => 'adr_'.Str::random(24),
            'account_type' => $accountType,
            'account_id' => $account->id,
            'requester_email' => $account->email,
            'source' => $source,
            'status' => AccountDeletionStatus::PendingVerification,
            'blocking_reasons' => $blockers,
            'verification_token_hash' => $tokenHash,
            'verification_expires_at' => CarbonImmutable::now()->addHours(24),
            'requested_at' => CarbonImmutable::now(),
        ]);

        // Send verification email to the account's registered address only.
        $verifyUrl = route('public.account-deletion.verify', [
            'reference' => $request->request_reference,
            'token' => $plainToken,
        ]);

        try {
            Mail::to($account->email)->send(new MalonTransactionalMail(
                mailSubject: 'Verify your MalonStays account deletion request',
                title: 'Verify Account Deletion',
                bodyText: 'You requested deletion of your MalonStays '.$accountType.' account. Click the link below to verify and proceed.',
                actionUrl: $verifyUrl,
                actionText: 'Verify Account Deletion',
                details: [
                    'account_type' => $accountType,
                    'request_reference' => $request->request_reference,
                ],
            ));
        } catch (\Throwable $e) {
            Log::warning('Account deletion verification email failed.', [
                'reference' => $request->request_reference,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            new AccountDeletionResult(
                status: 'deferred',
                message: 'If the account exists, a verification link has been sent to the registered email address.',
                isTerminal: false,
            ),
            $plainToken,
            $request->request_reference,
        ];
    }

    /**
     * Verify a web deletion token and process the request.
     */
    public function processWebVerification(string $requestReference, string $plainToken): AccountDeletionResult
    {
        $request = AccountDeletionRequest::query()
            ->where('request_reference', $requestReference)
            ->where('status', '!=', AccountDeletionStatus::Completed->value)
            ->where('status', '!=', AccountDeletionStatus::Expired->value)
            ->first();

        if (! $request instanceof AccountDeletionRequest) {
            return new AccountDeletionResult(
                status: 'deferred',
                message: 'The deletion link is invalid or has already been used.',
                isTerminal: false,
            );
        }

        if ($request->tokenExpired()) {
            $request->update(['status' => AccountDeletionStatus::Expired]);

            return new AccountDeletionResult(
                status: 'deferred',
                message: 'The deletion link has expired. Please request a new one.',
                isTerminal: false,
            );
        }

        $providedHash = hash('sha256', $plainToken);
        if (! hash_equals($request->verification_token_hash ?? '', $providedHash)) {
            return new AccountDeletionResult(
                status: 'deferred',
                message: 'The deletion link is invalid.',
                isTerminal: false,
            );
        }

        if ($request->account_type === 'customer') {
            $user = User::query()->find($request->account_id);
            if (! $user instanceof User) {
                return new AccountDeletionResult(
                    status: 'deferred',
                    message: 'Account not found.',
                    isTerminal: false,
                );
            }

            $blockers = $this->activeCustomerBlockers($user);
            if ($blockers !== []) {
                $request->update([
                    'status' => AccountDeletionStatus::PendingObligations,
                    'blocking_reasons' => $blockers,
                    'verified_at' => CarbonImmutable::now(),
                ]);

                return new AccountDeletionResult(
                    status: 'deferred',
                    message: 'Account deletion is deferred until active obligations are resolved.',
                    requestReference: $request->request_reference,
                    blockers: $blockers,
                    isTerminal: false,
                );
            }

            $result = $this->closeCustomer($user);

            $request->update([
                'status' => AccountDeletionStatus::Completed,
                'verified_at' => CarbonImmutable::now(),
                'completed_at' => CarbonImmutable::now(),
            ]);

            return $result;
        }

        $owner = Owner::query()->find($request->account_id);
        if (! $owner instanceof Owner) {
            return new AccountDeletionResult(
                status: 'deferred',
                message: 'Account not found.',
                isTerminal: false,
            );
        }

        $blockers = $this->activeOwnerBlockers($owner);
        if ($blockers !== []) {
            $request->update([
                'status' => AccountDeletionStatus::PendingObligations,
                'blocking_reasons' => $blockers,
                'verified_at' => CarbonImmutable::now(),
            ]);

            return new AccountDeletionResult(
                status: 'deferred',
                message: 'Partner account deletion is deferred until active obligations are resolved.',
                requestReference: $request->request_reference,
                blockers: $blockers,
                isTerminal: false,
            );
        }

        $result = $this->closeOwner($owner);

        $request->update([
            'status' => AccountDeletionStatus::Completed,
            'verified_at' => CarbonImmutable::now(),
            'completed_at' => CarbonImmutable::now(),
        ]);

        return $result;
    }

    /**
     * Re-evaluate pending-obligation requests and anonymize when blockers clear.
     */
    public function processPendingObligations(): int
    {
        $now = CarbonImmutable::now();

        $requests = AccountDeletionRequest::query()
            ->where('status', AccountDeletionStatus::PendingObligations)
            ->where(fn (Builder $query) => $query
                ->whereNull('verification_token_hash')->orWhereNotNull('verified_at'))
            ->get();

        $processed = 0;

        foreach ($requests as $request) {
            if ($request->account_type === 'customer') {
                $user = User::query()->find($request->account_id);
                if (! $user instanceof User) {
                    $request->update(['status' => AccountDeletionStatus::Completed]);
                    $processed++;

                    continue;
                }

                $blockers = $this->activeCustomerBlockers($user);
                if ($blockers === []) {
                    $result = $this->closeCustomer($user);
                    $request->update([
                        'status' => AccountDeletionStatus::Completed,
                        'completed_at' => $now,
                    ]);
                    $processed++;
                } else {
                    $request->update(['blocking_reasons' => $blockers]);
                }
            } else {
                $owner = Owner::query()->find($request->account_id);
                if (! $owner instanceof Owner) {
                    $request->update(['status' => AccountDeletionStatus::Completed]);
                    $processed++;

                    continue;
                }

                $blockers = $this->activeOwnerBlockers($owner);
                if ($blockers === []) {
                    $result = $this->closeOwner($owner);
                    $request->update([
                        'status' => AccountDeletionStatus::Completed,
                        'completed_at' => $now,
                    ]);
                    $processed++;
                } else {
                    $request->update(['blocking_reasons' => $blockers]);
                }
            }
        }

        return $processed;
    }

    /**
     * Expire stale pending-verification requests older than 24 hours.
     */
    public function expireStaleVerificationRequests(): int
    {
        $now = CarbonImmutable::now();

        return AccountDeletionRequest::query()
            ->whereIn('status', [AccountDeletionStatus::PendingVerification, AccountDeletionStatus::PendingObligations])
            ->whereNull('verified_at')
            ->whereNotNull('verification_expires_at')
            ->where('verification_expires_at', '<=', $now)
            ->update(['status' => AccountDeletionStatus::Expired]);
    }

    /**
     * Immediately close a customer account. Hard delete only when there is no
     * financial/transaction history; otherwise anonymize in place preserving
     * the row ID for FK and financial ledger integrity.
     */
    private function closeCustomer(User $user): AccountDeletionResult
    {
        return DB::transaction(function () use ($user): AccountDeletionResult {
            $user->setRawAttributes(User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            OtpService::invalidateAccountChallenges($user);

            return $this->customerHasHistory($user) ? $this->anonymizeCustomer($user) : $this->hardDeleteCustomer($user);
        });
    }

    private function customerHasHistory(User $user): bool
    {
        if ($user->reservations()->exists()) {
            return true;
        }
        if ($user->reviews()->exists()) {
            return true;
        }
        if (CustomerProtectionCase::query()->where('user_id', $user->id)->exists()) {
            return true;
        }
        if (SupportTicket::query()->where('user_id', $user->id)->exists()) {
            return true;
        }

        return false;
    }

    private function hardDeleteCustomer(User $user): AccountDeletionResult
    {
        $this->revokeCustomerDevicesAndTokens($user);
        DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        $this->withdrawCustomerMarketing($user);
        $this->purgeCustomerKyc($user);

        $user->tokens()->delete();
        $user->setRememberToken(null);
        $user->delete();

        return new AccountDeletionResult(
            status: 'deleted',
            message: 'Your customer account has been deleted.',
            isTerminal: true,
        );
    }

    private function anonymizeCustomer(User $user): AccountDeletionResult
    {
        $anonymizedEmail = 'deleted.'.$user->id.'@malonstays.invalid';

        $user->forceFill([
            'name' => 'Deleted Customer #'.$user->id,
            'email' => $anonymizedEmail,
            'phone' => null,
            'password' => Str::random(64),
            'email_verified_at' => null,
            'phone_verified_at' => null,
            'terms_accepted_at' => null,
            'remember_token' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'account_closed_at' => CarbonImmutable::now(),
        ])->save();

        $this->redactReservationContactFields($user->id);
        $this->redactPropertyReviews($user->id);
        $this->revokeCustomerDevicesAndTokens($user);
        DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        $this->withdrawCustomerMarketing($user);
        $this->purgeCustomerKyc($user);
        $this->deleteCustomerWishlists($user);
        $this->deleteCustomerReferralProfile($user);

        return new AccountDeletionResult(
            status: 'anonymized',
            message: 'Your customer account has been closed. Personal identifiers have been removed while financial and booking records are retained.',
            isTerminal: true,
        );
    }

    private function closeOwner(Owner $owner): AccountDeletionResult
    {
        return DB::transaction(function () use ($owner): AccountDeletionResult {
            $owner->setRawAttributes(Owner::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            OtpService::invalidateAccountChallenges($owner);

            return $this->ownerHasHistory($owner) ? $this->anonymizeOwner($owner) : $this->hardDeleteOwner($owner);
        });
    }

    private function ownerHasHistory(Owner $owner): bool
    {
        if ($owner->properties()->exists()) {
            return true;
        }
        if ($owner->settlements()->exists()) {
            return true;
        }
        if ($owner->commissionAgreements()->exists()) {
            return true;
        }
        if (SupportTicket::query()->where('owner_id', $owner->id)->exists()) {
            return true;
        }

        return false;
    }

    private function hardDeleteOwner(Owner $owner): AccountDeletionResult
    {
        $this->revokeOwnerDevicesAndTokens($owner);
        $this->withdrawOwnerMarketing($owner);

        $owner->tokens()->delete();
        $owner->setRememberToken(null);
        $owner->delete();

        return new AccountDeletionResult(
            status: 'deleted',
            message: 'Your partner account has been deleted.',
            isTerminal: true,
        );
    }

    private function anonymizeOwner(Owner $owner): AccountDeletionResult
    {
        $anonymizedEmail = 'deleted.'.$owner->id.'@malonstays.invalid';

        $owner->forceFill([
            'name' => 'Deleted Partner #'.$owner->id,
            'email' => $anonymizedEmail,
            'phone' => null,
            'phone_verified_at' => null,
            'password' => Str::random(64),
            'email_verified_at' => null,
            'remember_token' => null,
            'status' => OwnerStatus::Suspended,
            'account_closed_at' => CarbonImmutable::now(),
        ])->save();

        // Retain PAN/GSTIN/legal name for tax/settlement records; null bank and gateway details.
        $owner->financialProfile?->forceFill([
            'bank_beneficiary_name' => null,
            'bank_account_number_encrypted' => null,
            'bank_account_number_masked' => null,
            'bank_ifsc' => null,
            'bank_name' => null,
            'razorpay_account_id' => null,
            'linked_account_status' => 'closed',
            'cashfree_vendor_id' => null,
            'cashfree_vendor_status' => 'closed',
            'cashfree_vendor_metadata' => null,
        ])->save();

        $owner->businessProfile?->delete();

        $this->redactPropertyReviewsByOwner($owner->id);
        $this->revokeOwnerDevicesAndTokens($owner);
        $this->withdrawOwnerMarketing($owner);
        $this->deleteOwnerWishlists($owner);

        return new AccountDeletionResult(
            status: 'anonymized',
            message: 'Your partner account has been closed. Personal identifiers have been removed while tax and settlement records are retained.',
            isTerminal: true,
        );
    }

    /**
     * Active obligations that DEFER deletion (never indefinite rejection).
     * Historical completed records alone do NOT block.
     *
     * @return list<array<string, mixed>>
     */
    public function activeCustomerBlockers(User $user): array
    {
        $blockers = [];

        // Active/upcoming reservation consuming capacity.
        $activeReservation = $user->reservations()
            ->whereIn('status', [ReservationStatus::AwaitingPayment->value, ReservationStatus::Confirmed->value])
            ->where(function (Builder $q): void {
                $q->where('fulfillment_status', ReservationFulfillmentStatus::CheckedIn)
                    ->orWhereRaw('COALESCE(effective_checkout_date, checkout_date) >= ?', [now()->toDateString()]);
            })
            ->first();

        if ($activeReservation instanceof Reservation) {
            $blockers[] = [
                'code' => 'ACTIVE_RESERVATION',
                'label' => 'You have an active or upcoming reservation.',
                'resolution' => 'Complete or cancel the reservation before requesting account deletion.',
                'reference' => $activeReservation->booking_reference,
            ];
        }

        // Extension awaiting payment or requiring reconciliation.
        $activeExtension = ReservationExtension::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                ReservationExtensionStatus::AwaitingPayment->value,
                ReservationExtensionStatus::RequiresReconciliation->value,
            ])
            ->first();

        if ($activeExtension instanceof ReservationExtension) {
            $blockers[] = [
                'code' => 'ACTIVE_EXTENSION',
                'label' => 'You have a stay extension pending payment or under review.',
                'resolution' => 'Complete payment or cancel the extension before requesting account deletion.',
                'reference' => $activeExtension->extension_reference,
            ];
        }

        // Unresolved payments.
        $unresolvedPayment = ReservationPayment::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                PaymentStatus::Created->value,
                PaymentStatus::Pending->value,
                PaymentStatus::Authorized->value,
                PaymentStatus::RefundPending->value,
            ])
            ->first();

        if ($unresolvedPayment instanceof ReservationPayment) {
            $blockers[] = [
                'code' => 'UNRESOLVED_PAYMENT',
                'label' => 'You have an unresolved payment.',
                'resolution' => 'Resolve the payment before requesting account deletion.',
                'reference' => $unresolvedPayment->gateway_order_id,
            ];
        }

        // Unresolved refunds.
        $unresolvedRefund = ReservationRefund::query()
            ->where('reservation_id', '!=', null)
            ->whereHas('payment', function (Builder $q) use ($user): void {
                $q->where('user_id', $user->id);
            })
            ->whereIn('status', [
                RefundStatus::Requested->value,
                RefundStatus::Approved->value,
                RefundStatus::Pending->value,
                RefundStatus::Uncertain->value,
                RefundStatus::Processing->value,
            ])
            ->first();

        if ($unresolvedRefund instanceof ReservationRefund) {
            $blockers[] = [
                'code' => 'UNRESOLVED_REFUND',
                'label' => 'You have a refund in progress.',
                'resolution' => 'Wait for the refund to complete before requesting account deletion.',
                'reference' => $unresolvedRefund->id,
            ];
        }

        // Requires refund review.
        $reviewReservation = $user->reservations()
            ->where('requires_refund_review', true)
            ->first();

        if ($reviewReservation instanceof Reservation) {
            $blockers[] = [
                'code' => 'REFUND_REVIEW_REQUIRED',
                'label' => 'A reservation requires refund review.',
                'resolution' => 'Complete the refund review before requesting account deletion.',
                'reference' => $reviewReservation->booking_reference,
            ];
        }

        // Non-terminal protection case.
        $openCase = CustomerProtectionCase::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                'open', 'acknowledged', 'under_review', 'awaiting_customer',
                'awaiting_owner', 'relocation_offered', 'refund_review',
            ])
            ->first();

        if ($openCase instanceof CustomerProtectionCase) {
            $blockers[] = [
                'code' => 'OPEN_PROTECTION_CASE',
                'label' => 'You have an open customer protection case.',
                'resolution' => 'Resolve the protection case before requesting account deletion.',
                'reference' => $openCase->id,
            ];
        }

        // Non-terminal support ticket.
        $openTicket = SupportTicket::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                SupportTicketStatus::Open->value,
                SupportTicketStatus::InProgress->value,
                SupportTicketStatus::WaitingUser->value,
            ])
            ->first();

        if ($openTicket instanceof SupportTicket) {
            $blockers[] = [
                'code' => 'OPEN_SUPPORT_TICKET',
                'label' => 'You have an open support ticket.',
                'resolution' => 'Resolve the support ticket before requesting account deletion.',
                'reference' => $openTicket->id,
            ];
        }

        return $blockers;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function activeOwnerBlockers(Owner $owner): array
    {
        $blockers = [];

        // Active or temporarily-closed property (can still host bookings).
        $activeProperty = Property::query()
            ->where('owner_id', $owner->id)
            ->whereIn('status', [
                'active', 'temporarily_closed', 'draft',
            ])
            ->first();

        if ($activeProperty instanceof Property) {
            $blockers[] = [
                'code' => 'ACTIVE_PROPERTY',
                'label' => 'You have a property that is not archived.',
                'resolution' => 'Archive or transfer the property before requesting account deletion.',
                'reference' => $activeProperty->slug,
            ];
        }

        // Future/active bookings (including confirmed extensions and checked-in overstays) on owned properties.
        $futureBooking = Reservation::query()
            ->where('property_id', '!=', null)
            ->whereHas('property', function (Builder $q) use ($owner): void {
                $q->where('owner_id', $owner->id);
            })
            ->whereIn('status', [
                ReservationStatus::AwaitingPayment->value,
                ReservationStatus::Confirmed->value,
            ])
            ->where(function (Builder $q): void {
                $q->where('fulfillment_status', ReservationFulfillmentStatus::CheckedIn)
                    ->orWhereRaw('COALESCE(effective_checkout_date, checkout_date) >= ?', [now()->toDateString()]);
            })
            ->first();

        if ($futureBooking instanceof Reservation) {
            $blockers[] = [
                'code' => 'ACTIVE_BOOKING_ON_PROPERTY',
                'label' => 'A property you own has an active or upcoming booking.',
                'resolution' => 'Complete or cancel the booking before requesting account deletion.',
                'reference' => $futureBooking->booking_reference,
            ];
        }

        // Non-final settlement.
        $nonFinalSettlement = PartnerSettlement::query()
            ->where('owner_id', $owner->id)
            ->whereNotIn('status', ['settled', 'reversed', 'cancelled'])
            ->first();

        if ($nonFinalSettlement instanceof PartnerSettlement) {
            $blockers[] = [
                'code' => 'NON_FINAL_SETTLEMENT',
                'label' => 'You have a settlement that is not final.',
                'resolution' => 'Wait for the settlement to finalize before requesting account deletion.',
                'reference' => $nonFinalSettlement->id,
            ];
        }

        // Provider transfers pending/uncertain.
        $pendingTransfer = ProviderTransfer::query()
            ->whereHas('settlement', function (Builder $q) use ($owner): void {
                $q->where('owner_id', $owner->id);
            })
            ->whereIn('status', [
                ProviderTransferStatus::Pending->value,
                ProviderTransferStatus::Uncertain->value,
            ])
            ->first();

        if ($pendingTransfer instanceof ProviderTransfer) {
            $blockers[] = [
                'code' => 'PENDING_PROVIDER_TRANSFER',
                'label' => 'You have a provider transfer in progress.',
                'resolution' => 'Wait for the provider transfer to complete before requesting account deletion.',
                'reference' => $pendingTransfer->transfer_reference,
            ];
        }

        // Non-terminal partner support ticket.
        $openTicket = SupportTicket::query()
            ->where('owner_id', $owner->id)
            ->whereIn('status', [
                SupportTicketStatus::Open->value,
                SupportTicketStatus::InProgress->value,
                SupportTicketStatus::WaitingUser->value,
            ])
            ->first();

        if ($openTicket instanceof SupportTicket) {
            $blockers[] = [
                'code' => 'OPEN_SUPPORT_TICKET',
                'label' => 'You have an open support ticket.',
                'resolution' => 'Resolve the support ticket before requesting account deletion.',
                'reference' => $openTicket->id,
            ];
        }

        return $blockers;
    }

    private function revokeCustomerDevicesAndTokens(User $user): void
    {
        MobileDevice::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->update([
                'is_active' => false,
                'revoked_at' => CarbonImmutable::now(),
                'push_token' => null,
                'push_token_hash' => null,
            ]);

        WebPushSubscription::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->update([
                'is_active' => false,
                'revoked_at' => CarbonImmutable::now(),
            ]);

        $user->tokens()->delete();
    }

    private function revokeOwnerDevicesAndTokens(Owner $owner): void
    {
        MobileDevice::query()
            ->where('notifiable_type', $owner->getMorphClass())
            ->where('notifiable_id', $owner->id)
            ->update([
                'is_active' => false,
                'revoked_at' => CarbonImmutable::now(),
                'push_token' => null,
                'push_token_hash' => null,
            ]);

        WebPushSubscription::query()
            ->where('notifiable_type', $owner->getMorphClass())
            ->where('notifiable_id', $owner->id)
            ->update([
                'is_active' => false,
                'revoked_at' => CarbonImmutable::now(),
            ]);

        $owner->tokens()->delete();
    }

    private function withdrawCustomerMarketing(User $user): void
    {
        $subscriber = MarketingSubscriber::query()->where('email', $user->email)->first();
        if ($subscriber instanceof MarketingSubscriber) {
            $subscriber->update([
                'status' => SubscriberStatus::Unsubscribed,
                'unsubscribed_at' => CarbonImmutable::now(),
                'name' => null,
                'ip_address' => null,
                'user_agent' => null,
            ]);
        }
    }

    private function withdrawOwnerMarketing(Owner $owner): void
    {
        $subscriber = MarketingSubscriber::query()->where('email', $owner->email)->first();
        if ($subscriber instanceof MarketingSubscriber) {
            $subscriber->update([
                'status' => SubscriberStatus::Unsubscribed,
                'unsubscribed_at' => CarbonImmutable::now(),
                'name' => null,
                'ip_address' => null,
                'user_agent' => null,
            ]);
        }
    }

    private function purgeCustomerKyc(User $user): void
    {
        $this->kycOrchestrator->handleAccountDeletion($user);

        // Purge remaining KYC identity PII not covered by the orchestrator.
        CustomerIdentityVerification::query()
            ->where('user_id', $user->id)
            ->delete();

        CustomerVerificationAttempt::query()
            ->where('user_id', $user->id)
            ->delete();

        CustomerKycConsent::query()
            ->where('user_id', $user->id)
            ->delete();
    }

    private function redactReservationContactFields(int $userId): void
    {
        Reservation::query()
            ->where('user_id', $userId)
            ->update([
                'contact_name' => 'Deleted Customer',
                'contact_email' => 'deleted@example.invalid',
                'contact_phone' => '0000000000',
            ]);
    }

    private function redactPropertyReviews(int $userId): void
    {
        PropertyReview::query()
            ->where('user_id', $userId)
            ->update([
                'customer_display_name' => 'Deleted Customer',
            ]);
    }

    private function redactPropertyReviewsByOwner(int $ownerId): void
    {
        PropertyReview::query()
            ->where('owner_id', $ownerId)
            ->update([
                'customer_display_name' => 'Deleted Partner',
            ]);
    }

    private function deleteCustomerWishlists(User $user): void
    {
        CustomerWishlist::query()->where('user_id', $user->id)->delete();
    }

    private function deleteCustomerReferralProfile(User $user): void
    {
        CustomerReferralProfile::query()->where('user_id', $user->id)->delete();
    }

    private function deleteOwnerWishlists(Owner $owner): void
    {
        CustomerWishlist::query()->where('owner_id', $owner->id)->delete();
    }
}
