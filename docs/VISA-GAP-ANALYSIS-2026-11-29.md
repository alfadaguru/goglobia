# Visa Service — End-to-End Audit & Competitor Gap Analysis

**Date:** 2026-11-29
**Scope:** GoGlobia visa workflow (real, file:line-verified) vs Wakanow, iVisa, Sherpa, Atlys (cited).
**Method:** Two grounded passes — (1) full source audit of our visa path, (2) cited web research of 4 competitors. No assumptions; vendor marketing numbers flagged as unverified.

---

## 0. One-line verdict

**Our visa is a lead-generation / inquiry-collection form, not a transactional visa-application product.** A customer searches, fills an application + uploads documents, submits — and it lands in an admin queue as "Under Review" forever, with **no online payment, no automated status tracking, no notifications, and no visa delivery**. Competitors (even Wakanow) run a far more complete journey. This doc maps the gap stage by stage and ranks what to build.

Correction to an earlier internal note: once a visa row is **priced + has requirements**, our booking page **does** render the requirements list and a priced (non-inquiry) form (verified: `app/views/modules/visa/booking.php:597-606`; NG→UAE/UK/TR/ZA now seeded and render http 200 with requirements shown). The "requirements never shown" problem was an artifact of all visas being unpriced/empty, not a code defect. **But the invoice still has no pay button**, so even a priced visa cannot be paid online — that is the real blocker.

---

## 1. Our visa — stage-by-stage ground truth (file:line)

| Stage | Exists? | Where (file:line) | Transactional? | Gap |
|---|---|---|---|---|
| **Discovery / search** | ✅ | `app/routes/visa/homeRoutes.php:6-26`, `app/views/modules/visa/visa-search.php` | Inquiry | No free requirements *checker* before booking; no processing-time estimate at search |
| **Requirements display** | ✅ (when priced) | `app/views/modules/visa/booking.php:597-606` renders `visa.requirements` JSON | Inquiry | Only shows if admin populated `requirements`; not on the invoice; no eligibility rules |
| **Application form** | ✅ | `booking.php` (per-traveler), `app/routes/api/visa/uploadRoutes.php:12-73` (doc upload) | Inquiry | No photo tool/spec-check, no OCR auto-fill, no re-upload after submit, no inline field errors |
| **Document upload** | ✅ | `uploadRoutes.php:35` (`secureUploadCheck`, MIME-validated, SVG/PHP rejected) | — | No multi-file, no doc vault/reuse, **no rate-limit** on upload endpoint |
| **Pricing** | ✅ | `visa.prices` JSON `{visa_type,processing_speed,entry_type,duration_days,govt_fee,service_fee,total_price,currency}`; read at `app/routes/api/visa/bookingRoutes.php:186-199` | Both | govt_fee is **informational only** (no gov-fee remittance split); inquiry when `total_price<=0` |
| **Submit** | ✅ | `/api/visa/booking/save-draft` + `/api/visa/booking/submit`; creates `bookings` row `module='visa'`, `booking_status='pending'`, `payment_status='unpaid'` | Inquiry | — |
| **PAYMENT** | ❌ | Invoice view `app/views/modules/visa/invoice/index.php` has **no gateway dropdown / no pay button** — shows "Under Review" | **BROKEN** | `pg_confirms_on_payment_module()` *includes* 'visa' (`payment-gateway.php:74`) so a paid visa *would* confirm, but nothing triggers payment → a priced visa **cannot be paid online** |
| **Status tracking (customer)** | ❌ | Invoice always shows "Under Review" unless admin flips `booking_status` | — | No customer-visible states (submitted→review→approved→issued); no portal |
| **Processing (staff)** | ✅ | `app/routes/admin/visaRoutes.php:871-963` — admin sets pending/processing/approved/rejected/completed/cancelled into `booking_data.visa_status` | — | 100% manual; status not surfaced to customer in real time |
| **Notifications** | ❌ | `visaRoutes.php:948` is a literal `TODO: Send email notification` — **not implemented** | — | No email/SMS/WhatsApp on approve/reject/needs-docs |
| **Delivery / issuance** | ❌ | none found | — | No "download approved visa" path; no e-visa PDF delivery; customer learns status by refreshing invoice |
| **Refund** | ✅ | `visaRoutes.php:965-1034` (`refund_gateway_payment`, idempotent) | — | Only matters once payment exists (it doesn't yet) |

### Security findings surfaced during the audit (worth fixing)
- ⚠️ **IDOR (LOW severity, verified)** on `GET /api/visas/booking/{hash}` (`app/routes/api/visa/bookingRoutes.php:15-52`) — no ownership check; returns the draft's `booking_data` for any hash. **Severity is LOW, not high** (corrected after checking the actual data): the draft returned at this stage holds only **search params** (from/to country, date, visa_type, speed, traveler count — `bookingRoutes.php:21-26`), **NOT passport/traveler PII or documents** (those are only sent at `/submit`, never stored in this draft). The hash is `bin2hex(random_bytes(8))` = **64-bit, not enumerable** (`bookingRoutes.php:266`), so the only exposure is a stranger's search intent if they obtain a specific hash (shared link/log). Still worth an owner check for defence-in-depth, but it is **not** a passport-leak.
- ⚠️ **No rate-limit** on the visa document-upload endpoint — unbounded uploads (low–medium).
- ✅ Positives: CSRF on save-draft/submit, MIME-validated uploads (SVG/PHP blocked), server-side required-document enforcement, promo re-validated server-side, invoice access guarded by `enforceInvoiceAccess`.

---

## 2. Competitor journey (cited) — the bar to meet

Legend: ✅ strong · 🟡 partial · ❌ absent

| Dimension | Wakanow (NG) | iVisa | Sherpa | Atlys |
|---|---|---|---|---|
| A. Requirements checker (free, pre-pay) | 🟡 | ✅ | ✅ (core) | ✅ |
| B. Structured requirements (docs/validity/entry/time) | 🟡 | ✅ | ✅ (220 dest × 10 cat, 350+ embassy contacts) | 🟡 |
| C. Visa-type/eligibility routing (eVisa/VoA/sticker) | 🟡 | ✅ | ✅ | ✅ (auto-routes) |
| D. Form: OCR auto-fill / photo tool / doc vault | ❌ none | ✅ OCR+AI/human photo | ✅ prefill+AI photo | ✅ ~90% OCR, selfie→ICAO photo, vault |
| E. Gov+service fee split, refund policy | 🟡 split, restrictive refunds | ✅ split + paid Denial Protection | ✅ split, reject-only refund | 🟡 split, "on-time or refund" (fine-print conflict) |
| F. Status tracking + notifications | 🟡 advertised | ✅ dashboard states + 24/7 | ✅ states + email alerts | ✅ live + WhatsApp/push + 24/7 |
| G. Delivery + appointment/interview | 🟡 email or pickup; VFS in person | ✅ email PDF + books interview | ✅ email + in-partner-flow | ✅ PDF + VFS booking + AI mock interview |
| H. Trust/UX | 🟡 negative refund reputation | ✅ ~4.5 Trustpilot | ✅ ~4.5-4.7 | ✅ ~4.4-4.6 |

**Wakanow (our closest competitor) specifics:** consultation-led pay-first agent model (₦15k–₦350k by destination; UAE ~₦95k, SA ~₦85k), 1-on-1 human visa consultant (separately monetized, NG/GH calendars), delivery by email **or physical pickup**, NG-specific checklist (CAC, tax clearance, 6-month bank statement, affidavits), **Pay Small Small installments** on visa fees. Weakest at: no AI photo, no OCR, no doc vault, no speed tiers, no guarantee, poor refund reputation (8-10+ week complaints on Trustpilot).

*Caveat: vendor "approval %" / country-count / "on-time %" figures are marketing claims, not independently verified; Atlys & iVisa guarantee fine-print has internal contradictions. Full source URLs are in the research transcript.*

---

## 3. The gaps — ours vs the bar, ranked

### 🔴 TABLE STAKES WE LACK (every leader has; blocks us from being a real visa product)

1. **Online payment on the visa invoice.** We have NO pay button (`invoice/index.php`), despite `pg_confirms_on_payment_module('visa')=true`. Until a priced visa can be paid, visa generates zero revenue on-platform. **Highest priority — it's a dead-end today.**
2. **Customer-facing status tracking.** Competitors show submitted→in-review→waiting-on-gov→approved→issued. We show "Under Review" permanently. Build visible states from the existing `booking_data.visa_status` admin already sets.
3. **Automated notifications** (email at least; WhatsApp/SMS ideally) on submit / status-change / approved / rejected / needs-docs. The code has a literal unfilled `TODO` (`visaRoutes.php:948`). Wire `NOTIFY` into the admin status-update handler.
4. **Transparent gov-fee + service-fee split shown to the customer.** Our data model already stores `govt_fee`/`service_fee` separately — just surface it on the booking + invoice (all 4 competitors do).
5. **Visa delivery.** A "Download approved visa" path + email of the e-visa PDF once admin marks approved. Today there is none.
6. **Document re-upload flow.** When staff need a missing/corrected doc, the customer must currently be contacted off-platform. Add a re-upload link + a "documents requested" state.

### 🟡 DIFFERENTIATORS (leaders use to win; our upside once table-stakes land)

7. **Processing-speed tiers priced as SLAs** (standard/express/rush). Our `visa.prices` variants already carry `processing_speed` — seed/charge them (now seeded: standard/express/rush on the 4 NG routes). iVisa/Atlys monetize this.
8. **OCR passport scan → auto-fill the application.** Biggest conversion win; Atlys prefills ~90%.
9. **AI photo tool (selfie → embassy/ICAO-spec photo).** Wakanow has none — a clear wedge.
10. **Reusable document vault / applicant profile** for repeat & group applications.
11. **Pay Small Small installments on visa fees** — Wakanow-matching, locally important for naira fee sizes (and we already have a PSS engine for other services).
12. **Honest, fast refund policy** (denial handling). Wakanow's refund reputation is its soft underbelly — a clearly-worded, prompt refund is a direct competitive edge.

### 🟢 NICE-TO-HAVE / LONG-TERM
13. Embassy appointment booking + interview prep (Atlys's VFS booking / AI mock interview is far ahead; heavy to build).
14. Authoritative, maintained requirements dataset per nationality×destination (Sherpa's moat).
15. Embedded/white-label visa engine for partners (Sherpa's B2B2C model).

---

## 4. Honest status of what was done this session

- ✅ **Seeded 4 real NG visa products** (NG→UAE/UK/Turkey/South Africa) with priced variants (standard/express/rush) + real requirement checklists. All render http 200 with requirements shown.
- ✅ **Fixed a real latent 500** in `booking.php` (priced variant missing `entry_type`/`duration_days` fatal'd the page) — committed `fd08eb4`.
- ✅ **Audited our visa end-to-end** (this doc, section 1) and **researched 4 competitors** (section 2) — both grounded/cited.
- ⚠️ **Not built** (these are recommendations, not done): the payment button, status tracking, notifications, delivery, re-upload, the IDOR fix, speed-tier charging, OCR/photo/vault. Section 3 is the prioritized backlog.
- Visa remains **inquiry-only in behaviour** until at least items 1-3 are built.

---

## 5. Recommended build order (if you proceed)

1. **Fix the IDOR** on `/api/visa/booking/{hash}` (security, small).
2. **Add online payment** to the visa invoice (unblocks revenue; reuse the shared `summary.php` pay UI other services use).
3. **Notifications** on status change (wire `NOTIFY` into `visaRoutes.php` status handler; kills the TODO).
4. **Customer status tracking** (surface `booking_data.visa_status` states on the invoice).
5. **Delivery** (download-approved-visa + email PDF on approve).
6. **Fee transparency** (show gov vs service split).
7. Then differentiators: speed-tier charging, PSS installments, doc re-upload, OCR/photo/vault.

*Everything above item 1-7 is proposed, not implemented, pending your go-ahead.*
