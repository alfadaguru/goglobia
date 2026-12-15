# Flight 3-Step Flow & Adaptive Form — Verification Evidence

Verified 2026-12-15 against actual source (file:line) AND a watched real-browser
run on Apache. This is the pre-test verification the owner required: proof that
the three-step flow and the proposed adaptive form exist in the code before the
52 tests run. Spec of record: the owner's downloaded "Goglobia Checkout — 3-Click
Gap Analysis" artifact (identical in substance to scratchpad/checkout-gap.html).

Every claim below is backed by a file:line reference or a watched browser result.
No claim rests on HTTP 200 alone.

---

## A. The three-step flow — EXISTS (file:line)

| Step | What | Evidence |
|---|---|---|
| 1. Search | Route/dates/pax → results | `app/routes/flights/listingRoutes.php:86` — `GET /flights/{from}/{to}/{type}/{class}/{date}/...` (also multicity :11) |
| 2. Select | Pick a fare; fare-hold timer starts | `app/views/modules/flights/listing/flights.php:679` (timer bar), `:1414` `startFareTimer()`, `bookNow()` on each fare |
| 3. Fill & Pay | One screen: details + gateway + Terms + **Pay Now** → popup in place | `app/routes/flights/bookingRoutes.php:343` → renders `modules/flights/booking/index.php`; button "Pay Now" at `index.php:1569` |

**One-screen, no invoice redirect (the spec's flagged GAP — now closed):**
- `submitBooking()` opens the Paystack popup in place; the full-page
  "Processing… Do Not Refresh" overlay is forced OFF (`index.php:3150-3155`,
  comment "Owner's explicit one-screen flow").
- The only `window.location.href` left are legitimate: `:3445` book-on-hold
  (→ held booking) and `:3594` payment **onSuccess** (→ paid callback). The
  former "redirect to invoice on failure" is gone — failures now show an inline
  error and stay on the screen.
- Commits: one-screen flow `22b69823`; (earlier verify-email + inline finish per
  the artifact's "Shipped" section: `eb1eccfd`).

---

## B. The adaptive form field matrix — MATCHES SPEC (source + live)

**Gate:** `$isDomestic = both airport countries match` (`index.php:242-243`).
Fail-safe: if either country is unknown → NOT domestic → international → passport
asked (never under-collects). Verified.

| Field | Adult·dom | Adult·intl | Child/Infant·dom | Child/Infant·intl | Source gate |
|---|---|---|---|---|---|
| Title / First / Last | ✓ | ✓ | ✓ | ✓ | always (pax level) |
| Date of birth | ✓ | ✓ | ✓ | ✓ | always — adult `:584`, child `:940`, infant `:1117` |
| Nationality | — | ✓ | — | ✓ | `if(!$isDomestic)` — adult `:562`, child `:918`, infant |
| Passport № + expiry | — | ✓ | — | ✓ | `if(!$isDomestic)` — adult `:610`, child `:966` |
| Upload passport → autofill | — | ✓ | — | ✓ | `passport-scan.php` inside `if(!$isDomestic)` `:528-531,701,880,1057` |
| Mobile number | ✓ | ✓ | — | — | lead `primary_guest.phone` `:3194`; addl adults `if(pax.phone)` `:3202`; none on child/infant |
| Contact email (lead only) | lead | lead | — | — | `primary_guest.email` (bookingAuth) `:3174,3184` |
| Verify email (lead only) | lead | lead | — | — | `primary_guest.verify_email` `:3185` + client match-guard |

**Child & infant x-model field sets (verified):** `title, first_name, last_name,
dob_*` always; `nationality, passport_*` gated intl. NO email, NO phone — exactly
the spec ("children/infants give name + DOB; only lead gives contact email").

---

## C. Watched live proof (real browser, Apache, Tiqwa fares)

Ran `scratchpad/pw/verify_adaptive_form.js` — loaded a DOMESTIC and an
INTERNATIONAL booking page, both 1 Adult + 1 Child + 1 Infant, and read which
fields actually render per passenger:

```
### DOMESTIC (ABV→LOS, 1A+1C+1I)
  LEAD  : title✓ first✓ last✓ dob✓ nationality✗ passport✗
  CHILD : title✓ first✓ last✓ dob✓ nationality✗ passport✗
  INFANT: title✓ first✓ last✓ dob✓ nationality✗ passport✗
  lead email✓ | verify email✓ | lead phone✓ | Pay Now✓

### INTERNATIONAL (LOS→LHR, 1A+1C+1I)
  LEAD  : title✓ first✓ last✓ dob✓ nationality✓ passport✓
  CHILD : title✓ first✓ last✓ dob✓ nationality✓ passport✓
  INFANT: title✓ first✓ last✓ dob✓ nationality✓ passport✓
  lead email✓ | verify email✓ | lead phone✓ | Pay Now✓
```

Screenshots: `scratchpad/pw/shots_verify/domestic.png`, `international.png`.

**Result: the live form behaves exactly as the spec matrix requires** — domestic
is lean (name + DOB + contact), international adds nationality + passport for
every passenger, verify-email is present on the lead, and the finish button is
"Pay Now".

---

## D. Conclusion

The three-step flow, the one-screen Pay Now finish, and the full adaptive form
(domestic/international × adult/child/infant, lead-only contact + verify-email,
per-passenger passport-scan) **all exist in the code and are confirmed live**.
No gap found against the spec. Ready to run the 52-test matrix.
