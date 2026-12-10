<?php

namespace App\Contracts;

use App\Support\Payments\InvalidWebhook;
use App\Support\Payments\WalletLinkEvent;
use App\Support\Payments\WalletLinkStart;
use Illuminate\Http\Request;

/**
 * Phase 33.7: a gateway that can link a passenger's GCash or Maya account, so later rides are
 * paid from it without opening the wallet app each time. Xendit can; PayMongo cannot.
 */
interface LinksWallets
{
    /** Starts linking; the passenger approves at authUrl in GCash or Maya. */
    public function startLink(string $reference, string $method, string $successUrl, string $failureUrl): WalletLinkStart;

    /**
     * Reads a link webhook (activated or ended). Null when the webhook is not about a link.
     *
     * @throws InvalidWebhook when the signature is missing or wrong
     */
    public function parseLinkWebhook(Request $request): ?WalletLinkEvent;

    /** Ends the link at the gateway. */
    public function unlink(string $linkRef): void;
}
