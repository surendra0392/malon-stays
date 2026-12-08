<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ReservationExtensionStatus;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Payments\CashfreeGateway;
use App\Services\StayTimingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReconcileExpiredExtensions
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly RecordCapturedPayment $capture,
        private readonly StayTimingPolicy $timing,
    ) {}

    /**
     * @return array{expired: int, confirmed: int, reconciliation: int, errors: int}
     */
    public function execute(): array
    {
        $now = CarbonImmutable::now();

        $candidates = ReservationExtension::query()
            ->where('status', ReservationExtensionStatus::AwaitingPayment->value)
            ->where('payment_deadline_at', '<', $now)
            ->get();

        $expired = 0;
        $confirmed = 0;
        $reconciliation = 0;
        $errors = 0;

        foreach ($candidates as $candidate) {
            try {
                $result = $this->reconcile($candidate);

                if ($result === ReservationExtensionStatus::Expired->value) {
                    $expired++;
                } elseif ($result === ReservationExtensionStatus::Confirmed->value) {
                    $confirmed++;
                } elseif ($result === ReservationExtensionStatus::RequiresReconciliation->value) {
                    $reconciliation++;
                }
            } catch (\Throwable $e) {
                $errors++;
                Log::error("Failed to reconcile expired stay extension {$candidate->id}: {$e->getMessage()}");
            }
        }

        return [
            'expired' => $expired,
            'confirmed' => $confirmed,
            'reconciliation' => $reconciliation,
            'errors' => $errors,
        ];
    }

    private function reconcile(ReservationExtension $candidate): string
    {
        $extension = ReservationExtension::query()->find($candidate->id);
        if ($extension === null || ! $extension->isAwaitingPayment() || ! $extension->isPaymentDeadlineExpired()) {
            return 'skipped';
        }

        $payments = $extension->payments()
            ->where('payment_purpose', PaymentPurpose::StayExtension->value)
            ->orderBy('id')
            ->get();

        if ($payments->contains(fn (ReservationPayment $p): bool => $p->isCaptured())) {
            $captured = $payments->first(fn (ReservationPayment $p): bool => $p->status === PaymentStatus::Captured && $p->gateway_payment_id !== null);
            if ($captured instanceof ReservationPayment) {
                $this->capture->execute($captured, $this->gateway->fetchPayment($captured->gateway_payment_id), $captured->gateway_payment_id);
                $fresh = $extension->fresh();

                return ($fresh !== null ? $fresh->status : $extension->status)->value;
            }
        }

        /** @var array<int, string> $paymentSnapshot */
        $paymentSnapshot = $payments->mapWithKeys(
            fn (ReservationPayment $p): array => [$p->id => $p->gateway_order_id],
        )->all();

        foreach ($payments as $payment) {
            $result = $this->reconcileOrder($extension, $payment);
            if ($result !== null) {
                return $result;
            }
        }

        return DB::transaction(function () use ($extension, $paymentSnapshot): string {
            Property::query()->whereKey($extension->property_id)->lockForUpdate()->firstOrFail();
            Reservation::query()->whereKey($extension->reservation_id)->lockForUpdate()->firstOrFail();
            $locked = ReservationExtension::query()->whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isAwaitingPayment() || ! $locked->isPaymentDeadlineExpired()) {
                return 'skipped';
            }

            $currentPayments = $locked->payments()
                ->where('payment_purpose', PaymentPurpose::StayExtension->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($currentPayments->contains(fn (ReservationPayment $p): bool => $p->isCaptured())) {
                return 'unresolved';
            }

            $currentSnapshot = $currentPayments->mapWithKeys(
                fn (ReservationPayment $p): array => [$p->id => $p->gateway_order_id],
            )->all();

            if ($currentSnapshot !== $paymentSnapshot) {
                return 'unresolved';
            }

            $now = CarbonImmutable::now($this->timing->timezone());

            $locked->forceFill([
                'status' => ReservationExtensionStatus::Expired->value,
                'expired_at' => $now,
                'failure_reason' => 'Extension payment deadline expired without capture.',
            ])->save();

            $locked->payments()
                ->where('payment_purpose', PaymentPurpose::StayExtension->value)
                ->whereIn('status', [
                    PaymentStatus::Created->value,
                    PaymentStatus::Pending->value,
                    PaymentStatus::Authorized->value,
                ])
                ->update(['status' => PaymentStatus::Cancelled->value]);

            $savedId = $locked->id;
            $this->dispatchExpiredNotification($savedId);

            return ReservationExtensionStatus::Expired->value;
        }, 3);
    }

    private function reconcileOrder(ReservationExtension $extension, ReservationPayment $payment): ?string
    {
        if ($payment->gateway !== $this->gateway->gatewayName()) {
            return 'unresolved';
        }

        $isCashfree = $payment->gateway === CashfreeGateway::GATEWAY_NAME;
        $temporary = str_starts_with($payment->gateway_order_id, 'temp_');
        $receipt = null;

        if ($temporary) {
            $receipt = $payment->metadata['gateway_order_receipt'] ?? null;
            $validReceipt = $isCashfree
                ? (is_string($receipt) && preg_match('/^mln_ord_[A-Za-z0-9_-]{4,40}$/D', $receipt) === 1)
                : (is_string($receipt) && preg_match('/^mln_ord_[a-f0-9]{28,32}$/D', $receipt) === 1);

            if (! $validReceipt || $payment->gateway_order_id !== 'temp_'.$receipt) {
                return 'unresolved';
            }

            $order = $this->gateway->fetchOrderByReceipt($receipt);
            if ($order === null) {
                return null;
            }
        } else {
            $order = $this->gateway->fetchOrder($payment->gateway_order_id);
        }

        $orderId = $order['id'] ?? null;
        $validOrderId = $isCashfree
            ? CashfreeGateway::isCashfreeOrderId($orderId)
            : (is_string($orderId) && preg_match('/^order_[A-Za-z0-9_]+$/D', $orderId) === 1);

        if (! is_string($orderId) || ! $validOrderId
            || (! $temporary && $orderId !== $payment->gateway_order_id)
            || ($order['amount'] ?? null) !== $payment->amount_minor
            || ($order['currency'] ?? null) !== $payment->currency) {
            return 'unresolved';
        }

        $status = $order['status'] ?? null;
        if (! in_array($status, ['created', 'attempted', 'paid', 'expired', 'cancelled'], true)) {
            return 'unresolved';
        }

        if ($status !== 'paid' && (int) ($order['amount_paid'] ?? 0) === 0) {
            return null;
        }

        $capturedPayments = array_values(array_filter(
            $this->gateway->fetchOrderPayments($orderId),
            fn (array $item): bool => ($item['status'] ?? null) === 'captured',
        ));

        if (count($capturedPayments) !== 1) {
            return 'unresolved';
        }

        $captured = $capturedPayments[0];
        if ($receipt !== null) {
            $this->capture->executeRecoveredOrder($payment, $captured, $receipt, $orderId);
        } else {
            $this->capture->execute($payment, $captured);
        }

        $fresh = $extension->fresh();

        return ($fresh !== null ? $fresh->status : $extension->status)->value;
    }

    private function dispatchExpiredNotification(int $extensionId): void
    {
        $ext = ReservationExtension::query()->with(['reservation.user', 'reservation.property'])->find($extensionId);
        if ($ext === null || $ext->reservation->user === null || $ext->reservation->property === null) {
            return;
        }

        $res = $ext->reservation;
        app(NotificationDispatcher::class)->dispatch(
            eventType: 'reservation.extension_expired',
            recipients: $res->user,
            variables: [
                'customer_name' => $res->user->name,
                'booking_reference' => $res->booking_reference,
                'extension_reference' => $ext->extension_reference,
                'property_name' => $res->property->name,
                'previous_checkout_date' => $ext->previous_checkout_date->format('d M Y'),
                'new_checkout_date' => $ext->new_checkout_date->format('d M Y'),
                'additional_days' => (string) $ext->additional_days,
                'expired_at' => ($ext->expired_at ?? now())->setTimezone($this->timing->timezone())->format('d M Y, H:i T'),
                'action_url' => route('reservations.show', $res),
            ],
            related: $res,
            relatedReference: $ext->extension_reference,
            idempotencySeed: 'extension_expired_'.$ext->id,
        );
    }
}
