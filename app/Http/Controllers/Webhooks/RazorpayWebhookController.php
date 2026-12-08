<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Retired Razorpay webhook endpoint.
 *
 * MalonStays has migrated exclusively to Cashfree Payments (/webhooks/cashfree).
 * Returns HTTP 410 Gone so legacy providers do not retry and no active Razorpay
 * mutation path remains reachable.
 */
class RazorpayWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'gone',
            'message' => 'Razorpay webhook ingestion has been decommissioned. Active payment webhooks are handled at /webhooks/cashfree.',
        ], 410);
    }
}
