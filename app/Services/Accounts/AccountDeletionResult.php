<?php

declare(strict_types=1);

namespace App\Services\Accounts;

/**
 * @property string $status
 * @property string $message
 * @property string|null $requestReference
 * @property list<array<string, mixed>> $blockers
 * @property bool $isTerminal
 */
class AccountDeletionResult
{
    /**
     * @param  list<array<string, mixed>>  $blockers
     */
    public function __construct(
        public readonly string $status,
        public readonly string $message,
        public readonly ?string $requestReference = null,
        public readonly array $blockers = [],
        public readonly bool $isTerminal = false,
    ) {}

    /**
     * @return array{
     *     status: string,
     *     message: string,
     *     request_reference: string|null,
     *     blockers: list<array<string, mixed>>,
     *     is_terminal: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'message' => $this->message,
            'request_reference' => $this->requestReference,
            'blockers' => $this->blockers,
            'is_terminal' => $this->isTerminal,
        ];
    }
}
