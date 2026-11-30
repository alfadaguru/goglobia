# Document Vault → Umrah Integration — Build Scope

**Date:** 2026-11-30
**Author:** grounded audit (every claim file:line / schema-verified against source)
**Status:** scope / build-plan — nothing built yet.
**Context:** the reusable document vault shipped for visa (commits 18836107 + 3b04477c).
This scopes extending it into umrah, which the vault-extension deliberately did NOT
do because umrah uses a different, more complex document model.

---

## 0. One-line verdict

**Feasible, but it's a real integration — not the copy-paste the visa fields were.**
Umrah stores pilgrim documents in its OWN per-booking table (`umrah_documents`, keyed
by `umrah_booking_id` + `traveller_id`, with an ops `verify_status`), via its OWN
upload function that only accepts a live `$_FILES` entry. The vault is per-USER
(`user_traveller_documents`). So the work is a **bridge**: a new "copy a vault doc into
this pilgrim's umrah documents" path, plus surfacing the logged-in user's vault at the
point pilgrims are entered. Estimated **~1.5–2 days**, risk **MED** (touches the umrah
checkout + the ops verify flow).

---

## 1. How umrah documents actually work (file:line / schema)

| Piece | Where | Note |
|---|---|---|
| Pilgrim record | table `umrah_booking_travellers` (per-booking; id, umrah_booking_id, name, passport_*, `doc_status` enum, is_lead…) | NOT the reusable `user_travellers`. Created per booking. |
| Pilgrim documents | table `umrah_documents` (traveller_id, umrah_booking_id, doc_type, file_path, original_name, mime, **verify_status** enum pending/verified/rejected, verified_by/at) | per-booking-per-pilgrim; **ops verify them**. |
| Store function | `umrah_document_upload($db, $travellerId, $docType, $fileKey)` — `app/lib/umrah/operations.php:108` | **Requires a live `$_FILES[$fileKey]`.** MIME/size/PHP-injection guarded. Stores under `uploads/umrah/documents/{booking_id}/` with an auto-written `.htaccess` deny (already private). Inserts the `umrah_documents` row (`operations.php:155`), `verify_status='pending'`. |
| Upload route | `POST /api/v1/umrah/travellers/{tid}/documents` — `app/routes/api/umrah/v1Routes.php:742` (CSRF, `doc_type`, `file`) | what the checkout JS posts each passport to. |
| Checkout collection | `app/views/modules/umrah/v2/checkout.php:105` (`scanPassport`→OCR) + `:328-345` (after booking create, posts each `p.passportFile` to the route, index-aligned to `traveller_ids`) | passports captured here; "upload now or after payment" (`:193`). |
| Group-builder path | `umrah_group_member_passport_upload()` — `app/lib/umrah/groups.php:210`; insert `groups.php:589` | agent/group flow has its own per-member upload. |
| Checkout login context | `app/routes/umrah/umrahV2Routes.php:190` renders checkout — **does NOT resolve `$_SESSION['user_id']`** | the vault is per-user; the checkout currently has no user→vault surface (unlike visa, which already set `$isUserLoggedIn`). This is the main new seam. |

**Key contrasts vs visa (why this isn't copy-paste):**
1. Umrah docs are **per-booking** (`umrah_documents`), not stashed in a `travellers`
   JSON blob. A vault attach must create a real `umrah_documents` row.
2. Umrah's store fn takes **`$_FILES` only** — no path-based copy exists yet.
3. Umrah docs carry a **`verify_status`** (ops review). A vault-sourced doc should
   enter as `pending` like any other (do NOT auto-verify).
4. Umrah docs are **already private** (`uploads/umrah/documents/.htaccess` deny +
   an authorised serve route) — so no new guarded-serve route is needed (good).
5. The umrah **checkout doesn't know the logged-in user** today.

---

## 2. The bridge (the actual build)

### 2a. New copy-from-vault function
Add `umrah_document_copy_from_vault($db, $userId, $travellerId, $vaultDocId, $docType)`
(in `app/lib/umrah/operations.php`, sibling of `umrah_document_upload`):
- Resolve the pilgrim (`umrah_booking_travellers` by `$travellerId`) → its
  `umrah_booking_id`.
- **Ownership gate:** confirm the booking belongs to `$userId` (the booking's
  `user_id`), so a user can only pull their vault doc into their OWN booking.
- Resolve the vault doc via the existing `vault_doc_get($db,$userId,$vaultDocId)`
  (already user-scoped) → realpath-contain under `uploads/vault/`.
- **COPY** the file into `uploads/umrah/documents/{booking_id}/` (reuse the exact
  naming + the `.htaccess`-deny the store fn already writes) — copy, not reference, so
  a later vault deletion never corrupts the umrah booking (same safety rule as visa).
- Insert the `umrah_documents` row (`verify_status='pending'`, `original_name` carried
  from the vault doc) and bump the pilgrim `doc_status` exactly as `umrah_document_upload`
  does (reuse the readiness recompute `umrah_traveller_doc_status_value()` —
  `operations.php:90`).

### 2b. New attach route
`POST /api/v1/umrah/travellers/{tid}/documents/from-vault` (mirror the existing upload
route's auth: CSRF + the same booking-ownership check the upload route uses) → calls
2a with `$_SESSION['user_id']`. Returns `{success, document_id}`.

### 2c. Surface the vault at pilgrim entry
- **Checkout (pre-pay):** in `umrahV2Routes.php` checkout handler, resolve
  `$isUserLoggedIn` + load `vault_docs_list($db,$userId)` (passport/photo/id types) and
  pass to the Alpine component, exactly like visa booking.php does. In
  `checkout.php`, next to each pilgrim's "Upload passport", add a "Use a saved
  passport…" picker (shown only when logged in + has docs). On pick, store the chosen
  `vaultDocId` on the slot; after the booking is created and `traveller_ids` are known
  (the existing `:328` loop), for slots that chose a vault doc, call the from-vault
  route instead of uploading a file.
- **Post-booking (optional, recommended):** the same picker on whatever page lets a
  customer complete/replace pilgrim docs after payment (the "upload passports after
  payment" path). Identify that surface (likely the invoice/confirmation or a manage
  page) and add the picker there too, since umrah explicitly supports deferring docs.

### 2d. Save-to-vault (optional, symmetric)
After a fresh umrah passport upload, offer "save to my documents" → write a
`user_traveller_documents` row (requires a matching/saved `user_travellers` identity;
reuse `gia_traveller_upsert` to create one from the pilgrim's name/passport). Defer to a
fast-follow if it complicates the first pass (visa did manual-only first).

---

## 3. Security / correctness (must preserve)

- **User scoping both ends:** `vault_doc_get` is already user-scoped; the new fn must
  ALSO verify the umrah booking belongs to the same user (a pilgrim/booking IDOR guard).
  Never trust `traveller_id` alone.
- **Copy, not reference** (vault deletion safe) — same rule proven for visa.
- **Enter as `verify_status='pending'`** — a vault doc is still subject to ops review;
  never auto-verify.
- **Reuse the private storage** umrah already has (`.htaccess` deny + authorised serve);
  do not expose umrah docs publicly.
- **CSRF** on the new route; **logged-in gate** (guests keep file upload only).
- **MIME re-validation on copy** is optional (the vault file was validated on upload),
  but assert the extension is in the allowed set before copying.

---

## 4. Build plan (ordered)

1. `umrah_document_copy_from_vault()` in `operations.php` (ownership + copy + row +
   doc_status recompute). Requires `traveller_vault.php` (require_once — not autoloaded).
2. `POST /api/v1/umrah/travellers/{tid}/documents/from-vault` route (auth mirror of the
   upload route).
3. Checkout: resolve logged-in user + load vault docs in `umrahV2Routes.php`; pass to
   the component; add the per-pilgrim picker in `checkout.php`; branch the `:328` save
   loop to use the from-vault route for vault-chosen slots.
4. Post-booking surface: add the same picker where docs can be completed after payment.
5. (Optional) save-to-vault after a fresh upload.
6. Verify (see §6).

---

## 5. Effort, risk

**Effort:** ~1.5–2 days — the copy fn + route (~0.5d), checkout wiring incl. the
login-context seam + the save-loop branch (~1d), post-booking picker (~0.25d).

**Risk:** MED — it edits the umrah checkout (a money path) and the doc/verify flow.
Lower where it reuses proven pieces (vault_doc_get, the umrah store fn's storage +
doc_status recompute). The checkout save-loop branch is the part to test hard.

---

## 6. Testing plan

- `umrah_document_copy_from_vault`: owner → row created in `umrah_documents` under the
  booking dir, `verify_status='pending'`, pilgrim `doc_status` bumped; **cross-user**
  (user B's booking, user A's vault doc) → rejected; non-owned vault doc → rejected;
  vault deletion afterwards → the umrah copy SURVIVES (copy-independence).
- Route: CSRF-less → 403; not-logged-in → 401; wrong owner → 403/404.
- Checkout e2e: logged-in pilgrim picks a saved passport → after booking create, the
  from-vault route fires, the `umrah_documents` row exists, the OCR-captured identity
  still submits; a guest sees only file upload (unchanged).
- Ops: a vault-sourced doc appears in the admin verify queue as `pending` and verifies
  normally.

---

## 7. Open decisions for the owner

1. **Surfaces:** checkout only (fastest), or checkout + a post-booking manage page
   (recommended — umrah explicitly lets customers add docs after payment)?
2. **Group/agent flow** (`umrah_group_member_passport_upload`): include the picker in the
   group-builder too, or customer checkout only this pass? *Recommend customer-only
   first; group flow is a separate surface with its own member model.*
3. **Save-to-vault after upload:** in this pass, or defer (manual-only like visa did)?
   *Recommend defer.*
4. **Identity match:** when offering vault docs at checkout, filter to the saved
   traveller whose name/passport matches the pilgrim, or show all the user's docs and
   let them pick? *Recommend show all (simpler; the customer knows which is whose),
   like the visa picker.*

---

## 8. Honest notes

- This is **not** the same low-risk extension as the visa fields — umrah's per-booking,
  ops-verified document model + the checkout's missing user-context make it a genuine
  integration. Scoping it separately (rather than forcing it into the vault-extension
  commit) was the right call.
- Good news reused: umrah docs are **already private + guarded**, so no new serve route;
  the store fn's storage path, naming, `.htaccess`, and `doc_status` recompute are all
  reusable; `vault_doc_get` is already user-scoped. The genuinely new code is the
  copy-from-vault fn, one route, and the checkout login-context + picker wiring.
- Nothing above is built; §4 is the plan pending your go-ahead and the §7 decisions.
