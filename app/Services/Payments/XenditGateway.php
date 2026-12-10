<?php

namespace App\Services\Payments;

use App\Contracts\LinksWallets;
use App\Contracts\PaymentGateway;
use App\Support\Payments\Checkout;
use App\Support\Payments\CheckoutResult;
use App\Support\Payments\GatewayError;
use App\Support\Payments\GatewayEvent;
use App\Support\Payments\InvalidWebhook;
use App\Support\Payments\SettledTransaction;
use App\Support\Payments\WalletLinkEvent;
use App\Support\Payments\WalletLinkStart;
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
class XenditGateway implements LinksWallets, PaymentGateway
{
    public const BASE = 'https://api.xendit.co';

    private const CHANNELS = ['GCASH' => 'PH_GCASH', 'MAYA' => 'PH_PAYMAYA'];

    /** Channel codes of the Payment Methods (v2) API, used to link a wallet. */
    private const LINK_CHANNELS = ['GCASH' => 'GCASH', 'MAYA' => 'PAYMAYA'];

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
        $data = $this->send($this->http()->post(self::BASE.'/ewallets/charges', array_filter([
            'reference_id' => $checkout->reference,
            'currency' => 'PHP',
            'amount' => round($checkout->amount, 2),
            // Phase 33.7: a linked wallet is charged without sending the passenger to GCash / Maya.
            'checkout_method' => $checkout->linkRef ? 'TOKENIZED_PAYMENT' : 'ONE_TIME_PAYMENT',
            'payment_method_id' => $checkout->linkRef,
            'channel_code' => self::CHANNELS[$checkout->method],
            'channel_properties' => ['success_redirect_url' => $checkout->successUrl, 'failure_redirect_url' => $checkout->failureUrl],
            'metadata' => ['description' => $checkout->description],
        ])));
        $url = $data['actions']['mobile_web_checkout_url'] ?? $data['actions']['desktop_web_checkout_url'] ?? null;
        if (! $url && ! $checkout->linkRef) {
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

    public function startLink(string $reference, string $method, string $successUrl, string $failureUrl): WalletLinkStart
    {
        $data = $this->send($this->http()->post(self::BASE.'/v2/payment_methods', [
            'type' => 'EWALLET',
            'reusability' => 'MULTIPLE_USE',
            'reference_id' => $reference,
            'ewallet' => ['channel_code' => self::LINK_CHANNELS[$method],
                'channel_properties' => ['success_return_url' => $successUrl, 'failure_return_url' => $failureUrl]],
        ]));
        $auth = collect($data['actions'] ?? [])->firstWhere('action', 'AUTH');
        if (! ($auth['url'] ?? null)) {
            throw new GatewayError('Xendit returned no link to approve.');
        }

        return new WalletLinkStart($data['id'], $auth['url']);
    }

    public function parseLinkWebhook(Request $request): ?WalletLinkEvent
    {
        if (! hash_equals($this->callbackToken, (string) $request->header('x-callback-token'))) {
            throw new InvalidWebhook('Bad Xendit callback token.');
        }
        $event = (string) $request->json('event');
        if (! str_starts_with($event, 'payment_method.')) {
            return null;
        }
        $d = $request->json('data') ?? [];
        $digits = preg_replace('/\D/', '', (string) ($d['ewallet']['account']['account_details'] ?? ''));

        return new WalletLinkEvent((string) ($d['id'] ?? ''), ($d['status'] ?? '') === 'ACTIVE' && $event === 'payment_method.activated',
            $digits !== '' ? '••••'.substr($digits, -4) : null);
    }

    public function unlink(string $linkRef): void
    {
        $this->send($this->http()->post(self::BASE.'/v2/payment_methods/'.rawurlencode($linkRef).'/expire'));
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
