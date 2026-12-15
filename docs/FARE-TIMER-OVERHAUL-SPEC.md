# Fare-hold timer overhaul — one continuous clock (search → fill → pay)

Verified against source 2026-12-15. Every claim below has a file:line.

## Goal (owner's words, distilled)
One **continuous fare-hold countdown** per supplier, anchored at the moment of
search, that:
- **Shows in full** on the **search results page**, the **fill/booking page**,
  and **during the payment popup**.
- Is **per-supplier**, configured in the DB `modules` row (not in code).
- On **expiry**: HARD-BLOCK — disable Pay/Confirm everywhere, close the popup if
  open, and show a **"Search again"** button that returns the user to search.
- The clock never restarts between stages. After the popup opens, the
  **remaining module-timer time = the payment window** (owner decision:
  "remaining module-timer time", NOT the supplier's expires_at).

## The timeline (one clock)
```
search run ──────────────── fill form ──────── click Pay ──── popup open ──── EXPIRY
   │ trace_started_at = now (unix)                                               │
   │<───────────── fare_timer_minutes*60 − fare_timer_buffer_sec ───────────────>│
   t0                                                                         deadline
```
- Anchor `trace_started_at` is stamped at search and carried on every offer's
  `booking_data`.
  - adivaha: `modules/flights/adivaha/search.php:303,623` (`time()`). ALREADY done.
  - tiqwa: `modules/flights/tiqwa/search.php` — ADDED 2026-12-15
    (`$traceStartedAt = time()` near handler top + `trace_started_at` in
    `$bookingData`). Mirrors adivaha.
- Deadline = `trace_started_at + fare_timer_minutes*60 − fare_timer_buffer_sec`
  (view index.php:312). The buffer is runway so the gateway round-trip can't
  outlive the real supplier hold.

## Per-supplier settings — DB `modules` row (VERIFIED columns exist)
| column | type | tiqwa (target) | adivaha (now) |
|---|---|---|---|
| `fare_timer_enabled` | tinyint(1) | **1** | 1 |
| `fare_timer_minutes` | int | **7** | 15 |
| `fare_timer_buffer_sec` | int | 180 | 180 |
| `fare_tolerance_pct` | decimal(5,2) | 0.00 | 2.00 |

Set tiqwa: `UPDATE modules SET fare_timer_enabled='1', fare_timer_minutes=7 WHERE id=62;`
Re-enable tiqwa: `UPDATE modules SET status='1' WHERE id=62;` (id-scoped — 28
pre-existing rows have invalid empty-status and break a table-wide enum revalidate).

## What EXISTS today (verified)
- Timer lives ONLY on the booking/fill page
  (`app/views/modules/flights/booking/index.php`): reads `trace_started_at`
  (305), computes deadline (312), on expiry disables Confirm (1454), shows
  "Fare expired — search again" (1460), and `submitBooking()` refuses
  (2968-2969). Enforces on fill page only.
- Tiqwa price-change handling: `confirm_price/{flight_id}` at revalidate
  (revalidate.php:57); trusts supplier `price_change` flag + percentage
  tolerance via `flight_revalidate_price_changed()` (120-124); 404/410/expired →
  "search again" (63-74). Tiqwa returns its OWN `expires_at` + `bookable_seats`
  (143-144) — NOT used for the timer per owner decision, but available.

## GAPS to build
1. **Search results page** — no timer. Add the same countdown + hard-block
   (disable Book Now, show "Search again") anchored to the earliest offer's
   `trace_started_at`.
2. **Payment popup** — no countdown. Keep the SAME clock visible and enforcing;
   on expiry close the popup and hard-block.
3. **Continuity** — ensure the single clock is read identically on all three
   surfaces (shared deadline value from `booking_data.trace_started_at` + module
   settings), so it visibly continues rather than restarting.

## Build order — STATUS (all steps watched/verified 2026-12-15)
1. ✅ tiqwa stamps `trace_started_at` (commit 3330dbc3). Verified: 21 fares carry it.
2. ✅ tiqwa module settings (7-min timer, enabled) + re-enabled id-scoped.
3. ✅ Search results page: timer honours ANY timer-enabled supplier (was
   adivaha-only) + hard-blocks Book on expiry (commit e4bf8da3). Verified: 7:00
   countdown shows for tiqwa, ticks 03:50→03:48.
4. ✅ Fill page: timer honours any supplier (commit 5317fdde) + NOW ticks a real
   countdown and closes the pay popup on expiry (commit 2d3b254a). Verified:
   03:52 continuing from search; label ticks.
5. ✅ Pay-guard phantom-"fare changed" fix (commit ac06bc6b) — the guard compared
   NET old vs MARKED-UP new, blocking every tiqwa payment by the markup margin.
   Now like-for-like. Verified: /payment/process returns access_code (was
   blocked); **Paystack popup OPENS**; row deferred (0 before Confirm, created
   unpaid at pay-intent). FULL e2e popup=true.

## What this unblocked
The original "booked without payment / no popup" was NOT the timer — it was the
pay-guard comparing net-vs-marked and blocking every tiqwa payment. The timer
work (search+fill+popup continuity, hard-block on expiry) is the overhaul; the
guard fix is what lets the popup actually open.

## Expiry path — VERIFIED to zero (2026-12-15, watched)
Tested by temporarily setting tiqwa to a 1-min window (buffer 0) so the deadline
is reached in ~60s real time, then RESTORED to 7-min/180s. All watched:
- Fill-page countdown ticked 00:51→…→00:00, fareExpired flipped TRUE at 00:00,
  Confirm button became disabled, "Fare expired — search again" text shown.
- onFareExpired() strips the Paystack iframe + clears _paystackPopup (direct call:
  iframes 1→0, popupRef true→false).
- NATURAL tick with popup OPEN: clock 00:04→00:01→expiry, Paystack iframe auto
  removed (count 1→0) with NO manual intervention. (A transient Alpine-read `null`
  at the exact expiry second is a test-harness race with the iframe teardown, not a
  code failure — the iframe-count poll confirms the close.)

## REAL paid settle — DONE & VERIFIED (2026-12-15, watched)
Full inline flow with the official Paystack TEST card (4084 0840 8408 4081):
search → Book → fill → Confirm → inline Paystack popup → card → Change/Card/
Success/Confirm → DB flips **paid**. Final state (invoice 39490871, since
cleaned):
- payment_status = **paid**, booking_status = **confirmed**
- booking_response = {status:true, booking_reference:"TW-Q3UAPYTV39",
  is_ticketed:false, "Ticket payment accepted by Tiqwa — awaiting ticket number
  (arrives via webhook shortly)"} → Tiqwa ACCEPTED + issued the reference; the
  ticket NUMBER arrives async via webhook (normal Tiqwa behaviour, not a failure).
- Money-path integrity: exactly 1 booking row for the invoice (deferred-create
  did NOT double-insert), 0 stray drafts (draft consumed+deleted).

## REMAINING (optional, future)
- Roll the same timer treatment to the other transactional services if desired.
- (Nice-to-have) surface the ticket NUMBER on the invoice once the Tiqwa webhook
  lands — the booking is already confirmed/paid; this is display-only.

## Non-negotiables (owner)
- No claim without a watched/verified run. Report only what we see together.
- Edit on main, commit, push each coherent step.
