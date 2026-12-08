<?php

declare(strict_types=1);

namespace App\Actions\Financial;

use App\Enums\LinkedAccountStatus;
use App\Models\Admin;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Services\Payments\CashfreeEasySplitService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SyncCashfreeVendor
{
    public function __construct(
        private readonly CashfreeEasySplitService $easySplit,
    ) {}

    public function sync(Owner $owner, Admin $admin): OwnerFinancialProfile
    {
        abort_unless($admin->hasPermission('partners.financial.manage'), 403);

        if (! $this->easySplit->canSplit()) {
            throw ValidationException::withMessages([
                'cashfree_vendor' => 'Cashfree Easy Split is disabled or credentials are unavailable in the current environment.',
            ]);
        }

        /** @var OwnerFinancialProfile|null $profile */
        $profile = $owner->financialProfile()->first();
        if (! $profile instanceof OwnerFinancialProfile) {
            throw ValidationException::withMessages([
                'cashfree_vendor' => 'Partner must submit a financial profile before Cashfree vendor onboarding.',
            ]);
        }

        if ($profile->owner_id !== $owner->id) {
            throw ValidationException::withMessages([
                'cashfree_vendor' => 'Financial profile ownership mismatch.',
            ]);
        }

        $rawAccount = trim((string) ($profile->bank_account_number_encrypted ?? ''));
        if ($rawAccount === '' || blank($profile->bank_ifsc) || blank($profile->bank_beneficiary_name) || blank($profile->pan_number)) {
            throw ValidationException::withMessages([
                'cashfree_vendor' => 'Complete partner bank account number, IFSC, beneficiary name, and PAN are required before syncing to Cashfree Easy Split.',
            ]);
        }

        if (filled($profile->cashfree_vendor_id) && str_starts_with((string) $profile->cashfree_vendor_id, 'acc_')) {
            throw ValidationException::withMessages([
                'cashfree_vendor' => 'Legacy Razorpay linked-account identifiers cannot be used as Cashfree vendor IDs.',
            ]);
        }

        try {
            $response = filled($profile->cashfree_vendor_id)
                ? $this->easySplit->updateVendor($owner, $profile, $rawAccount)
                : $this->easySplit->createVendor($owner, $profile, $rawAccount);
        } catch (Throwable $exception) {
            // Timeout / uncertain vendor creation recovery: query deterministic vendor_id on Cashfree before failing.
            $candidateVendorId = filled($profile->cashfree_vendor_id)
                ? (string) $profile->cashfree_vendor_id
                : CashfreeEasySplitService::vendorIdFor($owner);
            try {
                $response = $this->easySplit->fetchVendor($candidateVendorId);
            } catch (Throwable) {
                throw ValidationException::withMessages([
                    'cashfree_vendor' => 'Cashfree Easy Split vendor sync failed: '.$exception->getMessage(),
                ]);
            }
        }

        return $this->persistVendorState($profile, $response);
    }

    public function refreshStatus(Owner $owner, Admin $admin): OwnerFinancialProfile
    {
        abort_unless($admin->hasPermission('partners.financial.manage'), 403);

        if (! $this->easySplit->canSplit()) {
            throw ValidationException::withMessages([
                'cashfree_vendor' => 'Cashfree Easy Split is disabled or credentials are unavailable in the current environment.',
            ]);
        }

        /** @var OwnerFinancialProfile|null $profile */
        $profile = $owner->financialProfile()->first();
        if (! $profile instanceof OwnerFinancialProfile || ! CashfreeEasySplitService::isCashfreeVendorId($profile->cashfree_vendor_id)) {
            throw ValidationException::withMessages([
                'cashfree_vendor' => 'Partner does not have an onboarded Cashfree Easy Split vendor ID.',
            ]);
        }

        try {
            $response = $this->easySplit->fetchVendor((string) $profile->cashfree_vendor_id);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'cashfree_vendor' => 'Unable to fetch Cashfree vendor status: '.$exception->getMessage(),
            ]);
        }

        return $this->persistVendorState($profile, $response);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function persistVendorState(OwnerFinancialProfile $profile, array $response): OwnerFinancialProfile
    {
        $vendorId = (string) ($response['vendor_id'] ?? $profile->cashfree_vendor_id ?? '');
        $vendorStatus = strtoupper(trim((string) ($response['status'] ?? 'IN_REVIEW')));

        $linkedStatus = match ($vendorStatus) {
            'ACTIVE' => LinkedAccountStatus::Active,
            'BLOCKED', 'DELETED', 'REJECTED' => LinkedAccountStatus::Rejected,
            default => LinkedAccountStatus::UnderReview,
        };

        $sanitizedMeta = [
            'vendor_id' => $vendorId,
            'status' => $vendorStatus,
            'schedule_option' => $response['schedule_option'] ?? $profile->cashfree_settlement_schedule_option,
            'mode' => $this->easySplit->credentialMode(),
            'synced_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        return DB::transaction(function () use ($profile, $vendorId, $vendorStatus, $linkedStatus, $sanitizedMeta): OwnerFinancialProfile {
            $locked = OwnerFinancialProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'cashfree_vendor_id' => $vendorId !== '' ? $vendorId : $locked->cashfree_vendor_id,
                'cashfree_vendor_status' => $vendorStatus,
                'cashfree_vendor_synced_at' => CarbonImmutable::now(),
                'cashfree_vendor_metadata' => $sanitizedMeta,
                'linked_account_status' => $linkedStatus,
            ])->save();

            return $locked->refresh();
        }, 3);
    }
}
