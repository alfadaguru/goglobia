# Agent Supplier-Timeout / Issue-Failure Recovery — Verification (2026-12-03)

Gate D item. The "**agent is never left paid-with-no-ticket**" guarantee: when a
live-supplier issue fails after the wallet was charged, the system must auto-refund
the wallet and cancel the booking — and it must NOT refund a booking the supplier
actually ticketed, nor double-refund on a retry.

## The recovery path

`_agent_issue_with_recovery()` (`agentBookingCentreRoutes.php`), called post-charge
by the agent `/pay` route and by the manual "retry issue" action:
1. Own-inventory / no-issue-endpoint service → just confirm (nothing to recover).
2. Live supplier → `bm_fire_supplier_issue()` POSTs to
   `/modules/{service}/{module}/issue` (300s timeout). **Retry once** on failure.
3. **Before a retry, re-read the booking** — if a PNR / supplier_ref now exists or
   the status is confirmed, treat as issued and DON'T re-fire (prevents
   double-booking a non-idempotent supplier on a loopback false-negative).
4. Still failed → **auto-refund the agency wallet (booking + the same per-service
   fee) + cancel the booking.** Idempotent via `AGT-REFUND-{invoice}`; currency
   from `currency_markup`; matches every internal-wallet gateway label.

## Tests (all live, synthetic flights/adivaha bookings, forced issue failure)

### 1. Issue failure → auto-refund + cancel (the core guarantee) — PASS
Paid 50,000 from wallet (737,030 → 687,030). Fired recovery; adivaha issue failed
("Offer/trace not found"). Result: `issued:false, refunded:true`, message *"your
payment was refunded to your wallet"*; booking → `cancelled` / `refunded` /
`refund_amount:50,000`; **wallet back to 737,030 — net delta 0, agent fully made
whole.**

### 2. Idempotency — re-run recovery must NOT double-refund — PASS
Paid 30,000 → recovery refunds (→737,030) → **second recovery is a no-op** (wallet
unchanged). The `AGT-REFUND-{inv}` key blocks a double-refund.

### 3. False-negative guard — booking with a PNR must NOT be refunded — PASS
A booking that already had a PNR (`ABC123`, i.e. the supplier DID issue even if our
loopback timed out) → recovery returned `issued:true, refunded:false, "Ticket
issued."`; **wallet unchanged, booking NOT cancelled.** This is the dangerous case:
without this guard, a false-negative timeout would refund the agent for a ticket
that actually exists.

## Verdict

- Paid-with-no-ticket is **impossible** on this path: a genuine issue failure
  auto-refunds exactly + cancels; the agent is made whole.
- The recovery is **idempotent** (no double-refund on retry) and **does not** refund
  a booking the supplier actually ticketed (PNR guard).
- Currency-aware (refunds in `currency_markup`), uses the correct multi-label wallet
  match (the money-loss class fixed earlier in the session).
- No bug found. Well-engineered defensive code.

## Go/no-go impact

- Supplier-timeout / issue-failure recovery: **verified** — auto-refund + cancel,
  idempotent, PNR-safe. One of the strongest-built money-safety paths in the agent
  portal.
- As always: committed state, **not yet deploy-verified on production** (re-check it
  on prod with a real supplier that can be made to fail, e.g. a deliberately bad
  offer, as part of the Gate A smoke test).
