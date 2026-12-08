<?php

declare(strict_types=1);

namespace App\Enums;

enum CustomerKycStatus: string
{
    case NotStarted = 'not_started';
    case Initiated = 'initiated';
    case InProgress = 'in_progress';
    case PendingVerification = 'pending_verification';
    case ManualReview = 'manual_review';
    case Verified = 'verified';
    case Failed = 'failed';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Not Started',
            self::Initiated => 'Session Initiated',
            self::InProgress => 'In Progress',
            self::PendingVerification => 'Pending Verification',
            self::ManualReview => 'Manual Review Required',
            self::Verified => 'Verified',
            self::Failed => 'Verification Failed',
            self::Expired => 'Session Expired',
            self::Cancelled => 'Cancelled',
            self::Revoked => 'Revoked',
        };
    }

    public function semantic(): string
    {
        return match ($this) {
            self::Verified => 'verified',
            self::Initiated, self::InProgress, self::PendingVerification => 'processing',
            self::ManualReview => 'warning',
            self::Failed, self::Revoked => 'rejected',
            self::Cancelled, self::Expired, self::NotStarted => 'neutral',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Verified,
            self::Failed,
            self::Expired,
            self::Cancelled,
            self::Revoked,
        ], true);
    }

    public function isActiveAttempt(): bool
    {
        return in_array($this, [
            self::Initiated,
            self::InProgress,
            self::PendingVerification,
        ], true);
    }

    public function allowsBooking(): bool
    {
        return $this === self::Verified;
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::NotStarted => [
                self::Initiated,
                self::ManualReview,
                self::Verified,
            ],
            self::Initiated => [
                self::InProgress,
                self::PendingVerification,
                self::ManualReview,
                self::Verified,
                self::Failed,
                self::Expired,
                self::Cancelled,
            ],
            self::InProgress => [
                self::PendingVerification,
                self::ManualReview,
                self::Verified,
                self::Failed,
                self::Expired,
                self::Cancelled,
            ],
            self::PendingVerification => [
                self::ManualReview,
                self::Verified,
                self::Failed,
                self::Expired,
                self::Cancelled,
            ],
            self::ManualReview => [
                self::Initiated,
                self::Verified,
                self::Failed,
                self::Cancelled,
                self::Revoked,
            ],
            self::Verified => [
                self::Expired,
                self::Revoked,
            ],
            self::Failed, self::Expired, self::Cancelled => [
                self::Initiated,
                self::ManualReview,
                self::Verified,
            ],
            self::Revoked => [
                self::Initiated,
                self::ManualReview,
            ],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $status): string => $status->value,
            self::cases(),
        );
    }
}
