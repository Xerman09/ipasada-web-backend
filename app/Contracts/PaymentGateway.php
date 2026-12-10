<?php

namespace App\Contracts;

use App\Support\Payments\Checkout;
use App\Support\Payments\CheckoutResult;
use App\Support\Payments\GatewayEvent;
use App\Support\Payments\InvalidWebhook;
use App\Support\Payments\SettledTransaction;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * Phase 33: an online payment gateway for GCash and Maya (docs/PAYMENTS.md). Adapters:
 * PayMongoGateway and XenditGateway; PAYMENTS_GATEWAY picks the one in use.
 * Amounts are in pesos everywhere outside the adapters.
 */
interface PaymentGateway
{
    /** "paymongo" or "xendit": stored on every payment and used in the webhook URL. */
    public function name(): string;

    /** True when its keys are set. */
    public function configured(): bool;

    /** Asks the gateway for a checkout page the passenger or driver opens to pay. */
    public function createCheckout(Checkout $checkout): CheckoutResult;

    /**
     * Reads a webhook after checking its signature. Null for events iPasada does not use.
     *
     * @throws InvalidWebhook when the signature is missing or wrong
     */
    public function parseWebhook(Request $request): ?GatewayEvent;

    /** Refunds part or all of a paid payment; returns the gateway's refund reference. */
    public function refund(string $paymentRef, float $amount, string $reason): string;

    /**
     * Payments the gateway settled on a day, for the daily match (33.6).
     *
     * @return list<SettledTransaction>
     */
    public function settledOn(CarbonInterface $day): array;
}
