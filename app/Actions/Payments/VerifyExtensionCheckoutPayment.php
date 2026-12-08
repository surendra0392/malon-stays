<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\User;
use App\Services\Payments\CashfreeGateway;
use Illuminate\Validation\ValidationException;

class VerifyExtensionCheckoutPayment
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly RecordCapturedPayment $capture,
    ) {}

    public function execute(
        ReservationExtension $extension,
        User $user,
        string $orderId,
        ?string $paymentId = null,
        ?string $signature = null,
    ): ReservationExtension {
        if ($extension->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'extension' => 'You are not authorised to verify payment for this stay extension.',
            ]);
        }

        $activeGateway = $this->gateway->gatewayName();

        if ($activeGateway === CashfreeGateway::GATEWAY_NAME) {
            return $this->verifyCashfreeExtensionOrder($extension, $orderId);
        }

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
        $payment = $extension->payments()
            ->where('gateway', $activeGateway)
            ->where('payment_purpose', PaymentPurpose::StayExtension->value)
            ->where('gateway_order_id', $orderId)
            ->first();

        if ($payment === null) {
            throw ValidationException::withMessages([
                'order_id' => 'Invalid payment order reference for this stay extension.',
            ]);
        }

        if (! preg_match('/^pay_[A-Za-z0-9_]+$/D', $paymentIdStr)) {
            throw ValidationException::withMessages(['payment' => 'Invalid gateway payment reference.']);
        }

        if ($payment->isCaptured()
            && $payment->gateway_payment_id === $paymentIdStr
            && ($payment->status !== PaymentStatus::Captured || ! $extension->isAwaitingPayment())) {
            return $extension->fresh() ?? $extension;
        }

        $this->capture->execute($payment, $this->gateway->fetchPayment($paymentIdStr, $orderId), $paymentIdStr);

        return $extension->fresh() ?? $extension;
    }

    private function verifyCashfreeExtensionOrder(ReservationExtension $extension, string $orderId): ReservationExtension
    {
        if (! CashfreeGateway::isCashfreeOrderId($orderId)) {
            throw ValidationException::withMessages(['order_id' => 'Invalid Cashfree order reference format.']);
        }

        /** @var ReservationPayment|null $payment */
        $payment = $extension->payments()
            ->where('gateway', CashfreeGateway::GATEWAY_NAME)
            ->where('payment_purpose', PaymentPurpose::StayExtension->value)
            ->where('gateway_order_id', $orderId)
            ->first();

        if ($payment === null) {
            throw ValidationException::withMessages([
                'order_id' => 'Invalid payment order reference for this stay extension.',
            ]);
        }

        if ($payment->isCaptured()
            && filled($payment->gateway_payment_id)
            && ($payment->status !== PaymentStatus::Captured || ! $extension->isAwaitingPayment())) {
            return $extension->fresh() ?? $extension;
        }

        $order = $this->gateway->fetchOrder($orderId);
        if (($order['id'] ?? null) !== $orderId
            || ($order['amount'] ?? null) !== $payment->amount_minor
            || strtoupper((string) ($order['currency'] ?? '')) !== strtoupper($payment->currency)) {
            throw ValidationException::withMessages([
                'payment' => 'Cashfree order metadata does not match this stay extension payment.',
            ]);
        }

        $orderPayments = $this->gateway->fetchOrderPayments($orderId);
        $successfulPayments = array_values(array_filter(
            $orderPayments,
            static fn (array $item): bool => ($item['status'] ?? null) === 'captured' && filled($item['id'] ?? null),
        ));

        if (($order['status'] ?? null) !== 'paid' || $successfulPayments === []) {
            throw ValidationException::withMessages([
                'payment' => 'Stay extension payment is not yet confirmed as paid by Cashfree.',
            ]);
        }

        $authoritativePayment = $successfulPayments[0];
        $this->capture->execute($payment, $authoritativePayment, (string) $authoritativePayment['id']);

        return $extension->fresh() ?? $extension;
    }
}
