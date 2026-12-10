<?php

namespace App\Services\Payments;

use App\Contracts\LinksWallets;
use App\Contracts\PaymentGateway;
use App\Models\User;
use App\Models\WalletLink;
use App\Services\ActivityLoggerService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Phase 33.7: linking a passenger's GCash or Maya account through the gateway, so their GCash /
 * Maya rides are paid from it when a driver accepts, without opening the wallet app.
 */
class WalletLinkService
{
    public function __construct(
        private readonly GatewayPaymentService $payments,
        private readonly ActivityLoggerService $logger,
    ) {}

    /** True when the gateway in use can link wallets and has its keys. */
    public function available(): bool
    {
        $gateway = $this->payments->current();

        return $gateway instanceof LinksWallets && $gateway->configured();
    }

    /** @return Collection<int, WalletLink> */
    public function linksOf(User $user): Collection
    {
        return WalletLink::where('user_id', $user->id)->whereIn('status', ['PENDING', 'ACTIVE'])->latest()->get();
    }

    /** The link the gateway in use can charge, if the passenger has one for this method. */
    public function activeLink(string $userId, string $method): ?WalletLink
    {
        return WalletLink::where('user_id', $userId)->where('method', $method)->where('status', 'ACTIVE')
            ->where('gateway', $this->payments->current()->name())->latest('activated_at')->first();
    }

    /**
     * Starts linking: returns the link row and the page where the passenger approves it.
     *
     * @return array{0: WalletLink, 1: string}
     */
    public function start(User $user, string $method): array
    {
        $gateway = $this->payments->current();
        if (! ($gateway instanceof LinksWallets && $gateway->configured())) {
            throw new \DomainException('Linking GCash or Maya is not available yet. You can still pay with them on each ride.');
        }
        if ($this->activeLink($user->id, $method)) {
            throw new \DomainException('This account is already linked. Unlink it first to link another.');
        }
        WalletLink::where('user_id', $user->id)->where('method', $method)->where('status', 'PENDING')->update(['status' => 'ENDED']);

        $link = WalletLink::create(['user_id' => $user->id, 'gateway' => $gateway->name(), 'method' => $method, 'status' => 'PENDING']);
        try {
            $start = $gateway->startLink($link->id, $method, route('payments.return', ['result' => 'linked']), route('payments.return', ['result' => 'failed']));
        } catch (\Throwable $e) {
            $link->update(['status' => 'ENDED']);
            throw $e;
        }
        $link->update(['link_ref' => $start->linkRef]);
        $this->logger->log('wallet_link_started', $link, null, ['method' => $method, 'gateway' => $gateway->name()]);

        return [$link, $start->authUrl];
    }

    /**
     * Applies a link webhook. Null when the webhook is not about a link.
     *
     * @return array{0: int, 1: string}|null
     */
    public function handleWebhook(PaymentGateway&LinksWallets $gateway, Request $request): ?array
    {
        $event = $gateway->parseLinkWebhook($request);
        if (! $event) {
            return null;
        }
        $link = WalletLink::where('gateway', $gateway->name())->where('link_ref', $event->linkRef)->first();
        if (! $link) {
            return [404, 'Link not found.'];
        }
        if ($event->active && $link->status === 'PENDING') {
            $link->update(['status' => 'ACTIVE', 'account_hint' => $event->accountHint, 'activated_at' => now()]);
            $this->logger->log('wallet_linked', $link, null, ['method' => $link->method]);
        } elseif (! $event->active && $link->status !== 'ENDED') {
            $link->update(['status' => 'ENDED']);
            $this->logger->log('wallet_unlinked', $link, null, ['method' => $link->method, 'by' => 'gateway']);
        }

        return [200, 'Link updated.'];
    }

    /** Ends the link here and at the gateway. Throws GatewayError if the gateway refuses. */
    public function unlink(WalletLink $link): void
    {
        $gateway = GatewayPaymentService::make($link->gateway);
        if ($link->link_ref && $link->status === 'ACTIVE' && $gateway instanceof LinksWallets && $gateway->configured()) {
            $gateway->unlink($link->link_ref);
        }
        $link->update(['status' => 'ENDED']);
        $this->logger->log('wallet_unlinked', $link, null, ['method' => $link->method, 'by' => 'passenger']);
    }
}
