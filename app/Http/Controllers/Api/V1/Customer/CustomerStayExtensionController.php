<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Customer;

use App\Actions\Payments\InitiateExtensionPaymentOrder;
use App\Actions\Payments\RecordCapturedPayment;
use App\Actions\Payments\VerifyExtensionCheckoutPayment;
use App\Actions\Reservations\CancelStayExtension;
use App\Actions\Reservations\CreateStayExtension;
use App\Enums\ReservationExtensionStatus;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Payments\VerifyPaymentRequest;
use App\Http\Requests\Reservations\StoreStayExtensionRequest;
use App\Http\Resources\Api\V1\ReservationResource;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\User;
use App\Services\Reservations\StayExtensionQuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class CustomerStayExtensionController extends ApiController
{
    public function options(
        Request $request,
        string $reference,
        StayExtensionQuoteService $quoteService,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $reservation = $this->findCustomerReservation($user, $reference);
        if ($reservation === null) {
            return $this->error("Reservation '{$reference}' not found.", 'RESERVATION_NOT_FOUND', 404);
        }

        $options = $quoteService->getOptions($reservation, $user);

        if ($options['active_extension'] instanceof ReservationExtension) {
            $options['active_extension'] = $this->serializeExtension($options['active_extension']);
        }

        if (is_array($options['packages'] ?? null)) {
            $options['packages'] = array_map(static function (array $pkg): array {
                $pkg['unit_rate_paise'] = (int) ($pkg['unit_rate_minor'] ?? 0);
                $pkg['total_amount_paise'] = (int) ($pkg['total_amount_minor'] ?? 0);

                return $pkg;
            }, $options['packages']);
        }

        return $this->success($options, 'Stay extension options retrieved successfully.');
    }

    public function store(
        StoreStayExtensionRequest $request,
        string $reference,
        CreateStayExtension $action,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $reservation = $this->findCustomerReservation($user, $reference);
        if ($reservation === null) {
            return $this->error("Reservation '{$reference}' not found.", 'RESERVATION_NOT_FOUND', 404);
        }

        try {
            $extension = $action->execute($reservation, $user, $request->validated());

            return $this->success(
                $this->serializeExtension($extension),
                'Stay extension hold created. Complete payment within 15 minutes to confirm instantly.',
                201,
            );
        } catch (ValidationException $e) {
            return $this->error(
                $e->validator->errors()->first() ?: $e->getMessage(),
                'EXTENSION_CREATION_FAILED',
                422,
                $e->errors(),
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->error($e->getMessage(), 'EXTENSION_CREATION_FAILED', 422);
        } catch (Throwable $e) {
            Log::error('API stay extension creation failed unexpectedly: '.$e->getMessage(), [
                'exception' => $e,
                'booking_reference' => $reference,
                'user_id' => $user->id,
            ]);

            return $this->error('Unable to create stay extension right now. Please try again.', 'EXTENSION_CREATION_ERROR', 500);
        }
    }

    public function initiatePayment(
        Request $request,
        string $reference,
        string $extensionReference,
        InitiateExtensionPaymentOrder $action,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $extension = $this->findCustomerExtension($user, $reference, $extensionReference);
        if ($extension === null) {
            return $this->error("Stay extension '{$extensionReference}' not found.", 'EXTENSION_NOT_FOUND', 404);
        }

        if (! $extension->isAwaitingPayment()) {
            return $this->error('This stay extension is not currently awaiting payment.', 'EXTENSION_NOT_AWAITING_PAYMENT', 422);
        }

        if ($extension->isPaymentDeadlineExpired()) {
            return $this->error('The payment window for this stay extension has expired.', 'EXTENSION_PAYMENT_WINDOW_EXPIRED', 422);
        }

        try {
            $rawKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');
            $idempotencyKey = is_string($rawKey) && trim($rawKey) !== '' ? trim($rawKey) : null;
            $payload = $action->execute($extension, $user, $idempotencyKey);

            return $this->success($payload, 'Extension payment order initiated successfully.');
        } catch (ValidationException $e) {
            return $this->error($e->getMessage(), 'EXTENSION_PAYMENT_INITIATION_FAILED', 422, $e->errors());
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->error($e->getMessage(), 'EXTENSION_PAYMENT_INITIATION_FAILED', 422);
        } catch (Throwable $e) {
            Log::error('API extension payment initiation failed unexpectedly: '.$e->getMessage(), [
                'exception' => $e,
                'booking_reference' => $reference,
                'extension_reference' => $extensionReference,
            ]);

            return $this->error('Unable to initiate extension payment right now. Please try again.', 'EXTENSION_PAYMENT_INITIATION_ERROR', 500);
        }
    }

    public function verifyPayment(
        VerifyPaymentRequest $request,
        string $reference,
        string $extensionReference,
        VerifyExtensionCheckoutPayment $action,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $extension = $this->findCustomerExtension($user, $reference, $extensionReference);
        if ($extension === null) {
            return $this->error("Stay extension '{$extensionReference}' not found.", 'EXTENSION_NOT_FOUND', 404);
        }

        try {
            $updated = $action->execute(
                $extension,
                $user,
                $request->resolvedOrderId(),
                $request->resolvedPaymentId(),
                $request->resolvedSignature(),
            );

            $reservation = $updated->reservation()->with([
                'property.city',
                'property.media',
                'roomType',
                'payments.extension',
                'refunds',
                'review',
                'user.identityVerification',
                'allocations.room',
                'extensions.payments',
            ])->firstOrFail();

            return $this->success(
                [
                    'extension' => $this->serializeExtension($updated),
                    'reservation' => new ReservationResource($reservation),
                ],
                $updated->status === ReservationExtensionStatus::RequiresReconciliation
                    ? 'Payment received. Your stay extension requires operations reconciliation.'
                    : 'Payment verified successfully. Your stay extension is confirmed.',
            );
        } catch (ValidationException $e) {
            return $this->error($e->getMessage(), 'EXTENSION_PAYMENT_VERIFICATION_FAILED', 422, $e->errors());
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->error($e->getMessage(), 'EXTENSION_PAYMENT_VERIFICATION_FAILED', 422);
        } catch (Throwable $e) {
            Log::error('API extension payment verification failed unexpectedly: '.$e->getMessage(), [
                'exception' => $e,
                'booking_reference' => $reference,
                'extension_reference' => $extensionReference,
            ]);

            return $this->error('Unable to verify extension payment right now. Please check your stay status shortly.', 'EXTENSION_PAYMENT_VERIFICATION_ERROR', 500);
        }
    }

    public function paymentStatus(
        Request $request,
        string $reference,
        string $extensionReference,
        RecordCapturedPayment $reconcileCaptured,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $extension = $this->findCustomerExtension($user, $reference, $extensionReference);
        if ($extension === null) {
            return $this->error("Stay extension '{$extensionReference}' not found.", 'EXTENSION_NOT_FOUND', 404);
        }

        $extension->loadMissing(['reservation', 'payments']);

        $latestPayment = $extension->payments->first(static fn (ReservationPayment $p): bool => $p->isCaptured())
            ?? $extension->payments->sortByDesc('id')->first();

        if ($extension->status === ReservationExtensionStatus::AwaitingPayment && $latestPayment instanceof ReservationPayment) {
            $reconcileCaptured->reconcilePendingOrderFromGateway($latestPayment);
            $extension = $extension->fresh(['reservation', 'payments']) ?? $extension;
            $latestPayment = $extension->payments->first(static fn (ReservationPayment $p): bool => $p->isCaptured())
                ?? $extension->payments->sortByDesc('id')->first();
        }

        return $this->success([
            'booking_reference' => $extension->reservation->booking_reference,
            'extension_reference' => $extension->extension_reference,
            'status' => $extension->status->value,
            'status_label' => $extension->status->label(),
            'can_pay' => $extension->canAcceptPayment(),
            'is_confirmed' => $extension->isConfirmed(),
            'requires_reconciliation' => $extension->status === ReservationExtensionStatus::RequiresReconciliation,
            'requires_refund_review' => (bool) $extension->requires_refund_review,
            'has_captured_payment' => $extension->successfulPayment()->exists(),
            'payment_deadline_at' => $extension->payment_deadline_at?->toIso8601String(),
            'is_deadline_expired' => $extension->isPaymentDeadlineExpired(),
            'new_checkout_date' => $extension->new_checkout_date->toDateString(),
            'latest_payment' => $latestPayment !== null ? [
                'id' => $latestPayment->id,
                'gateway' => $latestPayment->gateway,
                'status' => $latestPayment->status->value,
                'status_label' => $latestPayment->status->label(),
                'amount_minor' => (int) $latestPayment->amount_minor,
                'amount_paise' => (int) $latestPayment->amount_minor,
                'refunded_amount_minor' => (int) $latestPayment->refunded_amount_minor,
                'failure_reason' => $latestPayment->failure_reason,
                'captured_at' => $latestPayment->captured_at?->toIso8601String(),
                'failed_at' => $latestPayment->failed_at?->toIso8601String(),
            ] : null,
        ]);
    }

    public function cancel(
        Request $request,
        string $reference,
        string $extensionReference,
        CancelStayExtension $action,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $extension = $this->findCustomerExtension($user, $reference, $extensionReference);
        if ($extension === null) {
            return $this->error("Stay extension '{$extensionReference}' not found.", 'EXTENSION_NOT_FOUND', 404);
        }

        try {
            $cancelled = $action->execute($extension, $user);

            $reservation = $cancelled->reservation()->with([
                'property.city',
                'property.media',
                'roomType',
                'payments.extension',
                'refunds',
                'review',
                'user.identityVerification',
                'allocations.room',
                'extensions.payments',
            ])->firstOrFail();

            return $this->success(
                [
                    'extension' => $this->serializeExtension($cancelled),
                    'reservation' => new ReservationResource($reservation),
                ],
                'Pending stay extension cancelled successfully.',
            );
        } catch (ValidationException $e) {
            return $this->error(
                $e->validator->errors()->first() ?: $e->getMessage(),
                'EXTENSION_CANCELLATION_FAILED',
                422,
                $e->errors(),
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->error($e->getMessage(), 'EXTENSION_CANCELLATION_FAILED', 422);
        }
    }

    private function findCustomerReservation(User $user, string $reference): ?Reservation
    {
        return Reservation::query()
            ->where('booking_reference', $reference)
            ->where('user_id', $user->id)
            ->first();
    }

    private function findCustomerExtension(User $user, string $bookingReference, string $extensionReference): ?ReservationExtension
    {
        return ReservationExtension::query()
            ->where('extension_reference', $extensionReference)
            ->where('user_id', $user->id)
            ->whereHas('reservation', static function ($q) use ($bookingReference, $user): void {
                $q->where('booking_reference', $bookingReference)
                    ->where('user_id', $user->id);
            })
            ->first();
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
            'unit_rate_paise' => (int) $extension->unit_rate_minor,
            'total_amount_paise' => (int) $extension->total_amount_minor,
            'currency_code' => $extension->currency_code,
            'payment_deadline_at' => $extension->payment_deadline_at?->toIso8601String(),
            'confirmed_at' => $extension->confirmed_at?->toIso8601String(),
            'expired_at' => $extension->expired_at?->toIso8601String(),
            'cancelled_at' => $extension->cancelled_at?->toIso8601String(),
            'failed_at' => $extension->failed_at?->toIso8601String(),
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
