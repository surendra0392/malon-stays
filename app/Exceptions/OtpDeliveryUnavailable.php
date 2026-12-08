<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class OtpDeliveryUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('OTP delivery is temporarily unavailable. Please try again later.');
    }
}
