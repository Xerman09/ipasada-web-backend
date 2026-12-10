<?php

namespace App\Support\Payments;

/** What to charge: a ride payment or a wallet top-up, by GCash or Maya, in pesos. */
final class Checkout
{
    public function __construct(
        public readonly string $reference,      // our gateway_payments id, echoed back by the gateway
        public readonly string $method,         // GCASH or MAYA
        public readonly float $amount,
        public readonly string $description,
        public readonly string $successUrl,
        public readonly string $failureUrl,
        public readonly ?string $linkRef = null,  // Phase 33.7: pay from a linked wallet (gateways that link)
    ) {}
}
