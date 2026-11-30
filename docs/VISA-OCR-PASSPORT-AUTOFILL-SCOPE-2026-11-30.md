# Visa OCR Passport Auto-Fill — Build Scope

**Date:** 2026-11-30
**Author:** grounded audit (every claim file:line-verified against source)
**Status:** scope / build-plan — nothing built yet.
**Gap-doc reference:** `docs/VISA-GAP-ANALYSIS-2026-11-29.md` §3 item 8 (differentiator).

---

## 0. One-line verdict

**This is an INTEGRATION, not a net-new build.** The passport-OCR engine already
exists, is enabled, and is proven in production on **flights** and **umrah**. The
visa work is: add one scan endpoint, add a "Scan passport" control + handler to the
visa traveller Alpine component, and map the (already-normalized) extracted fields
onto visa's form shape. Two real gotchas (passenger-key format, draft-hash timing)
must be handled — they are the only non-trivial parts.

Estimated effort: **~0.5–1 day**, one engineer. Low risk (reuses tested machinery),
with a clean manual-entry fallback if anything fails.

---

## 1. What already exists (reuse as-is)

| Piece | Where (file:line) | Reuse |
|---|---|---|
| OCR engine | `app/lib/ai/aiExtractionService.php:17` `extractFromUpload($file,$bookingHash,$passengerKey)` | **as-is** |
| Provider chain + fallback | `aiExtractionService.php:25` (`passportAiProviderConfigChain`), Claude/OpenAI/Gemini providers | as-is |
| Normalized output | `app/lib/ai/passportExtractionHelpers.php:136-153` returns `{passport_number, first_name, middle_name, last_name, full_name, gender, date_of_birth (ISO), nationality (ISO-2), issuing_country, expiry_date (ISO), …}` | as-is |
| Rate limiting | `aiExtractionService.php:240` — **10 scans / 15 min per booking hash** | as-is |
| Config gate | `passportAiIsEnabled($db)` — currently **ENABLED**, provider=`claude` (settings.ai_configuration: `passport_enabled:true`) | as-is |
| Proven integration template | **flights**: route `app/routes/flights/bookingRoutes.php:276` (`POST /flights/passport/extract`) + UI `app/views/modules/flights/booking/index.php:2355-2443` (`scanPassport`/`applyPassportData`/`splitDate`) | **copy + adapt** |

The settle/field-apply JS in flights (`applyPassportData`, `splitDate`) maps **exactly
the fields visa needs**, including splitting an ISO date into day/month/year selects.

---

## 2. What visa needs (the form we fill)

Visa traveller fields (`app/views/modules/visa/booking.php`), Alpine `x-model`:

| OCR field (normalized) | Visa form target (`traveler.*`) | Note |
|---|---|---|
| `first_name` | `traveler.first_name` (`:320`) | direct |
| `last_name` | `traveler.last_name` (`:328`) | direct |
| `passport_number` | `traveler.passport_number` (`:340`) | direct (strip spaces, upper) |
| `nationality` (ISO-2) | `traveler.nationality` (select, `:348`) | set only if option exists |
| `gender` (M/F) | `traveler.title` (select, `:305`) | map M→Mr, F→Ms/Mrs |
| `date_of_birth` (ISO) | `traveler.dob_day` / `dob_month` / `dob_year` (`:404-425`) | **split via splitDate()** |
| `expiry_date` (ISO) | `traveler.expiry_day` / `expiry_month` / `expiry_year` (`:365-386`) | **split via splitDate()** |

> Field-name delta vs flights: flights uses `passport_expiry_day/month/year`; visa
> uses `expiry_day/month/year`. Flights uses `passport_expiry` highlight key; visa
> none yet. The `splitDate()` helper is reused verbatim, only the key names change.

The passport file input already exists (`booking.php:540`
`@change="handleFileUpload(..., 'passport_copy')"`), so the scan can piggyback on
the same upload (scan + store the copy in one action) or be a separate "Scan" button.

---

## 3. The two REAL gotchas (verified — these are the actual work)

### 3a. Passenger-key format
`aiExtractionService::isValidPassengerKey()` (`aiExtractionService.php`) accepts ONLY
`^(adult|child|infant)_\d+$`. Visa travelers are indexed `0,1,2…`. **Fix:** the visa
scan must send `passenger_key = 'adult_' + index` (visa applicants are treated as
adults for the OCR tag — the key is only a rate-limit/logging label, not a data field).

### 3b. Draft-hash timing (the main sequencing issue)
`extractFromUpload` **requires a valid 16-hex `bookingHash` that already exists in
`logs_bookings`** (`aiExtractionService.php:41-47`) — it is the rate-limit key and the
session-validity check. **But visa only creates its draft at `submitBooking()` time**
(`booking.php:1015`, `POST /api/visa/booking/save-draft`), i.e. the draft does NOT
exist while the customer is still filling the traveller form — which is exactly when
they'd scan.

**Fix (recommended):** mint the draft lazily on first scan. On "Scan passport" click,
if `this.bookingHash` is empty, call the existing `save-draft` endpoint first (it needs
only the search params, all present as PHP vars on the page — see `booking.php:1015-1037`),
store `draftData.hash` on the component, then POST the scan with that hash. Subsequent
scans reuse it. This reuses the exact draft call `submitBooking()` already makes, so
submit stays unchanged (save-draft is idempotent per the session).

> Alternative considered + rejected: create the draft on page load. Rejected because it
> writes a `logs_bookings` row for every visa booking-page view (noise + the recently
> added draft-IDOR binding would bind it to the page-load session unnecessarily). Lazy
> on-scan is cleaner.

---

## 4. Build plan (ordered)

1. **New route** `POST /visa/passport/extract` in `app/routes/visa/bookingRoutes.php`
   (or homeRoutes). Near-verbatim copy of `flights/bookingRoutes.php:276-358`:
   - CSRF via `CSRF::validateToken($_POST['csrf_token'] ?? X-CSRF-TOKEN)`.
   - Validate `booking_hash` belongs to the current visa session (compare against the
     session's visa draft hash, mirroring the flights session-hash check at `:307-324`;
     for visa, track the minted hash in `$_SESSION['visa_booking_hash']` when save-draft
     runs, or accept any hash that resolves to a `logs_bookings` row owned by this
     session — reuse the draft-IDOR `_owner_sid` binding added in commit 4ad7b177).
   - `new \App\lib\ai\aiExtractionService($db); ->extractFromUpload($_FILES['passport_image'], $hash, $passengerKey)`.
   - Return the service result JSON unchanged.
2. **Scan control** in the visa traveller card (`booking.php` ~`:536`, next to the
   passport_copy upload): a "Scan passport to auto-fill" button + hidden file/camera
   input (`accept="image/*" capture="environment"` for mobile camera), per traveler,
   gated on a `passportScanEnabled` PHP flag (`passportAiIsEnabled($db)`).
3. **Alpine handlers** on the visa component (copy from flights `index.php:2320-2443`):
   - `scanVisaPassport(index, fileEvent)`: ensure draft hash (3b), build FormData
     (`passport_image`, `passenger_key='adult_'+index`, `booking_hash`, `csrf_token`),
     POST to `/visa/passport/extract`, then `applyVisaPassportData(index, json.data)`.
   - `applyVisaPassportData(index, data)`: the flights `applyPassportData` adapted to
     `traveler.*` keys incl. `splitDate(data.date_of_birth,'dob_day','dob_month','dob_year')`
     and `splitDate(data.expiry_date,'expiry_day','expiry_month','expiry_year')`; set
     `title` from gender; set `nationality` only if the ISO code exists as an option.
   - Per-traveler busy/status/error/warning state + a "please review" notice (copy
     flights' UX strings verbatim — they are honest and tested).
4. **Highlight reviewed fields** (optional, nice-to-have): reuse flights'
   `passportAiHighlights` map to visual-flag auto-filled fields so the customer verifies.

No new DB columns. No new library. No schema migration.

---

## 5. Security & correctness (inherited, must preserve)

- **CSRF** on the new endpoint (visa already mints `meta[name=csrf-token]`).
- **Upload validation** is inside `extractFromUpload` (`validateUploadedFile`): size +
  real-MIME + allowed types (jpg/jpeg/png/webp; **no SVG/PDF for scan** — PDF is fine as
  a stored copy but the OCR path takes images). Do NOT bypass it.
- **Rate limit** (10 / 15 min / hash) is automatic once a valid hash is used.
- **Session binding**: the scan must not let a stranger OCR against someone else's draft
  hash — bind to the session that owns the draft (reuse the `_owner_sid` check from the
  draft-IDOR fix, commit 4ad7b177; see `app/routes/api/visa/bookingRoutes.php`).
- **Auto-fill is advisory**: all fields stay user-editable and the submit-side
  server validation (`app/routes/api/visa/bookingRoutes.php:439-467`) remains the source
  of truth. OCR never writes directly to a booking.

---

## 6. Config dependencies (no code — operational)

- `settings.ai_configuration.passport_enabled` must be `true` (**currently true**).
- A provider API key must be configured (provider=`claude`; key lives in
  `settings.ai_configuration.providers`). If no key, the engine returns
  `AI_NOT_CONFIGURED` and the UI must fall back to manual entry (it does — the scan is
  additive and the button can be hidden when `passportAiIsEnabled` is false).
- ⚠️ Per CLAUDE.md: when touching anything under `app/lib/ai/` or Anthropic calls, load
  the `claude-api` skill and confirm the current model ID — the default here
  (`claude-sonnet-4-6`) may be stale. **This build does NOT edit the provider**, so it
  inherits whatever model is configured; no model change in scope.

---

## 7. Effort, risk, and what's explicitly OUT of scope

**Effort:** ~0.5–1 day. The engine, route pattern, rate-limit, provider chain, and
apply-logic all exist; the net-new code is one ~40-line route + ~80 lines of Alpine JS
adapted from flights + a button.

**Risk:** LOW. Reuses production-tested machinery; additive; manual entry is the
fallback at every failure point.

**Testing plan:**
- Unit: hit `/visa/passport/extract` with a sample passport image → assert normalized
  fields returned; assert CSRF-less call → 403; assert bad hash → `AI_INVALID_BOOKING`;
  assert 11th scan in 15 min → `AI_RATE_LIMITED`.
- E2E (shim + real provider or a stubbed provider): scan on the visa booking page →
  fields populate (name/passport/nationality/DOB-split/expiry-split), title set from
  gender, all remain editable, submit still validates server-side.

**OUT of scope (separate gap-doc items):**
- AI photo tool (selfie → ICAO) — item 9.
- Reusable document vault — item 10.
- Scanning the *stored* `passport_copy` PDF post-submit (this scope is pre-submit,
  image-based, auto-fill only).
- Changing the OCR provider/model or prompt.

---

## 8. Open decisions for the owner

1. **Scan button placement**: separate "Scan passport" button, OR auto-trigger OCR when
   the customer uploads the passport_copy image (one action: upload + autofill)?
   *Recommendation: auto-trigger on image upload, with a manual "Re-scan" button — fewest
   clicks, matches Atlys/iVisa UX.*
2. **Should a scan also store the image as `passport_copy`?** (Avoids a double upload.)
   *Recommendation: yes — store the scanned image as the copy, since it's already uploaded.*
3. **Camera capture on mobile** (`capture="environment"`) in addition to file upload?
   *Recommendation: yes — biggest conversion win on mobile, zero extra backend.*
