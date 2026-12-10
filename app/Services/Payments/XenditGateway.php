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
 * Xendit (docs/PAYMENTS.md): an e-wallet charge per payment (PH_GCASH / PH_PAYMAYA), refunds on
 * the charge. Webhooks carry x-callback-token, which must equal the account's callback token.
 * Amounts at Xendit are in pesos.
 */
class XenditGateway implements PaymentGateway
{
    public const BASE = 'https://api.xendit.co';

    private const CHANNELS = ['GCASH' => 'PH_GCASH', 'MAYA' => 'PH_PAYMAYA'];

    public function __construct(private readonly string $secretKey, private readonly string $callbackToken) {}

    public function name(): string
    {
        return 'xendit';
    }

    public function configured(): bool
    {
        return $this->secretKey !== '' && $this->callbackToken !== '';
    }

    public function createCheckout(Checkout $checkout): CheckoutResult
    {
        $data = $this->send($this->http()->post(self::BASE.'/ewallets/charges', [
            'reference_id' => $checkout->reference,
            'currency' => 'PHP',
            'amount' => round($checkout->amount, 2),
            'checkout_method' => 'ONE_TIME_PAYMENT',
            'channel_code' => self::CHANNELS[$checkout->method],
            'channel_properties' => ['success_redirect_url' => $checkout->successUrl, 'failure_redirect_url' => $checkout->failureUrl],
            'metadata' => ['description' => $checkout->description],
        ]));
        $url = $data['actions']['mobile_web_checkout_url'] ?? $data['actions']['desktop_web_checkout_url'] ?? null;
        if (! $url) {
            throw new GatewayError('Xendit returned no checkout link.');
        }

        return new CheckoutResult($data['id'], $url);
    }

    public function parseWebhook(Request $request): ?GatewayEvent
    {
        if (! hash_equals($this->callbackToken, (string) $request->header('x-callback-token'))) {
            throw new InvalidWebhook('Bad Xendit callback token.');
        }
        if ($request->json('event') !== 'ewallet.capture') {
            return null;
        }
        $d = $request->json('data') ?? [];
        $type = match ($d['status'] ?? '') {
            'SUCCEEDED' => GatewayEvent::PAID,
            'FAILED', 'VOIDED' => GatewayEvent::FAILED,
            default => null,
        };

        return $type ? new GatewayEvent($type, (string) ($d['id'] ?? ''), $d['id'] ?? null,
            (float) ($d['capture_amount'] ?? $d['charge_amount'] ?? 0)) : null;
    }

    public function refund(string $paymentRef, float $amount, string $reason): string
    {
        $data = $this->send($this->http()->post(self::BASE.'/ewallets/charges/'.rawurlencode($paymentRef).'/refunds', [
            'amount' => round($amount, 2),
            'reason' => 'REQUESTED_BY_CUSTOMER',
            'metadata' => ['note' => mb_substr($reason, 0, 255)],
        ]));

        return $data['id'];
    }

    public function settledOn(CarbonInterface $day): array
    {
        $out = [];
        $after = null;
        do {
            $page = $this->send($this->http()->get(self::BASE.'/transactions', array_filter([
                'types' => 'PAYMENT',
                'statuses' => 'SUCCESS',
                'created[gte]' => $day->copy()->startOfDay()->toIso8601ZuluString(),
                'created[lte]' => $day->copy()->endOfDay()->toIso8601ZuluString(),
                'limit' => 50,
                'after_id' => $after,
            ])));
            foreach ($page['data'] ?? [] as $t) {
                $out[] = new SettledTransaction((string) $t['product_id'], (float) $t['amount'],
                    (float) (($t['fee']['xendit_fee'] ?? 0) + ($t['fee']['value_added_tax'] ?? 0)));
            }
            $after = ($page['has_more'] ?? false) ? (end($page['data'])['id'] ?? null) : null;
        } while ($after);

        return $out;
    }

    private function http(): PendingRequest
    {
        return Http::withBasicAuth($this->secretKey, '')->acceptJson()->asJson()->timeout(15);
    }

    private function send(Response $response): array
    {
        if ($response->failed()) {
            throw new GatewayError('Xendit: '.($response->json('message') ?? 'HTTP '.$response->status()));
        }

        return $response->json();
    }
}
