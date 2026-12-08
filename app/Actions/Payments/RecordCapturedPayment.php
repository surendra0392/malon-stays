<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Reservations\ConfirmStayExtension;
use App\Actions\Reservations\ReservationLifecycle;
use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Services\Payments\CashfreeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordCapturedPayment
{
    private readonly ConfirmStayExtension $confirmExtension;

    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly ReservationLifecycle $lifecycle,
        ?ConfirmStayExtension $confirmExtension = null,
    ) {
        $this->confirmExtension = $confirmExtension ?? app(ConfirmStayExtension::class);
    }

    /** @param array<string, mixed> $providerPayment */
    public function execute(ReservationPayment $payment, array $providerPayment, ?string $expectedPaymentId = null): Reservation
    {
        return $this->apply($payment, $providerPayment, $expectedPaymentId);
    }

    /** @param array<string, mixed> $providerPayment */
    public function executeRecoveredOrder(ReservationPayment $payment, array $providerPayment, string $receipt, string $orderId): Reservation
    {
        $expectedPaymentId = is_string($providerPayment['id'] ?? null) ? $providerPayment['id'] : null;

        return $this->apply($payment, $providerPayment, $expectedPaymentId, $receipt, $orderId);
    }

    /** @param array<string, mixed> $entity */
    public function fromWebhook(string $orderId, string $paymentId, array $entity, string $gateway = CashfreeGateway::GATEWAY_NAME): ?Reservation
    {
        $validOrder = $gateway === CashfreeGateway::GATEWAY_NAME
            ? CashfreeGateway::isCashfreeOrderId($orderId)
            : preg_match('/^order_[A-Za-z0-9_]+$/D', $orderId) === 1;

        if (! $validOrder || trim($paymentId) === '') {
            return null;
        }

        $payment = ReservationPayment::query()->where('gateway', $gateway)->where('gateway_order_id', $orderId)->first();

        if ($payment instanceof ReservationPayment) {
            return $this->execute($payment, $entity, $paymentId);
        }

        $tempPrefix = $gateway === CashfreeGateway::GATEWAY_NAME ? 'temp_mln_ord_%' : 'temp_mln_ord_%';
        if (! ReservationPayment::query()->where('gateway', $gateway)->where('gateway_order_id', 'like', $tempPrefix)->exists()) {
            return null;
        }

        if ($gateway === CashfreeGateway::GATEWAY_NAME) {
            $payment = ReservationPayment::query()->where('gateway', $gateway)->where('gateway_order_id', 'temp_'.$orderId)->first();
            if (! $payment instanceof ReservationPayment
                || ($payment->metadata['gateway_order_receipt'] ?? null) !== $orderId) {
                return null;
            }

            return $this->apply($payment, $entity, $paymentId, $orderId, $orderId);
        }

        $order = $this->gateway->fetchOrder($orderId);
        $receipt = $order['receipt'] ?? null;
        if (($order['id'] ?? null) !== $orderId || ! is_string($receipt) || ! preg_match('/^mln_ord_[a-f0-9]{28,32}$/D', $receipt)) {
            return null;
        }

        $payment = ReservationPayment::query()->where('gateway', 'razorpay')->where('gateway_order_id', 'temp_'.$receipt)->first();
        if (! $payment instanceof ReservationPayment
            || ($payment->metadata['gateway_order_receipt'] ?? null) !== $receipt
            || ($order['amount'] ?? null) !== $payment->amount_minor
            || ($order['currency'] ?? null) !== $payment->currency) {
            return null;
        }

        return $this->apply($payment, $entity, $paymentId, $receipt, $orderId);
    }

    /** @param array<string, mixed> $providerPayment */
    private function apply(ReservationPayment $payment, array $providerPayment, ?string $expectedPaymentId, ?string $receipt = null, ?string $expectedOrderId = null): Reservation
    {
        $propertyId = $payment->reservation->property_id;

        return DB::transaction(function () use ($payment, $providerPayment, $expectedPaymentId, $receipt, $expectedOrderId, $propertyId): Reservation {
            Property::query()->whereKey($propertyId)->lockForUpdate()->firstOrFail();
            $reservation = Reservation::query()->whereKey($payment->reservation_id)->lockForUpdate()->firstOrFail();
            $lockedPayment = $reservation->payments()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            $paymentId = $providerPayment['id'] ?? null;
            $orderId = $providerPayment['order_id'] ?? null;
            $isCashfree = $lockedPayment->gateway === CashfreeGateway::GATEWAY_NAME;
            $isRazorpay = $lockedPayment->gateway === 'razorpay';

            $validPaymentId = $isCashfree
                ? CashfreeGateway::isCashfreePaymentId($paymentId)
                : (is_string($paymentId) && preg_match('/^pay_[A-Za-z0-9_]+$/D', $paymentId) === 1);

            if (! is_string($paymentId) || ! $validPaymentId
                || ($expectedPaymentId !== null && $paymentId !== $expectedPaymentId)) {
                throw ValidationException::withMessages(['payment' => 'Gateway payment reference does not match the capture.']);
            }

            $validOrderId = $isCashfree
                ? CashfreeGateway::isCashfreeOrderId($orderId)
                : (is_string($orderId) && preg_match('/^order_[A-Za-z0-9_]+$/D', $orderId) === 1);

            $recoveringOrder = $receipt !== null
                && $lockedPayment->gateway_order_id === 'temp_'.$receipt
                && ($lockedPayment->metadata['gateway_order_receipt'] ?? null) === $receipt;
            if ((! $isCashfree && ! $isRazorpay)
                || $lockedPayment->user_id !== $reservation->user_id
                || ! is_string($orderId) || ! $validOrderId
                || ($expectedOrderId !== null && $orderId !== $expectedOrderId)
                || (! $recoveringOrder && $orderId !== $lockedPayment->gateway_order_id)) {
                throw ValidationException::withMessages(['payment' => 'Gateway order reference does not match checkout attempt.']);
            }

            $isExtensionPayment = $lockedPayment->isStayExtension();
            $lockedExtension = null;

            if ($isExtensionPayment) {
                $lockedExtension = ReservationExtension::query()
                    ->whereKey($lockedPayment->reservation_extension_id)
                    ->where('reservation_id', $reservation->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (($providerPayment['amount'] ?? null) !== $lockedPayment->amount_minor
                    || $lockedPayment->amount_minor !== $lockedExtension->total_amount_minor) {
                    throw ValidationException::withMessages(['amount' => 'Payment amount mismatch between gateway and stay extension.']);
                }

                $currency = $providerPayment['currency'] ?? null;
                if (! is_string($currency) || strtoupper($currency) !== strtoupper($lockedPayment->currency)
                    || strtoupper($lockedPayment->currency) !== strtoupper($lockedExtension->currency_code)) {
                    throw ValidationException::withMessages(['currency' => 'Payment currency mismatch.']);
                }
            } else {
                if (($providerPayment['amount'] ?? null) !== $lockedPayment->amount_minor
                    || $lockedPayment->amount_minor !== $reservation->total_amount_minor) {
                    throw ValidationException::withMessages(['amount' => 'Payment amount mismatch between gateway and reservation.']);
                }

                $currency = $providerPayment['currency'] ?? null;
                if (! is_string($currency) || strtoupper($currency) !== strtoupper($lockedPayment->currency)
                    || strtoupper($lockedPayment->currency) !== strtoupper($reservation->currency_code)) {
                    throw ValidationException::withMessages(['currency' => 'Payment currency mismatch.']);
                }
            }

            $status = $providerPayment['status'] ?? null;
            if ($status !== 'captured') {
                throw ValidationException::withMessages(['status' => 'The gateway payment has not been captured.']);
            }

            if ($lockedPayment->isCaptured() && $lockedPayment->gateway_payment_id !== null) {
                if ($lockedPayment->gateway_payment_id !== $paymentId) {
                    throw ValidationException::withMessages(['payment' => 'A different captured payment is already recorded for this order.']);
                }

                if ($lockedExtension instanceof ReservationExtension) {
                    if ($lockedPayment->status === PaymentStatus::Captured && $lockedExtension->isAwaitingPayment()) {
                        $this->confirmExtension->confirmPaid($reservation, $lockedExtension, $lockedPayment);

                        return $reservation->fresh() ?? $reservation;
                    }

                    return $reservation;
                }

                if ($lockedPayment->status === PaymentStatus::Captured && $reservation->isAwaitingPayment()) {
                    return $this->lifecycle->confirmPaid($reservation, $lockedPayment);
                }

                return $reservation;
            }

            $capturedAt = $lockedPayment->captured_at;
            if ($capturedAt === null) {
                $capturedAt = isset($providerPayment['created_at']) && is_numeric($providerPayment['created_at'])
                    ? CarbonImmutable::createFromTimestamp((int) $providerPayment['created_at'])
                    : CarbonImmutable::now();
            }

            $lockedPayment->forceFill([
                'gateway_order_id' => $orderId,
                'gateway_payment_id' => $paymentId,
                'status' => $lockedPayment->isCaptured() ? $lockedPayment->status : PaymentStatus::Captured,
                'captured_at' => $capturedAt,
                'failure_code' => null,
                'failure_description' => null,
                'metadata' => array_merge((array) $lockedPayment->metadata, [
                    'gateway_payment' => $providerPayment,
                    'method' => $providerPayment['method'] ?? null,
                ]),
            ])->save();

            if ($lockedExtension instanceof ReservationExtension) {
                if ($lockedPayment->status === PaymentStatus::Captured) {
                    $this->confirmExtension->confirmPaid($reservation, $lockedExtension, $lockedPayment);

                    return $reservation->fresh() ?? $reservation;
                }

                return $reservation;
            }

            return $lockedPayment->status === PaymentStatus::Captured
                ? $this->lifecycle->confirmPaid($reservation, $lockedPayment)
                : $reservation;
        }, 3);
    }

    /**
     * Reconcile a pending gateway order against authoritative provider order-payments on client status polling.
     */
    public function reconcilePendingOrderFromGateway(ReservationPayment $payment): void
    {
        if ($payment->gateway !== $this->gateway->gatewayName() || $payment->isCaptured()) {
            return;
        }

        $validOrderId = $payment->gateway === CashfreeGateway::GATEWAY_NAME
            ? CashfreeGateway::isCashfreeOrderId($payment->gateway_order_id)
            : preg_match('/^order_[A-Za-z0-9_]+$/D', (string) $payment->gateway_order_id) === 1;

        if (! $validOrderId || $this->gateway->getPublicKey() === '') {
            return;
        }

        try {
            $payments = $this->gateway->fetchOrderPayments($payment->gateway_order_id);
            foreach ($payments as $entity) {
                if (($entity['status'] ?? null) === 'captured' && is_string($entity['id'] ?? null)) {
                    $this->execute($payment, $entity, $entity['id']);

                    return;
                }
            }
        } catch (\Throwable) {
            // Fall back safely to authoritative DB state when gateway check is unavailable or stubbed.
        }
    }
}
