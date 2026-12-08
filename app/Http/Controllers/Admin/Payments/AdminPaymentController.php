<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Payments;

use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\ReconcilePaymentRefund;
use App\Contracts\PaymentGateway;
use App\Enums\CaseCategory;
use App\Enums\CaseStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationExtensionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Payments\CreateAdminRefundRequest;
use App\Models\Admin;
use App\Models\CustomerProtectionCase;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class AdminPaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizePaymentView($request);
        $status = $request->query('status');
        $search = $request->query('search');

        $query = ReservationPayment::query()
            ->with(['reservation.property', 'user', 'extension'])
            ->latest('id');

        if (is_string($status) && $status !== '' && PaymentStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        if (is_string($search) && trim($search) !== '') {
            $term = trim($search);
            $query->where(function (Builder $q) use ($term): void {
                $q->where('gateway_order_id', 'like', "%{$term}%")
                    ->orWhere('gateway_payment_id', 'like', "%{$term}%")
                    ->orWhereHas('reservation', function (Builder $rq) use ($term): void {
                        $rq->where('booking_reference', 'like', "%{$term}%");
                    })
                    ->orWhereHas('user', function (Builder $uq) use ($term): void {
                        $uq->where('name', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%");
                    });
            });
        }

        $payments = $query->paginate(15)->withQueryString()->through(fn (ReservationPayment $p): array => [
            'id' => $p->id,
            'payment_purpose' => $p->payment_purpose->value,
            'extension_reference' => $p->extension?->extension_reference,
            'extension_requires_reconciliation' => $p->extension !== null && $p->extension->requires_refund_review,
            'gateway' => $p->gateway,
            'gateway_order_id' => $p->gateway_order_id,
            'gateway_payment_id' => $p->gateway_payment_id,
            'amount_minor' => $p->amount_minor,
            'refunded_amount_minor' => $p->refunded_amount_minor,
            'currency_code' => $p->currency,
            'status' => $p->status->value,
            'status_label' => $p->status->label(),
            'payment_method' => $p->payment_method,
            'customer_name' => $p->user?->name,
            'customer_email' => $p->user?->email,
            'booking_reference' => $p->reservation?->booking_reference,
            'property_name' => $p->reservation?->property?->name,
            'captured_at' => $p->captured_at?->toISOString(),
            'created_at' => $p->created_at?->toISOString(),
        ]);

        return Inertia::render('admin/payments/index', [
            'payments' => $payments,
            'filters' => [
                'status' => is_string($status) ? $status : '',
                'search' => is_string($search) ? $search : '',
            ],
            'statusOptions' => collect(PaymentStatus::cases())->map(fn (PaymentStatus $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ])->values()->all(),
        ]);
    }

    public function show(Request $request, ReservationPayment $payment): Response
    {
        $admin = $this->authorizePaymentView($request);
        $payment->loadMissing([
            'reservation.property.city',
            'reservation.roomType',
            'extension',
            'user',
            'refunds.initiatedByAdmin',
        ]);

        $refundableBalance = $payment->refundableBalanceMinor();
        $hasUnresolvedRefund = $payment->hasUnresolvedRefund();

        $activeGateway = app(PaymentGateway::class)->gatewayName();
        $isActiveGatewayPayment = $payment->gateway === $activeGateway;

        return Inertia::render('admin/payments/show', [
            'status' => $request->session()->get('status'),
            'refund_request_key' => (string) Str::uuid(),
            'can_view_reservation' => $admin->hasPermission('bookings.view') || $admin->hasPermission('bookings.manage'),
            'payment' => [
                'id' => $payment->id,
                'payment_purpose' => $payment->payment_purpose->value,
                'extension_reference' => $payment->extension?->extension_reference,
                'extension_status' => $payment->extension?->status->value,
                'extension_status_label' => $payment->extension?->status->label(),
                'extension_requires_reconciliation' => $payment->extension !== null
                    && ($payment->extension->status === ReservationExtensionStatus::RequiresReconciliation
                        || $payment->extension->requires_refund_review),
                'extension_failure_reason' => $payment->extension?->failure_reason,
                'gateway' => $payment->gateway,
                'gateway_mode' => $payment->gateway_mode,
                'gateway_order_id' => $payment->gateway_order_id,
                'provider_order_reference' => $payment->provider_order_reference,
                'gateway_payment_id' => $payment->gateway_payment_id,
                'is_historical_gateway' => ! $isActiveGatewayPayment,
                'amount_minor' => $payment->amount_minor,
                'refunded_amount_minor' => $payment->refunded_amount_minor,
                'refundable_balance_minor' => $refundableBalance,
                'currency_code' => $payment->currency,
                'status' => $payment->status->value,
                'status_label' => $payment->status->label(),
                'payment_method' => $payment->payment_method,
                'failure_reason' => $payment->failure_reason,
                'captured_at' => $payment->captured_at?->toISOString(),
                'failed_at' => $payment->failed_at?->toISOString(),
                'created_at' => $payment->created_at?->toISOString(),
                'has_unresolved_refund' => $hasUnresolvedRefund,
                'can_reconcile_refunds' => $admin->canRefundPayments() && $isActiveGatewayPayment,
                'can_refund' => $admin->canRefundPayments() && $isActiveGatewayPayment && $refundableBalance > 0 && $payment->isCaptured() && ! $hasUnresolvedRefund,
            ],
            'reservation' => [
                'id' => $payment->reservation->id,
                'booking_reference' => $payment->reservation->booking_reference,
                'status' => $payment->reservation->status->value,
                'status_label' => $payment->reservation->statusLabel(),
                'property_name' => $payment->reservation->property?->name,
                'room_type_name' => $payment->reservation->roomType?->name,
                'check_in_date' => $payment->reservation->check_in_date->toDateString(),
                'checkout_date' => $payment->reservation->effectiveCheckoutDate()->toDateString(),
                'original_checkout_date' => $payment->reservation->checkout_date->toDateString(),
                'is_extended' => $payment->reservation->hasConfirmedExtensions(),
                'requires_refund_review' => (bool) $payment->reservation->requires_refund_review,
                'payment_purpose' => $payment->payment_purpose->value,
                'extension_reference' => $payment->extension?->extension_reference,
                'total_amount_minor' => $payment->reservation->combinedTotalAmountMinor(),
            ],
            'customer' => [
                'id' => $payment->user?->id,
                'name' => $payment->user?->name,
                'email' => $payment->user?->email,
                'phone' => $payment->user?->phone,
            ],
            'refunds' => $payment->refunds->map(fn ($r): array => [
                'id' => $r->id,
                'gateway' => $r->gateway ?? $payment->gateway,
                'gateway_refund_id' => $r->gateway_refund_id,
                'provider_refund_reference' => $r->provider_refund_reference,
                'refund_arn' => $r->refund_arn,
                'amount_minor' => $r->amount_minor,
                'currency_code' => $r->currency,
                'status' => $r->status->value,
                'status_label' => $r->status->label(),
                'reason' => $r->reason,
                'failure_reason' => $r->failure_reason,
                'can_reconcile' => $r->gateway_refund_id === null && in_array($r->status, [RefundStatus::Uncertain, RefundStatus::Pending, RefundStatus::Processing, RefundStatus::Failed], true),
                'admin_name' => $r->initiatedByAdmin?->name,
                'processed_at' => $r->gateway_processed_at?->toISOString(),
                'created_at' => $r->created_at?->toISOString(),
            ])->values()->all(),
        ]);
    }

    public function refund(
        CreateAdminRefundRequest $request,
        ReservationPayment $payment,
        InitiateAdminRefund $action,
    ): RedirectResponse {
        $admin = $request->user('admin');
        if (! $admin instanceof Admin) {
            abort(403);
        }

        $validated = $request->validated();
        $amountMinor = (int) $validated['amount_minor'];
        $reason = (string) $validated['reason'];
        $payment->loadMissing('extension');

        $caseId = null;
        if ($payment->isStayExtension() && $payment->extension !== null) {
            $caseId = CustomerProtectionCase::query()
                ->where('reservation_id', $payment->reservation_id)
                ->where('category', CaseCategory::PaymentProblem)
                ->where('status', CaseStatus::RefundReview)
                ->where('description', 'like', '%'.$payment->extension->extension_reference.'%')
                ->orderByDesc('id')
                ->value('id');
        }

        $refund = $action->execute($payment, $admin, $amountMinor, $reason, $validated['idempotency_key'] ?? null, is_int($caseId) ? $caseId : null);

        $gatewayLabel = ucfirst($payment->gateway ?: 'cashfree');

        return back()->with('status', match ($refund->status) {
            RefundStatus::Uncertain => "{$gatewayLabel} has not confirmed this refund. Reconcile the existing refund before trying again.",
            RefundStatus::Failed => "{$gatewayLabel} reported that the refund failed.",
            RefundStatus::Processed => "{$gatewayLabel} confirmed that the refund was processed.",
            default => "{$gatewayLabel} is processing the refund.",
        });
    }

    public function reconcileRefund(
        Request $request,
        ReservationPayment $payment,
        ReservationRefund $refund,
        ReconcilePaymentRefund $reconciler,
    ): RedirectResponse {
        $admin = $this->authorizePaymentView($request);
        abort_unless($admin->canRefundPayments(), 403);
        abort_unless($refund->reservation_payment_id === $payment->id, 404);

        $updated = $reconciler->reconcileOrRetrySubmission($refund, allowResubmit: true);
        $gatewayLabel = ucfirst($payment->gateway ?: 'cashfree');

        return back()->with('status', match ($updated?->status) {
            RefundStatus::Processed => "{$gatewayLabel} confirmed that the refund was processed.",
            RefundStatus::Processing => "{$gatewayLabel} is processing the reconciled refund.",
            RefundStatus::Failed => "{$gatewayLabel} rejected or failed the refund attempt and released the payment lock.",
            default => "Refund reconciliation checked; still awaiting {$gatewayLabel} confirmation.",
        });
    }

    private function authorizePaymentView(Request $request): Admin
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && $admin->hasPermission('payments.view'), 403);

        return $admin;
    }
}
