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
