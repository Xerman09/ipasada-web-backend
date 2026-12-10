<?php

namespace App\Support\Payments;

final class CheckoutResult
{
    public function __construct(
        public readonly string $checkoutRef,    // PayMongo cs_…, Xendit ewc_…
        public readonly ?string $checkoutUrl,    // null when a linked wallet is charged directly
    ) {}
}
