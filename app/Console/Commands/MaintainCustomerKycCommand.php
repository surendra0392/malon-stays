<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CustomerKycStatus;
use App\Models\CustomerIdentityVerification;
use App\Models\CustomerKycConsent;
use App\Models\CustomerKycEvent;
use App\Models\CustomerKycWebhookEvent;
use App\Models\CustomerVerificationAttempt;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MaintainCustomerKycCommand extends Command
{
    protected $signature = 'malon:kyc:maintain';

    protected $description = 'Expire overdue KYC attempts, expire past-validity verifications, and purge stale webhook/session artifacts per retention policy.';

    public function handle(): int
    {
        $now = CarbonImmutable::now();

        $expiredAttempts = 0;
        CustomerVerificationAttempt::query()
            ->whereIn('status', [
                CustomerKycStatus::Initiated->value,
                CustomerKycStatus::InProgress->value,
                CustomerKycStatus::PendingVerification->value,
            ])
            ->where('expires_at', '<=', $now)
            ->chunkById(100, function ($attempts) use (&$expiredAttempts, $now): void {
                foreach ($attempts as $attempt) {
                    DB::transaction(function () use ($attempt, &$expiredAttempts, $now): void {
                        $locked = CustomerVerificationAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();
                        if (! $locked instanceof CustomerVerificationAttempt || $locked->status->isTerminal()) {
                            return;
                        }

                        $locked->forceFill([
                            'status' => CustomerKycStatus::Expired,
                            'completed_at' => $now,
                            'hosted_url_encrypted' => null,
                            'sanitized_error_code' => 'SESSION_EXPIRED',
                            'sanitized_error_message' => 'Verification session expired.',
                        ])->save();

                        $verification = CustomerIdentityVerification::query()->whereKey($locked->verification_id)->lockForUpdate()->first();
                        if ($verification instanceof CustomerIdentityVerification && ! $verification->isCurrentlyValid()) {
                            $prev = $verification->status;
                            $verification->forceFill([
                                'status' => CustomerKycStatus::Expired,
                            ])->save();

                            CustomerKycEvent::record(
                                verification: $verification,
                                eventType: 'attempt_expired_by_scheduler',
                                previousStatus: $prev,
                                newStatus: CustomerKycStatus::Expired,
                                actorType: 'system',
                                attemptId: $locked->id,
                            );
                        }

                        $expiredAttempts++;
                    }, 3);
                }
            });

        $expiredVerifications = 0;
        CustomerIdentityVerification::query()
            ->where('status', CustomerKycStatus::Verified->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->chunkById(100, function ($verifications) use (&$expiredVerifications): void {
                foreach ($verifications as $verification) {
                    DB::transaction(function () use ($verification, &$expiredVerifications): void {
                        $locked = CustomerIdentityVerification::query()->whereKey($verification->id)->lockForUpdate()->first();
                        if (! $locked instanceof CustomerIdentityVerification || $locked->status !== CustomerKycStatus::Verified) {
                            return;
                        }

                        $locked->forceFill([
                            'status' => CustomerKycStatus::Expired,
                        ])->save();

                        CustomerKycEvent::record(
                            verification: $locked,
                            eventType: 'verification_expired_by_scheduler',
                            previousStatus: CustomerKycStatus::Verified,
                            newStatus: CustomerKycStatus::Expired,
                            actorType: 'system',
                        );

                        $expiredVerifications++;
                    }, 3);
                }
            });

        $retentionDays = max(30, (int) config('malon.customer_kyc.retention_days', 365));
        $cutoff = $now->subDays($retentionDays);

        $clearedAttempts = CustomerVerificationAttempt::query()
            ->whereNotNull('completed_at')
            ->where('completed_at', '<=', $now->subDay())
            ->where(function ($q): void {
                $q->whereNotNull('hosted_url_encrypted')
                    ->orWhereNotNull('callback_state_hash')
                    ->orWhereNotNull('return_url');
            })
            ->update([
                'hosted_url_encrypted' => null,
                'callback_state_hash' => null,
                'return_url' => null,
            ]);

        $scrubbedVerifications = CustomerIdentityVerification::query()
            ->whereIn('status', [
                CustomerKycStatus::Expired->value,
                CustomerKycStatus::Revoked->value,
                CustomerKycStatus::Failed->value,
                CustomerKycStatus::Cancelled->value,
            ])
            ->where('updated_at', '<=', $cutoff)
            ->where(function ($q): void {
                $q->whereNotNull('verified_name_encrypted')
                    ->orWhereNotNull('masked_identifier')
                    ->orWhereNotNull('identifier_hash')
                    ->orWhereNotNull('evidence_reference')
                    ->orWhereNotNull('manual_review_notes');
            })
            ->update([
                'verified_name_encrypted' => null,
                'masked_identifier' => null,
                'identifier_hash' => null,
                'evidence_reference' => null,
                'provider_reference' => null,
                'manual_review_notes' => null,
            ]);

        $scrubbedConsents = CustomerKycConsent::query()
            ->where('consented_at', '<=', $cutoff)
            ->where(function ($q): void {
                $q->whereNotNull('ip_address')
                    ->orWhereNotNull('user_agent');
            })
            ->where(function ($q): void {
                $q->whereNotNull('withdrawn_at')
                    ->orWhereIn('user_id', CustomerIdentityVerification::query()
                        ->select('user_id')
                        ->whereIn('status', [
                            CustomerKycStatus::Expired->value,
                            CustomerKycStatus::Revoked->value,
                            CustomerKycStatus::Failed->value,
                            CustomerKycStatus::Cancelled->value,
                        ]));
            })
            ->update([
                'ip_address' => null,
                'user_agent' => null,
            ]);

        $prunedWebhooks = CustomerKycWebhookEvent::query()
            ->where('created_at', '<=', $cutoff)
            ->delete();

        $this->info("KYC maintenance completed: expired_attempts={$expiredAttempts}, expired_verifications={$expiredVerifications}, cleared_attempts={$clearedAttempts}, scrubbed_verifications={$scrubbedVerifications}, scrubbed_consents={$scrubbedConsents}, pruned_webhooks={$prunedWebhooks}.");

        return self::SUCCESS;
    }
}
