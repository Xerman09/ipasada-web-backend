<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\LinksWallets;
use App\Http\Controllers\Controller;
use App\Services\ActivityLoggerService;
use App\Services\Payments\GatewayPaymentService;
use App\Services\Payments\WalletLinkService;
use App\Support\Payments\InvalidWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Phase 33.2: POST /api/v1/payments/gateway/{gateway}/webhook (PayMongo or Xendit). */
class GatewayWebhookController extends Controller
{
    public function __invoke(Request $request, string $gateway, GatewayPaymentService $payments, ActivityLoggerService $logger): JsonResponse
    {
        abort_unless(in_array($gateway, GatewayPaymentService::GATEWAYS, true), 404);
        $adapter = GatewayPaymentService::make($gateway);
        abort_unless($adapter->configured(), 503, 'This payment gateway is not configured.');

        try {
            // Phase 33.7: link webhooks first (gateways that link wallets), then payments.
            $linked = $adapter instanceof LinksWallets ? app(WalletLinkService::class)->handleWebhook($adapter, $request) : null;
            [$status, $message] = $linked ?? $payments->handleWebhook($adapter, $request);
        } catch (InvalidWebhook $e) {
            Log::warning('Payment webhook with a bad signature', ['gateway' => $gateway, 'ip' => $request->ip()]);
            $logger->log('payment_webhook_rejected', null, null, ['provider' => $gateway, 'reason' => 'Bad signature', 'ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        return response()->json(['message' => $message], $status);
    }
}
