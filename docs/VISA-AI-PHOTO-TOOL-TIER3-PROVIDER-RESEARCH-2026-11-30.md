# Photo-Tool Tier 3 — Background-Removal / Passport-Photo Provider Research

**Date:** 2026-11-30
**Scope:** choose the external provider for the deferred Tier 3 of the AI photo tool —
"selfie → embassy/ICAO-compliant passport photo" (subject segmentation + plain-background
compositing). Builds on `docs/VISA-AI-PHOTO-TOOL-SCOPE-2026-11-30.md` (Tier 1+2 shipped).
**Method:** deep-research workflow (22 sources fetched, 94 claims extracted with direct
quotes).

> ⚠️ **Confidence caveat (read first).** The research's **adversarial verification pass
> was rate-limited** ("Server is temporarily limiting requests") and produced **0
> machine-confirmed claims** — an infrastructure failure, not a research finding. Every
> fact below is **source-cited (primary docs / vendor pages) but NOT independently
> re-verified**. Treat pricing and privacy terms as *vendor-stated, to confirm at
> integration time* (they change often). The strategic conclusions are robust; the exact
> numbers are directional. Before any build, re-check the chosen provider's live pricing
> page + DPA.

---

## 0. One-line verdict

**Do NOT send passport-photo PII to a general third-party bg-removal API, and do NOT
integrate remove.bg (it shuts down 1 Dec 2026).** Two sound paths: **(A)** a **one-call
passport-photo compliance API** (IDPhoto.ai / Snap2Pass) that returns a *finished
compliant photo* (best UX, external PII) — use Base64, not URL delivery; or **(B)
self-host rembg/BiRefNet** (zero data egress, best privacy, more infra). For a
Nigeria-focused OTA handling ID PII, **(B) self-hosted is the privacy-safe default; (A)
IDPhoto.ai-class is the fastest-to-value if a vetted DPA is acceptable.** Still a
genuine build either way — **recommend keeping Tier 3 deferred** unless there's real
customer demand; Tiers 1+2 already let a customer produce a compliant photo from a good
source image.

---

## 1. Decision-changing facts (time-sensitive)

| Fact | Source | Why it matters |
|---|---|---|
| **remove.bg (Kaleido) self-serve API shuts down 1 Dec 2026, 09:00 CET.** Successor = Leonardo.ai (~$0.1047/img), NOT a drop-in. | remove.bg shutdown checklist (dev.to) | **Eliminates remove.bg** — the "obvious" choice is a dead end for a new build. |
| **Azure AI Vision Segment / background-removal API RETIRED 31 Mar 2025;** MS docs now point to self-hostable **BiRefNet**. | learn.microsoft.com (primary) | Azure is out; MS itself endorses the self-host path. |
| **AWS Rekognition gives bounding boxes only — no pixel segmentation masks** — and by default **stores + trains on uploaded inputs** (opt-out is an org policy, not per-request). | aws.amazon.com/rekognition/faqs (primary) | **Rekognition unfit** on both capability and privacy. |
| **Google Cloud Vision has no background-removal/segmentation output** (detection only); processes online images in memory, no training. | cloud.google.com/vision/docs/data-usage (primary) | Not a bg-removal engine; good privacy but wrong tool. |
| **Nigeria:** Stripe routes via **Paystack** (no full Stripe business acct); foreign API subscriptions are typically paid via **PayPal + a virtual USD card**. | startglobal.co, clickstartng (blog) | Paying a foreign image API from Nigeria is doable but adds a billing step — favours a provider with simple card/PayPal billing (or self-host = no recurring vendor). |

---

## 2. Option A — One-call passport-photo COMPLIANCE APIs (best UX)

These return a **finished, correctly-sized, plain-background compliant photo** in one
call (not just a cutout) — the closest match to "selfie in, compliant photo out".

| Provider | Price (vendor-stated) | Output | Privacy (vendor-stated) | Source |
|---|---|---|---|---|
| **IDPhoto.ai** | **~$0.20/photo**, dashboard trial, volume on request | bg-removal + spec-accurate crop + quality checks, **300+ specs / 200+ countries**, one call | **Base64 delivery = no face stored**; URL delivery uses temp S3 (2h–14d); states GDPR/CCPA | idphoto.ai (primary) |
| **Snap2Pass** | (trial; pricing on site) | one-call compliant, ISO crop/positioning, **44 doc types (24 passports/16 visas)** | not used for training; **auto-delete 30d**; private encrypted S3; **request records NOT auto-deleted; GDPR not explicitly stated** | github.com/snap2pass (primary) |
| **idphotoapi (OSS-backed API)** | (see repo) | one call: bg-removal + spec-crop + resize; `specCode` per country | **⚠️ repo documents NO privacy/retention policy** — a real gap for ID PII | github.com/idphotoapi (primary) |
| Digital Photo Systems AutoCrop | contact-sales only | **crop/geometry ONLY — no bg removal** | no public pricing/privacy/REST spec | icao.digitalphotosystems.nl (primary) |

**Read:** **IDPhoto.ai is the strongest Option-A fit** — true one-call compliant output,
explicit **Base64 mode so no face photo is stored server-side**, stated GDPR/CCPA, ~$0.20
is fine at visa volumes. Snap2Pass is a close second but flags that *request records
aren't auto-deleted* and doesn't assert GDPR. idphotoapi's **missing privacy policy is a
disqualifier for ID PII** unless clarified. AutoCrop doesn't remove backgrounds (would
still need a segmentation step).

---

## 3. Option B — Dedicated background-removal APIs (cutout only; you still crop/compose)

These return a transparent cutout; you'd still composite a white background + crop to
spec (Tier-2 canvas already does the crop). Cheaper per call but **more glue + still
sends the face photo out.**

| Provider | Price (vendor-stated) | Privacy (vendor-stated) | Note |
|---|---|---|---|
| **withoutBG** | (free tier + paid) | **Strongest: RAM-only, image discarded after inference, NEVER used for training, AWS Frankfurt/EU, DPA offered** | best privacy posture of the hosted cutout APIs |
| **Photoroom API** | **~$0.02/img** | **API images NOT used to train models** (non-API are, by default); external DPO | cheap + decent privacy; a strong value pick |
| **Pixian.ai** | **~$0.0009–$0.0185/img** (by resolution) — cheapest | (confirm retention) | cheapest paid; verify privacy before ID use |
| **remove.bg** | $0.16–$0.27/img (most expensive) | 60-min delete, 90-day cap, GDPR Art.28 DPA | **❌ SHUTTING DOWN 1 Dec 2026 — do not integrate** |
| Clipdrop / Slazzer / Cutout.pro | (various) | (confirm) | not differentiated enough to lead here |

**Read:** if going hosted-cutout, **withoutBG (privacy) or Photoroom (price+privacy)**;
avoid remove.bg (dead) and confirm Pixian's retention before trusting it with faces.

---

## 4. Option C — Self-hosted (rembg / U²-Net / BiRefNet) — the privacy-safe default

- **rembg** (MIT, ONNX, runs locally) — **no data transmission**; the privacy-preserving
  choice for face/passport PII (`github.com/danielgatis/rembg`, primary).
- **BiRefNet** — highest quality in production benchmarks; MS's own recommended successor
  to its retired Azure API.
- **Cost:** no per-image fee; the cost is **infra + ops** — this is a **framework-less
  PHP app**, so it means a small **Python sidecar** (FastAPI + rembg/ONNX) or a container,
  plus CPU/RAM (GPU optional for latency). Our `aiHttpPost` can call a *local* sidecar
  exactly like a remote API.

**Read:** **the only option where a customer's face photo never leaves our
infrastructure** — materially the safest for ID PII, and the right default for a
privacy-sensitive, Nigeria-based operator. Trade-off: we own the sidecar's deployment +
uptime (the one piece that doesn't fit the pure-PHP, shared-hosting shape).

---

## 5. Integration fit (this codebase)

- **⚠️ `aiHttpPost` sends JSON only** (`CURLOPT_POSTFIELDS => json_encode(...)`,
  `app/lib/ai/aiHttp.php:19`). Hosted bg-removal/compliance APIs usually want
  **multipart/form-data (file)** OR a **base64 field in JSON**. → Prefer a provider with a
  **base64-in-JSON** mode (IDPhoto.ai and most support it — and base64 is also the
  privacy-preferred mode), OR add a tiny `aiHttpMultipart()` helper. Either is ~1 hour.
- **Keys** live in `settings.ai_configuration.providers` — add a `bg_removal` provider
  entry (key/endpoint/model), mirroring the existing registry (`passportAiProvidersRegistry`).
- **Where it plugs in:** after Tier-2 crop, a new `aiPhotoGenerateService` (sibling of
  `aiPhotoCheckService`) calls the provider, stores the result as `traveler.visa_photo`.
  Gated on a new enable flag so it's **off by default** (like all AI here). Reuse the OCR
  build's `require_once` pattern (App\lib\ai\* not autoloaded) + rate limit + session hash.
- **Effort:** Option A (IDPhoto.ai, base64) ≈ **1–1.5 days** (service + endpoint + UI
  "Make it compliant" button + off-by-default flag). Option C (self-host) ≈ **the same PHP
  work + a sidecar to stand up/own** (infra, not code).

---

## 6. Recommendation

1. **Keep Tier 3 DEFERRED** unless there's real demand — Tiers 1+2 (checker + guided crop)
   already let a motivated customer produce a compliant photo from a decent source. Tier 3
   buys "auto-fix a bad background," which is polish.
2. **If built, pick by the privacy stance the owner is comfortable with:**
   - **Privacy-max (recommended for ID PII):** **self-host rembg/BiRefNet** (Option C) —
     face never leaves our infra. Accept the sidecar ops cost.
   - **Fastest-to-value, acceptable-DPA:** **IDPhoto.ai** (Option A) — one-call compliant
     output, **Base64 mode (no server-side face storage)**, ~$0.20/photo, GDPR/CCPA
     stated. Confirm the live DPA + pricing first.
3. **Hard "no" list for ID-photo PII:** remove.bg (shutting down), AWS Rekognition
   (no segmentation + trains on inputs), Azure (retired), idphotoapi (no privacy policy),
   any provider that won't commit in writing to *no-training + prompt deletion*.
4. **Nigeria billing:** whichever hosted API, confirm it bills by card/PayPal (payable via
   a Nigerian virtual USD card); self-host sidesteps recurring foreign billing entirely.

*Nothing is built. This is research + a scoped recommendation pending the owner's call on
the privacy/dependency trade-off. Re-verify pricing + DPA at integration time — the
verification pass here was rate-limited, so figures are vendor-stated, not confirmed.*
