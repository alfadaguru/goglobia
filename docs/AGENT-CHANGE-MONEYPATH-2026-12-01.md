# Agent Change / Reschedule Money-Path — Test Findings (2026-12-01)

Testing the agent change/reschedule money paths (a go-live blocker) surfaced
**three instances of one money-loss bug class** and **one deeper overcharge bug**
— **all four are now fixed, verified, and pushed** (`c9923a4d`, `8b22f761`).

## 1. Fixed in this pass — internal-wallet label mismatch (money-loss)

Same class as the refund fix (`52a7028e`): several wallet-credit paths only
matched the literal `payment_gateway == 'Wallet'`, but the invoice-page settle
stamps `'Wallet Balance'` (and `'Credits'` for the credits gateway). So any
wallet-credit on a booking paid via the invoice page silently did nothing.

Three sites found and fixed to match every internal-wallet label
(`wallet / wallet balance / internal_wallet / credits`):

1. **Refund** — `agentBookingCentreRoutes.php` (fixed earlier, `52a7028e`).
2. **Change fare-DROP refund** — `booking_manager.php` `bm_apply_agent_booking_change()`.
   A change that lowers the fare credits the agency wallet. Verified live: a
   `fare_difference = -5000` change credited **+5,000 exact** to the wallet.
3. **retry_issue auto-refund** — `agentBookingCentreRoutes.php`. When a paid
   booking's supplier issue fails after a retry, the money is auto-refunded. The
   label check would have left `'Wallet Balance'`-paid money stuck.

### Change money-path behaviour verified correct (after the fix)
- **Fare DROP** (`-5000`, fee 0) → `direction:refund`, wallet **+5,000 exact**. ✅
- **Fare INCREASE** (`+3000` fare + `500` fee) → `direction:charge`, `payment_due:3500`,
  booking flips to `partially_paid`, `price_markup` bumped by 3,500, **wallet not
  credited** (correct — the increase is collected, not refunded). ✅
- **Zero change** (`0`/`0`) → rejected ("Enter a fare difference and/or a change
  fee"). ✅
- Change refund is **idempotent** (shares the adjustment `ref` as the wallet
  idempotency key). ✅

## 2. FIXED (2026-12-01) — overcharge when paying a change-induced balance

**Severity: HIGH (agent overcharged).** **Trigger:** a fare-INCREASE change (which
flips a paid booking to `partially_paid` and bumps `price_markup`), followed by
paying the balance via `POST /agent/booking/{inv}/pay`.

**What happens.** The pay handler computes
`$agentCost = price_markup` (`agentBookingCentreRoutes.php` ~line 387) — the FULL
(now-bumped) price, with **no subtraction of the amount already paid**. So the
original amount is charged a second time.

**Reproduced live** (bus booking `28EDE26C`, method=wallet ledger):

| # | Direction | Amount | Note |
|---|---|---|---|
| settle | −15,000 | | original invoice-page payment |
| change | +5,000 | | fare-drop refund (Test 1 above) |
| pay    | −13,500 | | paying the +3,500 change balance charged the FULL 13,500 |

Net wallet impact **−23,500** for a booking that should cost **13,500** — the agent
was **overcharged by 10,000**.

**THE FIX (shipped).** `agent_api_charge_wallet()` gained an optional
`$chargeKeySuffix` param (default `''` → byte-identical for all existing callers:
empty suffix resolves to the exact old `AGT-BOOK-{invoice}-{service}` key, verified).
The agent `/pay` route now: when `partially_paid`, sums the un-settled `charge`
adjustments' `payment_due`, charges ONLY that (passing the adjustment ref(s) as the
suffix so the top-up gets its own idempotency keys), stamps the adjustments
`settled`, flips back to `paid`, and does NOT re-fire the supplier issue (already
issued on first payment). Verified live: a 15,000 booking +3,000 change then paid
charged EXACTLY 3,000 (wallet net −18,000 for an 18,000 booking); idempotent
(re-pay = no-op); a normal booking still charges full price once with the unchanged
key; umrah/API-cert callers pass no suffix → unchanged.

**Original analysis (why it needed a workstream, now resolved).** The data to do it right exists
(`booking_data.meta.adjustments[].payment_due` records the outstanding 3,500), so
the pay handler *could* charge only the outstanding sum. BUT
`agent_api_charge_wallet()` hard-codes its wallet idempotency key as
`AGT-BOOK-{invoice}-{service}` (per invoice, not per payment leg). A correct fix
must:
  1. charge only the outstanding `payment_due` when `partially_paid`;
  2. mark those adjustments `settled` so a repeat pay is a no-op;
  3. rework the idempotency key to be **per-payment-leg**, because the current
     per-invoice key would make the second (change-balance) charge collide with the
     first and either no-op (charge nothing but mark paid) or need a distinct key.
Item 3 touches `agent_api_charge_wallet`, which is **shared by umrah + the API
certification flow**, so it needs its own careful change + regression test — not a
blind patch dropped into "test the change path". A placeholder comment marking the
bug was left at the charge site.

**Scope / blast radius.** This ONLY triggers on the change-then-pay sequence. A
normal booking pays exactly `price_markup` once (re-verified: an un-changed cars
booking netted exactly its price, then a clean refund netted 0). So it does not
affect the ordinary book→pay→refund flow proven in the sweep — but it IS a real
overcharge on the change path and is a **go-live blocker for agent booking
changes**.

## 3. A non-bug worth recording (double transaction ROW is NOT a double charge)

Every wallet-paid booking writes **two** `money_transactions` rows:
`GWPAY-{inv}-{gatewayId}` (`method=gateway`, the gateway-layer audit record,
`wallet_id` null) and `WLTPAY-{inv}-…` (`method=wallet`, the real spine debit).
Only the `method=wallet` row moves `wallets.balance` (which is what
`wallet_balance()` reads). Confirmed by reconciliation: a clean booking's
`method=wallet` rows net to exactly its price. So the paired rows are audit +
ledger, **not** a double charge. (Called out because it looks alarming in the raw
`money_transactions` dump.)

## Go/no-go impact

- Change fare-drop refund + retry_issue auto-refund: **fixed + verified** (`c9923a4d`).
- Change-balance overcharge: **fixed + verified** (`8b22f761`) — pay-the-balance now
  charges only the outstanding delta, is idempotent, and leaves normal bookings +
  umrah/API-cert callers unchanged.
- The agent change/reschedule money path is now internally correct. As with every
  fix this session, these are committed/pushed but **not yet deploy-verified on
  production** — the remaining go-live gate.
