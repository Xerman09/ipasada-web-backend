<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Support\Payments\Checkout;
use App\Support\Payments\CheckoutResult;
use App\Support\Payments\GatewayError;
use App\Support\Payments\GatewayEvent;
use App\Support\Payments\InvalidWebhook;
use App\Support\Payments\SettledTransaction;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * PayMongo (docs/PAYMENTS.md): a Checkout Session per payment, refunds through /v1/refunds.
 * Webhooks carry Paymongo-Signature "t=…,te=…,li=…": HMAC-SHA256 of "t.body" with the webhook
 * secret, in te (test mode) or li (live mode). Amounts at PayMongo are in centavos.
 */
class PayMongoGateway implements PaymentGateway
{
    public const BASE = 'https://api.paymongo.com/v1';

    private const METHODS = ['GCASH' => 'gcash', 'MAYA' => 'paymaya'];

    /** Webhooks older than this are refused, so a captured one cannot be replayed later. */
    private const MAX_AGE_SECONDS = 300;

    public function __construct(private readonly string $secretKey, private readonly string $webhookSecret) {}

    public function name(): string
    {
        return 'paymongo';
    }

    public function configured(): bool
    {
        return $this->secretKey !== '' && $this->webhookSecret !== '';
    }

    public function createCheckout(Checkout $checkout): CheckoutResult
    {
        $data = $this->send($this->http()->post(self::BASE.'/checkout_sessions', ['data' => ['attributes' => [
            'line_items' => [['name' => $checkout->description, 'quantity' => 1, 'currency' => 'PHP', 'amount' => self::centavos($checkout->amount)]],
            'payment_method_types' => [self::METHODS[$checkout->method]],
            'description' => $checkout->description,
            'reference_number' => $checkout->reference,
            'success_url' => $checkout->successUrl,
            'cancel_url' => $checkout->failureUrl,
            'send_email_receipt' => false,
            'show_line_items' => true,
            'metadata' => ['ref' => $checkout->reference],
        ]]]));

        return new CheckoutResult($data['data']['id'], $data['data']['attributes']['checkout_url']);
    }

    public function parseWebhook(Request $request): ?GatewayEvent
    {
        $parts = [];
        foreach (explode(',', (string) $request->header('Paymongo-Signature')) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$k] = $v;
        }
        $t = $parts['t'] ?? '';
        $given = ($parts['li'] ?? '') !== '' ? $parts['li'] : ($parts['te'] ?? '');
        $expected = hash_hmac('sha256', $t.'.'.$request->getContent(), $this->webhookSecret);
        if ($t === '' || $given === '' || ! hash_equals($expected, strtolower($given))) {
            throw new InvalidWebhook('Bad PayMongo signature.');
        }
        if (abs(time() - (int) $t) > self::MAX_AGE_SECONDS) {
            throw new InvalidWebhook('Stale PayMongo webhook.');
        }

        $event = $request->json('data.attributes');
        $type = $event['type'] ?? '';
        $resource = $event['data'] ?? [];

        // Checkout paid: the session id is what we stored; its first payment is what refunds use.
        if ($type === 'checkout_session.payment.paid') {
            $payment = $resource['attributes']['payments'][0] ?? [];

            return new GatewayEvent(GatewayEvent::PAID, (string) ($resource['id'] ?? ''), $payment['id'] ?? null,
                ((int) ($payment['attributes']['amount'] ?? 0)) / 100);
        }
        if ($type === 'payment.failed') {
            $checkoutRef = $resource['attributes']['metadata']['checkout_session_id'] ?? null;

            return $checkoutRef ? new GatewayEvent(GatewayEvent::FAILED, $checkoutRef, $resource['id'] ?? null,
                ((int) ($resource['attributes']['amount'] ?? 0)) / 100) : null;
        }

        return null;
    }

    public function refund(string $paymentRef, float $amount, string $reason): string
    {
        $data = $this->send($this->http()->post(self::BASE.'/refunds', ['data' => ['attributes' => [
            'payment_id' => $paymentRef,
            'amount' => self::centavos($amount),
            'reason' => 'requested_by_customer',
            'notes' => mb_substr($reason, 0, 255),
        ]]]));

        return $data['data']['id'];
    }

    public function settledOn(CarbonInterface $day): array
    {
        $from = $day->copy()->startOfDay()->getTimestamp();
        $to = $day->copy()->endOfDay()->getTimestamp();
        $out = [];
        $after = null;
        do {
            $page = $this->send($this->http()->get(self::BASE.'/payments', array_filter(['limit' => 100, 'after' => $after])));
            $rows = $page['data'] ?? [];
            foreach ($rows as $p) {
                $a = $p['attributes'];
                $paidAt = (int) ($a['paid_at'] ?? 0);
                if (($a['status'] ?? '') === 'paid' && $paidAt >= $from && $paidAt <= $to) {
                    $out[] = new SettledTransaction($p['id'], ((int) $a['amount']) / 100, ((int) ($a['fee'] ?? 0)) / 100);
                }
            }
            $after = end($rows)['id'] ?? null;
            // The list is newest first: stop once a page reaches before the day.
            $oldest = (int) (end($rows)['attributes']['created_at'] ?? 0);
        } while (($page['has_more'] ?? false) && $after && $oldest >= $from);

        return $out;
    }

    private function http(): PendingRequest
    {
        return Http::withBasicAuth($this->secretKey, '')->acceptJson()->asJson()->timeout(15);
    }

    private function send(Response $response): array
    {
        if ($response->failed()) {
            throw new GatewayError('PayMongo: '.($response->json('errors.0.detail') ?? 'HTTP '.$response->status()));
        }

        return $response->json();
    }

    private static function centavos(float $pesos): int
    {
        return (int) round($pesos * 100);
    }
}
