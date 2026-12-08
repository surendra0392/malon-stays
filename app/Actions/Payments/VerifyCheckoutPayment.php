<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\User;
use App\Services\Payments\CashfreeGateway;
use Illuminate\Validation\ValidationException;

class VerifyCheckoutPayment
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly RecordCapturedPayment $capture,
    ) {}

    public function execute(
        Reservation $reservation,
        User $user,
        string $orderId,
        ?string $paymentId = null,
        ?string $signature = null,
    ): Reservation {
        if ($reservation->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'reservation' => 'You are not authorised to verify payment for this reservation.',
            ]);
        }

        $activeGateway = $this->gateway->gatewayName();

        if ($activeGateway === CashfreeGateway::GATEWAY_NAME) {
            return $this->verifyCashfreeOrder($reservation, $orderId);
        }

        // Legacy compatibility path strictly when a non-Cashfree mock gateway is bound in legacy tests.
        if (! preg_match('/^order_[A-Za-z0-9_]+$/D', $orderId)) {
            throw ValidationException::withMessages(['order_id' => 'Invalid payment order reference format.']);
        }

        $paymentIdStr = (string) ($paymentId ?? '');
        $signatureStr = (string) ($signature ?? '');

        if (! $this->gateway->verifyCheckoutSignature($orderId, $paymentIdStr, $signatureStr)) {
            throw ValidationException::withMessages([
                'signature' => 'Payment signature verification failed.',
            ]);
        }

        /** @var ReservationPayment|null $payment */
        $payment = $reservation->payments()->where('gateway', $activeGateway)->where('gateway_order_id', $orderId)->first();
        if ($payment === null) {
            throw ValidationException::withMessages(['order_id' => 'Invalid payment order reference for this reservation.']);
        }

        if (! preg_match('/^pay_[A-Za-z0-9_]+$/D', $paymentIdStr)) {
            throw ValidationException::withMessages(['payment' => 'Invalid gateway payment reference.']);
        }

        if ($payment->isCaptured() && $payment->gateway_payment_id === $paymentIdStr
            && ($payment->status !== PaymentStatus::Captured || ! $reservation->isAwaitingPayment())) {
            return $reservation->fresh() ?? $reservation;
        }

        return $this->capture->execute($payment, $this->gateway->fetchPayment($paymentIdStr, $orderId), $paymentIdStr);
    }

    /**
     * Authoritative Cashfree order & payment status verification via server-to-server Cashfree PG API.
     * Never trusts client callbacks, URL query params, or unverified browser redirects.
     */
    private function verifyCashfreeOrder(Reservation $reservation, string $orderId): Reservation
    {
        if (! CashfreeGateway::isCashfreeOrderId($orderId)) {
            throw ValidationException::withMessages(['order_id' => 'Invalid Cashfree order reference format.']);
        }

        /** @var ReservationPayment|null $payment */
        $payment = $reservation->payments()
            ->where('gateway', CashfreeGateway::GATEWAY_NAME)
            ->where('gateway_order_id', $orderId)
            ->first();

        if ($payment === null) {
            throw ValidationException::withMessages(['order_id' => 'Invalid payment order reference for this reservation.']);
        }

        if ($payment->isCaptured() && filled($payment->gateway_payment_id)
            && ($payment->status !== PaymentStatus::Captured || ! $reservation->isAwaitingPayment())) {
            return $reservation->fresh() ?? $reservation;
        }

        $order = $this->gateway->fetchOrder($orderId);
        if (($order['id'] ?? null) !== $orderId
            || ($order['amount'] ?? null) !== $payment->amount_minor
            || strtoupper((string) ($order['currency'] ?? '')) !== strtoupper($payment->currency)) {
            throw ValidationException::withMessages([
                'payment' => 'Cashfree order metadata does not match this reservation payment.',
            ]);
        }

        $orderPayments = $this->gateway->fetchOrderPayments($orderId);
        $successfulPayments = array_values(array_filter(
            $orderPayments,
            static fn (array $item): bool => ($item['status'] ?? null) === 'captured' && filled($item['id'] ?? null),
        ));

        if (($order['status'] ?? null) !== 'paid' || $successfulPayments === []) {
            $latestAttempt = $orderPayments[0] ?? null;
            $attemptStatus = is_array($latestAttempt) ? ($latestAttempt['status'] ?? 'pending') : 'pending';

            if ($attemptStatus === 'failed' && ! $payment->isCaptured()) {
                $payment->forceFill([
                    'status' => PaymentStatus::Failed,
                    'failure_code' => (string) ($latestAttempt['provider_status'] ?? 'PAYMENT_FAILED'),
                    'failure_description' => (string) ($latestAttempt['payment_message'] ?? 'Payment was not completed.'),
                ])->save();

                throw ValidationException::withMessages([
                    'payment' => 'Payment was not completed with Cashfree. You can retry checkout while your hold is active.',
                ]);
            }

            throw ValidationException::withMessages([
                'payment' => 'Payment is still awaiting authoritative confirmation from Cashfree. Please refresh shortly.',
            ]);
        }

        $authoritativePayment = $successfulPayments[0];
        $cfPaymentId = (string) $authoritativePayment['id'];

        return $this->capture->execute($payment, $authoritativePayment, $cfPaymentId);
    }
}
