# Reusable Document Vault — Build Scope

**Date:** 2026-11-30
**Author:** grounded audit (every claim file:line / schema-verified against source)
**Status:** scope / build-plan — nothing built yet.
**Gap-doc reference:** `docs/VISA-GAP-ANALYSIS-2026-11-29.md` §3 item 10 (differentiator).

---

## 0. One-line verdict

**The identity half of the vault already exists (Saved Travellers over
`user_travellers`); the DOCUMENT half does not.** A logged-in customer can already save
and reuse a traveller's name/DOB/passport-number/expiry, but the actual FILES (passport
scan, photo, national ID) are re-uploaded on every booking. The vault is: attach reusable
**documents** to a saved traveller, and let a booking **link** an existing document
instead of re-uploading it. This is a focused extension of a system that's already here —
plus one real security upgrade (the uploads dir is public-by-URL; a vault of passports
should be served through an access-guarded route).

Estimated effort: **~2–3 days.** Risk: **MED** — not for the plumbing (which mirrors
existing tables), but because it concentrates sensitive PII and touches the
guest-vs-logged-in boundary, so the access model must be right.

---

## 1. What already exists (reuse)

| Piece | Where (file:line / table) | Role |
|---|---|---|
| **Saved Travellers store** | table `user_travellers` (id, user_id, title, first/middle/last, gender, dob, nationality, passport_number, passport_expiry, email, phone, relationship, is_self, dedupe_key, use_count…) | the vault's **identity** records (the "who"). **No document columns.** |
| **Travellers CRUD + helpers** | `app/routes/users/travellersRoutes.php` (`GET /travellers`, `POST /travellers/save`, `POST /travellers/delete`); `app/lib/ai/gia_travellers.php` (`gia_travellers_list`, `gia_traveller_upsert`, `gia_traveller_dedupe_key`, `ensureGiaTravellersSchema`) | list/upsert/forget + the **schema-ensure pattern** to copy. CSRF-guarded, user-scoped. |
| **Saved Travellers UI** | `app/views/auth/travellers.php` | where the vault's document section attaches. |
| **Canonical document-table shape** | table `agent_client_documents` (owner_user_id, client_id, doc_type, title, file_path, original_name, mime, size_bytes, uploaded_by, created_at); and `umrah_documents` (adds verify_status enum) | **mirror this** for the new vault table. |
| **Validated upload** | `secureUploadCheck()` (functions.php) — real-MIME + anti-polyglot, used by `app/routes/api/visa/uploadRoutes.php:33` | reuse for vault uploads. |
| **Access-guarded serve pattern** | the issued-visa delivery route I built — `app/routes/visa/invoiceRoutes.php` `/api/visa/booking/visa-document/{inv}` (enforceInvoiceAccess + realpath containment) | **template for a guarded vault-doc serve route** (see §4 security). |
| **Booking traveller doc fields** | visa `traveler.passport_copy / national_id_front_copy / national_id_back_copy / visa_photo` (booking.php); stored in `bookings.travellers` JSON | the **link targets** when prefilling from the vault. |

**So:** the identity vault, the CRUD, the helpers, the upload validation, and a guarded-
serve pattern all exist. The new work is the document layer + the link-into-booking flow.

---

## 2. What is MISSING (the actual build)

1. **No document storage tied to a saved traveller.** `user_travellers` has zero file
   columns; documents live only inside a specific booking's `travellers` JSON and are
   never promoted to the profile.
2. **No "reuse this document" at booking time.** Every booking's passport/photo upload
   starts empty.
3. **Uploads are public-by-URL** (`uploads/.htaccess` disables script execution but does
   NOT gate reads — files are served by direct URL; filenames are random hex, so it's
   obscurity, not authorization). A vault that concentrates passports/photos warrants a
   guarded serve route, not URL-obscurity.

---

## 3. Data model (new)

New table **`user_traveller_documents`** (mirrors `agent_client_documents`, scoped to a
saved traveller + user):

```
id              INT PK AUTO
user_id         VARCHAR(255)   -- owner (defense-in-depth; always filter on it)
traveller_id    INT            -- FK -> user_travellers.id
doc_type        VARCHAR(48)    -- passport | photo | national_id_front | national_id_back | other
title           VARCHAR(191)
file_path       VARCHAR(255)   -- uploads/vault/<user>/<random>.<ext>
original_name   VARCHAR(255)
mime            VARCHAR(80)
size_bytes      INT
expires_on      DATE NULL      -- optional (e.g. passport expiry) for "expiring soon" nudges
created_at      DATETIME
updated_at      DATETIME NULL
```

- Follow the **self-healing schema** convention: a `ensureTravellerDocumentsSchema($db)`
  (SHOW COLUMNS + CREATE/ALTER, idempotent, swallow failure) + add to `install/db.sql`.
- Store files under a **new `uploads/vault/` subtree** (so the guarded serve route can
  scope to exactly it), random filename from the verified MIME (never the client name).

---

## 4. Security — the part that must be right

- **Guarded serve route** (NEW): `GET /vault/document/{id}` that loads the row, checks
  `user_id === session user`, realpath-contains the file under `uploads/vault/`, and
  streams it. Model it on the issued-visa delivery route (realpath containment +
  owner check). Do NOT rely on the public `uploads/` URL for vault files.
- **Logged-in only.** The vault is a per-account feature — gate every endpoint on
  `checkUser()` / a resolved `user_id`. Guests keep the current per-booking upload (no
  vault). (Saved Travellers already works this way.)
- **Upload validation** via `secureUploadCheck` (image/pdf only, real-MIME, anti-
  polyglot, size cap). No SVG.
- **CSRF** on every mutating endpoint (save/delete/attach), matching
  `travellersRoutes.php`.
- **Ownership on every query** — filter by `user_id` AND `traveller_id` so one user can
  never read/attach another's document (IDOR).
- **Deletion** removes the DB row AND the file (best-effort unlink), and must not break a
  past booking that already copied the file into its own `travellers` JSON — so
  **attaching to a booking COPIES the file** into the booking's own upload path (or
  records an immutable snapshot), rather than referencing the vault path that could later
  be deleted. (Decision point — see §7.)

---

## 5. Build plan (ordered)

1. **Schema**: `ensureTravellerDocumentsSchema($db)` + `install/db.sql` entry.
2. **Helper lib** `app/lib/traveller_vault.php` (or extend `gia_travellers.php`):
   `vault_docs_list($db,$userId,$travellerId)`, `vault_doc_add($db,$userId,$travellerId,$file,$docType)`
   (validates + stores under `uploads/vault/`), `vault_doc_delete($db,$userId,$id)`,
   `vault_doc_get($db,$userId,$id)`. All user-scoped.
3. **Endpoints** (in `travellersRoutes.php`, CSRF + logged-in):
   - `POST /travellers/documents/upload` (multipart: traveller_id, doc_type, file).
   - `POST /travellers/documents/delete` (id).
   - `GET /vault/document/{id}` — guarded serve (owner + realpath).
4. **Vault UI** on `app/views/auth/travellers.php`: under each saved traveller, a
   "Documents" area — list stored docs (type, thumbnail/pdf icon, expiry, delete) + an
   uploader. Show an "expiring soon" badge from `expires_on`.
5. **Booking prefill** (the payoff): on the visa booking form, for a logged-in user, add a
   "Use a saved document" picker per traveller that lists vault docs for the matched
   saved traveller and, on pick, **copies** the file into the booking's upload (sets
   `traveler.passport_copy` / `visa_photo` etc.). Reuse the existing upload endpoint to
   copy server-side, or a small `POST /travellers/documents/attach` that returns a
   booking-scoped path. Also offer **"save to vault"** after a fresh upload so the next
   booking can reuse it.
6. **(Optional) auto-capture**: when a booking completes, offer to save the uploaded
   docs to the vault for that traveller (mirrors how `gia_traveller_upsert` already
   auto-saves identity from history).

Scope the booking-prefill wiring to **visa first** (where the gap was analysed); the same
helper then extends to flights/umrah/stays travellers later.

---

## 6. Effort, risk, testing

**Effort:** ~2–3 days — schema + helper (~0.5d), endpoints incl. guarded serve (~0.5d),
vault UI (~1d), booking prefill + save-to-vault (~1d).

**Risk:** MED — the plumbing is low-risk (mirrors existing tables/helpers), but the
feature concentrates passport/photo PII, so the access model (guarded serve, strict
user scoping, copy-on-attach) is the thing to get right and test hard.

**Testing:**
- Upload → stored under `uploads/vault/`, row scoped to user+traveller; real-MIME
  rejected for a mislabeled file; oversize rejected.
- Guarded serve: owner → file; different user → 403; path traversal → 404.
- IDOR: user B cannot list/serve/delete user A's docs.
- Delete removes row + file; a booking that already copied the file is unaffected.
- Prefill: pick a vault doc on a visa booking → `traveler.passport_copy` set, booking
  submits with it; the vault file is not left dangling.

---

## 7. Open decisions for the owner

1. **Attach = copy or reference?** *Recommend COPY the file into the booking's own upload
   path* so a later vault deletion never corrupts a historical booking. (Slightly more
   storage; much safer.)
2. **Scope now:** visa-only booking prefill first (recommended), or wire all services
   (flights/umrah/stays travellers) in this pass?
3. **Auto-save to vault on booking completion** (opt-in), or manual-only in the vault UI
   to start? *Recommend manual first, auto-save as a fast follow.*
4. **Expiry nudges**: surface "passport expiring within N months" from `expires_on` on
   the vault + dashboard? (Cheap, high-value — recommend yes, in a later pass.)
5. **Guests**: keep vault logged-in-only (recommended), or offer a session-scoped
   temporary reuse for guests? (Logged-in-only is simpler and safer.)

---

## 8. Honest notes

- This is **not** net-new infrastructure: it extends Saved Travellers + mirrors
  `agent_client_documents` + reuses `secureUploadCheck` and the guarded-serve pattern.
- The one genuinely new security concern is that **vault files must not be served from the
  public `uploads/` URL** — build the guarded `/vault/document/{id}` route. Flagging it
  here so it isn't skipped.
- Nothing above is built; §5 is the plan pending your go-ahead and the §7 decisions.
