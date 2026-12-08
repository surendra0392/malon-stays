<?php

declare(strict_types=1);

namespace App\Http\Controllers\Customer;

use App\Actions\Payments\InitiateExtensionPaymentOrder;
use App\Actions\Payments\VerifyExtensionCheckoutPayment;
use App\Actions\Reservations\CancelStayExtension;
use App\Actions\Reservations\CreateStayExtension;
use App\Enums\ReservationExtensionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\VerifyPaymentRequest;
use App\Http\Requests\Reservations\StoreStayExtensionRequest;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\User;
use App\Services\Reservations\StayExtensionQuoteService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class StayExtensionController extends Controller
{
    public function options(
        Request $request,
        Reservation $reservation,
        StayExtensionQuoteService $quoteService,
    ): JsonResponse {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id) {
            abort(403);
        }

        $options = $quoteService->getOptions($reservation, $user);

        if ($options['active_extension'] instanceof ReservationExtension) {
            $options['active_extension'] = $this->serializeExtension($options['active_extension']);
        }

        return response()->json($options);
    }

    public function store(
        StoreStayExtensionRequest $request,
        Reservation $reservation,
        CreateStayExtension $action,
    ): JsonResponse {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id) {
            abort(403);
        }

        try {
            $extension = $action->execute($reservation, $user, $request->validated());

            return response()->json([
                'message' => 'Stay extension hold created. Complete payment before deadline to confirm instantly.',
                'extension' => $this->serializeExtension($extension),
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->validator->errors()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function initiatePayment(
        Request $request,
        Reservation $reservation,
        ReservationExtension $extension,
        InitiateExtensionPaymentOrder $action,
    ): JsonResponse {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id || $extension->reservation_id !== $reservation->id) {
            abort(403);
        }

        try {
            $rawKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');
            $idempotencyKey = is_string($rawKey) && trim($rawKey) !== '' ? trim($rawKey) : null;
            $payload = $action->execute($extension, $user, $idempotencyKey);

            return response()->json($payload);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->validator->errors()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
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

    public function verifyPayment(
        VerifyPaymentRequest $request,
        Reservation $reservation,
        ReservationExtension $extension,
        VerifyExtensionCheckoutPayment $action,
    ): RedirectResponse|JsonResponse {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id || $extension->reservation_id !== $reservation->id) {
            abort(403);
        }

        try {
            $updated = $action->execute(
                $extension,
                $user,
                $request->resolvedOrderId(),
                $request->resolvedPaymentId(),
                $request->resolvedSignature(),
            );
        } catch (ConnectionException|RuntimeException $e) {
            $message = 'Unable to verify extension payment with Cashfree right now. If funds were debited, your extension will synchronize automatically.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                ], 502);
            }

            return redirect()
                ->route('reservations.show', $reservation)
                ->withErrors(['payment' => $message]);
        }

        $flashMessage = $updated->status === ReservationExtensionStatus::RequiresReconciliation
            ? 'Payment received, but stay extension requires operations reconciliation. Your original stay remains protected.'
            : sprintf(
                'Stay extended! Your new checkout date is %s at 08:00 IST.',
                $updated->new_checkout_date->format('d M Y'),
            );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $flashMessage,
                'extension' => $this->serializeExtension($updated),
            ]);
        }

        return redirect()
            ->route('reservations.show', $reservation)
            ->with('status', $flashMessage);
    }

    public function cancel(
        Request $request,
        Reservation $reservation,
        ReservationExtension $extension,
        CancelStayExtension $action,
    ): RedirectResponse|JsonResponse {
        $user = $request->user();
        if (! $user instanceof User || $reservation->user_id !== $user->id || $extension->reservation_id !== $reservation->id) {
            abort(403);
        }

        try {
            $cancelled = $action->execute($extension, $user);

            $message = 'Pending stay extension cancelled. Your original booking remains unchanged.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                    'extension' => $this->serializeExtension($cancelled),
                ]);
            }

            return redirect()
                ->route('reservations.show', $reservation)
                ->with('status', $message);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->validator->errors()->first() ?: $e->getMessage(),
                    'errors' => $e->errors(),
                ], 422);
            }

            return back()->withErrors($e->errors());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeExtension(ReservationExtension $extension): array
    {
        $extension->loadMissing('payments');

        $latestPayment = $extension->payments->first(static fn (ReservationPayment $p): bool => $p->isCaptured())
            ?? $extension->payments->sortByDesc('id')->first();

        return [
            'id' => $extension->id,
            'extension_reference' => $extension->extension_reference,
            'sequence_number' => (int) $extension->sequence_number,
            'status' => $extension->status->value,
            'status_label' => $extension->status->label(),
            'status_semantic' => $extension->status->semantic(),
            'duration_type' => $extension->duration_type,
            'duration_label' => match ($extension->duration_type) {
                'daily' => 'Daily Stay (+1 day)',
                'weekly' => 'Weekly Stay (+7 days)',
                'monthly' => 'Monthly Stay (+30 days)',
                default => $extension->durationLabel(),
            },
            'duration_quantity' => (int) $extension->duration_quantity,
            'additional_days' => (int) $extension->additional_days,
            'previous_checkout_date' => $extension->previous_checkout_date->toDateString(),
            'new_checkout_date' => $extension->new_checkout_date->toDateString(),
            'unit_rate_minor' => (int) $extension->unit_rate_minor,
            'total_amount_minor' => (int) $extension->total_amount_minor,
            'currency_code' => $extension->currency_code,
            'payment_deadline_at' => $extension->payment_deadline_at?->toISOString(),
            'confirmed_at' => $extension->confirmed_at?->toISOString(),
            'expired_at' => $extension->expired_at?->toISOString(),
            'cancelled_at' => $extension->cancelled_at?->toISOString(),
            'failed_at' => $extension->failed_at?->toISOString(),
            'failure_reason' => $extension->failure_reason,
            'requires_refund_review' => (bool) $extension->requires_refund_review,
            'reconciliation_reason' => is_array($extension->metadata) && isset($extension->metadata['reconciliation_reason'])
                ? (string) $extension->metadata['reconciliation_reason']
                : $extension->failure_reason,
            'is_awaiting_payment' => $extension->isAwaitingPayment(),
            'is_confirmed' => $extension->isConfirmed(),
            'requires_reconciliation' => $extension->status === ReservationExtensionStatus::RequiresReconciliation,
            'can_pay' => $extension->canAcceptPayment(),
            'can_cancel' => $extension->isAwaitingPayment(),
            'payment_summary' => $latestPayment !== null ? [
                'id' => $latestPayment->id,
                'gateway_payment_id' => $latestPayment->gateway_payment_id,
                'status' => $latestPayment->status->value,
                'status_label' => $latestPayment->status->label(),
                'amount_minor' => (int) $latestPayment->amount_minor,
                'payment_method' => $latestPayment->payment_method,
                'captured_at' => $latestPayment->captured_at?->toIso8601String(),
            ] : null,
        ];
    }
}
