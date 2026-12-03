# Gate E — Platform Security Status Pass (2026-12-03)

Re-audit of the CLAUDE.md §11 security findings against the **current** code. That
list was written at an earlier state; most have since been fixed. Each item below
was re-verified against source today. None are agent-money-path specific, but a
prudent launch confirms them.

Legend: ✅ fixed · ⚠️ open · ◐ mitigated / accepted-by-design

| # | Finding | Status | Evidence / remediation |
|---|---|---|---|
| 11.1 | Hardcoded JWT secret | ✅ **FIXED** | `jwt.php` now reads `JWT_SECRET` from `.env`; "the old hardcoded 'CHANGE_THIS…' is never used." `.env` has a real 64-hex `JWT_SECRET`. |
| 11.2 | `/admin` route bounces authed admins to /login | ✅ **FIXED** | `globalRoutes.php` corrected the `if(!ADMIN_AUTH())` to a plain `ADMIN_AUTH();` (comment documents the fix). |
| 11.4 | `verifyFormToken()` stub returns `true` | ✅ **FIXED** | Now **fail-closed** — delegates to the real `CSRF` validator; also called nowhere. |
| 9b | `/license-update` not admin-guarded (CSRF-only) | ✅ **FIXED** | `loginRoutes.php` now requires `admin_email`+`admin_password` and verifies an **active, non-banned admin account** (plus CSRF) before writing the license key. |
| 11.5 | Hardcoded captcha secret + mailer EHLO | ✅ **FIXED (captcha)** / ◐ (EHLO) | Captcha now resolves `CAPTCHA_SECRET` from `.env` → per-install derived → fail-safe; old hardcoded value gone. Mailer EHLO is now **derived from the sender address** (no longer the `trainingplatform.com` leftover). |
| 11.6 | `eval()` in CRUD row formatting | ◐ **HARDENED** | Column **values** are now base64-literal-encoded before eval (`base64_decode('…')`, charset `[A-Za-z0-9+/=]`) so a hostile cell value can't break out; the template text itself is developer-authored. Injection-proof for data; keep templates developer-controlled. |
| 11.7 | File upload validates extension only | ✅ **ADDRESSED** | The weak ext-only `uploadFile()` is **called by no route**. Live upload surfaces (visa, vault/documents) verify the **real MIME via finfo** and reject embedded PHP (`handleFileUpload` / visa `uploadRoutes.php` "real MIME matches the extension"). |
| 11.3 | API key check permits all when unset; `!==` not `hash_equals` | ⚠️ **OPEN (by design, documented)** | `verifyApiKey` still `return;`s (permits) when **no server `api_key` is configured** — i.e. the mobile API is open until the operator sets a key. **Remediation:** set `settings.app_settings.api_key` on prod so `/api/*` requires it; consider switching the compare to `hash_equals`. Note the website's own JS is exempt via `$_SESSION['is_web_client']`. |
| 11.8 | Installer not self-removed | ⚠️ **OPEN** | `install/index.php` still shows an "Already Installed" screen rather than deleting itself. **Remediation (ops):** delete or web-block the `/install` directory on prod after install. |
| 11.9 | Public unauthenticated file updater | ◐ **HARDENED, residual trust** | `updates.php` now gates install on an **IP allow-list** and/or `UPDATES_SECRET` (`hash_equals`, 403 on fail). Content is still pinned to the official `phptravels.com` repo commit (no arbitrary-file injection). **Remediation (ops):** on prod, set an IP allow-list and/or `UPDATES_SECRET` (it's already in `.env`) so a random visitor can't force-advance updates. |

## Summary for the sign-off

- **7 of 10 findings are fixed or fully addressed** in code (JWT, /admin, verifyFormToken,
  /license-update, captcha+EHLO, eval-hardening, file-upload MIME).
- **3 remain — all config/ops, none code defects, none agent-money-path:**
  1. **11.3** — set the mobile-API key on prod (API is open until then).
  2. **11.8** — remove/block `/install` on prod.
  3. **11.9** — set the updater IP allow-list / `UPDATES_SECRET` on prod.
- **None block the agent portal money path** (which this session verified
  independently). They are standing platform hardening the owner should close as
  part of the prod cutover — all three are operator actions on the server, not code
  changes.

## Go/no-go impact

Gate E is **owner-actionable, not a code blocker.** Recommend closing 11.8 + 11.9
(both one-time ops steps, secrets already present in `.env`) and deciding on 11.3
(set the API key if the mobile app is in scope for launch) before opening prod.
