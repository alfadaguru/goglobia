# Visa AI Photo Tool — Build Scope

**Date:** 2026-11-30
**Author:** grounded audit (every capability claim file:line-verified against source)
**Status:** scope / build-plan — nothing built yet.
**Gap-doc reference:** `docs/VISA-GAP-ANALYSIS-2026-11-29.md` §3 item 9 (differentiator).

---

## 0. One-line verdict

**The honest split: a photo CHECKER + guided cropper is feasible now with what's in
the stack; a full auto-GENERATE tool (Atlys-style: background removal/replacement,
head re-composition) is NOT — it needs an image-editing/segmentation capability the
codebase does not have and that is genuinely heavy.** This doc tiers the build so the
owner picks the scope; recommendation is **Tier 1 + Tier 2** (check + guided crop),
which delivers ~80% of the customer value at low risk, and flags Tier 3 as a
separate, heavier decision.

---

## 1. What "AI photo tool" means (the competitor bar)

Atlys/iVisa deliver, roughly in order of value:
1. **Compliance feedback** — "too dark / face not centered / background not plain /
   wearing glasses / cropped too tight." (AI vision judgement.)
2. **Auto-crop** to the correct head size/position within the official aspect ratio
   (e.g. 35×45mm or 2×2in) — a geometric transform.
3. **Background replacement** — swap a busy background for a plain white/grey one.
   (Needs subject segmentation / matting.)
4. **Output a print- and upload-ready file** at the right pixel dimensions + DPI.

Items 1, 2, 4 are achievable with the current stack. **Item 3 is the hard one** and is
the line between "feasible now" and "net-new external capability."

---

## 2. What the codebase ALREADY has (reuse)

| Capability | Where (file:line) | Use for |
|---|---|---|
| **AI vision (image-in → text-out)** | `app/lib/ai/claudeProvider.php:20,37` (`/v1/messages`, image block); Gemini `geminiProvider.php:23`; shared `aiHttpPost` `app/lib/ai/aiHttp.php:9` | **Tier 1 compliance check** — send the photo + an ICAO-rules prompt, get back pass/fail per rule + reasons. Same pattern as passport OCR. |
| **GD image load/save/scale** | `app/lib/supplier_image.php:109` (`supplier_image_load`), `:123` (`_save`), `:147` (`_scaled`, `imagecopyresampled`) — JPEG/PNG/WEBP | **Tier 2 crop/resize** to the target aspect + pixel dims + re-encode. |
| **Browser camera capture (`getUserMedia`)** | `app/views/modules/flights/booking/index.php:2178-2213` (live camera stream); `app/views/ai/gia-widget.php:684,797`; native `capture` in `partials/passport-scan.php:66` | **Live selfie capture** on mobile + desktop webcam; proven pattern. |
| **Upload validation + rate limit** | `aiExtractionService.php:170` (`validateUploadedFile`: size + real-MIME), `:240` (`checkRateLimit`: 10 / 15 min / hash) | reuse verbatim for the photo endpoint. |
| **AI config + provider chain + billing-safe errors** | `passportAiIsEnabled($db)`, `passportAiProviderConfigChain` (functions.php), the `$usage` error-path fix shipped in `0c25d000` | gate the feature + fail over keys + surface clean errors. |
| **Session-scoped draft hash** | visa `save-draft` + `$_SESSION['visa_booking_hash']` (added in the OCR build) | scope the photo endpoint to the owning session (same as the OCR endpoint). |

## 3. What is MISSING (the Tier-3 gap — be honest)

- **No image GENERATION or EDITING anywhere.** The three AI providers are
  vision-in/**text-out** only (`extract()` returns JSON, not an image). No DALL-E /
  gpt-image / Imagen / Gemini-image-out wiring; the Gemini client here is
  `generateContent` text-mode (`geminiProvider.php:23`).
- **No subject segmentation / background removal / matting** library (no Imagick
  `remove`, no rembg, no ML model). GD can crop/scale but cannot isolate a person from
  a background.
- **No face detection.** GD has none; there is no OpenCV/MediaPipe. So "auto-crop to the
  face" cannot be done *geometrically* without a face box — it must come from AI vision
  (ask the model for the face bounding box) or from a user-dragged crop box.

**Consequence:** background replacement (item 3) and fully-automatic face-locked crop
require a NEW external capability (a background-removal API, or an image-gen model, or a
bundled face-detection model). That is the Tier-3 decision.

---

## 4. Tiered build options

### Tier 1 — AI compliance checker (RECOMMENDED, highest value/effort)
Customer uploads/snaps a photo → we send it to the vision model with an ICAO-rules
prompt → return a structured verdict and show it:
- Per-rule pass/warn/fail: face centered & facing camera, neutral expression, eyes open,
  no glasses glare, plain light background, even lighting (no shadows), head size within
  range, nothing covering the face, adequate resolution.
- An overall "looks acceptable / fix these" summary + specific guidance.
- Store the photo as the visa photo document (new `booking_data`/traveller field or an
  uploads path) once the customer accepts.

**Reuses:** vision provider + `aiHttpPost` + upload-validation + rate-limit + config gate,
exactly like the OCR build. **Net-new:** one `POST /visa/photo/check` endpoint (~40 lines,
sibling of `/visa/passport/extract`) + a prompt + a results UI panel in `booking.php`.

**Effort:** ~0.5–1 day. **Risk:** LOW. Advisory; manual upload still works if AI is off.

### Tier 2 — Guided crop & resize (client-side, no AI)
A canvas-based crop box locked to the official aspect ratio (configurable per
destination; default 35×45mm = 7:9, plus a 2×2in square option). The customer drags/zooms
the photo within the box; on confirm we export a correctly-sized image (e.g. 413×531px
@300DPI for 35×45mm) via canvas → upload. Optionally GD re-encodes server-side to
guarantee dimensions/quality (`supplier_image_scaled`).
- **No external library** (CSP blocks CDNs) — hand-rolled canvas crop (~150 lines JS),
  or server-side GD crop from a user-entered box.
**Effort:** ~1–1.5 days (the canvas UX is the bulk). **Risk:** LOW–MED (UX polish).

### Tier 3 — Auto background replacement / full auto-generate (SEPARATE DECISION)
To match Atlys's "selfie in, compliant photo out," we need subject segmentation +
background compositing. Options, each a real cost:
- **(a) External background-removal API** (e.g. remove.bg or a cloud vision segmentation
  endpoint): add a provider + key + per-image cost + a new outbound dependency + privacy
  review (sending a face photo to a third party). ~2–4 days + ongoing per-image cost.
- **(b) Bundled ML model** (rembg/U²-Net via a Python sidecar or ONNX): heavy infra, not
  this stack's shape (framework-less PHP), likely rejected.
- **(c) Image-gen model** (edit/outpaint): quality/consistency risk for ID photos +
  compliance liability (an AI-altered face photo may be rejected by embassies).
**Recommendation: DEFER.** Tiers 1–2 already let a customer produce a compliant photo
from a good source image; Tier 3 adds polish at disproportionate cost/risk. Decide
separately with the owner, and prefer (a) if pursued.

---

## 5. Recommended scope

**Build Tier 1 + Tier 2.** Together: the customer takes/upload a selfie, crops it to the
official frame (Tier 2), and gets an AI compliance verdict before submitting (Tier 1) —
a real, honest "AI photo tool" that stops bad photos at the source. Explicitly scope
**out** background replacement (Tier 3) pending an owner decision on the external
dependency.

**Combined effort:** ~2–2.5 days. **Risk:** LOW–MED. **New external cost:** none (reuses
the already-configured vision provider; no new API).

---

## 6. Build plan (Tier 1 + 2)

1. **Endpoint** `POST /visa/photo/check` in `app/routes/visa/bookingRoutes.php`
   (sibling of `/visa/passport/extract`): CSRF + `$_SESSION['visa_booking_hash']`
   ownership + reuse `validateUploadedFile`/`checkRateLimit`. Build an ICAO-rules vision
   call via the provider chain (new small helper, or a thin `aiPhotoCheckService`
   mirroring `aiExtractionService`), return `{status, verdict:{pass:bool, checks:[{rule,
   result, note}], summary}}`. **Must** `require_once` the `App\lib\ai\*` class files
   (they are NOT autoloaded — same trap fixed in the OCR build `0c25d000`).
2. **Prompt**: a strict ICAO/visa-photo rubric returning JSON (no prose), temperature
   omitted (consistency), reusing `passportExtractionHelpers`-style normalization.
3. **UI** in `booking.php` (per traveller, near the existing passport_copy upload):
   - A "Passport photo" uploader with camera capture (reuse the `getUserMedia` pattern
     from flights `index.php:2178` or the native `capture` partial).
   - **Tier 2** crop modal: canvas crop locked to the chosen aspect; export sized image.
   - **Tier 1** results panel: per-rule chips (green/amber/red) + summary + "use anyway"
     (advisory, never a hard block — embassies, not us, are the authority).
   - Store the final image as the traveller's visa photo (new `visa_photo` field in the
     traveller object + a stored uploads path, mirroring `passport_copy`).
4. **Config**: gate on `passportAiIsEnabled($db)` (reuse); when off, Tier 2 crop still
   works (pure client-side), Tier 1 check is hidden.

No new DB table required (photo path rides the existing traveller JSON). An optional
`visa_photo_specs` config (aspect/pixels per destination) can live in settings later;
default to 35×45mm to start.

---

## 7. Security, correctness, honesty

- **CSRF + session-scoped hash + rate limit** inherited from the OCR pattern.
- **Upload validation**: real-MIME image only (jpg/png/webp), size cap — reuse
  `validateUploadedFile`. No SVG (stored-XSS risk, consistent with the rest of visa).
- **Privacy**: Tier 1 sends the photo to the *already-configured* vision provider (same
  trust boundary as OCR — no NEW third party). Tier 3(a) would add a new one → privacy
  review required; that's a reason to defer it.
- **Advisory, never authoritative**: the AI verdict guides; it never blocks submission
  and the copy must not promise embassy acceptance ("helps you meet common requirements,"
  not "guaranteed accepted"). Avoids the Atlys/iVisa guarantee fine-print trap.
- **Billing reality**: like OCR, Tier 1 needs Anthropic/provider credit; with none it
  returns the clean `AI_PROVIDER_UNAVAILABLE` message (post-`0c25d000`), and Tier 2 crop
  still functions.

---

## 8. Testing plan

- Endpoint: CSRF-less → 403; unowned hash → 403; oversized/non-image → validation error;
  valid image → structured verdict JSON (shape-asserted). (Live vision call needs provider
  credit — same constraint as OCR; prove the wiring + a stubbed verdict otherwise.)
- Tier 2: unit-test the canvas export dimensions (35×45mm @300DPI → 413×531px) and the
  GD re-encode path; verify the cropped file stores + previews.
- E2E on the booking page: capture/upload → crop → check panel renders per-rule results →
  stored as the traveller photo → submit still validates server-side.

---

## 9. Open decisions for the owner

1. **Scope**: Tier 1+2 (recommended), or Tier 1 only (fastest, check-but-no-crop), or go
   all the way to Tier 3 background replacement?
2. **Tier 3 appetite** (only if chosen): accept a new external background-removal API
   (per-image cost + a face photo leaving our infra), or defer?
3. **Photo spec**: start with one default (35×45mm), or make aspect/pixels configurable
   per destination up front?
4. **Where to store the visa photo**: as a new traveller field in the booking JSON
   (simplest, recommended), or a first-class document like the issued-visa delivery file?
