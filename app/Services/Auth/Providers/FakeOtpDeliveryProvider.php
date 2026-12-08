<?php

declare(strict_types=1);

namespace App\Services\Auth\Providers;

use App\Contracts\OtpDeliveryProvider;

class FakeOtpDeliveryProvider implements OtpDeliveryProvider
{
    /** @var list<array{phone: string, code: string, ttl: int}> */
    private array $sent = [];

    private ?string $lastCode = null;

    private bool $failMode = false;

    public function send(string $phone, string $code, int $ttlMinutes): array
    {
        if ($this->failMode) {
            return ['success' => false, 'provider' => 'fake', 'reference' => null, 'error' => 'Simulated provider failure'];
        }
        $this->sent[] = ['phone' => $phone, 'code' => $code, 'ttl' => $ttlMinutes];
        $this->lastCode = $code;

        return ['success' => true, 'provider' => 'fake', 'reference' => 'fake_'.uniqid(), 'error' => null];
    }

    /** @return list<array{phone: string, code: string, ttl: int}> */
    public function getSent(): array
    {
        return $this->sent;
    }

    public function getLastCode(): ?string
    {
        return $this->lastCode;
    }

    public function setFailMode(bool $fail): void
    {
        $this->failMode = $fail;
    }
}
