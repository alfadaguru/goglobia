# Flights one-block merge — dependency map + safe plan

Goal (owner): EVERY scenario is one-block-per-passenger. The lead's contact
(name/email/mobile/verify) must sit in the SAME block as the lead's DOB/passport,
not in a separate shared "Guest Details" card. Guest path only for now.

## Hard constraints (verified)
- `booking-auth.php` is a SHARED partial used by 10 services — MUST NOT be edited
  or its behaviour changed for others.
- It DEFINES the `bookingAuth()` Alpine component (line 468) AND renders the
  Guest Details CARD (117-435) AND a `<script>` (464-607).
- The flights main component `bookingForm()` (index.php:1910) ALREADY owns
  `formData.primary_guest` (2002) and syncs from bookingAuth via the
  `guest-updated` event → `handleGuestUpdate()` (2098). Submit uses
  `formData.primary_guest` / `guestComponent.primary_guest` (3438).

## Function ownership (who defines what)
| fn | bookingForm() (flights) | bookingAuth() (shared) |
|---|---|---|
| isValidPhoneNumber | ✅ 3121 | — |
| handleGuestUpdate | ✅ 2098 | referenced |
| sanitizePhone | ❌ | ✅ only here |
| phoneMaxLength | ❌ | ✅ only here |
| initUserData | ❌ | ✅ only here |
| quickLogin | ref only | ✅ only here |

→ If flights stops including booking-auth.php, the embedded phone input's
`@input="sanitizePhone()"` and `:maxlength="phoneMaxLength()"` BREAK unless those
fns are added to bookingForm(). quickLogin/initUserData only matter for the
login/logged-in path (out of scope now — guest only).

## SAFE plan (contained to flights view, shared partial untouched)
1. Add a flights-only lead CONTACT fieldset INSIDE the lead passenger block,
   bound to `formData.primary_guest.*` (bookingForm scope — already exists):
   Title, First, Last, Email, Country code, Mobile, Verify email. Use the
   flights form's own validation; for the phone input do NOT call sanitizePhone/
   phoneMaxLength (or port minimal versions into bookingForm) to avoid the dep.
2. Keep a small "Have an account? Log in ↗" link per spec (wires to login later).
3. REMOVE the shared `booking-auth.php` card include from flights ONLY. Keep
   `handleGuestUpdate` (harmless if no event fires). Other 9 services keep the
   partial untouched.
4. The lead block becomes: [contact fields] + DOB(intl) + nationality/passport/
   scan(intl) — ONE block. Other passengers already one block each. The empty-
   card gating from efe15d1d can then be simplified/removed since the lead block
   always has the contact.

## Regression gates (must ALL pass before claiming done)
- Per-passenger field audit (audit_locked.js) ✅ all 4 tabs.
- Guest contact still binds + submits (primary_guest populated at submit).
- A real domestic + a real intl booking complete end-to-end (search→fill→pay→
  confirmed) — NOT just field presence.
- No JS console errors on the booking page.
- Lead name NOT duplicated; verify-email mismatch still blocks submit.

## Risk
HIGH — touches the live payment form. Do in small steps, re-audit + re-book after
each. Revert via git if any gate fails. Do NOT claim complete on field-presence
alone (the owner has repeatedly caught that).
