<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\User;
use App\Services\Kyc\CustomerKycEligibilityService;
use App\Services\Payments\CashfreeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class InitiatePaymentOrder
{
    private readonly CustomerKycEligibilityService $kycEligibility;

    public function __construct(
        private readonly PaymentGateway $gateway,
        ?CustomerKycEligibilityService $kycEligibility = null,
    ) {
        $this->kycEligibility = $kycEligibility ?? app(CustomerKycEligibilityService::class);
    }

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
     *     prefill: array{name: string, email: string, contact: string},
     *     notes: array<string, string>,
     *     theme: array{color: string},
     * }
     */
    public function execute(Reservation $reservation, User $user, ?string $idempotencyKey = null): array
    {
        $this->assertOwner($reservation, $user);
        $this->kycEligibility->assertEligibleForPaymentInitiation($user, $reservation);

        if ($reservation->total_amount_minor < 100) {
            throw new InvalidArgumentException('Minimum payment order amount is 100 paise.');
        }

        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Payment initiation requires its own transaction so the order attempt can be committed before dispatch.');
        }

        [$locked, $payment, $dispatch] = $this->claimOrder($reservation, $user, $idempotencyKey);
        $receipt = $this->orderReceipt($locked, $payment);
        $temporary = str_starts_with($payment->gateway_order_id, 'temp_');

        try {
            $order = match (true) {
                $dispatch => $this->gateway->createOrder($locked, $payment),
                $temporary => $this->gateway->fetchOrderByReceipt($receipt),
                default => $this->gateway->fetchOrder($payment->gateway_order_id),
            };
        } catch (ConnectionException $e) {
            throw new RuntimeException('The payment gateway is unavailable. Retry to check the existing order.', previous: $e);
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
                'payment' => 'The existing payment order is awaiting confirmation from the provider. Please try again shortly.',
            ]);
        }

        $orderId = $this->verifiedOrderId($order, $payment, $receipt);
        [$locked, $payment] = DB::transaction(function () use ($locked, $user, $payment, $order, $orderId): array {
            $current = Reservation::query()->whereKey($locked->id)->lockForUpdate()->firstOrFail();
            $attempt = $current->payments()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $this->assertOwner($current, $user);

            if ($attempt->gateway_order_id === $payment->gateway_order_id
                && str_starts_with($attempt->gateway_order_id, 'temp_')) {
                // Link a confirmed provider identifier even if checkout expired in flight, so a later capture can be recovered.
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
                throw ValidationException::withMessages(['payment' => 'The provider order does not match this payment attempt.']);
            } elseif (is_string($order['payment_session_id'] ?? null) && $attempt->payment_session_id !== $order['payment_session_id']) {
                $attempt->forceFill([
                    'payment_session_id' => $order['payment_session_id'],
                    'provider_order_reference' => is_string($order['cf_order_id'] ?? null) ? $order['cf_order_id'] : $attempt->provider_order_reference,
                ])->save();
            }

            return [$current, $attempt];
        }, 3);

        $this->assertCheckoutAvailable($locked);
        $this->assertOrderMatchesReservation($payment, $locked, $user);

        if (! in_array($order['status'] ?? null, ['created', 'attempted'], true)
            || ($order['amount_paid'] ?? null) !== 0
            || in_array($payment->status, [PaymentStatus::Authorized, PaymentStatus::Cancelled], true)) {
            throw ValidationException::withMessages([
                'payment' => 'This order is no longer available for checkout. Check the existing payment before trying again.',
            ]);
        }

        $checkoutMode = is_string($order['checkout_mode'] ?? null)
            ? $order['checkout_mode']
            : ($this->gateway instanceof CashfreeGateway ? $this->gateway->getMode() : 'sandbox');
        $returnUrl = rtrim((string) config('app.url', 'http://malon.test'), '/')
            .'/reservations/'.rawurlencode($locked->booking_reference)
            .'/payment/return?cf_order_id='.rawurlencode($payment->gateway_order_id);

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
            'description' => "Stay at {$locked->snapshot_property_name} ({$locked->booking_reference})",
            'booking_reference' => $locked->booking_reference,
            'prefill' => [
                'name' => $locked->contact_name,
                'email' => $locked->contact_email,
                'contact' => $locked->contact_phone,
            ],
            'notes' => [
                'booking_reference' => $locked->booking_reference,
                'reservation_id' => (string) $locked->id,
            ],
            'theme' => [
                'color' => '#2E2A26',
            ],
        ];
    }

    /** @return array{Reservation, ReservationPayment, bool} */
    private function claimOrder(Reservation $reservation, User $user, ?string $idempotencyKey): array
    {
        if ($idempotencyKey !== null && ! preg_match('/^[a-zA-Z0-9_.:\/-]{1,64}$/D', $idempotencyKey)) {
            throw ValidationException::withMessages(['payment' => 'The payment request identifier is invalid.']);
        }

        return DB::transaction(function () use ($reservation, $user, $idempotencyKey): array {
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $this->assertOwner($locked, $user);
            $this->kycEligibility->assertEligibleForPaymentInitiationLocked($user, $locked);
            $this->assertCheckoutAvailable($locked);

            if ($locked->total_amount_minor < 100) {
                throw new InvalidArgumentException('Minimum payment order amount is 100 paise.');
            }

            $keyed = $idempotencyKey === null
                ? null
                : ReservationPayment::query()->where('idempotency_key', $idempotencyKey)->first();

            // A failed payment does not close its Razorpay order. Repay through that order when the provider still permits checkout.
            $attempts = $locked->payments()
                ->where('payment_purpose', PaymentPurpose::InitialBooking->value)
                ->whereIn('status', [PaymentStatus::Created, PaymentStatus::Pending, PaymentStatus::Authorized, PaymentStatus::Failed])
                ->where(fn ($query) => $query->whereNull('failure_code')->orWhereNotIn('failure_code', ['ORDER_AUTH_REJECTED', 'ORDER_CREATION_REJECTED']))
                ->lockForUpdate()
                ->limit(2)
                ->get();

            if ($attempts->count() > 1) {
                throw ValidationException::withMessages([
                    'payment' => 'This reservation has more than one unresolved payment order. Reconcile them before continuing checkout.',
                ]);
            }

            $payment = $attempts->first();

            if ($keyed !== null && $keyed->id !== $payment?->id) {
                if (! in_array($keyed->failure_code, ['ORDER_AUTH_REJECTED', 'ORDER_CREATION_REJECTED'], true)
                    || $keyed->status !== PaymentStatus::Failed
                    || $keyed->user_id !== $user->id
                    || $keyed->reservation_id !== $locked->id
                    || $keyed->reservation_extension_id !== null
                    || $keyed->payment_purpose !== PaymentPurpose::InitialBooking
                    || ! str_starts_with($keyed->gateway_order_id, 'temp_')) {
                    throw ValidationException::withMessages(['payment' => 'This payment request identifier has already been used.']);
                }

                if ($payment === null) {
                    $this->assertOrderMatchesReservation($keyed, $locked, $user);
                    $keyed->update(['status' => PaymentStatus::Created, 'failure_code' => null, 'failure_description' => null]);

                    return [$locked, $keyed, true];
                }
            }

            if ($payment !== null) {
                $this->assertOrderMatchesReservation($payment, $locked, $user);

                return [$locked, $payment, false];
            }

            $activeGateway = $this->gateway->gatewayName();
            $receipt = ($activeGateway === CashfreeGateway::GATEWAY_NAME ? 'mln_ord_' : 'mln_ord_').substr(str_replace('-', '', (string) Str::uuid()), 0, 28);
            $payment = $locked->payments()->create([
                'user_id' => $user->id,
                'payment_purpose' => PaymentPurpose::InitialBooking->value,
                'gateway' => $activeGateway,
                'gateway_mode' => $this->gateway instanceof CashfreeGateway ? $this->gateway->getMode() : null,
                'gateway_order_id' => 'temp_'.$receipt,
                'idempotency_key' => $idempotencyKey ?? (string) Str::uuid(),
                'amount_minor' => $locked->total_amount_minor,
                'currency' => $locked->currency_code,
                'status' => PaymentStatus::Created,
                'metadata' => ['gateway_order_receipt' => $receipt],
            ]);

            return [$locked, $payment, true];
        }, 3);
    }

    private function assertOwner(Reservation $reservation, User $user): void
    {
        if ($reservation->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'reservation' => 'You are not authorised to pay for this reservation.',
            ]);
        }
    }

    private function assertCheckoutAvailable(Reservation $reservation): void
    {
        if ($reservation->status !== ReservationStatus::AwaitingPayment) {
            throw ValidationException::withMessages([
                'reservation' => $reservation->status === ReservationStatus::Confirmed
                    ? 'This reservation is already confirmed and paid.'
                    : 'Payment cannot be initiated for this reservation at its current status.',
            ]);
        }

        if ($reservation->payment_deadline_at !== null && ! $reservation->payment_deadline_at->isFuture()) {
            throw ValidationException::withMessages([
                'reservation' => 'The payment window for this reservation has expired.',
            ]);
        }

        if ($reservation->payments()
            ->where('payment_purpose', PaymentPurpose::InitialBooking->value)
            ->whereIn('status', [
                PaymentStatus::Captured,
                PaymentStatus::RefundPending,
                PaymentStatus::PartiallyRefunded,
                PaymentStatus::Refunded,
            ])->exists()) {
            throw ValidationException::withMessages([
                'reservation' => 'A successful payment has already been recorded for this reservation.',
            ]);
        }
    }

    private function orderReceipt(Reservation $reservation, ReservationPayment $payment): string
    {
        $receipt = $payment->metadata['gateway_order_receipt'] ?? null;

        return is_string($receipt) ? $receipt : $reservation->booking_reference;
    }

    private function assertOrderMatchesReservation(ReservationPayment $payment, Reservation $reservation, User $user): void
    {
        if ($payment->gateway !== $this->gateway->gatewayName() || $payment->user_id !== $user->id
            || $payment->amount_minor !== $reservation->total_amount_minor || $payment->currency !== $reservation->currency_code) {
            throw ValidationException::withMessages([
                'payment' => 'The existing payment order does not match the current reservation. Reconcile it before starting a new order.',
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
                'payment' => 'The provider order does not match this payment attempt.',
            ]);
        }

        return $id;
    }
}
