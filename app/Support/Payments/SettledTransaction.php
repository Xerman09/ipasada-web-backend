<?php

namespace App\Support\Payments;

final class SettledTransaction
{
    public function __construct(
        public readonly string $paymentRef,
        public readonly float $amount,
        public readonly float $fee,
    ) {}
}
