# No booking before payment — the one-screen pay design (all 12 services)

## FINAL DECISION (2026-12 — owner-approved): build ALL FOUR layers, industry-standard

The owner approved the complete industry-standard pending-order treatment. Build
order is lowest-risk → highest-risk, each a separate committed + live-tested
checkpoint, flights first and fully proven before any other service:

- **Layer A — confirmed webhook + PDF move to after-payment.** Stop firing
  `*.booking.confirmed` and generating the e-ticket PDF for an UNPAID order; they
  run only after payment verifies (callback). (flights: bookingRoutes.php:1656, 1677.)
- **Layer B — sweep abandoned unpaid orders. ALREADY EXISTS (verified).** The
  platform already has `abandoned_booking_sweep($db)` (app/lib/cron_jobs.php:471,
  added in commit 2aa145c8), registered in the cron registry (cron_registry.php:79,
  enabled) with route `/abandoned_booking_sweep`. It selects unpaid+pending bookings
  past a grace window (settings.abandoned_booking_grace_minutes, default 180min;
  agent grace default 48h for funding transfers), excludes Pay-Later + umrah/ai_trip,
  and CANCELS them (booking_status='cancelled', releases holds) — it does not delete.
  Covers flights. Verified it runs: `{status:true,grace_minutes:180,scanned:0,...}`.
  → NO new code needed for Layer B. (Note: it cancels, not deletes; cancelled rows
  persist as cancelled. If the owner wants truly-abandoned ones DELETED rather than
  cancelled, that is a small addition — flag for decision.)
- **Layer C — exclude unpaid orders from booking lists/counts.** A shared filter so
  an unpaid "pending order" is never shown/counted as a real booking across the
  ~66 list/count sites — while PRESERVING legitimate admin "pending payment" /
  `awaiting_verification` (manual bank transfer) views.
- **Layer D — row-less gateway path (payment-intent model). APPROVED, in progress.**
  The literal "no bookings row until payment" for the GATEWAY (Paystack/Stripe) path.
  Verified design (file:line):
  - At SUBMIT (bookingRoutes.php, the branch at the current insert line 1632):
    resolve the chosen gateway ($paymentGateway = formData.selected_payment, line
    1245) + payment_actor_is_agent($db). IF it is a GATEWAY payment (gateway type
    ≠ internal_wallet AND not an agent) → do NOT insert; instead STORE the fully-
    computed $flightBookingRowPayload into the draft (logs_bookings.data.
    pending_booking_row), skip the post-insert side-effects, return {ok, invoice_id,
    booking_hash, defer_payment:true}. No bookings row exists.
  - WALLET (customer) + AGENT paths → insert at submit exactly as today (unchanged):
    their settle pages (summary.php / agentBookingCentreRoutes.php:258) READ the row,
    so they cannot be row-less. Verified actor matrix below.
  - At /payment/process, the "payment intent" moment is line 633 ("GUARDS-PASSED
    creating token") — AFTER every money-safety guard passes, right before the token
    is minted. CREATE the bookings row there from the draft's pending_booking_row
    (idempotent — if the row already exists, reuse it). This is the industry-standard
    PaymentIntent moment: the customer has committed to pay, the gateway init is
    about to run. Creating here (not in the callback) AVOIDS the "money-taken-but-
    insert-failed" race (the callback trace flagged this). Abandoned intents (popup
    closed, never paid) are swept by Layer B.
  - The guard fields /payment/process reads before line 633 (booking_data,
    currency_markup, currency_original, module, module_type, payment_status,
    price_original) are sourced from the draft when no row exists yet — verified the
    draft contains them.

Verified actor matrix (who can be row-less):
| Actor + method | Row created | Why |
|---|---|---|
| Guest + gateway (Paystack/Stripe) | in callback, after payment | one-screen popup — row-less ✓ |
| Customer + gateway | in callback, after payment | same ✓ |
| Customer + wallet | at submit (pre-exists) | wallet settle (invoice page) reads the row |
| Agent + wallet | at submit (pre-exists) | agent pay page reads the row (agentBookingCentreRoutes.php:258) |

Checkpoint 1 already committed: 5d512ad6 (extract row payload to a named var, zero
behaviour change).

---

Governing plan. Every statement below was verified against the actual source
(file:line given). The agreed UX is the three-step flow from the checkout artifact:

> **1. Search** — route, dates, pax
> **2. Select** — pick the fare
> **3. Fill & pay** — details, gateway, Terms, Pay — **one screen, no invoice page in between**

Plus the owner's hard rule: **no `bookings` row is written to the database until
payment is actually initiated.** A record that sits in the `bookings` table before
any payment is what the owner (correctly) objects to — it reads as "a booking
happened without payment."

---

## 1. What the code does today (verified, platform-wide)

Every one of the 12 services creates the `bookings` row **at submit**, before
payment, with `booking_status='pending'`, `payment_status='unpaid'`:

| Service | Insert at submit | file:line |
|---|---|---|
| flights | yes | flights/bookingRoutes.php:1571 |
| stays | yes | stays/bookingRoutes.php:953 |
| tours | yes | tours/bookingRoutes.php:577 |
| cars | yes | cars/bookingRoutes.php:396 |
| ferries | yes | api/ferries/bookingRoutes.php:1073 |
| rail | yes | rail/bookingRoutes.php:246 (via fn) |
| bus | yes | bus/bookingRoutes.php:304 |
| esim | yes | api/esim/bookingRoutes.php:429 |
| visa | yes | visa/bookingRoutes.php:373 |
| insurance | yes | insurance/bookingRoutes.php:76 / 292 |
| cruises | yes | cruises/bookingRoutes.php:167 |
| umrah (customer) | yes | umrah/services.php:995 |
| umrah (group wallet) | **row already PAID** | umrah/groups.php:615 — agent wallet-settle, NOT a customer gateway; leave as-is |

Nothing is charged, issued, or booked with the supplier before payment — the
ticket is only issued in `handle_payment_callback` **after** payment verifies
(payment-gateway.php:147: "issuing modules attempt the supplier issue FIRST and
are confirmed only on success"). So the row is really an **unpaid order / invoice**
— but it lives in `bookings` looking like a real booking. That is the problem.

## 2. The payment entry point (verified)

`/payment/process` (globalRoutes.php:328) is keyed on an **existing** `invoice_id`:
- reads the row: `$db->get('bookings','*',['invoice_id'=>$invoiceId])` (globalRoutes.php:378)
- mints a token from the **full row**: `create_payment_token($booking,$gateway)`
  needs invoice_id, id, price_markup, currency, email, module (payment-gateway.php:1950)
- the callback reads/updates that row by invoice_id to issue the ticket.

So the whole pay→verify→issue chain assumes a persistent `bookings` row.

## 3. The draft already exists (verified) — the key enabler

Flight (and rail/ferries) details already live in a **`logs_bookings` draft** BEFORE
the booking page, and the submit deletes it after creating the row:
- draft created: `POST /api/flight/booking/save-draft` → `$db->insert('logs_bookings',…)` (flights/bookingRoutes.php:502)
- draft read in submit: flights/bookingRoutes.php:1083
- draft deleted after insert: flights/bookingRoutes.php:1634
- the booking page holds the draft hash (`bookingHash`, index.php:1764) and already
  SENDS `booking_hash` on submit + revalidate (index.php:3190, 3047).

`logs_bookings.data` (JSON) already holds flight_data, search_params, passengers,
pricing — everything needed to build the row. So the draft can BE the pre-payment
store; the `bookings` row is created FROM it only when Pay is clicked.

## 4. The design — "row created at Pay-initiation, swept if abandoned"

Honest boundary: the gateway handshake (token → popup → callback) needs the row to
exist DURING the popup, so the row cannot be created only after payment completes.
The closest real-world match to "no booking without payment" is:

- The `bookings` row is **created the instant the customer clicks Pay** (payment
  initiated) — not at Confirm, not while filling the form.
- If the customer closes the popup / abandons, a **sweep** deletes the unpaid row
  after N minutes, so no stale unpaid bookings linger.
- Result: a row exists only for customers who have actually started paying; it
  becomes `paid`/`confirmed` on success, or is swept if abandoned.

This removes the "pending unpaid booking sitting in the DB from merely filling the
form" — which is exactly the owner's objection.

### Flow (flights, the template for all services)

```
Search  → /flights/{route}/…                 (unchanged)
Select  → Book Now → save-draft → /flights/booking/{hash}   (unchanged; draft only)
Fill    → booking page: fill details, pick gateway          (NO row yet)
Pay     → POST /api/flight/booking/pay-init {booking_hash, gateway_id}
            1. re-run ALL money-safety validations (age-band, supplier revalidate,
               tiqwa pax) — same as submit does today, BEFORE any row
            2. flight_create_booking_from_draft($db,$hash,$gatewayCtx)
               → creates the bookings row from the draft (the code moved out of
                 /submit), deletes the draft, runs post-create side-effects
            3. mint payment token + return the Paystack access_code (inline)
         → popup opens IN-PAGE (no invoice hop)
         → onSuccess → handle_payment_callback verifies + issues ticket (unchanged)
Abandon → sweep deletes the unpaid row after N min (cron)
```

`/api/flight/booking/submit` becomes **validate-only** (or is merged into pay-init):
it runs the validations and returns `{ok:true}` WITHOUT writing a row. The actual
create happens at pay-init.

### Shared helper
Extract the create logic (currently flights/bookingRoutes.php:1571–1759) into:
`flight_create_booking_from_draft($db, $bookingHash, $gatewayCtx): array`
returning `['ok'=>bool,'invoice_id'=>…,'booking'=>row,'message'=>…]`. Each service
gets its own `<svc>_create_booking_from_draft` with the same shape, so the pay-init
entry point is uniform.

## 5. Rollout order (one service fully built + live-tested before the next)

1. **flights** — the template. Extract helper → pay-init creates row → sweep →
   full visible e2e (guest + customer, single + multi-pax, abandon case). (#89–92)
2. **stays, tours, cars** (own-inventory) (#93)
3. **ferries, rail, bus** (transport; rail/ferries already draft-based) (#94)
4. **esim, visa, insurance, cruises** (visa/cruises/insurance use own inline forms) (#95)
5. **umrah** customer path (group-wallet left as-is) (#96)
6. **full-platform regression** (#97)

## 6. Test gates (every service must pass before "done")
- After **Confirm/fill**: `SELECT COUNT(*) FROM bookings WHERE <this order>` = **0**.
- After **Pay click**: row exists, `payment_status='unpaid'`, popup open in-page.
- After **pay success**: `payment_status='paid'`, `booking_status='confirmed'`, ticket/issue ran.
- After **abandon + sweep**: unpaid row gone.
- Guest AND logged-in customer AND (where relevant) agent/wallet paths intact.
- No invoice-page hop for the inline-capable gateway.
- Proven on screen (headed Playwright) + DB-verified — not inferred.

## 7. Honesty notes
- Row is created at **Pay-initiation**, not payment-completion — a true "only after
  money cleared" would break the gateway handshake. The sweep covers abandonment.
- umrah group-wallet is already paid-at-create (agent settles immediately) — not a
  customer gateway; it stays.
- This is a large, money-path-adjacent change across 12 services. It will be done
  one service at a time, each fully live-tested before the next. No service is
  marked done on inference — only on a visible, DB-verified run.
