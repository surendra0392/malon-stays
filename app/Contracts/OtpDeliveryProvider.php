<?php

declare(strict_types=1);

namespace App\Contracts;

interface OtpDeliveryProvider
{
    /**
     * @return array{success: bool, provider: string, reference: string|null, error: string|null}
     */
    public function send(string $phone, string $code, int $ttlMinutes): array;
}
