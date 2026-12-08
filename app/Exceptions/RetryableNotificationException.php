<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Marks a notification provider failure as transient and eligible for bounded queue retry.
 */
class RetryableNotificationException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $errorDescription,
        public readonly string $provider,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($errorDescription);
    }
}
