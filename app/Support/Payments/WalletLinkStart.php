<?php

namespace App\Support\Payments;

final class WalletLinkStart
{
    public function __construct(
        public readonly string $linkRef,
        public readonly string $authUrl,
    ) {}
}
