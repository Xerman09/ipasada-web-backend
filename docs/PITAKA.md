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
- **Deleting an account with money in Pitaka:** it is lost, after a second warning (see "Deleting an
  account" below). The owner still has to confirm this rule.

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

## Paying for a ride (45.5) and paying the driver (45.7)

- `payment_method: "PITAKA"` on the fare sheet. It replaced `WALLET_CREDIT`, which was accepted but
  never paid by anything.
- **The fare is held when the booking is made**, in the same transaction. If Pitaka is off, frozen
  or short, the booking is refused (`reason`: `PITAKA_OFF`, `PITAKA_FROZEN`, `PITAKA_SHORT`) and no
  driver is offered the ride. The passenger tops up or picks another way to pay. Holding it this
  early, not when a driver accepts, means the passenger can still switch before anyone is on the
  way.
- Because the fare is held up front, a Pitaka ride counts as paid ahead, like GCash and Maya, for
  the Task 5.4 risk check.
- **Released** (given back) when the passenger cancels, no driver is found, or the passenger is a
  no-show. The no-show fee is charged separately, as before.
- **Taken at drop-off.** The driver's drop-off answer says `paid_by_pitaka` and an `amount_due` of
  ₱0. If the fare went up at drop-off, Pitaka pays what was held and the rest is cash.
- At trip completion the Pitaka fares are added to the driver's wallet with the GCash and Maya fares
  (`TRIP_PAYOUT`), after the commission comes out.
- **What the driver is told:** the trip card carries `paid_in_app` and `cash_due`, so the rider app says
  "Collect nothing" for a ride paid by Pitaka, GCash or Maya, also before drop-off and without signal.
- Pabili is refused: the driver pays the store first, so it stays cash. Padala can use Pitaka.
- The fare estimate returns `pitaka: {available, balance, is_frozen}` for the fare sheet.

## Refunds (45.6)

- A fare refunded from the ride's page in the portal goes **into Pitaka at once** when Pitaka is on.
- A fare paid with Pitaka always goes back to Pitaka.
- For a fare paid by GCash or Maya, the admin can pick "Back to GCash / Maya" if the passenger
  prefers; it is then refunded through the gateway as before (`docs/PAYMENTS.md`). For a cash fare,
  that option means paying it back by hand.
- Large refunds still wait for a second admin (`MONEY_APPROVAL_THRESHOLD`), and each refund is
  credited once.
- Automatic refunds for GCash and Maya rides not taken (no-show, cancelled, paid twice) still go back
  to GCash or Maya, because the passenger never chose Pitaka for them.

## In the portal (45.9)

**Money → Pitaka** (general admins and Finance): the total iPasada holds for passengers, each
balance and its history, and for one passenger:

- **Adjust**: add or take money, with a reason. `MONEY_APPROVAL_THRESHOLD` or more needs a second
  admin (Adjustments and refunds). Money set aside for a ride can't be taken.
- **Freeze**: stops topping up and paying, with a reason. Booked rides still finish and refunds
  still arrive.

## Deleting an account

Pitaka is never cashed out, so what is left is **lost** when the passenger deletes the account. The
app says how much and asks again (`DELETE /me` answers 409 `PITAKA_BALANCE` until `forfeit_pitaka` is
sent). The amount is kept as a FORFEIT entry. *This is the suggested rule; it waits for the owner's
and lawyer's decision.*

## Daily check (45.10)

`itrike:pitaka:check` runs at 06:20 for the day before and raises a fraud flag when:

- a balance or the money set aside does not match the wallet's own history;
- GCash or Maya took a top-up that never reached Pitaka;
- there were 5 or more top-ups in a day, or 3 or more refunds in 7 days.

`itrike:payments:match` (06:10) matches top-ups against the gateway's own list, like every other
online payment.

## Weekly driver payout (45.8)

Fares paid by Pitaka, GCash or Maya reach iPasada, so drivers get them in **cash, once a week**,
through their TODA. Switch: `DRIVER_PAYOUT_ENABLED` (off at first).

1. **Monday 05:00** (`itrike:payouts:prepare`): a list for the week that ended on Sunday, Philippine
   time. A driver is owed that week's fares plus what was not claimed before, but never more than the
   wallet holds, so unpaid commission comes off first. Drivers with only top-ups or bonuses are not
   listed. The command runs daily: a missed week is caught up, and a week is listed once.
2. **Admin** (Money → Driver payouts): approves the list, sends each TODA its cash and records it
   with the receipt number. Cash a TODA still has from before comes off what is sent. The drivers
   are told their payout is ready.
3. **TODA president** (Operations → Driver payouts): hands over the cash and presses Paid. This takes
   the money out of the wallet, once. If commission was charged since Monday, the smaller amount shows.
4. **Driver** (rider app): confirms, or says it was not received. An admin then decides: paid after
   all, or back in the wallet to be paid again.

- Unclaimed payouts move to the next list.
- An open **fraud flag** puts a payout on hold, with the reason, until an admin releases it. The
  president only sees that it is on hold.
- Only admins with all towns can open the payout pages, because a list covers every TODA.
- Tables: `driver_payouts` (weeks), `driver_payout_lines` (one per driver), `driver_payout_sends`
  (cash given to a TODA). Wallet entries are `CASH_PAYOUT`.
