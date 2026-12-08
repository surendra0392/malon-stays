<?php

declare(strict_types=1);

namespace App\Services\Kyc\DTO;

use Carbon\CarbonImmutable;

readonly class VerifiedWebhookPayload
{
    /**
     * @param  array<string, mixed>  $sanitizedMetadata
     */
    public function __construct(
        public string $provider,
        public string $providerEventId,
        public string $eventType,
        public ?string $attemptReference,
        public ?string $providerSessionId,
        public VerificationOutcomeResult $outcome,
        public ?CarbonImmutable $eventTimestamp = null,
        public array $sanitizedMetadata = [],
    ) {}
}
