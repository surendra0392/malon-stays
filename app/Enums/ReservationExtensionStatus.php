<?php

declare(strict_types=1);

namespace App\Enums;

enum ReservationExtensionStatus: string
{
    case AwaitingPayment = 'awaiting_payment';
    case Confirmed = 'confirmed';
    case Expired = 'expired';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case RequiresReconciliation = 'requires_reconciliation';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'Awaiting Payment',
            self::Confirmed => 'Confirmed',
            self::Expired => 'Expired',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
            self::RequiresReconciliation => 'Payment Under Review',
        };
    }

    public function semantic(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'warning',
            self::Confirmed => 'success',
            self::RequiresReconciliation => 'warning',
            self::Expired, self::Failed, self::Cancelled => 'danger',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Confirmed,
            self::Expired,
            self::Failed,
            self::Cancelled,
            self::RequiresReconciliation,
        ], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
