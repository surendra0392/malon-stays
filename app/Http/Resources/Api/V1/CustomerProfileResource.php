<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Enums\CustomerKycStatus;
use App\Models\CustomerIdentityVerification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class CustomerProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $verification = $this->relationLoaded('identityVerification')
            ? $this->getRelation('identityVerification')
            : null;
        $kycStatus = $verification instanceof CustomerIdentityVerification
            ? ($verification->isCurrentlyValid() ? CustomerKycStatus::Verified : $verification->status)
            : CustomerKycStatus::NotStarted;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'email_verified' => $this->email_verified_at !== null,
            'phone_verified' => $this->phone_verified_at !== null,
            'two_factor_enabled' => $this->hasEnabledTwoFactorAuthentication(),
            'terms_accepted' => ($this->resource->hasAttribute('terms_accepted_at') ? $this->terms_accepted_at : null) !== null,
            'marketing_consent' => (bool) ($this->resource->getAttributes()['marketing_consent'] ?? false),
            'kyc_status' => $kycStatus->value,
            'kyc_status_label' => $kycStatus->label(),
            'kyc_verified' => $kycStatus === CustomerKycStatus::Verified,
            'account_type' => 'customer',
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
