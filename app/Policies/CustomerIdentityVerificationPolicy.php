<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\CustomerIdentityVerification;
use App\Models\User;

class CustomerIdentityVerificationPolicy
{
    public function view(mixed $actor, CustomerIdentityVerification $verification): bool
    {
        if ($actor instanceof User) {
            return $verification->user_id === $actor->id;
        }

        if ($actor instanceof Admin) {
            return $actor->isActive() && (
                $actor->hasRole(AdminRole::SuperAdmin, AdminRole::Operations, AdminRole::PropertyVerification, AdminRole::CustomerSupport)
                || $actor->hasPermission('customer_kyc.view')
            );
        }

        return false;
    }

    public function review(mixed $actor, CustomerIdentityVerification $verification): bool
    {
        return $actor instanceof Admin && $actor->hasPermission('customer_kyc.review');
    }

    public function revoke(mixed $actor, CustomerIdentityVerification $verification): bool
    {
        return $actor instanceof Admin && $actor->hasPermission('customer_kyc.revoke');
    }
}
