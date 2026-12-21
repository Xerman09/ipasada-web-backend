# Pitaka, the passenger wallet (Phase 45)

Pitaka is a wallet in the passenger app, like foodpanda's pandapay. It is a **closed loop**: its
balance only pays for iPasada services.

## Rules (45.1)

| Money in | Money out |
| --- | --- |
| Top-up by GCash or Maya | Ride fares |
| Refunds from iPasada | Padala fares and fees |
| Credit given by iPasada | Nothing else |

- **No cash-out.** The balance is never paid out in cash, sent to a bank or e-wallet, or sent to
  another passenger. There is no code path that does any of these.
- **Pabili is never paid with Pitaka**, because the driver pays the store first.
- **Before top-up goes live**, a lawyer must confirm that a closed-loop wallet needs no BSP license.
  Top-up has its own switch for this reason.
- **Deleting an account with money in Pitaka:** waiting on a decision (see `IMPROVEMENT_PHASES.md`,
  "Waiting on a decision"). The entries are kept either way.

## Switches (Configuration)

| Key | Default | What it does |
| --- | --- | --- |
| `PITAKA_ENABLED` | 0 | Shows Pitaka in the passenger app and lets passengers pay rides with it. |
| `PITAKA_TOPUP_ENABLED` | 0 | Top-up by GCash or Maya. Keep off until the BSP check is done. Needs `PITAKA_ENABLED` and a payment gateway with keys. |
| `PITAKA_TOPUP_AMOUNTS` | 50, 100, 200, 500 | The amounts a passenger can pick. |
| `PITAKA_MAX_BALANCE` | 10000 | The most one Pitaka can hold. |
| `PITAKA_DAILY_TOPUP_LIMIT` | 5000 | The most one passenger can top up in a day (Philippine time). |

## How the money is kept (45.2)

- `passenger_wallets`: one per passenger, apart from the driver credit wallet. `held` is the part
  set aside for rides not yet finished. The database refuses a balance below ₱0 or more held than
  there is.
- `passenger_wallet_entries`: every peso in or out, with the balance after it. Entries are never
  edited or deleted; a mistake is fixed with a new entry. A top-up or refund with the same outside
  reference is credited once.
- `passenger_wallet_holds`: one per booking paid with Pitaka, so a fare is held, taken or released
  once.
- Every change locks the passenger's wallet row first. When a driver's wallet also changes, the
  passenger wallet is locked before it, so the two can never deadlock.

## Top-up (45.4)

- The app shows "Pitaka money can only pay for iPasada rides and can't be cashed out" before every
  top-up; the server refuses a top-up unless the app sends `no_cash_out: true`.
- `POST /api/v1/passenger/pitaka/topup {amount, method, no_cash_out}` opens a checkout at the payment
  gateway in use (`docs/PAYMENTS.md`). A checkout still open counts toward both limits.
- The money is credited once, only after the gateway's webhook confirms it. A replayed webhook
  changes nothing.
- A payment the gateway confirmed is **always credited**, even when it takes the balance over the
  limit (for example because the limit was lowered while the checkout was open). That raises a
  Pitaka fraud flag instead.
- The daily payment match (`payments:match`) covers Pitaka top-ups like any other online payment.
