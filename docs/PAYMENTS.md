# Online payments (Phase 33)

## Decision (33.1, 2026-12-10)

iPasada takes GCash and Maya through **a payment gateway behind one interface, with two adapters:
PayMongo and Xendit**. `PAYMENTS_GATEWAY` picks the one in use (`paymongo` by default). Either
can be switched to without touching rides, top-ups, refunds or the daily match.

Why both: fees and terms change. With one interface, moving gateways is a setting, and the second
adapter is a ready fallback if the first has an outage or changes its pricing.

| | PayMongo | Xendit |
|---|---|---|
| GCash fee (third-party sources, before VAT) | about 2.23% | 3% + ₱11 since 1 Oct 2026 |
| Maya fee | about 1.79% | 2% + ₱11 |
| Payout to the bank | e-wallets about T+2 banking days, weekly | depends on the method |
| Refunds | GCash within 180 days, Maya within 12 months; Maya allows only a full refund on the same day | Refunds pay the processing fee again |
| Test mode | test keys (`sk_test_…`) | test keys (`xnd_development_…`) |
| Webhook check | `Paymongo-Signature`: HMAC-SHA256 of `t.body` | `x-callback-token` equals the account's token |

Default: **PayMongo**, the lower fees in the sources found. Check both on each gateway's own pricing
page and the merchant dashboard before going live: these numbers come from comparison sites.

## How a ride is paid

GCash and Maya cannot hold money the way a card can. So:

1. The passenger picks GCash or Maya on the fare sheet (33.3).
2. When a driver accepts, the server asks the gateway for a checkout and the app opens it. The
   passenger approves in GCash or Maya. The gateway's webhook marks the payment PAID.
3. At drop-off nothing more is charged. A payment still unpaid at drop-off becomes cash: the
   driver collects it, as for any cash ride.
4. A ride cancelled after paying is refunded in full through the gateway, automatically.

## The pieces

- `App\Contracts\PaymentGateway`: create a checkout, read a webhook (signature checked first),
  refund, and list a day's settled transactions. Adapters: `PayMongoGateway`, `XenditGateway`.
- `gateway_payments`: one row per checkout (ride payment or wallet top-up), with the gateway, its
  reference, the amount and status. Refunds are kept in `gateway_refunds` with their reason.
- Webhooks: `POST /api/v1/payments/gateway/{gateway}/webhook`. Nothing is read or changed before
  the signature checks out; replays are acknowledged without change.
- Refunds from Money controls (33.4) go back through the gateway; a cash fare refund stays manual.
- Driver top-ups by GCash or Maya (33.5) use the same checkout.
- A daily match (33.6) compares the gateway's settled transactions with rides and top-ups.
- Linked wallets (33.7): with Xendit, a passenger can link GCash or Maya once (Payment Methods
  API, `MULTIPLE_USE`); their GCash / Maya rides are then charged from it when a driver accepts,
  with no checkout page. Only a masked hint of the number is kept. PayMongo cannot link GCash, so
  with PayMongo the app shows that linking is not available and each ride opens a checkout.

## Ads billing (33.8)

Advertisers pay per 1,000 views plus per tap (`ADS_RATE_PER_1000_VIEWS`, `ADS_RATE_PER_TAP` on the
Configuration page, or an advertiser's own rates on the Advertisers page). Taps the fraud guard
blocked are free. On the 1st, `itrike:ads:invoice` makes one invoice per advertiser for the month
before, from the daily ad counts. Ad invoices (portal) can be printed, marked paid (bank, cash,
GCash, Maya), voided with a reason, or paid through a GCash / Maya link that marks them paid.

## Settings

```
PAYMENTS_GATEWAY=paymongo        # or xendit
PAYMONGO_SECRET_KEY=sk_test_...
PAYMONGO_WEBHOOK_SECRET=whsk_...
XENDIT_SECRET_KEY=xnd_development_...
XENDIT_CALLBACK_TOKEN=...
```

Empty keys mean online payment is off: the apps only offer cash, as before.

## Before going live

- Check each adapter against the gateway's current API docs with test keys on staging, then run
  a real ₱1 payment and refund with live keys.
- Register the webhook URL in the gateway's dashboard.
- Confirm the fees and payout schedule in the merchant agreement.
