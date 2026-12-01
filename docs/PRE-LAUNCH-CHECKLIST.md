# Pre-Launch Checklist — GoGlobia (business & service readiness)

**Scope (reconciled 2026-12-01):** this is the **single source** for the *business /
service* side of going live — payment gateways, suppliers, scheduled jobs, FX,
notifications, data, and the live money proof. It is **not** the server/infrastructure
guide: `.env`, file permissions, HTTPS, removing `install/`, and the webroot `.htaccess`
now live in **`docs/CPANEL-DEPLOY-GUIDE.md`** so they are not duplicated (and can't
drift) here.

Nothing in this list is a code bug — it is configuration, credentials, scheduling, and
one live proof. The booking code is audited and code-complete across all services + the
shared money spine; this is the gap between *code-complete* and *safe to take real
money*.

> **The three launch docs — one chain, no overlap:**
> 1. **`CPANEL-DEPLOY-GUIDE.md`** — infrastructure: get it running + hardened on cPanel
>    (env, DB, PHP, SSL, perms, cron install, the 6 infra blockers).
> 2. **this doc** — business readiness: gateways live, suppliers live, jobs scheduled,
>    FX/notifications/data, and the per-service money proof.
> 3. **`CRON.md`** — the cron registry internals (what each job does, how to add one).
>
> Separate launch, separate audience: **`AGENT-GO-LIVE-CHECKLIST-2026-12-01.md`** covers
> the **agent / B2B portal** go-live (tenant isolation, agent wallet/credit money paths).
> It is not folded in here because it is a different product surface — read it if you are
> launching the agent portal, not just the customer storefront.
>
> Do the cPanel guide first, then this, then smoke-test. Do **not** skip §9 (one real
> transaction per active service) — it is the only step that proves money actually moves
> and inventory is actually fulfilled.

Legend: ☐ = do it · 🔴 = blocker (cannot sell without it) · 🟡 = strongly recommended ·
🔎 = verify.

---

## 1. Infrastructure prerequisite  🔴 → see the cPanel guide

Before anything below, complete **`docs/CPANEL-DEPLOY-GUIDE.md`** §1–§10. That covers the
six infra blockers: delete the DB dump from the web root, `.env` at 0600 with
`APP_DEBUG=false` + real `https` `APP_URL`, remove `install/`, set `UPDATES_SECRET`, and
HTTPS with force-redirect. Those are not repeated here.

- 🔎 Quick gate before proceeding: `curl -s -o /dev/null -w "%{http_code}\n"
  https://<domain>/.env` returns **403**, and `https://<domain>/` loads over HTTPS. If
  not, finish the cPanel guide first.

---

## 2. License  🔴

- ☐ 🔴 Set a valid `ORD-…` license key — admin license screen, or `.env` `LICENSE_KEY`.
  On a real domain the license **is enforced at the login gate**: if it doesn't
  validate, **nobody can log in** (admin or customer). It does **not** block the public
  storefront, but you can't administer anything. (The `localhost`/`.test` dev bypass does
  not apply on your real domain.)
- ☐ 🟡 Log in once on the production domain to force a live license check and cache it
  (the result is cached ~7 days).

---

## 3. Payment gateways — flip to LIVE and prove it  🔴

For **each** gateway you intend to accept money with:

- ☐ 🔴 Replace test keys with **live** keys in **admin → Payment Gateways** (the `c1..c5`
  credential fields), and set the gateway's `dev_mode`/live toggle to live.
- ☐ 🔴 Set the **webhook URL** in the gateway's own dashboard to your production domain:
  - Paystack webhook → `https://<domain>/paystack/webhook` (charge + transfer events).
  - Adyen notifications → the Adyen route on your domain (if Adyen is used).
  - Confirm the gateway's **HMAC/signing secret** matches what's stored in admin — the
    app verifies signatures with `hash_equals`, so a mismatch **silently rejects every
    webhook** (payments confirm server-side on the return leg, but you lose the webhook
    safety net).
- ☐ 🔴 **Run ONE real low-value transaction per live gateway** end-to-end: pay → gateway
  confirms → booking flips to paid → customer gets the confirmation. Then **refund it**
  from admin and confirm the refund lands. This is the single most important step here.
- ☐ 🟡 **Currency ↔ gateway mapping.** The pay page filters gateways by the booking
  currency. If a live customer currency has no live gateway enabled, they **can't pay** —
  test one booking in each currency you advertise (e.g. NGN → Paystack, USD/card →
  Stripe).

> Note on the money spine (already audited): checkout re-verifies every payment
> server-to-server with the gateway before confirming, amount+currency are bound in a
> signed token, and a forged "success" is rejected. Stripe zero-decimal currencies
> (JPY/KRW/VND) are handled. You are flipping credentials, not trusting the client.

---

## 4. Suppliers — live credentials + one real fulfilment each  🔴

For **each real (external) supplier you will actually sell**:

- ☐ 🔴 Enter **production** API credentials in admin → that module, and switch
  `dev_mode`/sandbox → **live**. A paid **sandbox** order takes the customer's money and
  never fulfils — do not advertise a service whose supplier is still in sandbox.
- ☐ 🔴 Place **one real booking** through to the supplier and confirm fulfilment:
  - eSIM (Airalo): real order places; QR/activation delivered on the invoice.
  - Cars / transfers / flights / stays / tours: real confirmation / PNR / voucher comes
    back.
- ☐ 🔴 Confirm the **auto-refund-on-issue-failure** path once live: if the supplier
  declines after payment, the customer is auto-refunded (designed behaviour for real
  suppliers; it was the source of several earlier bugs, so prove it once).
- 🟢 **Own-inventory services** (own flights, visa, own cars, own stays, bus, cruises,
  umrah, insurance plans) confirm on payment with no external supplier call — no supplier
  credential needed, but still run §9's one-transaction test for each.

> The exact sandbox/live state of each supplier changes as you configure them — check
> each module's `dev_mode` toggle in admin at deploy time rather than trusting any
> snapshot. (Historically airalo, mozio, cartrawler, kiwitaxi, iway, adivaha shipped in
> sandbox.)

---

## 5. Cron / scheduler — the lifecycle depends on it  🔴

Background jobs (unpaid-booking auto-cancel, held-seat release, FX refresh, reminders,
paid-but-unissued recovery) have **no internal ticker** — they must be driven by the
server scheduler. If nothing is scheduled, these silently do nothing (oversell risk,
stale FX, no reminders).

- ☐ 🔴 **Install the one-line cron** (the crontab is now a single central dispatcher —
  the old per-endpoint block is superseded):
  ```
  * * * * *   curl -s "https://<domain>/cron/run" > /dev/null 2>&1
  ```
  Each job self-throttles to its own cadence inside the registry, so pinging every minute
  does **not** run everything every minute. Full cPanel steps: CPANEL-DEPLOY-GUIDE §9.
  Registry internals and the per-job list: **`docs/CRON.md`**.
- ☐ 🟡 If you set `CRON_SECRET` in `.env`, append `?key=YOUR_CRON_SECRET` to the cron URL
  (secret-gated jobs won't run from `/cron/run` without it).
- 🔎 **Verify jobs run:** admin → **Reports → Cron Jobs** shows recent executions and
  lets you fire one manually. A page-load self-tick is a fallback on trafficked sites,
  but install the real cron anyway.

---

## 6. Currency / FX  🔴

FX drives every cross-currency price; a stale/invalid key **silently freezes** rates at
their last value (no error to the customer, but mispriced in secondary currencies).

- ☐ 🔴 Confirm a **valid** currency-API key in admin (stored in
  `settings.currency_api_key`, seeded from the `.env` `API_LAYER_KEY`). Trigger a refresh
  (the `update_currency_rates` job via `/cron/run`, or the admin control) and confirm
  rates updated.
- ☐ 🟡 Spot-check one product's price in NGN / USD / GBP / EUR after the first live
  refresh.

---

## 7. Notifications (email / WhatsApp / SMS)  🟡

Confirm the configured providers are **production** credentials, not test.

- ☐ 🟡 Admin → Settings: confirm the **active** email provider (SMTP / SendGrid / Mailgun
  / Postmark / etc.) sends a real test email.
- ☐ 🟡 WhatsApp: confirm it's connected and the webhook URL points at the **production**
  domain. Note the audited Green API behaviour — it **silently drops** messages to
  non-WhatsApp numbers while returning "success", so test with a real WhatsApp number,
  not a placeholder.
- ☐ 🟡 Send yourself one real booking-confirmation + one payment-receipt to confirm the
  templates render and every link points at the live domain.

---

## 8. Data & schema  🟡

- ☐ 🔴 Run the admin **Database Update** tool once after deploy (admin → Updates →
  Database). Schema changes ship via `install/db.sql` and are applied by this tool,
  **not** by the file updater — a known seam. (Full note: CPANEL-DEPLOY-GUIDE §8.)
- ☐ 🟡 Seed real inventory for own-inventory services you'll sell (bus routes + calendar,
  cruises, umrah departures, insurance plans). Production needs real data or the results
  pages are empty.
- ☐ 🟡 Confirm `countries` / `currencies` / `languages` are populated and every currency
  you advertise has `status=1`.

---

## 9. Final smoke test before announcing  🔴🔎

Do this as a real customer on the live domain, once everything above is green. This is
the proof, not the plan.

- ☐ 🔴 Book **one real paid order per active service**, each in its primary currency,
  through to confirmation + fulfilment (QR / PNR / voucher / policy as applicable).
- ☐ 🔴 **Refund one** of them from admin and confirm the money returns.
- ☐ 🔴 Leave one booking unpaid and confirm the relevant sweep **auto-cancels it** and
  **releases held inventory** within its grace window (proves §5 cron is live).
- ☐ 🔎 Open an invoice as a different (non-owner) session → expect **403 / redirect**
  (IDOR guard holding on the live domain).
- ☐ 🔎 Confirm a sensitive upload is not public: `curl -I
  https://<domain>/uploads/vault/<anything>` → **403** (passport/vault PII deny holding).
- ☐ 🟡 Load each service results page on phone / tablet / desktop widths in each
  advertised currency — prices render and the page doesn't scroll sideways.

---

## 10. Owner actions / business policy  🟡

- ☐ 🔴 **Rotate the ToursBMS `secretKey`** if ToursBMS is used. It was exposed in repo
  history and should be treated as compromised — regenerate it in the ToursBMS dashboard
  and update it in admin. (A third-party key can only be rotated by you.)
- ☐ 🟡 **Rotate any other secret** that ever lived in a dev `.env`, git history, or a
  screenshot (DB password, `JWT_SECRET`, gateway keys, AI keys) — see CPANEL-DEPLOY-GUIDE
  §11.
- ☐ 🟡 **Discount/promo margin floor.** Set a floor on any discount rule where you don't
  intend a loss-leader; without one, stacked promos can price below supplier cost.
- ☐ 🟡 Create the real admin account(s); remove or disable any test/demo logins.
- ☐ 🟡 Decide your `/updates` policy. It's public-by-design and now **fails closed**
  without `UPDATES_SECRET` (set in the cPanel guide). Only run updates deliberately — its
  trust rests on `phptravels.com` + GitHub + TLS.

---

### What is already done in code (so you don't re-check it)

- All customer booking flows: code-audited line-by-line and booked end-to-end across
  NGN/USD/GBP/EUR; verified defects fixed and pushed to `main`.
- Money math (pricing, tax, promos, refunds, installments, wallet), auth, IDOR, XSS,
  CSRF, webhook-signature verification, settlement idempotency — audited.
- Security hardening shipped 2026-12-01: webroot deny for secrets/dumps/logs
  (`4e29bac6`), `/updates` fail-closed (`57102f4d`), visa/vault PII behind guarded routes
  (`e2e4f68e`), email PII redacted from `error_log` (`4227aec4`); flight price-trust gaps
  and the 13 disabled-supplier search prices closed (`88c9ee64`, `591364a9`).

**The blockers between here and taking real money are: the cPanel guide's infra blockers,
then §2, §3, §4, §5, §6, §8, §9, and §10 (rotate key) above.**
