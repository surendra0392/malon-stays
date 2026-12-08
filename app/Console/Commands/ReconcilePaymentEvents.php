<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Actions\Payments\ProcessWebhookEvent;
use App\Contracts\PaymentGateway;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\CashfreeGateway;
use Illuminate\Console\Command;
use Throwable;

class ReconcilePaymentEvents extends Command
{
    protected $signature = 'malon:reconcile-payment-events';

    protected $description = 'Replay stored payment gateway webhook events without submitting a payment.';

    public function handle(
        PaymentGateway $gateway,
        ProcessCashfreeWebhookEvent $processCashfreeWebhook,
        ProcessWebhookEvent $processLegacyWebhook,
    ): int {
        $activeGateway = $gateway->gatewayName();
        $events = PaymentWebhookEvent::query()
            ->where('gateway', $activeGateway)
            ->whereIn('event_type', $activeGateway === CashfreeGateway::GATEWAY_NAME
                ? ProcessCashfreeWebhookEvent::PAYMENT_EVENTS
                : ProcessWebhookEvent::PAYMENT_EVENTS)
            ->whereIn('status', ['received', 'failed', 'unresolved']);

        $unresolved = 0;
        foreach ($events->lazyById() as $event) {
            try {
                $outcome = $activeGateway === CashfreeGateway::GATEWAY_NAME
                    ? $processCashfreeWebhook->replayStoredEvent($event)
                    : $processLegacyWebhook->replayPayment($event);

                if ($outcome === 'unresolved') {
                    $unresolved++;
                    $this->warn("Payment event {$event->event_id} is still unresolved.");
                }
            } catch (Throwable $exception) {
                $unresolved++;
                $this->warn("Payment event {$event->event_id} could not be replayed.");
                report($exception);
            }
        }

        $this->info("Payment event reconciliation finished with {$unresolved} unresolved events.");

        return $unresolved === 0 ? self::SUCCESS : self::FAILURE;
    }
}
