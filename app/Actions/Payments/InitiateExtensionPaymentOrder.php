<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ReservationExtensionStatus;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\User;
use App\Services\Payments\CashfreeGateway;
use App\Services\Reservations\StayExtensionEligibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class InitiateExtensionPaymentOrder
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly StayExtensionEligibilityService $eligibility,
    ) {}

    /**
     * @return array{
     *     gateway: string,
     *     mode: string,
     *     key: string,
     *     key_id: string,
     *     payment_id: int,
     *     order_id: string,
     *     gateway_order_id: string,
     *     cf_order_id: string|null,
     *     payment_session_id: string|null,
     *     return_url: string,
     *     amount: int,
     *     amount_minor: int,
     *     currency: string,
     *     name: string,
     *     description: string,
     *     booking_reference: string,
     *     extension_reference: string,
     *     new_checkout_date: string,
     *     additional_days: int,
     *     prefill: array{name: string, email: string, contact: string},
     *     notes: array<string, string>,
     *     theme: array{color: string},
     * }
     */
    public function execute(ReservationExtension $extension, User $user, ?string $idempotencyKey = null): array
    {
        if ($extension->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'extension' => 'You are not authorised to pay for this stay extension.',
            ]);
        }

        if ($extension->total_amount_minor < 100) {
            throw new InvalidArgumentException('Minimum payment order amount is 100 paise.');
        }

        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Extension payment initiation requires its own transaction so the order attempt can be committed before dispatch.');
        }

        [$lockedReservation, $lockedExtension, $payment, $dispatch] = $this->claimOrder($extension, $user, $idempotencyKey);
        $receipt = $this->orderReceipt($lockedExtension, $payment);
        $temporary = str_starts_with($payment->gateway_order_id, 'temp_');

        try {
            $order = match (true) {
                $dispatch => $this->gateway->createOrder($lockedReservation, $payment),
                $temporary => $this->gateway->fetchOrderByReceipt($receipt),
                default => $this->gateway->fetchOrder($payment->gateway_order_id),
            };
        } catch (ConnectionException $e) {
            throw new RuntimeException('The payment gateway is unavailable. Retry to check the existing extension payment order.', previous: $e);
        } catch (RuntimeException $e) {
            if ($dispatch) {
                $code = $e->getCode();
                $confirmedMissingOnServer = ($code >= 400 && $code < 500 && $code !== 429)
                    || ($code >= 500 && $this->gateway->fetchOrderByReceipt($receipt) === null);

                if ($confirmedMissingOnServer) {
                    ReservationPayment::query()->whereKey($payment->id)
                        ->where('status', PaymentStatus::Created)
                        ->where('gateway_order_id', $payment->gateway_order_id)
                        ->update([
                            'status' => PaymentStatus::Failed,
                            'failure_code' => $code === 401 ? 'ORDER_AUTH_REJECTED' : 'ORDER_CREATION_REJECTED',
                        ]);
                }
            }

            throw $e;
        }

        if ($order === null) {
            throw ValidationException::withMessages([
                'payment' => 'The existing extension payment order is awaiting confirmation from the provider. Please try again shortly.',
            ]);
        }

        $orderId = $this->verifiedOrderId($order, $payment, $receipt);

        [$lockedReservation, $lockedExtension, $payment] = DB::transaction(function () use (
            $lockedReservation,
            $lockedExtension,
            $user,
            $payment,
            $order,
            $orderId,
        ): array {
            $currentRes = Reservation::query()->whereKey($lockedReservation->id)->lockForUpdate()->firstOrFail();
            $currentExt = ReservationExtension::query()->whereKey($lockedExtension->id)->lockForUpdate()->firstOrFail();
            $attempt = $currentExt->payments()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($currentExt->user_id !== $user->id) {
                throw ValidationException::withMessages(['extension' => 'You are not authorised to pay for this stay extension.']);
            }

            if ($attempt->gateway_order_id === $payment->gateway_order_id
                && str_starts_with($attempt->gateway_order_id, 'temp_')) {
                $attempt->forceFill([
                    'gateway_order_id' => $orderId,
                    'provider_order_reference' => is_string($order['cf_order_id'] ?? null) ? $order['cf_order_id'] : $attempt->provider_order_reference,
                    'payment_session_id' => is_string($order['payment_session_id'] ?? null) ? $order['payment_session_id'] : $attempt->payment_session_id,
                    'gateway_mode' => is_string($order['checkout_mode'] ?? null) ? $order['checkout_mode'] : $attempt->gateway_mode,
                    'status' => $attempt->status === PaymentStatus::Created ? PaymentStatus::Pending : $attempt->status,
                    'gateway_order_created_at' => CarbonImmutable::now(),
                    'metadata' => array_merge($order, (array) $attempt->metadata),
                ])->save();
            } elseif ($attempt->gateway_order_id !== $orderId) {
                throw ValidationException::withMessages(['payment' => 'The provider order does not match this extension payment attempt.']);
            } elseif (is_string($order['payment_session_id'] ?? null) && $attempt->payment_session_id !== $order['payment_session_id']) {
                $attempt->forceFill([
                    'payment_session_id' => $order['payment_session_id'],
                    'provider_order_reference' => is_string($order['cf_order_id'] ?? null) ? $order['cf_order_id'] : $attempt->provider_order_reference,
                ])->save();
            }

            return [$currentRes, $currentExt, $attempt];
        }, 3);

        $this->assertExtensionCheckoutAvailable($lockedReservation, $lockedExtension);
        $this->assertOrderMatchesExtension($payment, $lockedExtension, $user);

        if (! in_array($order['status'] ?? null, ['created', 'attempted'], true)
            || ($order['amount_paid'] ?? null) !== 0
            || in_array($payment->status, [PaymentStatus::Authorized, PaymentStatus::Cancelled], true)) {
            throw ValidationException::withMessages([
                'payment' => 'This extension order is no longer available for checkout. Check the existing payment status before trying again.',
            ]);
        }

        $checkoutMode = is_string($order['checkout_mode'] ?? null)
            ? $order['checkout_mode']
            : ($this->gateway instanceof CashfreeGateway ? $this->gateway->getMode() : 'sandbox');
        $returnUrl = rtrim((string) config('app.url', 'http://malon.test'), '/')
            .'/reservations/'.rawurlencode($lockedReservation->booking_reference)
            .'?cf_return=1&cf_purpose=stay_extension&cf_order_id='.rawurlencode($payment->gateway_order_id);

        return [
            'gateway' => $payment->gateway,
            'mode' => $checkoutMode,
            'key' => $this->gateway->getPublicKey(),
            'key_id' => $this->gateway->getPublicKey(),
            'payment_id' => $payment->id,
            'order_id' => $payment->gateway_order_id,
            'gateway_order_id' => $payment->gateway_order_id,
            'cf_order_id' => $payment->provider_order_reference,
            'payment_session_id' => $payment->payment_session_id ?? (is_string($order['payment_session_id'] ?? null) ? $order['payment_session_id'] : null),
            'return_url' => $returnUrl,
            'amount' => $payment->amount_minor,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'name' => 'MalonStays',
            'description' => "Stay Extension {$lockedExtension->extension_reference} (+{$lockedExtension->additional_days}d) · {$lockedReservation->booking_reference}",
            'booking_reference' => $lockedReservation->booking_reference,
            'extension_reference' => $lockedExtension->extension_reference,
            'new_checkout_date' => $lockedExtension->new_checkout_date->toDateString(),
            'additional_days' => (int) $lockedExtension->additional_days,
            'prefill' => [
                'name' => $lockedReservation->contact_name,
                'email' => $lockedReservation->contact_email,
                'contact' => $lockedReservation->contact_phone,
            ],
            'notes' => [
                'booking_reference' => $lockedReservation->booking_reference,
                'reservation_id' => (string) $lockedReservation->id,
                'extension_reference' => $lockedExtension->extension_reference,
                'reservation_extension_id' => (string) $lockedExtension->id,
                'payment_purpose' => PaymentPurpose::StayExtension->value,
            ],
            'theme' => [
                'color' => '#2E2A26',
            ],
        ];
    }

    /** @return array{Reservation, ReservationExtension, ReservationPayment, bool} */
    private function claimOrder(ReservationExtension $extension, User $user, ?string $idempotencyKey): array
    {
        if ($idempotencyKey !== null && ! preg_match('/^[a-zA-Z0-9_.:\/-]{1,64}$/D', $idempotencyKey)) {
            throw ValidationException::withMessages(['payment' => 'The payment request identifier is invalid.']);
        }

        return DB::transaction(function () use ($extension, $user, $idempotencyKey): array {
            $lockedReservation = Reservation::query()->whereKey($extension->reservation_id)->lockForUpdate()->firstOrFail();
            $lockedExtension = ReservationExtension::query()->whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if ($lockedExtension->user_id !== $user->id) {
                throw ValidationException::withMessages(['extension' => 'You are not authorised to pay for this stay extension.']);
            }

            $this->assertExtensionCheckoutAvailable($lockedReservation, $lockedExtension);

            if ($lockedExtension->total_amount_minor < 100) {
                throw new InvalidArgumentException('Minimum payment order amount is 100 paise.');
            }

            $keyed = $idempotencyKey === null
                ? null
                : ReservationPayment::query()->where('idempotency_key', $idempotencyKey)->first();

            $attempts = $lockedExtension->payments()
                ->where('payment_purpose', PaymentPurpose::StayExtension->value)
                ->whereIn('status', [PaymentStatus::Created, PaymentStatus::Pending, PaymentStatus::Authorized, PaymentStatus::Failed])
                ->where(fn ($query) => $query->whereNull('failure_code')->orWhereNotIn('failure_code', ['ORDER_AUTH_REJECTED', 'ORDER_CREATION_REJECTED']))
                ->lockForUpdate()
                ->limit(2)
                ->get();

            if ($attempts->count() > 1) {
                throw ValidationException::withMessages([
                    'payment' => 'This extension has more than one unresolved payment order. Please check status before retrying.',
                ]);
            }

            $payment = $attempts->first();

            if ($keyed !== null && $keyed->id !== $payment?->id) {
                if (! in_array($keyed->failure_code, ['ORDER_AUTH_REJECTED', 'ORDER_CREATION_REJECTED'], true)
                    || $keyed->status !== PaymentStatus::Failed
                    || $keyed->user_id !== $user->id
                    || $keyed->reservation_id !== $lockedReservation->id
                    || $keyed->reservation_extension_id !== $lockedExtension->id
                    || $keyed->payment_purpose !== PaymentPurpose::StayExtension
                    || ! str_starts_with($keyed->gateway_order_id, 'temp_')) {
                    throw ValidationException::withMessages(['payment' => 'This payment request identifier has already been used.']);
                }

                if ($payment === null) {
                    $this->assertOrderMatchesExtension($keyed, $lockedExtension, $user);
                    $keyed->update(['status' => PaymentStatus::Created, 'failure_code' => null, 'failure_description' => null]);

                    return [$lockedReservation, $lockedExtension, $keyed, true];
                }
            }

            if ($payment !== null) {
                $this->assertOrderMatchesExtension($payment, $lockedExtension, $user);

                return [$lockedReservation, $lockedExtension, $payment, false];
            }

            $activeGateway = $this->gateway->gatewayName();
            $receipt = ($activeGateway === CashfreeGateway::GATEWAY_NAME ? 'mln_ord_' : 'mln_ord_').substr(str_replace('-', '', (string) Str::uuid()), 0, 28);
            $payment = $lockedExtension->payments()->create([
                'reservation_id' => $lockedReservation->id,
                'user_id' => $user->id,
                'payment_purpose' => PaymentPurpose::StayExtension->value,
                'reservation_extension_id' => $lockedExtension->id,
                'gateway' => $activeGateway,
                'gateway_mode' => $this->gateway instanceof CashfreeGateway ? $this->gateway->getMode() : null,
                'gateway_order_id' => 'temp_'.$receipt,
                'idempotency_key' => $idempotencyKey ?? (string) Str::uuid(),
                'amount_minor' => $lockedExtension->total_amount_minor,
                'currency' => $lockedExtension->currency_code,
                'status' => PaymentStatus::Created,
                'metadata' => [
                    'gateway_order_receipt' => $receipt,
                    'extension_reference' => $lockedExtension->extension_reference,
                ],
            ]);

            return [$lockedReservation, $lockedExtension, $payment, true];
        }, 3);
    }

    private function assertExtensionCheckoutAvailable(Reservation $reservation, ReservationExtension $extension): void
    {
        if ($extension->status !== ReservationExtensionStatus::AwaitingPayment) {
            throw ValidationException::withMessages([
                'extension' => $extension->status === ReservationExtensionStatus::Confirmed
                    ? 'This stay extension is already confirmed and paid.'
                    : 'Payment cannot be initiated for this extension in its current status.',
            ]);
        }

        if ($extension->payment_deadline_at !== null && ! $extension->payment_deadline_at->isFuture()) {
            throw ValidationException::withMessages([
                'extension' => 'The payment window for this extension has expired.',
            ]);
        }

        if ($extension->successfulPayment()->exists()) {
            throw ValidationException::withMessages([
                'extension' => 'A successful payment has already been recorded for this extension.',
            ]);
        }

        $eval = $this->eligibility->evaluate($reservation);
        if (! $eval['eligible'] && $eval['reason_code'] !== 'pending_extension_exists') {
            throw ValidationException::withMessages([
                'extension' => (string) ($eval['reason'] ?? 'This reservation is no longer eligible for stay extension.'),
            ]);
        }
    }

    private function orderReceipt(ReservationExtension $extension, ReservationPayment $payment): string
    {
        $receipt = $payment->metadata['gateway_order_receipt'] ?? null;

        return is_string($receipt) ? $receipt : $extension->extension_reference;
    }

    private function assertOrderMatchesExtension(ReservationPayment $payment, ReservationExtension $extension, User $user): void
    {
        if ($payment->gateway !== $this->gateway->gatewayName()
            || $payment->user_id !== $user->id
            || $payment->reservation_extension_id !== $extension->id
            || $payment->payment_purpose !== PaymentPurpose::StayExtension
            || $payment->amount_minor !== $extension->total_amount_minor
            || $payment->currency !== $extension->currency_code) {
            throw ValidationException::withMessages([
                'payment' => 'The existing payment order does not match this stay extension.',
            ]);
        }
    }

    /** @param array<string, mixed> $order */
    private function verifiedOrderId(array $order, ReservationPayment $payment, string $receipt): string
    {
        $id = $order['id'] ?? null;
        $validOrderFormat = $payment->gateway === CashfreeGateway::GATEWAY_NAME
            ? CashfreeGateway::isCashfreeOrderId($id)
            : (is_string($id) && preg_match('/^order_[a-zA-Z0-9_]{1,94}$/D', $id) === 1);

        if (! is_string($id) || ! $validOrderFormat
            || ($order['receipt'] ?? null) !== $receipt
            || ($order['amount'] ?? null) !== $payment->amount_minor
            || ($order['currency'] ?? null) !== $payment->currency
            || (! str_starts_with($payment->gateway_order_id, 'temp_') && $id !== $payment->gateway_order_id)) {
            throw ValidationException::withMessages([
                'payment' => 'The provider order does not match this extension payment attempt.',
            ]);
        }

        return $id;
    }
}
