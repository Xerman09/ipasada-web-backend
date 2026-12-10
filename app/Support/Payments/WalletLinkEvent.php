<?php

namespace App\Support\Payments;

final class WalletLinkEvent
{
    public function __construct(
        public readonly string $linkRef,
        public readonly bool $active,
        public readonly ?string $accountHint,   // for example "****1234"; never the full number
    ) {}
}
