# Agent Wallet — Concurrency / Race Verification (2026-12-13)

Gate D (load/concurrency, the money-safety slice). Proves the wallet's `FOR UPDATE`
row lock prevents the two race conditions that would be catastrophic for an agent
wallet: **overdraft under concurrent debits** and **double-charge under a
double-submit / retry storm**.

## What's under test

`wallet_apply()` / `wallet_spend()` run inside `$db->action()` (a transaction) and
do `SELECT ... FROM wallets WHERE user_id AND currency FOR UPDATE`, read the
balance, check `(balance + credit_line) >= amount`, then update. All three tables
(`wallets`, `money_transactions`, `bookings`) are **InnoDB**, so the row lock is
real. The question: does it actually serialize concurrent requests?

## Harness

A loopback-only (`127.0.0.1`) endpoint fired **truly in parallel** via background
HTTP requests (bash `&` … `wait`), each a `wallet_spend` with a unique (or
deliberately shared) idempotency key, against a **dedicated test user
`RACETEST_USER` + a throwaway `XTS` currency** — so no real NGN/USD funds were ever
touched. Cleaned up after (0 rows left).

## Test 1 — Overdraft race (the core guarantee)

Fund a wallet with **exactly 9,000**, fire **10 parallel charges of 1,000**. If the
lock works: exactly 9 succeed, 1 fails, balance lands at 0, never negative.

- **Result: 9 succeeded, 1 failed** (`ok:false` on the 10th), **balance exactly 0**,
  **never negative**, exactly **9 debit rows**, reconciles (9000 − 9000 = 0).
- The in-flight response balances were a clean serialized descent
  (8000, 7000, …, 1000, 0) — no two requests read the same balance.
- **Repeated 5× back-to-back → 5/5 PASS** (9 debits, balance 0 every time). Not
  lucky timing.

## Test 2 — Idempotency under concurrency (double-submit storm)

Fund 50,000, fire **10 parallel charges of 5,000 ALL WITH THE SAME idempotency
key** (simulates a user mashing "pay" / a network retry storm hitting
simultaneously).

- **Result: debited exactly ONCE** — balance 50,000 → 45,000 (not −0), **1 ledger
  debit, 1 money_transaction**. PASS.

## Verdict

- The `FOR UPDATE` lock **serializes concurrent debits correctly** — no overdraft,
  no double-spend, exact ledger, balance never negative (9/9 across 5 runs).
- The idempotency key **holds under true parallelism** — a double-submit storm
  charges once, not N times.
- These are the two races that matter for a shared agent wallet; both are safe.

## Honest scope / what this does NOT cover

- This proves the **wallet-lock correctness** under ~10 concurrent requests on a dev
  box. It is **not** a production **load/throughput** test (sustained high RPS,
  connection-pool limits, lock-wait timeouts under real volume, supplier-API latency
  under load). Those need a **staging environment with prod-like data + a load tool**
  (k6/ab/vegeta) and cannot be meaningfully measured on single-box dev XAMPP.
- Recommended prod follow-up (Gate D load item): run a short load test against
  staging that includes concurrent wallet settlements + a burst of same-booking
  double-submits, and confirm `money_transactions` has no duplicate/negative rows
  afterward. The correctness primitive is proven; the remaining question is purely
  throughput/limits.

## Go/no-go impact

- Wallet concurrency **correctness**: **verified** (no overdraft race, no
  double-charge under concurrency).
- Production **load/throughput**: still a staging task (the only Gate D item that
  genuinely needs an environment dev can't provide).
