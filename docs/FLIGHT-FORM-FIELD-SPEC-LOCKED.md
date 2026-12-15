# Flight Checkout Form — LOCKED field spec (owner-confirmed 2026-12-15)

This is the authoritative per-passenger, per-scenario field spec, given verbatim
by the owner (resolving the contradictions in the HTML artifact). GUEST booking
only for now; login revisited later. Layout: ONE block per passenger ("Lead
passenger & contact" for the lead), not split Guest/Passenger cards.

## Field presence by passenger × scenario

Legend: ✓ = field present · — = absent

| Field | A: 1A dom | B: 1A intl | C lead (multi dom) | C adult2 | C child | C infant | D lead (multi intl) | D adult2 | D child | D infant |
|---|---|---|---|---|---|---|---|---|---|---|
| Title / First / Last | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| **Date of birth** | ✓ | ✓ | **—** | **—** | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| **Mobile (+country)** | ✓ | ✓ | ✓ | ✓ | — | — | ✓ | ✓ | — | — |
| Contact email (lead) | ✓ | ✓ | ✓ | — | — | — | ✓ | — | — | — |
| Verify email (lead) | ✓ | ✓ | ✓ | — | — | — | ✓ | — | — | — |
| Nationality | — | ✓ | — | — | — | — | ✓ | ✓ | ✓ | ✓ |
| Passport № + expiry | — | ✓ | — | — | — | — | ✓ | ✓ | ✓ | ✓ |
| Upload passport scan | — | ✓ | — | — | — | — | ✓ | ✓ | ✓ | ✓ |

## The rules (derived, unambiguous)

1. **Title / First / Last** — EVERY passenger, EVERY scenario.
2. **Date of birth** — OWNER-CONFIRMED RULE (2026-12-15):
   - **ADULTS: shown ONLY on INTERNATIONAL. NEVER on domestic** (any pax count,
     including a single adult — this overrides Tab A's single-adult DOB).
   - **CHILD & INFANT: ALWAYS shown** (domestic AND international).
   → adult DOB === !$isDomestic. child/infant DOB === always.

   (NOTE: the table above still shows ✓ for "A: 1A dom" DOB from the HTML mock;
   the owner's explicit later decision supersedes it — adults get NO domestic DOB.
   Updated audit expects adult DOB absent on A and C, present on B and D.)
3. **Mobile (+ country code)** — EVERY adult (lead + additional), EVERY scenario. NEVER child/infant.
4. **Contact email + Verify email** — LEAD adult ONLY. Never other adults, never child/infant.
5. **Nationality + Passport № + Passport expiry + Upload-scan** — EVERY passenger, INTERNATIONAL only. Never domestic.
6. **Layout** — ONE block per passenger. Lead = "Lead passenger & contact"
   (name + DOB[per rule 2] + mobile + email + verify + [intl passport]). No
   separate Guest Details + Passengers Details split; no duplicated name.

## Scope
- GUEST booking path first. (Login/member path: adopt the same field shape later.)
- "I'm booking for someone else" still allowed — lets the lead passenger name
  differ from the account holder.

## Verification rule (do NOT claim done without this)
A per-passenger, per-scenario live DOM audit must show EXACTLY the ✓/— pattern in
the table above — field present where ✓, ABSENT where —. "Present somewhere" is
NOT enough; absence where — is required too. Script: audit must check both
presence AND absence per role per tab.
