# Flights checkout — every scenario by account type & passenger type

Source-verified record of how the flights one-page checkout behaves across the
full matrix of **account types** (guest / logged-in customer / guest-who-logs-in)
and **passenger types** (adult / child / infant), for every **trip type** and
**route geography**. Every statement has a `file:line` citation and was read from
the actual code — not described from memory.

Scope note (honest): the **guest** path is proven both in code AND visually
(real Playwright screenshots). The **logged-in customer** and **login-on-form**
paths are verified in **code** here; a visual e2e for them is a separate step.

---

## 1. The three account types (how they are resolved)

`app/views/includes/booking/booking-auth.php`:

- `$isUserLoggedIn = isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);` (line 15)
- `$bookingType = ($isUserLoggedIn) ? 'logged_in' : ($isGuestBookingEnabled ? 'guest' : 'login');` (line 106)

So the client has **three** `bookingType` states (confirmed at lines 106, 544, 429):

| bookingType | Meaning | When |
|---|---|---|
| `guest` | Booking as a guest, no account | Not logged in, `settings.guest_booking != '0'` |
| `login` | Guest chose to **log in on the form** | Not logged in, picked the "Member Booking" radio |
| `logged_in` | Already an authenticated member | `$isUserLoggedIn === true` |

A fourth actor, **agent**, is a logged-in user whose role is `agent`
(`payment_actor_is_agent`, `app/lib/wallet.php:657`). Agents pay wallet-only.

The hidden field `<input name="booking_type" :value="bookingType">`
(booking-auth.php:429) sends this to the server with every submit.

---

## 2. GUEST

### Form (what a guest fills)
- Guest/Member toggle, defaulting to **Guest** when enabled (booking-auth.php:106, 128).
- Lead contact: title, first, last, email, country code, phone.
- **Verify Email** field — guest-only. Gated `<?php if (!$isUserLoggedIn): ?>`
  AND `x-show="bookingType === 'guest'"`, `:required="bookingType === 'guest'"`,
  with a live red mismatch hint (booking-auth.php:379–404). *This is the
  net-new field added to mirror MaxAir/Videcom.*

### Verify-email is enforced in THREE layers
1. **HTML required** + live hint — booking-auth.php:391, 397.
2. **Client submit block** — `flights/booking/index.php:3002`:
   ```js
   if (guestComponent.bookingType === 'guest') {
     const em = ...email, ve = ...verify_email;
     if (ve !== em) { this.showError('Email addresses do not match…'); return; }
   }
   ```
3. **Server re-check (defense-in-depth)** — `flights/bookingRoutes.php`:
   ```php
   if (($formData['booking_type'] ?? '') === 'guest'
       && isset($primaryGuest['verify_email']) && trim(...) !== ''
       && strtolower(trim($primaryGuest['verify_email'])) !== strtolower(trim($primaryGuest['email']))) {
     throw new Exception('Email addresses do not match…');
   }
   ```
   Only enforced when `booking_type === 'guest'` AND a value was supplied — so
   logged-in users and older clients are unaffected.

### Payment (guest)
- `payment-methods.php:35` filters gateways via `payment_gateway_allowed_for_actor`.
  For a guest (`$uid === ''`) the rule (`wallet.php:681`) returns
  **external gateways only — no wallet.**
- **Wallet nudge** (guest-only) — payment-methods.php:207: a
  "Have a wallet? Log in to pay from your balance" button that flips the
  guest-auth card into login mode (`bookingType='login'`), so a guest can sign in
  mid-checkout to unlock wallet, without leaving the page.
- If Paystack is chosen → the **inline popup** opens on the booking page
  (`tryInlinePay`, gated `gw.name === 'paystack'`, index.php:3332). Any block
  (e.g. fare change) returns JSON and hard-navigates to the invoice page — never
  a stranded spinner (globalRoutes.php `$__blockOrRedirect`).

### Booking ownership (guest)
- The guest session owns the booking it just made via
  `grantInvoiceSessionOwnership($invoiceId)` (flights/bookingRoutes.php:1735–1736),
  so the guest can reach the invoice/pay page without logging in.

---

## 3. LOGGED-IN CUSTOMER (member)

### Form (pre-filled from the account)
- `initUserData(isLoggedIn, userData)` (booking-auth.php) sets
  `bookingType='logged_in'` and pre-fills title / first / last / email / phone /
  country from the account:
  ```js
  if (isLoggedIn && userData) {
    this.bookingType = 'logged_in';
    this.primary_guest.first_name = userData.first_name; … email … phone … country_code
  }
  ```
- **No Verify-Email field** — it is inside `<?php if (!$isUserLoggedIn): ?>`, so a
  member never sees it (their account email is already known/verified). Correct.
- The guest/login radio chooser is also hidden for a member
  (`<?php if (!$isUserLoggedIn): ?>` at booking-auth.php:135).

### Payment (customer)
- `payment_gateway_allowed_for_actor` (wallet.php:689) for a non-agent logged-in
  user returns **true for anything enabled** → **wallet OR any gateway**.
- The wallet-nudge button is hidden (`if (!$pmUserLoggedIn)` — a member already
  sees the wallet option in the list).
- If the member picks **Paystack** → inline popup (same as guest).
- If the member picks **Wallet** → NOT Paystack, so `tryInlinePay` returns false
  (index.php:3332) and the normal wallet settle path runs. The popup correctly
  never fires for a wallet payment.

---

## 4. GUEST WHO LOGS IN ON THE FORM (`bookingType = 'login'`)

- Picking "Member Booking" (or the wallet nudge) sets `bookingType='login'` and
  reveals an inline email+password mini-form (booking-auth.php:209+).
- `quickLogin()` (booking-auth.php:544) POSTs to `/api/booking/quick-login`
  (loginRoutes.php:369) with `redirect_to = current page`.
- The endpoint authenticates (with the same brute-force lockout + status/ban gates
  as /login, loginRoutes.php:420–477), establishes the session, and crucially
  **re-parents the guest's in-session bookings to the now-logged-in user**:
  ```php
  if (function_exists('claimGuestBookingsForUser')) { claimGuestBookingsForUser($db, $user); }  // loginRoutes.php:486
  ```
  then redirects back to the checkout page — now rendered as a **member**
  (pre-filled, wallet available, no verify-email).

So "log in on the form" is a real, complete path: guest → member, same page, with
their booking carried over.

---

## 5. Passenger types (adult / child / infant) — the age-band rule

`flight_validate_pax_age_band` (`flights/bookingRoutes.php:96`), enforced at
submit (bookingRoutes.php:1191–1196). Ages computed on the **travel date**:

| Passenger | Age band (travel date) | Source |
|---|---|---|
| **Adult** | 12 or older | bookingRoutes.php:133 |
| **Child** | between 2 and 11 | bookingRoutes.php:127 |
| **Infant** | under 2 | bookingRoutes.php:130 |

A passenger whose DOB puts them outside their type's band is **rejected** with a
clear message ("…this passenger would be N. Please search again with the correct
passenger type"). This is independent of account type — it applies to every
booking. (It is why a test that gave a "child" a DOB making them 12 was correctly
rejected — the app, not the test, was right.)

### Fields collected per passenger (× geography)
`$isDomestic` = both airports same country (`flights/booking/index.php:234–243`);
unknown country → fails safe to international.

| Field | Adult dom | Adult intl | Child/Infant dom | Child/Infant intl |
|---|:--:|:--:|:--:|:--:|
| Title / First / Last | ✓ | ✓ | ✓ | ✓ |
| **Date of birth** | ✓ | ✓ | ✓ | ✓ |
| Nationality | — | ✓ | — | ✓ |
| Passport № + expiry | — | ✓ | — | ✓ |
| Upload-passport auto-fill | — | ✓ | — | ✓ |

(DOB is collected for **every** passenger on **every** trip — adult DOB is
outside the `!isDomestic` gate, booking-auth-adjacent at booking/index.php:576–605.
Only nationality + passport are international-only.)

Lead contact (email + verify-email) is the **lead only**; other adults give a
mobile; children/infants give name + DOB only — matching the MaxAir multi-pax page.

---

## 6. Trip types — all three, in full

Route patterns (verified):
- **One-way**   — `/flights/{from}/{to}/oneway/{class}/{date}/{A}/{C}/{I}` (flights-search.php:577)
- **Round-trip** — `/flights/{from}/{to}/roundtrip/{class}/{date}/{retDate}/{A}/{C}/{I}` (flights-search.php:580)
- **Multi-city** — `/flights/multicity/{class}/{from-to-date}/{from-to-date}/…/{A}/{C}/{I}` (flights-search.php:533)

`{class}` ∈ `economy | premium_economy | business | first` (listingRoutes.php:86).

| Trip | Legs | Dates in URL | Example |
|---|---|---|---|
| **One-way** | 1 | 1 departure | `LOS → ABV` on 10 Mar |
| **Round-trip** | 2 (out + return) | departure + return | `LOS → LHR` out 10 Mar, back 20 Mar |
| **Multi-city** | N (2+) | one per leg | `LOS → ABV` 10 Mar, `ABV → KAN` 20 Mar, `KAN → LOS` 25 Mar |

Trip type changes **only the number of legs/dates** — it does **not** change the
passenger form, the age bands, or the account-type logic. A 2A1C1I booking fills
the same passenger blocks whether it is one-way, round-trip, or a 4-leg multi-city.

---

## 6a. Passenger combinations — the full space

Each count is set independently in the search widget (`increment()`,
flights-search.php):

| Passenger | Min | Max | Source |
|---|---|---|---|
| **Adults**   | **1** | **9** | `this.adults < 9` / `this.adults > 1` (lines 1150–1156) |
| **Children** | **0** | **9** | `this.children < 9` (line 1177) |
| **Infants**  | **0** | **9** | `this.infants < 9` (line 1231) |

Each cap is enforced independently (no widget-level total cap, and the widget
does not block infants > adults). So the **valid combination space** is:

> **Adults (1–9) × Children (0–9) × Infants (0–9) = 9 × 10 × 10 = 900 passenger
> combinations per trip type × 3 trip types = 2,700 total.**

### Real-world note (honest)
The widget does not *block* `infants > adults`, but airlines require **one lap
infant per adult** (an infant has no seat — it sits on an adult's lap). Tiqwa/
Amadeus treat a lap infant as `HELD_INFANT` linked to an adult
(`modules/flights/amadeus_enterprise/search.php:266`). So while 1A/3I can be
*entered*, the supplier will reject it at book/issue time — the sensible real set
is **infants ≤ adults**. With that constraint the practical space per trip type is
smaller but still large (e.g. for A=1..9, I can be 0..A).

### Combination enumeration (the generator, not 2,700 literal rows)
```
for adults   in 1..9        # at least one adult always
  for children in 0..9
    for infants  in 0..9    # practical: 0..adults
      → one valid passenger combination
      → bookable as one-way, round-trip, OR multi-city
      → the form shows: <adults> adult blocks + <children> child blocks
                         + <infants> infant blocks (each with the fields in §5)
```

### Representative combinations (common sets, all reachable)
| Code | Adults | Children | Infants | Total | Form blocks rendered |
|---|:--:|:--:|:--:|:--:|---|
| 1A | 1 | 0 | 0 | 1 | adult_0 |
| 2A | 2 | 0 | 0 | 2 | adult_0, adult_1 |
| 1A1C | 1 | 1 | 0 | 2 | adult_0, child_0 |
| 1A1I | 1 | 0 | 1 | 2 | adult_0, infant_0 |
| 2A1C | 2 | 1 | 0 | 3 | adult_0,1 · child_0 |
| 2A2C | 2 | 2 | 0 | 4 | adult_0,1 · child_0,1 |
| 2A1C1I | 2 | 1 | 1 | 4 | adult_0,1 · child_0 · infant_0 |
| 2A2C2I | 2 | 2 | 2 | 6 | adult_0,1 · child_0,1 · infant_0,1 |
| 1A2C | 1 | 2 | 0 | 3 | adult_0 · child_0,1 |
| 3A | 3 | 0 | 0 | 3 | adult_0,1,2 |
| 9A | 9 | 0 | 0 | 9 | adult_0…8 (max adults) |
| 9A9C9I | 9 | 9 | 9 | 27 | the widget maximum (supplier may cap lower) |

The form renders exactly `adults` adult blocks + `children` child blocks +
`infants` infant blocks (counting loops at flights/booking/index.php:508, 661,
813, 963 for adult/child/infant respectively). This holds for every trip type and
every account type.

---

## 7. Pay-outcome branches (after "Confirm Booking")

`flights/booking/index.php:3259–3270` + `globalRoutes.php` /payment/process:

1. **Inline Paystack popup** — Paystack selected, fare stable → popup on the page.
2. **Fare-changed / guard block** — supplier re-prices beyond tolerance, or any
   money guard fires → server returns JSON (inline) → client hard-navigates to the
   **invoice page** with the notice. (Fixed: no stranded spinner — commit 07e89545.)
3. **Wallet** (customer/agent) — not Paystack → normal wallet settle.
4. **Hold-then-pay** — "Hold this fare" for a hold-capable supplier → reserve → invoice.
5. **Other gateway** (Stripe, etc.) → redirect to invoice to pay.

---

## 8. The full matrix (account × passenger × trip × geography)

Every cell is a real, reachable combination. Account-type logic is **orthogonal**
to passenger/trip/geography — it changes the form header (guest chooser vs member
prefill), the verify-email field (guest-only), and the payment options (wallet
availability), while the passenger form and trip legs are the same.

| Account | Passenger mix | Trip | Geo | Verify-email | Wallet option | Inline popup |
|---|---|---|---|:--:|:--:|:--:|
| Guest | 1A | OW/RT/MC | dom/intl | ✓ shown | nudge-to-login | ✓ if Paystack |
| Guest | 2A | " | " | ✓ | nudge | ✓ if Paystack |
| Guest | adults+children+infants | " | " | ✓ (lead) | nudge | ✓ if Paystack |
| Customer | any pax | " | " | — hidden | ✓ wallet or gateway | ✓ if Paystack; wallet otherwise |
| Login-on-form | any pax | " | " | guest→member mid-flow | unlocked after login | per final type |
| Agent | any pax | " | " | — | wallet ONLY | ✗ (wallet only) |

Passenger-type rules (adult 12+, child 2–11, infant <2; intl adds
nationality+passport) apply identically in every row.

---

## 9. Proven vs code-verified (honesty)

- **Guest path** — proven in code (above) AND **visually** via real Playwright
  (search → Book Now → one-page checkout → fill → Confirm → invoice page on a
  fare-block). Screenshots in `scratchpad/pw/flightmatrix/live_shots/`.
- **Form matrix** — proven by a 14-scenario Playwright run (trip × geo × cabin ×
  pax), 100% form-check pass. `scratchpad/pw/flightmatrix/`.
- **Logged-in customer / login-on-form** — verified in **code** here; a visual
  e2e for these two is the next step, not yet run.
- **Paid Paystack popup** — not demonstrated on flights because the available
  supplier (tiqwa) re-prices +3% at pay-time and its 0% tolerance correctly
  blocks. Needs a stable fare (adivaha) or an authorized tolerance change.
