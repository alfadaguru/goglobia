# Flights 3-click checkout — field matrix & inline-pay (source-verified)

Status: **shipped** (commits `eb1eccfd` flights, `089fd0ab` rollout) and verified
with a 16-scenario Playwright matrix under real Apache.

This is the durable record of the one-page checkout work and — importantly — the
**corrected** adaptive-form field matrix. An earlier draft of the proposal claimed
adult DOB is omitted on domestic trips; the Playwright matrix caught that it is
wrong. The truth below is verified against `app/views/modules/flights/booking/index.php`.

## The adaptive form rule (`$isDomestic`)

A trip is **domestic** only when the origin and destination airports are in the
same country (`flights_airports.country`). If either country is unknown it
**fails safe to international** (asks for passport). File: `flights/booking/index.php`
lines ~234–243.

### Field matrix (verified by source + 16-scenario Playwright test)

| Field                       | Adult dom | Adult intl | Child/Infant dom | Child/Infant intl |
|-----------------------------|:---------:|:----------:|:----------------:|:-----------------:|
| Title / First / Last        |    ✓      |     ✓      |        ✓         |        ✓          |
| **Date of birth**           |  **✓**    |     ✓      |        ✓         |        ✓          |
| Nationality                 |    —      |     ✓      |        —         |        ✓          |
| Passport № + expiry         |    —      |     ✓      |        —         |        ✓          |
| Upload-passport auto-fill   |    —      |     ✓      |        —         |        ✓          |

Key, non-obvious facts (the ones that are easy to get wrong):

- **DOB is collected for EVERY passenger on EVERY trip** — adult included,
  domestic included. In the source, the adult DOB block is **outside** the
  `if (!$isDomestic)` gate (lines ~576–605). Only nationality + passport + the
  upload-passport bar are international-only.
- **Contact email + Verify email are LEAD-ONLY.** Other adults give a mobile;
  children/infants give neither — just name + DOB. (Matches the MaxAir/Videcom
  multi-pax page.)
- The passport auto-fill supports **Upload** (primary) and **Use Camera**
  (secondary) — `flights/booking/partials/passport-scan.php`.

## Verify-email (the one net-new field)

Guest-only field next to the lead's contact email (`primary_guest.verify_email`),
with a live mismatch hint. Submit is blocked client-side on mismatch and
re-checked server-side in `/api/flight/booking/submit` (client can be bypassed).
Only enforced for a guest booking that supplied a confirmation value — logged-in
flow and older clients (no verify_email) are unaffected. New UI strings use
`defined('T::x') ? T::x : '...'` because an undefined class constant **fatals**
even with `??`.

## Inline pay (one-page finish)

After a booking is created, when the selected gateway is **Paystack**, the
Paystack InlineJS popup opens **on the booking page** instead of redirecting to
`invoice/<module>/<id>`. It reuses the proven money-safe flow
(`POST /payment/process?inline=1` → access_code → popup → onSuccess → the same
verify callback). All money-safety guards stay server-side. Every failure mode
(not Paystack, popup blocked, no access_code, network, cancel) falls back to the
invoice page — never a dead end.

- Flights: own component method `tryInlinePay()` (committed first).
- stays / tours / cars / esim / ferries / rail / bus: shared partial
  `app/views/includes/booking/inline-pay.php` exposing `window.goglobiaInlinePay()`,
  reading `window.__gwById` from `payment-methods.php`.
- **Visa is intentionally not wired** — it has no on-page gateway picker
  (inquiry-first flow), so inline pay doesn't apply.

## Verification harness

`scratchpad/pw/flightmatrix/`:
- `seed.php` — seeds flights drafts for every (trip-type × pax-combo) by writing
  controlled `search_params` into `logs_bookings` (clean up after with a DELETE).
- `test_matrix.js` — loads each scenario under Apache, asserts the exact field
  matrix per passenger, verify-email mismatch blocking, and inline-pay plumbing.
  16 scenarios (8 pax-combos × domestic/international), ~420 assertions.
- `test_happypath.js` — stubs revalidate + submit + /payment/process to prove the
  full chain `submitBooking → revalidate → submit → tryInlinePay → inline=1`.
- `paid_popup_e2e.js` — real adivaha (dev_mode=1, SIMULATED) search → book →
  booking page → fill → Paystack → inline popup → settle with the test card →
  poll DB for `paid`.

Pax combos covered: 1A, 2A, 1A1C, 1A1I, 2A1C1I, 2A2C2I, 1A2C, 3A — each domestic
(ABV→KAN) and international (LOS→LHR).
