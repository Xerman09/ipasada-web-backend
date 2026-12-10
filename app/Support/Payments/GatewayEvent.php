<?php

namespace App\Support\Payments;

/** A webhook, mapped to what iPasada needs from it. */
final class GatewayEvent
{
    public const PAID = 'paid';

    public const FAILED = 'failed';

    public function __construct(
        public readonly string $type,           // PAID or FAILED
        public readonly string $checkoutRef,
        public readonly ?string $paymentRef,    // what refunds use (PayMongo pay_…, Xendit ewc_…)
        public readonly float $amount,
    ) {}
}
