# Agent Booking-Funnel Sweep — All 11 Services (2026-11-29 → 2026-11-30)

**Scope.** Drive every service's customer-facing booking funnel **end to end, in a
real headless browser (Playwright/Chromium), as a logged-in travel agent** of one
agency ("Travel Demo Agency"), and verify the money in the database at each step:
booking status, payment status, payment gateway, the exact wallet debit, and the
agent-attribution stamp. Not HTTP-200 smoke tests — real DOM, real Alpine widgets,
real supplier/own-inventory search, real settlement, real DB reads.

**Headline.** All 11 services were exercised. **6 completed a full paid booking**
from the agent wallet with the ledger debited to the cent and the booking
attributed to the agency. **2 are correct up to the supplier boundary** but can't
complete locally (one sandbox rejects all reservations, one ships placeholder
credentials). **5 real bugs were found, fixed, verified, and pushed** — the most
important one was blocking agent wallet payment on **every** service.

> Honesty notes are inline. Where something was blocked by environment/supplier
> rather than code, it says so. Where a "bug" turned out to be a test-harness
> artifact, that's recorded too.

---

## 1. Results at a glance

### Proven paid end-to-end (search → book → pay from agent wallet → confirmed/paid/attributed)

| Service | Booking | Price (NGN) | Gateway | Wallet debit | Outcome |
|---|---|---|---|---|---|
| **Stays** | 771 / `E2612DB4` | 64,800 | Wallet | exact | ✅ + bug fixed (`fac7ce7a`) |
| **Stays** (invoice-path re-proof) | 777 / `7E360995` | 64,800 | Wallet Balance | exact | ✅ |
| **Tours** | 787 / `DC91F5E8` | 90,000 | Wallet Balance | exact | ✅ clean |
| **Cars** | 790 / `38861206` | 146,792.45 | Wallet Balance | exact | ✅ + bug fixed (`142adb83`) |
| **eSIM** | 792 / `61094556` | 6,738.54 | Wallet Balance | exact | ✅ + real Airalo issuance |
| **Umrah** | 793 / `50A5FBEA` | 2,450,000 | Wallet Balance | exact | ✅ money-path; + attribution bug fixed (`2268d401`) |
| **Bus** | 802 / `9452F00C` | 15,000 | Wallet Balance | exact | ✅ clean |

Every row above: `booking_status=confirmed`, `payment_status=paid`, wallet ledger
debited by exactly the booking total, and (where the fix was in place)
`agency_id` + `booking_channel='agent'` + `booked_by_staff_id` stamped.

### Verified to the supplier boundary (own code correct; supplier can't complete locally)

| Service | Status | Reason |
|---|---|---|
| **Ferries** | Search → listing → booking → submit all correct; money-safe | Kikoto **sandbox** returns HTTP 400 "An error occurred while making the reservation" for **every** `v1/bookings` call (confirmed across the full supplier request-log history). App handles it cleanly: **no phantom booking, no wallet debit.** |
| **Rail** | Funnel UI correct, renders gracefully | Supplier **unconfigured** — the module ships placeholder credentials (`c1=YOUR_RAIL_API_KEY`, `c2=YOUR_RAIL_BASE_URL`). No trains can be fetched until real rail creds are set. A real info-leak bug here was fixed (`b018588c`). |

### Also covered earlier this session (separate work, same period)

Visa, Flights, and Insurance funnels were exercised in related work during the
same window. This document focuses on the 2026-11-29→30 browser sweep of the
remaining seven (stays, tours, cars, esim, umrah, ferries, rail, bus).

---

## 2. Bugs found, fixed, and pushed

All five are on `main` and pushed.

### 2.1 — `fac7ce7a` · Invoice "Wallet Balance" read the wrong wallet (CUSTOMER-BLOCKING for agents, **all services**)

**Symptom.** On the invoice page, the "Wallet Balance" card showed *"Insufficient
balance"* and **disabled the "Make Payment" button** for a funded agent.

**Root cause.** The shared invoice component called `/api/user/wallet-balance`,
which read the legacy **`users.balance` column**. That column is only maintained
for customers; for an agent it stays `0` (agent money lives in the `wallets`
ledger). So the pre-check always said "0" and blocked payment — even though the
actual settle code (`app/views/payment-gateways/wallet_balance.php`) *already*
used the correct ledger (`wallet_balance()` / `wallet_spend()`). The display
disagreed with the settle.

**Fix.** `/api/user/wallet-balance` now reads `wallet_balance()` (the same ledger
the settle locks and debits), scoped to the booking currency via a new optional
`?currency=` param. **Customers are unaffected** — their `wallets.balance` mirrors
`users.balance` (verified MATCH on a 10M NGN customer). Because this lives in the
**shared** invoice component, the fix unblocked agent wallet payment on **every**
service at once.

**Files.** `app/routes/ajaxRoutes.php`, `app/views/includes/invoice/summary.php`.

### 2.2 — `142adb83` · Cars search always returned "0 Cars found"

**Symptom.** The cars listing showed "0 Cars found" for every search, regardless
of inventory (own cars *and* suppliers).

**Root cause.** The listing fetched `root + cars/<token>/search` — **missing the
`modules/` prefix**. The supplier search gateway lives under `/modules/*`; every
other service fetches `root + modules/<service>/<token>/search` (verified in
stays and tours). The cars URL matched no route, fell through to the SPA/404
handler, and returned an HTML page that parsed to zero results.

**Fix.** Added the `modules/` prefix to match the working services. Verified: a
published car then renders and a full agent booking completes.

**Files.** `app/views/modules/cars/listing/cars.php`.

### 2.3 — `2268d401` · Umrah never stamped agent attribution

**Symptom.** An agent's individual Umrah booking had `agency_id=null`,
`booking_channel='web'`, `booked_by_staff_id=null` — so it never surfaced in the
agency Booking Centre, credited no staff, and broke agent Umrah reporting.

**Root cause.** `umrah_booking_create()` inserted the booking **without calling
`agent_stamp_booking_attribution()`**. Every other service calls it right after
its booking insert (9 call sites: stays/tours/cars/flights/visa/bus/rail/esim/
insurance). Umrah was the only one that skipped it — ironic, since its pricing
path already computes `agent_earning` and its checkout already branches on
`umrah_is_agent()`.

**Fix.** Call `agent_stamp_booking_attribution()` after the booking transaction
succeeds, matching the other services. It's **fail-safe and a strict no-op for
non-agents** (verified), so the customer Umrah path is unchanged. Proven: a
post-fix booking has `agency_id` + `booking_channel='agent'` + `booked_by_staff_id`
all set. (The pre-fix booking 793 in the table above is the one that *proved* the
bug — `agency_id=null`; the post-fix booking 794 was correctly attributed.)

**Files.** `app/lib/umrah/services.php`.

### 2.4 — `b018588c` · Rail leaked raw cURL transport errors to the customer

**Symptom.** When the rail supplier is unreachable, the search-results UI showed
the raw cURL error *including the internal config placeholder*
`YOUR_RAIL_BASE_URL`.

**Root cause.** `_train_human_fail_message()` mapped only specific supplier strings
and then echoed anything else verbatim — so any transport-level failure (host
won't resolve, timeout, connection refused, SSL) leaked internal detail to the
end user.

**Fix.** Map any transport-level failure to one clean message: *"Rail search is
temporarily unavailable. Please try again shortly."* The raw message is kept as
`msg` for server logs; only the customer-facing `msg_en` is sanitised.

**Files.** `modules/rail/train/search.php`.

### 2.5 — `47344689` · Gitignore the loopback E2E test shims

The `__e2e_login.php` / `__e2e_router.php` 127.0.0.1-gated session helpers used
for local testing were untracked but not ignored, so they could be committed by
accident and ship a loopback auth-bypass. Added them to `.gitignore`.

**Files.** `.gitignore`.

---

## 3. What the sweep confirmed beyond "it works"

- **The money spine is consistent across services.** Every completed booking
  debited the **ledger wallet** (`wallets.balance` via `wallet_spend()`) by the
  exact total, flipped `payment_status` to `paid`, and stamped the gateway as
  "Wallet Balance". No over-charge, under-charge, or double-charge was observed.
- **Agent attribution is now uniform.** After fix 2.3, all services stamp
  `agency_id` / `booking_channel='agent'` / `booked_by_staff_id` at booking
  creation — so agent bookings surface in the Booking Centre and credit the right
  staff for every service.
- **Failure handling is money-safe.** The ferries supplier failure created **no
  phantom booking and no wallet debit** — the app fails closed and surfaces a
  clean error. That is the correct behaviour for a supplier that can't fulfil.
- **eSIM issues a real product.** The eSIM booking didn't just record a payment —
  it placed a real Airalo order (PNR, ICCID, QR, activation data) and set
  `esim_phone_delivered_at`, proving the full issue-on-payment chain for a
  live-supplier service.

---

## 4. Environment / supplier gaps (not code defects — for the operator)

These block a *paid* end-to-end locally but are configuration, not bugs:

1. **Rail** — set real credentials on the `train` module (`c1` API key, `c2` base
   URL); they currently ship as `YOUR_RAIL_API_KEY` / `YOUR_RAIL_BASE_URL`.
2. **Ferries** — the Kikoto **sandbox** rejects all reservations; completing a paid
   ferries booking needs production Kikoto credentials (or a sandbox that permits
   bookings). The search/pricing path already works.
3. **Inventory is thin in this install** — most services have a single published
   item (1 stay, 1 tour, 1 bus; cars had 0 published until a test fixture was
   published-then-reverted). That's a seed-data limitation, not a funnel defect;
   search correctly returns what's published.

---

## 5. Method & reproducibility

- **Harness.** Headless Chromium via Playwright; a loopback-only (`127.0.0.1`)
  session shim establishes the agent session; funnels driven through real Alpine
  widgets (set `x-model` state / call component methods where a custom widget has
  no stable selector); DB verified with loopback PHP probes (no manual SQL CLI).
- **Per service.** (1) ground-truth the inventory + publish state + agent wallet;
  (2) drive search → listing/detail → book → booking page → pay from Wallet
  Balance; (3) read back the `bookings` row + `wallet_balance()` to confirm
  status, gateway, exact debit, and attribution.
- **Test data.** Test bookings (IDs 771–802) and a temporary wallet top-up (to
  cover the ₦2.45M Umrah pilgrim) remain as test data in this dev install. One
  cars test fixture (a published Audi) was reverted to its original draft state
  after use.

**Detailed per-service notes** live in the session memory files
(`agent-<service>-e2e-2026-11-30`), including exact URLs, Alpine component quirks,
and the precise wallet deltas for each booking.
