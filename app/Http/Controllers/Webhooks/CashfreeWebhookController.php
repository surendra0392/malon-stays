<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class CashfreeWebhookController extends Controller
{
    public function __invoke(Request $request, ProcessCashfreeWebhookEvent $action): JsonResponse
    {
        $rawPayload = (string) $request->getContent();
        $signature = (string) $request->header('x-webhook-signature', '');
        $timestamp = (string) $request->header('x-webhook-timestamp', '');

        if ($rawPayload === '' || trim($signature) === '' || trim($timestamp) === '') {
            throw new BadRequestHttpException('Missing Cashfree webhook signature, timestamp, or payload.');
        }

        try {
            $idempotencyKey = $request->header('x-idempotency-key');
            $attemptHeader = $request->header('x-webhook-attempt');
            $result = $action->execute(
                rawPayload: $rawPayload,
                signature: $signature,
                timestamp: $timestamp,
                idempotencyHeader: is_string($idempotencyKey) ? $idempotencyKey : null,
                webhookAttempt: is_string($attemptHeader) ? $attemptHeader : null,
            );
        } catch (RuntimeException $e) {
            throw new BadRequestHttpException($e->getMessage());
        }

        return response()->json([
            'status' => 'ok',
            'event_id' => $result['event_id'],
            'event_type' => $result['event_type'],
            'processing_status' => $result['status'],
        ]);
    }
}
