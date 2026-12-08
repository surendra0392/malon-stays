<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RefundStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $reservation_payment_id
 * @property int $reservation_id
 * @property int|null $customer_protection_case_id
 * @property int|null $initiated_by_admin_id
 * @property string|null $gateway
 * @property string|null $gateway_refund_id
 * @property string|null $provider_refund_reference
 * @property string|null $refund_arn
 * @property string $idempotency_key
 * @property int $amount_minor
 * @property string $currency
 * @property RefundStatus $status
 * @property string $reason
 * @property string $refund_source
 * @property string|null $provider_refund_type
 * @property CarbonImmutable|null $gateway_processed_at
 * @property string|null $failure_reason
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ReservationPayment $payment
 * @property-read Reservation $reservation
 * @property-read Admin|null $initiatedByAdmin
 */
class ReservationRefund extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'reservation_payment_id',
        'reservation_id',
        'customer_protection_case_id',
        'initiated_by_admin_id',
        'gateway',
        'gateway_refund_id',
        'provider_refund_reference',
        'refund_arn',
        'idempotency_key',
        'amount_minor',
        'currency',
        'status',
        'reason',
        'refund_source',
        'provider_refund_type',
        'gateway_processed_at',
        'failure_reason',
        'metadata',
    ];

    public static function receiptFor(string $idempotencyKey): string
    {
        return 'rfnd_'.substr(hash('sha256', $idempotencyKey), 0, 32);
    }

    /**
     * @return array{
     *     status: 'App\\Enums\\RefundStatus',
     *     amount_minor: 'integer',
     *     metadata: 'array',
     *     gateway_processed_at: 'datetime',
     * }
     */
    protected function casts(): array
    {
        return [
            'status' => RefundStatus::class,
            'amount_minor' => 'integer',
            'metadata' => 'array',
            'gateway_processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ReservationPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(ReservationPayment::class, 'reservation_payment_id');
    }

    /**
     * @return BelongsTo<Reservation, $this>
     */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function initiatedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'initiated_by_admin_id');
    }

    /**
     * @return BelongsTo<CustomerProtectionCase, $this>
     */
    public function case(): BelongsTo
    {
        return $this->belongsTo(CustomerProtectionCase::class, 'customer_protection_case_id');
    }
}
