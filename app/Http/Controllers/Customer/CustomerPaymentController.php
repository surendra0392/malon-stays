<?php

declare(strict_types=1);

namespace App\Http\Controllers\Customer;

use App\Actions\Payments\InitiatePaymentOrder;
use App\Actions\Payments\VerifyCheckoutPayment;
use App\Enums\ReservationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\VerifyPaymentRequest;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Kyc\Exceptions\CustomerKycRequiredException;
use App\Services\ReservationData;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;

class CustomerPaymentController extends Controller
{
    public function initiate(
        Request $request,
        Reservation $reservation,
        InitiatePaymentOrder $action,
    ): JsonResponse {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id) {
            abort(403);
        }

        if ($reservation->status->value !== 'awaiting_payment') {
            return response()->json([
                'message' => 'This reservation is not awaiting payment.',
            ], 422);
        }

        if ($reservation->payment_deadline_at !== null && $reservation->payment_deadline_at->isPast()) {
            return response()->json([
                'message' => 'The payment window for this reservation has expired.',
            ], 422);
        }

        try {
            $rawKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');
            $idempotencyKey = is_string($rawKey) && trim($rawKey) !== '' ? trim($rawKey) : null;
            $orderPayload = $action->execute($reservation, $user, $idempotencyKey);

            return response()->json($orderPayload);
        } catch (CustomerKycRequiredException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
                'error_code' => $e->errorCode,
                'kyc_status' => $e->kycStatus->value,
                'action_url' => $e->actionUrl,
            ], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (RuntimeException $e) {
            $status = $e->getCode() === 401 ? 401 : 500;

            return response()->json([
                'message' => $e->getMessage(),
            ], $status);
        }
    }

    public function verify(
        VerifyPaymentRequest $request,
        Reservation $reservation,
        VerifyCheckoutPayment $action,
    ): RedirectResponse {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id) {
            abort(403);
        }

        try {
            $verified = $action->execute(
                $reservation,
                $user,
                $request->resolvedOrderId(),
                $request->resolvedPaymentId(),
                $request->resolvedSignature(),
            );
        } catch (ConnectionException|RuntimeException $e) {
            return redirect()
                ->route('reservations.show', $reservation)
                ->withErrors(['payment' => 'Unable to verify payment with Cashfree right now. If funds were debited, your booking will synchronize automatically.']);
        }

        return redirect()
            ->route('reservations.show', $reservation)
            ->with('status', $verified->requires_refund_review || $verified->status !== ReservationStatus::Confirmed
                ? 'Payment received. Your reservation requires manual review.'
                : 'Payment successful! Your stay reservation is confirmed.');
    }

    /**
     * Authoritative Cashfree hosted/SDK checkout return URL handler.
     * The redirect itself is NEVER proof of payment — always fetches authoritative Cashfree status server-side.
     */
    public function handleReturn(
        Request $request,
        Reservation $reservation,
        VerifyCheckoutPayment $action,
    ): RedirectResponse {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id) {
            abort(403);
        }

        $rawOrderId = $request->query('cf_order_id') ?? $request->query('order_id');
        $orderId = is_string($rawOrderId) ? trim($rawOrderId) : '';
        if ($orderId === '') {
            $latest = $reservation->payments()->latest('id')->first();
            $orderId = $latest !== null ? (string) $latest->gateway_order_id : '';
        }

        if ($orderId === '') {
            return redirect()
                ->route('reservations.show', $reservation)
                ->withErrors(['payment' => 'No payment order reference was found for this reservation.']);
        }

        try {
            $verified = $action->execute($reservation, $user, $orderId);
        } catch (ValidationException $e) {
            return redirect()
                ->route('reservations.show', $reservation)
                ->withErrors($e->errors());
        } catch (ConnectionException|RuntimeException $e) {
            return redirect()
                ->route('reservations.show', $reservation)
                ->withErrors(['payment' => 'Payment confirmation is pending verification from Cashfree. Please refresh shortly.']);
        }

        return redirect()
            ->route('reservations.show', $reservation)
            ->with('status', $verified->requires_refund_review || $verified->status !== ReservationStatus::Confirmed
                ? 'Payment received. Your reservation requires manual review.'
                : 'Payment successful! Your stay reservation is confirmed.');
    }

    public function receipt(
        Request $request,
        Reservation $reservation,
        ReservationData $reservationData,
    ): Response {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id) {
            abort(403);
        }

        $reservation->loadMissing(['payments', 'successfulPayment', 'property', 'roomType']);

        abort_unless(
            $reservation->status === ReservationStatus::Confirmed
                && ($reservation->successfulPayment !== null || $reservation->total_amount_minor === 0),
            404,
            'Receipt is only available for confirmed paid reservations.',
        );

        return Inertia::render('reservations/receipt', [
            'reservation' => $reservationData->detail($reservation, 'customer'),
        ]);
    }
}
