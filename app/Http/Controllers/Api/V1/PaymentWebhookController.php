<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\WalletTopup;
use App\Services\ActivityLoggerService;
use App\Services\SettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * GCash / Maya payment webhooks (Task 6.5): POST /api/v1/payments/webhook/{provider}.
 *
 * The request must be signed: header X-Timestamp = the Unix time it was sent, and header
 * X-Signature = hex HMAC-SHA256 of "<X-Timestamp>.<raw body>" with the provider's webhook
 * secret (GCASH_WEBHOOK_SECRET / MAYA_WEBHOOK_SECRET). A request more than 5 minutes old (or
 * ahead) is refused, and the same signed request is only acted on once, so a captured
 * callback cannot be sent again later. Nothing is read or changed before these checks pass.
 * Expected body (a gateway adapter maps each provider's own format to it):
 *
 *   {"event": "payment.paid" | "payment.failed", "reference_number": "...", "amount": 100.00,
 *    "metadata": {"type": "BOOKING_PAYMENT" | "WALLET_TOPUP", "id": "<payment or top-up id>"}}
 *
 * A payment or top-up that is already settled is also acknowledged without change.
 */
class PaymentWebhookController extends Controller
{
    public const PROVIDERS = ['gcash' => 'GCASH', 'maya' => 'MAYA'];

    /** Webhooks older (or further ahead) than this are refused, as for PayMongo. */
    public const MAX_AGE_SECONDS = 300;

    public function __construct(
        private readonly SettlementService $settlement,
        private readonly ActivityLoggerService $logger,
    ) {}

    public function handle(Request $request, string $provider): JsonResponse
    {
        $method = self::PROVIDERS[strtolower($provider)] ?? abort(404, 'Unknown payment provider.');
        $secret = (string) config('services.payments.'.strtolower($provider).'.webhook_secret');
        if ($secret === '') {
            $this->logger->log('payment_webhook_rejected', null, null, ['provider' => $method, 'reason' => 'Provider not configured']);
            abort(503, 'This payment provider is not configured.');
        }

        $timestamp = (string) $request->header('X-Timestamp');
        $signature = strtolower((string) $request->header('X-Signature'));
        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);
        if (! ctype_digit($timestamp) || ! hash_equals($expected, $signature)) {
            Log::warning('Payment webhook with a bad signature', ['provider' => $method, 'ip' => $request->ip()]);
            $this->logger->log('payment_webhook_rejected', null, null, ['provider' => $method, 'reason' => 'Bad signature', 'ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }
        if (abs(time() - (int) $timestamp) > self::MAX_AGE_SECONDS) {
            $this->logger->log('payment_webhook_rejected', null, null, ['provider' => $method, 'reason' => 'Stale timestamp', 'ip' => $request->ip()]);

            return response()->json(['message' => 'Webhook too old.'], 401);
        }
        // The same signed request is acted on once. Kept longer than the time window, so a
        // copy sent inside the window is caught too.
        if (! Cache::add('payment-webhook:'.$method.':'.$signature, true, self::MAX_AGE_SECONDS * 2)) {
            $this->logger->log('payment_webhook_rejected', null, null, ['provider' => $method, 'reason' => 'Replayed', 'ip' => $request->ip()]);

            return response()->json(['message' => 'Already received.']);
        }

        $data = $request->validate([
            'event' => ['required', 'in:payment.paid,payment.failed'],
            'reference_number' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'min:0'],
            'metadata.type' => ['required', 'in:BOOKING_PAYMENT,WALLET_TOPUP'],
            'metadata.id' => ['required', 'uuid'],
        ]);
        $paid = $data['event'] === 'payment.paid';

        return $data['metadata']['type'] === 'WALLET_TOPUP'
            ? $this->walletTopUp($method, $data, $paid)
            : $this->bookingPayment($method, $data, $paid);
    }

    private function walletTopUp(string $method, array $data, bool $paid): JsonResponse
    {
        $topUp = WalletTopup::find($data['metadata']['id']);
        if (! ($topUp && $topUp->provider === $method)) {
            $this->logger->log('payment_webhook_rejected', null, null, ['provider' => $method, 'reason' => 'Unknown top-up', 'reference' => $data['reference_number']]);
        }
        abort_unless($topUp && $topUp->provider === $method, 404, 'Top-up not found.');
        if ($topUp->status !== 'PENDING') {
            return response()->json(['message' => 'Already processed.', 'status' => $topUp->status]);
        }
        $this->assertAmount((float) $topUp->amount, (float) $data['amount'], $topUp);

        if (! $paid) {
            $topUp->update(['status' => 'FAILED']);

            return response()->json(['message' => 'Top-up marked as failed.', 'status' => 'FAILED']);
        }

        DB::transaction(function () use ($topUp, $data, $method) {
            $locked = WalletTopup::whereKey($topUp->id)->lockForUpdate()->first();
            if ($locked->status !== 'PENDING') {
                return;
            }
            $locked->update(['status' => 'PAID', 'paid_at' => now()]);
            $this->settlement->topUpWallet($locked->driver_id, (float) $locked->amount, $method, $data['reference_number']);
        });

        return response()->json(['message' => 'Wallet credited.', 'status' => 'PAID']);
    }

    private function bookingPayment(string $method, array $data, bool $paid): JsonResponse
    {
        $payment = Payment::find($data['metadata']['id']);
        if (! ($payment && $payment->payment_method === $method)) {
            $this->logger->log('payment_webhook_rejected', null, null, ['provider' => $method, 'reason' => 'Unknown payment', 'reference' => $data['reference_number']]);
        }
        abort_unless($payment && $payment->payment_method === $method, 404, 'Payment not found.');
        if ($payment->status !== 'PENDING') {
            return response()->json(['message' => 'Already processed.', 'status' => $payment->status]);
        }
        $this->assertAmount((float) $payment->amount, (float) $data['amount'], $payment);

        $payment->update($paid
            ? ['status' => 'PAID', 'paid_at' => now(), 'reference_number' => $data['reference_number']]
            : ['status' => 'FAILED', 'reference_number' => $data['reference_number']]);

        return response()->json(['message' => $paid ? 'Payment confirmed.' : 'Payment marked as failed.', 'status' => $payment->status]);
    }

    private function assertAmount(float $expected, float $received, $model): void
    {
        if (abs($expected - $received) >= 0.005) {
            $this->logger->log('payment_webhook_amount_mismatch', $model, null, ['expected' => $expected, 'received' => $received]);
            abort(422, 'The amount does not match.');
        }
    }
}
