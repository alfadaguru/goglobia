# Agent Non-NGN Currency Money-Path — Test Findings (2026-12-03)

Gate D item. The agent wallet is **per-currency** (`wallets` keyed on
`user_id, currency`; agent has an NGN wallet + a USD wallet). Tested that a
non-base-currency booking charges/refunds the **correct-currency** wallet exactly,
with no cross-currency leakage.

## Core result: currency isolation is CORRECT

Direct test of `agent_api_charge_wallet` + `wallet_spend`/`wallet_refund` on USD:

| Step | NGN wallet | USD wallet |
|---|---|---|
| Fund +1000 USD | unchanged | 1000 |
| Charge 250 USD booking | **unchanged** | 750 |
| Refund 250 USD | **unchanged** | 1000 |

- A USD booking charges the **USD** wallet exactly, never the NGN wallet.
- Refund returns to the **same** currency wallet, exact.
- **No FX conversion at spend time** — `wallet_spend()` locks
  `WHERE user_id AND currency = <booking currency>` (wallet.php) and the agent
  `/pay` derives the currency from `bookings.currency_markup`. By design there is
  no cross-currency spend.

## Bug FIXED — currency-blind affordability pre-check (`functions.php`)

**What was wrong.** `agent_api_charge_wallet()`'s affordability **pre-check** used
`agent_api_wallet_balance($db, $userId)`, which sums the `credits` ledger across
**ALL currencies** (no currency arg). So for a USD charge it compared the required
USD amount against the agent's **blended** balance — e.g. a 300 USD charge was
"afforded" by a 737,030 NGN balance even though the USD wallet was empty.

**Was money at risk?** No — `wallet_spend()` is currency-scoped and caught every
case (the USD debit failed on the empty USD wallet; NGN was never touched,
verified). But the pre-check was a **false pass** that (a) gave a confusing
cross-currency error ("need USD 300, balance 737030" — different currencies) and
(b) provided zero real protection for non-NGN, leaving `wallet_spend` as the sole
guard.

**Fix.** The pre-check now reads the **per-currency** balance
`wallet_balance($db, $userId, $currency)` — mirroring exactly what `wallet_spend`
will lock — and returns the correct-currency `balance` + `currency` in the error.
Verified after fix: a USD charge with an empty USD wallet now fails the pre-check
with `balance:0, currency:USD, required:300`; a USD-funded charge succeeds and
debits USD only; an NGN base charge is unchanged.

## Related, NOT widened here — credit-line currency mix (pre-existing, narrow)

`users.credit_limits` is stored in the **base currency** (admin `usersRoutes.php`
converts input to base on save). But `wallet_spend()` (wallet.php ~290-297) applies
that base-currency headroom to a debit in **any** currency — so an NGN credit line
would extend overdraft headroom on a USD spend (a currency mix). This is
**pre-existing** and only bites when an agent has a credit line AND books in a
non-base currency — a narrow combination.

To avoid propagating the mix in the code I touched, the **pre-check now only
applies the credit line when the charge is in the base currency**. The deeper
`wallet_spend` credit-line-vs-currency issue is left as a separate, tracked item —
fixing it blind (it's the real spend guard, shared by every service + the API cert
flow) would be the same mistake I avoided on the change-overcharge: it deserves its
own workstream + regression test. Recommended follow-up: either store/convert the
credit line per charge currency, or disallow credit-line overdraft on non-base
currencies.

## Go/no-go impact

- Non-NGN book / pay / refund: **currency-isolated and exact** — verified.
- Affordability pre-check: **fixed** (currency-aware, clear error).
- Credit-line-on-non-base-currency: **known narrow gap**, pre-check no longer
  propagates it; `wallet_spend` fix is a tracked follow-up (not a launch blocker
  unless agents get credit lines AND book in non-base currency).
- As with every fix this session: committed/pushed, **not yet deploy-verified on
  production**.
