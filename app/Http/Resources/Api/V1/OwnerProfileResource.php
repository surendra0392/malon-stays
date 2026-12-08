<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\Owner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Owner
 */
class OwnerProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'phone_verified_at' => $this->phone_verified_at?->toISOString(),
            'business_name' => $this->businessProfile?->display_business_name ?? $this->businessProfile?->legal_business_name,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'is_verified' => $this->hasVerifiedEmail(),
            'can_sign_in' => $this->canSignIn(),
            'can_publish_properties' => $this->canPublishProperties(),
            'account_type' => 'partner',
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
