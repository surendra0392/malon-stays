<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Kyc;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Enums\CustomerKycStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kyc\AdminApproveManualKycRequest;
use App\Http\Requests\Kyc\AdminKycDecisionRequest;
use App\Models\Admin;
use App\Models\CustomerIdentityVerification;
use App\Models\CustomerVerificationAttempt;
use App\Models\User;
use App\Services\Kyc\CustomerKycOrchestrator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminCustomerKycController extends Controller
{
    public function index(Request $request): Response
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 401);
        abort_unless($admin->hasPermission('customer_kyc.view'), 403);

        $search = trim((string) $request->query('search', ''));
        $statusFilter = trim((string) $request->query('status', ''));
        $providerFilter = trim((string) $request->query('provider', ''));
        $documentFilter = trim((string) $request->query('document_type', ''));
        $fromFilter = trim((string) $request->query('from', ''));
        $toFilter = trim((string) $request->query('to', ''));

        $query = CustomerIdentityVerification::query()
            ->with(['user'])
            ->latest('id');

        if ($statusFilter !== '' && CustomerKycStatus::tryFrom($statusFilter) !== null) {
            $query->where('status', $statusFilter);
        }

        if ($providerFilter !== '') {
            $query->where('provider', $providerFilter);
        }

        if ($documentFilter !== '' && CustomerKycDocumentType::tryFrom($documentFilter) !== null) {
            $query->where('document_type', $documentFilter);
        }

        if ($fromFilter !== '') {
            $query->whereDate('created_at', '>=', $fromFilter);
        }

        if ($toFilter !== '') {
            $query->whereDate('created_at', '<=', $toFilter);
        }

        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('verification_reference', 'like', "%{$search}%")
                    ->orWhere('masked_identifier', 'like', "%{$search}%")
                    ->orWhereHas('user', static function (Builder $uq) use ($search): void {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        $verifications = $query->paginate(15)->withQueryString()->through(static function (CustomerIdentityVerification $v): array {
            return [
                'id' => $v->id,
                'verification_reference' => $v->verification_reference,
                'customer_id' => $v->user_id,
                'customer_name' => $v->user->name,
                'customer_email' => $v->user->email,
                'provider' => $v->provider,
                'verification_method' => $v->verification_method->value,
                'verification_method_label' => $v->verification_method->label(),
                'document_type' => $v->document_type?->value,
                'document_type_label' => $v->document_type?->label(),
                'status' => $v->status->value,
                'status_label' => $v->status->label(),
                'status_semantic' => $v->status->semantic(),
                'masked_identifier' => $v->masked_identifier,
                'reverification_required' => (bool) $v->reverification_required,
                'verified_at' => $v->verified_at?->toISOString(),
                'expires_at' => $v->expires_at?->toISOString(),
                'revoked_at' => $v->revoked_at?->toISOString(),
                'last_error_code' => $v->last_sanitized_error_code,
                'updated_at' => $v->updated_at?->toISOString(),
            ];
        });

        $totalCustomers = User::query()->count();
        $verifiedCount = CustomerIdentityVerification::query()
            ->where('status', CustomerKycStatus::Verified->value)
            ->where('reverification_required', false)
            ->where(static function (Builder $q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', CarbonImmutable::now());
            })
            ->count();
        $pendingCount = CustomerIdentityVerification::query()
            ->whereIn('status', [
                CustomerKycStatus::Initiated->value,
                CustomerKycStatus::InProgress->value,
                CustomerKycStatus::PendingVerification->value,
            ])->count();
        $manualReviewCount = CustomerIdentityVerification::query()
            ->where('status', CustomerKycStatus::ManualReview->value)
            ->count();
        $revokedCount = CustomerIdentityVerification::query()
            ->where('status', CustomerKycStatus::Revoked->value)
            ->count();
        $failedAttemptsCount = CustomerVerificationAttempt::query()
            ->where('status', CustomerKycStatus::Failed->value)
            ->count();
        $totalAttemptsCount = CustomerVerificationAttempt::query()->count();
        $completedAttemptsCount = CustomerVerificationAttempt::query()
            ->where('status', CustomerKycStatus::Verified->value)
            ->whereNotNull('completed_at')
            ->count();
        $providerErrorCount = CustomerVerificationAttempt::query()
            ->where('sanitized_error_code', 'PROVIDER_UNAVAILABLE')
            ->count();

        $avgDurationSeconds = null;
        $completedDurations = CustomerVerificationAttempt::query()
            ->where('status', CustomerKycStatus::Verified->value)
            ->whereNotNull('completed_at')
            ->limit(200)
            ->get(['initiated_at', 'completed_at']);
        if ($completedDurations->isNotEmpty()) {
            $avgDurationSeconds = (int) round(
                $completedDurations->avg(static fn ($a): int => max(0, (int) $a->initiated_at->diffInSeconds($a->completed_at))) ?? 0
            );
        }

        $completionRatePct = $totalAttemptsCount > 0
            ? round(($completedAttemptsCount / $totalAttemptsCount) * 100, 1)
            : 0.0;
        $providerErrorRatePct = $totalAttemptsCount > 0
            ? round(($providerErrorCount / $totalAttemptsCount) * 100, 1)
            : 0.0;

        return Inertia::render('admin/kyc/index', [
            'verifications' => $verifications,
            'metrics' => [
                'total_customers' => $totalCustomers,
                'verified_customers' => $verifiedCount,
                'unverified_customers' => max(0, $totalCustomers - $verifiedCount),
                'pending_verification' => $pendingCount,
                'failed_attempts' => $failedAttemptsCount,
                'manual_review_cases' => $manualReviewCount,
                'revoked_verifications' => $revokedCount,
                'completion_rate_pct' => $completionRatePct,
                'provider_error_rate_pct' => $providerErrorRatePct,
                'avg_duration_seconds' => $avgDurationSeconds,
            ],
            'filters' => [
                'search' => $search,
                'status' => $statusFilter,
                'provider' => $providerFilter,
                'document_type' => $documentFilter,
                'from' => $fromFilter,
                'to' => $toFilter,
            ],
            'statusOptions' => array_map(
                static fn (CustomerKycStatus $s): array => ['value' => $s->value, 'label' => $s->label()],
                CustomerKycStatus::cases(),
            ),
            'documentOptions' => array_map(
                static fn (CustomerKycDocumentType $d): array => ['value' => $d->value, 'label' => $d->label()],
                CustomerKycDocumentType::cases(),
            ),
            'methodOptions' => array_map(
                static fn (CustomerKycMethod $m): array => ['value' => $m->value, 'label' => $m->label()],
                CustomerKycMethod::cases(),
            ),
            'capabilities' => [
                'canReview' => $admin->hasPermission('customer_kyc.review'),
                'canRevoke' => $admin->hasPermission('customer_kyc.revoke'),
            ],
        ]);
    }

    public function show(Request $request, CustomerIdentityVerification $verification): Response
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 401);
        abort_unless($admin->hasPermission('customer_kyc.view'), 403);

        $verification->loadMissing([
            'user',
            'reviewedByAdmin',
            'revokedByAdmin',
            'attempts',
            'events',
        ]);

        $consents = $verification->user
            ->kycConsents()
            ->limit(15)
            ->get()
            ->map(static fn ($c): array => [
                'id' => $c->id,
                'purpose' => $c->purpose,
                'consent_version' => $c->consent_version,
                'privacy_notice_version' => $c->privacy_notice_version,
                'document_type' => $c->document_type->label(),
                'verification_method' => $c->verification_method->label(),
                'consented_at' => $c->consented_at->toISOString(),
                'withdrawn_at' => $c->withdrawn_at?->toISOString(),
                'withdrawal_reason' => $c->withdrawal_reason,
            ])
            ->all();

        return Inertia::render('admin/kyc/show', [
            'verification' => [
                'id' => $verification->id,
                'verification_reference' => $verification->verification_reference,
                'customer_id' => $verification->user_id,
                'customer_name' => $verification->user->name,
                'customer_email' => $verification->user->email,
                'customer_phone' => $verification->user->phone,
                'verified_name' => $verification->verified_name_encrypted,
                'provider' => $verification->provider,
                'verification_method' => $verification->verification_method->value,
                'verification_method_label' => $verification->verification_method->label(),
                'is_issuer_backed' => $verification->verification_method->isIssuerBacked(),
                'document_type' => $verification->document_type?->value,
                'document_type_label' => $verification->document_type?->label(),
                'status' => $verification->status->value,
                'status_label' => $verification->status->label(),
                'status_semantic' => $verification->status->semantic(),
                'masked_identifier' => $verification->masked_identifier,
                'issuer_name' => $verification->issuer_name,
                'evidence_reference' => $verification->evidence_reference,
                'verified_at' => $verification->verified_at?->toISOString(),
                'expires_at' => $verification->expires_at?->toISOString(),
                'reverification_required' => (bool) $verification->reverification_required,
                'reverification_reason' => $verification->reverification_reason,
                'revoked_at' => $verification->revoked_at?->toISOString(),
                'revocation_reason' => $verification->revocation_reason,
                'revoked_by_name' => $verification->revokedByAdmin?->name,
                'reviewed_at' => $verification->reviewed_at?->toISOString(),
                'reviewed_by_name' => $verification->reviewedByAdmin?->name,
                'manual_review_notes' => $verification->manual_review_notes,
                'last_error_code' => $verification->last_sanitized_error_code,
                'last_error_message' => $verification->last_sanitized_error_message,
                'created_at' => $verification->created_at?->toISOString(),
                'updated_at' => $verification->updated_at?->toISOString(),
            ],
            'attempts' => $verification->attempts->map(static fn (CustomerVerificationAttempt $a): array => [
                'attempt_reference' => $a->attempt_reference,
                'provider' => $a->provider,
                'verification_method_label' => $a->verification_method->label(),
                'document_type_label' => $a->document_type->label(),
                'status' => $a->status->value,
                'status_label' => $a->status->label(),
                'status_semantic' => $a->status->semantic(),
                'sanitized_error_code' => $a->sanitized_error_code,
                'sanitized_error_message' => $a->sanitized_error_message,
                'initiated_at' => $a->initiated_at->toISOString(),
                'completed_at' => $a->completed_at?->toISOString(),
                'expires_at' => $a->expires_at->toISOString(),
            ])->all(),
            'consents' => $consents,
            'events' => $verification->events->map(static fn ($e): array => [
                'id' => $e->id,
                'event_type' => $e->event_type,
                'previous_status' => $e->previous_status,
                'new_status' => $e->new_status,
                'actor_type' => $e->actor_type,
                'actor_name' => $e->actor_name,
                'reason' => $e->reason,
                'created_at' => $e->created_at->toISOString(),
            ])->all(),
            'documentOptions' => array_map(
                static fn (CustomerKycDocumentType $d): array => ['value' => $d->value, 'label' => $d->label()],
                CustomerKycDocumentType::cases(),
            ),
            'capabilities' => [
                'canReview' => $admin->hasPermission('customer_kyc.review'),
                'canRevoke' => $admin->hasPermission('customer_kyc.revoke'),
            ],
        ]);
    }

    public function approveManual(
        AdminApproveManualKycRequest $request,
        CustomerIdentityVerification $verification,
        CustomerKycOrchestrator $orchestrator,
    ): RedirectResponse {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && $admin->hasPermission('customer_kyc.review'), 403);

        $orchestrator->approveManualReview($admin, $verification, $request->validated());

        return back()->with('status', 'Alternative evidence-backed customer identity verification approved.');
    }

    public function reject(
        AdminKycDecisionRequest $request,
        CustomerIdentityVerification $verification,
        CustomerKycOrchestrator $orchestrator,
    ): RedirectResponse {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && $admin->hasPermission('customer_kyc.review'), 403);

        $orchestrator->rejectVerification($admin, $verification, (string) $request->validated('reason'));

        return back()->with('status', 'Customer identity verification rejected.');
    }

    public function requestReverification(
        AdminKycDecisionRequest $request,
        CustomerIdentityVerification $verification,
        CustomerKycOrchestrator $orchestrator,
    ): RedirectResponse {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && $admin->hasPermission('customer_kyc.review'), 403);

        $orchestrator->requestReverification($admin, $verification, (string) $request->validated('reason'));

        return back()->with('status', 'Reverification requested from customer.');
    }

    public function revoke(
        AdminKycDecisionRequest $request,
        CustomerIdentityVerification $verification,
        CustomerKycOrchestrator $orchestrator,
    ): RedirectResponse {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && $admin->hasPermission('customer_kyc.revoke'), 403);

        $orchestrator->revokeVerification($admin, $verification, (string) $request->validated('reason'));

        return back()->with('status', 'Customer identity verification revoked.');
    }
}
