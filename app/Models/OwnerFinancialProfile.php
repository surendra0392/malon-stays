<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OwnerFinancialProfile extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'owner_id',
        'legal_business_name',
        'business_constitution',
        'pan_number',
        'pan_verified_at',
        'gst_registered',
        'gstin',
        'supplier_legal_classification',
        'razorpay_account_id',
        'linked_account_status',
        'cashfree_vendor_id',
        'cashfree_vendor_status',
        'cashfree_vendor_synced_at',
        'cashfree_settlement_schedule_option',
        'cashfree_vendor_metadata',
        'bank_beneficiary_name',
        'bank_account_number_masked',
        'bank_account_number_encrypted',
        'bank_ifsc',
        'bank_name',
        'beneficiary_verified_at',
        'onboarding_status',
        'verified_by_admin_id',
        'verified_at',
        'rejection_reason',
    ];

    /**
     * Sensitive encrypted bank account details must never serialize into JSON/Inertia payloads.
     *
     * @var list<string>
     */
    protected $hidden = [
        'bank_account_number_encrypted',
    ];

    /**
     * @return array{
     *     pan_verified_at: 'datetime',
     *     gst_registered: 'boolean',
     *     beneficiary_verified_at: 'datetime',
     *     verified_at: 'datetime',
     *     cashfree_vendor_synced_at: 'datetime',
     *     cashfree_settlement_schedule_option: 'integer',
     *     cashfree_vendor_metadata: 'array',
     *     bank_account_number_encrypted: 'encrypted',
     *     onboarding_status: 'App\\Enums\\FinancialOnboardingStatus',
     *     linked_account_status: 'App\\Enums\\LinkedAccountStatus',
     * }
     */
    protected function casts(): array
    {
        return [
            'pan_verified_at' => 'datetime',
            'gst_registered' => 'boolean',
            'beneficiary_verified_at' => 'datetime',
            'verified_at' => 'datetime',
            'cashfree_vendor_synced_at' => 'datetime',
            'cashfree_settlement_schedule_option' => 'integer',
            'cashfree_vendor_metadata' => 'array',
            'bank_account_number_encrypted' => 'encrypted',
            'onboarding_status' => FinancialOnboardingStatus::class,
            'linked_account_status' => LinkedAccountStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Owner, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function verifiedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'verified_by_admin_id');
    }

    /**
     * @return HasMany<PartnerSettlement, $this>
     */
    public function settlements(): HasMany
    {
        return $this->hasMany(PartnerSettlement::class);
    }

    public function isCashfreeVendorEligible(): bool
    {
        return $this->onboarding_status === FinancialOnboardingStatus::Active
            && $this->linked_account_status === LinkedAccountStatus::Active
            && $this->verified_at !== null
            && filled($this->bank_ifsc)
            && filled($this->bank_beneficiary_name)
            && filled($this->pan_number)
            && strtoupper((string) $this->cashfree_vendor_status) === 'ACTIVE'
            && filled($this->cashfree_vendor_id)
            && ! str_starts_with((string) $this->cashfree_vendor_id, 'acc_');
    }

    public function isSettlementEligible(): bool
    {
        if ($this->isCashfreeVendorEligible()) {
            return true;
        }

        // Legacy Razorpay Route accounts remain eligible ONLY for historical Razorpay settlement batches.
        return $this->onboarding_status === FinancialOnboardingStatus::Active
            && $this->linked_account_status === LinkedAccountStatus::Active
            && ! blank($this->razorpay_account_id);
    }

    public function isVerified(): bool
    {
        return $this->onboarding_status === FinancialOnboardingStatus::Active
            && $this->verified_at !== null;
    }
}
