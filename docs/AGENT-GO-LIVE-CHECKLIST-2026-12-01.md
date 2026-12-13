# Agent Portal — Go-Live Checklist (2026-12-01)

**Current verdict: NO-GO** until the gates below are cleared. This checklist is the
evidence-backed path from "code verified in dev" to "defensible production launch."
Nothing here is a code assistant's authority to *launch* — the final GO is a human
sign-off (whoever owns the financial/operational risk).

**What IS done (verified in dev, pushed to `main` @ `6975f8e0`):**
the agent booking money paths — book → pay → refund → change/reschedule — are
internally correct and tested per service, tenant isolation holds under live
attack, and 7 real bugs were found and fixed. **What is NOT done:** none of it is
verified *on production yet*, and two supplier services can't transact.

---

## GATE A — Deploy & verify the fixes on PRODUCTION  *(hard blocker)*

All 7 fixes are committed + pushed but exist **only in the repo**. Per this repo's
process, the owner deploys via `/updates.php` (file updates) then the admin DB tool
(schema). **Dev-green ≠ prod-green** — three testing passes this session each found
a money bug the forward path hid, which is exactly why each fix must be re-smoke-
tested *after* it is live.

**Fixes to deploy (all on `main`):**

| Commit | Area | Risk if not live |
|---|---|---|
| `fac7ce7a` | Invoice "Wallet Balance" reads the ledger (all services) | Agents can't pay — Make Payment stays disabled |
| `142adb83` | Cars search `/modules/` prefix | Cars shows "0 results" always |
| `2268d401` | Umrah stamps agent attribution | Agent umrah bookings invisible/uncredited |
| `b018588c` | Rail error-leak sanitised | Customer sees internal config string |
| `47344689` | Gitignore E2E shims | (dev hygiene — already effective) |
| `52a7028e` | Refund recognises all wallet labels | **Refund cancels but keeps the money** |
| `c9923a4d` | Change fare-drop refund + retry auto-refund labels | **Wallet credit silently lost** |
| `8b22f761` | Change-balance overcharge fixed | **Agent overcharged on change-then-pay** |

**Schema note:** none of the money fixes add a DB column — the change `settled`
flag lives inside the existing `bookings.booking_data` JSON. So after the file
deploy, the admin "Database Update" tool is only needed for *other* pending schema
(run it anyway to be safe; it's idempotent).

**Post-deploy production smoke test (must pass before opening to agents):**
Full step-by-step with the exact SQL pass/fail checks is in
**`docs/AGENT-PROD-DEPLOY-RUNBOOK-2026-12-01.md` §4**. In brief:
- [ ] One real agent: fund wallet → book 1 own-inventory service (bus/stays) →
      pay from wallet → confirm `paid`/`confirmed`, wallet debited exactly once.
- [ ] Refund that booking → money returns to the wallet, exact.
- [ ] Apply a `+` fare change → pay the balance → wallet drops by the delta ONLY.
- [ ] Cars search returns results; umrah booking shows in the agency Booking Centre.
- [ ] Invoice "Wallet Balance" card shows the real balance + enables Make Payment.

---

## GATE B — Supplier credentials for the two blocked services  *(hard blocker for those tabs)*

Both are **config, not code** — the funnels are built and correct.

- [ ] **Rail** — set real credentials on the `train` module (`c1` API key, `c2`
      base URL); they currently ship as `YOUR_RAIL_API_KEY` / `YOUR_RAIL_BASE_URL`.
      Until then rail search can never return trains.
- [ ] **Ferries** — the Kikoto **sandbox** rejects every reservation (`v1/bookings`
      → HTTP 400). Needs production Kikoto creds (or a sandbox that permits
      bookings). The app fails safe (no phantom booking, no wallet debit), so this
      is "can't complete," not "loses money."
- [ ] **Decision (owner):** either credential both, OR **hide the rail + ferries
      tabs** in the agent workspace for launch so agents don't hit dead ends on a
      real money attempt. Shipping them live-but-broken is the worst option.

**STATUS (2026-12-01): HIDE chosen + implemented.** `install/db.sql` now seeds both
modules `status='0'` (fresh installs ship them hidden). Verified in dev: setting
`modules.status='0'` for `train`+`kikoto` removes them from the agent Booking
Centre AND the public nav (the module list is filtered on `status='1' AND
active='1'`), bus/other services unaffected — fully reversible. **On PROD this is
one manual SQL** (existing DBs don't pick up a seed change) — see step 3 of
`docs/AGENT-PROD-DEPLOY-RUNBOOK-2026-12-01.md`:
`UPDATE modules SET status='0' WHERE name IN ('train','kikoto');`
Reverse when creds arrive: set the real creds + `status='1'`.

---

## GATE C — Verified-safe, no action needed (record for the sign-off)

These were the launch risks I could resolve with evidence this session:

- [x] **Cross-agency tenant isolation** — PROVEN under live attack. Stood up a 2nd
      agency; as agency A, every attempt to view / pay / cancel / refund / change
      agency B's booking was denied ("does not belong to your agency"); 0 money
      moved; control (B on B's own booking) allowed. (Guard:
      `_agent_booking_for_settle`, agency-scoped, on every mutating agent route.)
- [x] **Wallet double-submit / double-charge** — `wallet_spend` is idempotent +
      row-locked; verified re-pay is a no-op.
- [x] **Agents can't bypass wallet-only payment** — server-side enforced
      (`payment_gateway_allowed_for_actor`); a POSTed card gateway is rejected.
- [x] **The "double transaction row" is NOT a double charge** — one gateway audit
      row + one wallet-spine debit per payment; only the spine row moves the
      balance (reconciled).
- [x] **Book → pay → refund → change** money math proven exact per service
      (stays/tours/cars/esim/bus; umrah money-path proven, attribution fixed).

---

## GATE D — Tested-but-thin; recommend before a FULL launch  *(soft blockers)*

Honest about scope: this session proved the **happy paths + tenant isolation +
the deny side of cross-tenant**. These remain thinly tested:

- [~] **Load / concurrency** — **wallet-lock CORRECTNESS verified (2026-12-13).**
      Fired 10 truly-parallel wallet charges against a 9,000 wallet → exactly 9
      succeeded, balance 0, never negative, 9 ledger debits, reconciled (5/5 runs).
      Double-submit storm (same idempotency key ×10 parallel) → debited ONCE. So the
      `FOR UPDATE` lock + idempotency hold under concurrency: no overdraft race, no
      double-charge. See `docs/AGENT-WALLET-CONCURRENCY-2026-12-13.md`.
      **STILL OPEN (needs staging):** production LOAD/throughput test (sustained RPS,
      lock-wait under volume, supplier latency) — can't be measured on dev XAMPP;
      run a k6/ab burst against staging incl. concurrent settlements + double-submits
      and confirm no duplicate/negative `money_transactions` rows.
- [x] **Deposit / installment money paths** (umrah 50-25-25) — **VERIFIED
      (2026-12-03).** Two findings: (1) **By design, agents pay umrah in FULL
      up-front from the wallet** — `/api/v1/umrah/bookings` + the agent checkout
      collapse the installment schedule into one settlement (code comment:
      "agents pay the full amount upfront by wallet, so the installment schedule is
      satisfied in one settlement"). Installments are a CUSTOMER/retail feature, not
      an agent-wallet feature. Confirmed on the live agent booking: `PP-FULL`,
      single 100% installment `paid`, `amount_paid=total`, `balance=0`, NOT a
      half-paid booking. (2) The underlying **customer** engine `umrah_settle_payment`
      was unit-tested on a synthetic 50-25-25 (1,000,000): deposit 500k →
      `deposit_paid` (amount_paid 500k / balance 500k), +250k, +250k → `fully_paid`
      (balance 0), each slice allocated to the correct installment EXACTLY, and
      **idempotent** (re-firing the same txn id did NOT double-apply). The engine is
      solid. Pay-later (non-umrah) is a separate gateway and not re-tested here.
- [ ] **Staff RBAC under real multi-staff concurrency** — per-area perms audited in
      code; not stress-tested with simultaneous staff actions.
- [x] **Supplier timeout / issue-failure recovery** — **VERIFIED (2026-12-03).**
      Forced an adivaha issue failure on a paid agent booking: recovery
      auto-refunded the exact amount + cancelled the booking, wallet net delta 0
      (agent made whole). Also proven: **idempotent** (second recovery = no-op, no
      double-refund) and the **PNR false-negative guard** (a booking the supplier
      actually ticketed is NOT refunded/cancelled). No bug — one of the strongest
      money-safety paths. Re-exercise on prod with a deliberately-bad offer in the
      Gate A smoke test. See `docs/AGENT-SUPPLIER-RECOVERY-2026-12-03.md`.
- [x] **Non-NGN currency** — **VERIFIED + fixed (2026-12-03, `7f13482f`).** The
      agent wallet is per-currency; a USD booking charges/refunds the USD wallet
      exactly, never NGN, no FX at spend time. Fixed a currency-blind affordability
      pre-check (it compared a non-NGN requirement against the blended all-currency
      balance → false pass + confusing error; `wallet_spend` always caught it so no
      money leaked). Known narrow follow-up: `wallet_spend` applies the base-currency
      credit line to any-currency debits — only bites with credit-line + non-base
      booking; tracked in `docs/AGENT-NONNGN-CURRENCY-2026-12-03.md`.
- [~] **Background jobs scheduled** — **VERIFIED in dev (2026-12-03).** 23 jobs in
      `cron_registry()`, dispatched by `cron_dispatch()` with per-job heartbeat
      due-tracking; `/cron/run` returns `{ran,skipped,errors}` HTTP 200; all 8
      money-safety jobs (pay_later/umrah_holds/supplier_earnings/refund_retry/
      bm_stranded_issue/adivaha_reconcile/tiqwa_complete/currency_rates) ran within
      minutes; two rapid calls proved **no double-run** (just-run job = `not_due`);
      0 errors. The 4 non-running jobs are `enabled:false` (opt-in PMS) or daily-
      interval — not defects. **REMAINING PROD ACTION (ops):** the self-tick fires on
      page loads, so a LOW-TRAFFIC prod site needs the crontab line installed:
      `* * * * * curl -s "https://<host>/cron/run" >/dev/null 2>&1` — then confirm
      the money jobs advance with zero traffic. See
      `docs/AGENT-CRON-VERIFY-2026-12-03.md`.

---

## GATE E — Security review of the standing platform findings  *(owner call)*

**STATUS PASS done (2026-12-03) — full table in `docs/AGENT-GATE-E-SECURITY-2026-12-03.md`.**
Re-audited all 10 CLAUDE.md §11 findings against current code. **7 are fixed/addressed:**
JWT secret (env), `/admin` bounce, `verifyFormToken` (fail-closed), `/license-update`
(now admin-credential + CSRF), captcha secret + mailer EHLO, `eval()` (values
base64-encoded = injection-proof), file-upload (weak `uploadFile` unused; live paths
verify real MIME via finfo).

**3 remain — all config/ops, no code defect, none agent-money-path. Owner to close
at cutover (secrets already in `.env`):**
- [ ] **11.3** — set the mobile-API key (`settings.app_settings.api_key`) on prod;
      until set, `/api/*` is open (website JS exempt via `is_web_client`).
- [ ] **11.8** — delete / web-block the `/install` directory on prod.
- [ ] **11.9** — set the updater IP allow-list and/or `UPDATES_SECRET` on prod so a
      random visitor can't force-advance official updates.

(None block the *agent* money path — verified independently this session.)

---

## Recommended launch shape (owner decision)

1. Clear **Gate A** (deploy + prod smoke test) and **Gate B** (credential or hide
   rail/ferries). These two are the hard blockers.
2. **Staged rollout, not big-bang:** enable the agent portal for a small set of
   trusted pilot agencies first, with wallet top-up caps, and watch the money
   ledger (`money_transactions`) for a week before widening.
3. Keep **Gate D** items as fast-follows during the pilot — they're real, but a
   controlled pilot surfaces them safely rather than blocking a limited launch.
4. **Human sign-off** on the financial risk before widening beyond pilot.

---

## Bottom line

- **Agent money correctness (dev):** ✅ verified — book/pay/refund/change all exact,
  tenant-isolated, 7 bugs fixed.
- **Production readiness:** ❌ not yet — nothing is deploy-verified live, rail/ferries
  can't transact.
- **Verdict:** **NO-GO** until Gates A + B are closed and a human signs a staged
  rollout. After that, a *conditional, piloted* GO is defensible; a full big-bang
  launch is not recommended until Gate D is worked down.
