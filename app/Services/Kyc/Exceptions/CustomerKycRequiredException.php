<?php

declare(strict_types=1);

namespace App\Services\Kyc\Exceptions;

use App\Enums\CustomerKycStatus;
use RuntimeException;

class CustomerKycRequiredException extends RuntimeException
{
    public function __construct(
        string $message = 'Identity verification is required before making a new reservation.',
        public readonly CustomerKycStatus $kycStatus = CustomerKycStatus::NotStarted,
        public readonly string $actionUrl = '/customer/kyc',
        public readonly string $errorCode = 'CUSTOMER_KYC_REQUIRED',
    ) {
        parent::__construct($message);
    }
}
