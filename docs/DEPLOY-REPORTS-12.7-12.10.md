# Deploy instruction — fixes for Reports 12.7, 12.9, 12.10

**Date prepared:** 2026-12-10 · **Last updated:** 2026-12-12 (now 15 commits — + front-desk earnings fix)
**Who runs this:** whoever operates the production/Infinity server (deploy is owner-handled).

---

## Why this document exists

Reports 12.7, 12.9 and 12.10 all re-report issues that are **already fixed in the
code and pushed to `main` on GitHub** — but the fixes have **not been installed on
the running server** yet. The server is still running the pre-fix code, so the
same bugs keep appearing in testing.

Confirmed from the updater's own ledger (`app/updates.json`): the last commit
installed on the server is `002a2fd3`. The fix commits below come **after** it and
are not installed.

**Until these are deployed, re-testing on Infinity Hotel will keep showing the old
behaviour.** This is not a code problem — it is a deploy step that hasn't been run.
Every fix has been verified end-to-end in a real browser on a server that HAS the
code; the only thing missing is installing it where you test.

---

## What needs to be installed (15 commits, in this exact order)

The updater installs the **oldest pending commit first**, one at a time, and will
not let you skip or reorder — so you simply click Install once per commit, in the
order they appear. All fifteen are listed below for completeness (the doc-only and
internal-test ones are harmless and just install in sequence).

| # | Commit  | What it is |
|---|---------|-----------|
| 1 | `26ca24c0` | **Report 12.7** — own-inventory rooms no longer get a silent 3% markup by default (supplier's listed rate = guest's charge). |
| 2 | `25171cab` | **Report 12.9** — (a) inclusive-tax exemption now actually lowers the bill; (b) group booking now applies tax exemption; (c) group invoice shows per-member bills instead of "No folio items". |
| 3 | `944ddbcb` | **Report 12.9 follow-up** — group invoice room-block shows the real count ("2 (2 booked)") instead of "0". |
| 4 | `bcd6986b` | *(Internal flight-booking test harness — not a fix. Harmless; installs in sequence. No action.)* |
| 5 | `044b6928` | **Report 12.10** — group create screen shows tax + a "Customer is tax exempt" badge; the badge now recognises customers exempted via the **Tax-screen exemption list**, not just the per-customer flag (affected single booking too). |
| 6 | `f6d12ac8` | **Report 12.10** — group tax exemption now **follows the group payer/organiser**: a tax-exempt organiser exempts the whole group; a normal organiser's group is still charged. |
| 7 | `68e77235` | *(Docs only — this deploy instruction. Harmless.)* |
| 8 | `12e1bd9c` | **Updates-page usability** — a **search box** (find any update by name/author/commit id) + the **Installed tab sorted newest-first**. |
| 9 | `eca803fd` | **Report 12.10** — the **WEBSITE** booking path now applies tax exemption too (it never did) — inclusive AND exclusive — matching front desk and group. |
| 10 | `e3c2d97b` | *(Docs only. Harmless.)* |
| 11 | `0765297e` | *(Docs only. Harmless.)* |
| 12 | `1bc85dde` | **Owner feature — one room per guest.** A guest can only be checked into one room at a time; a second check-in is refused (naming the room they're in). The payer/customer can still hold many rooms. |
| 13 | `b8d9bb9f` | **Owner feature — referee commissions.** Register referees, attach one to a booking, and they earn a fixed or % commission on checkout; settle it via a referee statement. New screen under Finance → **Referees**. |
| 14 | `c95f7aaa` | *(Docs only — this deploy instruction. Harmless.)* |
| 15 | `642eea79` | **Money-visibility fix (full-hotel audit).** Front-desk cash/manual bookings now record a supplier earning on checkout — before, desk-paid revenue never appeared in the supplier's earnings/payouts (accrual only fired on online + website bookings). |

> After #15 shows installed, everything — the reports, the two owner features, and
> the front-desk earnings fix — is live.

---

## How to deploy (standard `/updates.php` flow)

1. Open **`https://<your-domain>/updates`** on the production server.
   (This is the standalone updater. It pulls the official commits from GitHub.)
2. You will see the pending commits listed **oldest-first**. The first one pending
   should be **`26ca24c0`** ("Own-inventory markup: default to ZERO…").
3. Click **Install** on it. Wait for it to complete.
4. The next pending commit becomes installable. Click **Install**.
5. Repeat until all fifteen (through `642eea79`) show as installed.

> The updater only lets you install the **next** pending commit in order, so you
> cannot skip or reorder — just install fifteen times, top to bottom.

---

## Do I need to run the "Database Update" admin tool?

**No.** None of these commits needs the admin DB tool. The tax/markup columns were
added by earlier commits already deployed (`72d499d6`, `f988a564`). The referee
feature (#13) adds its own three tables (`supplier_referees`, `supplier_referee_bookings`,
`supplier_referee_statements`) — but it **self-heals**: the tables are created
automatically on the first page load after install (an idempotent `CREATE TABLE IF
NOT EXISTS` wired into `config.php`), so there is still **nothing to run manually**.

---

## After deploying — re-test these on Infinity Hotel

Each of these was verified working against a server that **has** the fix
(local Apache, through the real UI). They should now behave the same on Infinity:

1. **Group booking, exempt ORGANISER (the 12.10 complaint).**
   - Set a tax profile (exclusive OR inclusive).
   - Add a customer to the **Tax screen's exemption list** (or flag them exempt).
   - Create a **group** booking and pick that customer as the group's
     **payer / organiser**; book a member (the guest can be anyone).
   - **Expect:** on the create screen you now see a **"Customer is tax exempt"**
     badge and a line saying taxes are added by your pricing rules.
   - **Expect:** the booked member's tax is **0**; for inclusive tax the total
     drops to the net (e.g. 54,000 incl 7.5% → **50,232.56**), not the gross —
     **even if the guest is a different, non-exempt person**, because exemption now
     follows the group's payer.
   - A group whose **payer is NOT exempt** still pays full tax (not blanket).

2. **Inclusive tax exemption on a single/front-desk booking.**
   - Exempt customer, inclusive profile → the **bill total drops to the net**
     (not just a zeroed tax line with an unchanged total).

3. **The exempt badge recognises a registry exemption (single AND group).**
   - Exempt a customer via the **Tax screen's exemption list** (not the per-customer
     flag). Pick them on the booking/group screen.
   - **Expect:** the **"tax exempt"** badge lights up. (Before, it only lit for the
     per-customer flag, so a registry-exempt customer looked un-exempt.)

4. **Group invoice.**
   - Open the group invoice after booking/marking paid.
   - **Expect:** one **line per booked member** with a Paid/Unpaid badge, correct
     Charges/Payments/Balance — not "No folio items" / 0.00.
   - Room block shows **"N (M booked)"**, not "0".

5. **Own-inventory room charge (12.7).**
   - Book a room at the front desk with taxes off and no custom markup.
   - **Expect:** the charge equals the listed rate — **no unexplained +3%**.

6. **One room per guest (owner feature, #12).**
   - Check a guest into room A, then try to check the SAME guest into room B.
   - **Expect:** refused, naming room A ("already checked into another room…").
     Check them out of A and B then succeeds. A different guest is unaffected, and
     the payer/customer can still hold many rooms.

7. **Referee commissions (owner feature, #13).**
   - Under **Finance → Referees**, register a referee (e.g. 10% or a flat amount).
   - On a front-desk reservation, pick that referee; book and check the guest out.
   - **Expect:** the referee's commission (e.g. 10% of the room) appears as *earned*
     on the Referees screen; **Statement** → **Mark paid** settles it.

8. **Front-desk revenue shows in earnings (#15).**
   - Take a walk-in booking at the front desk, collect payment (cash/transfer),
     check the guest in, then check them out.
   - **Expect:** that booking's revenue now appears in the supplier's earnings /
     payouts. (Before this fix, only online + website bookings did; desk-paid
     revenue was invisible.)

If any of these still fails **after** all fifteen commits (through `642eea79`) show
installed in the updater, that is a genuine environment-specific issue to
investigate further. Based on the code and real-browser UI verification on a server
that has the fix, they should pass.

---

## One-line summary for the owner

> The fixes for Reports 12.7 / 12.9 / 12.10 — plus two new owner features (one room
> per guest, and referee commissions) — are done and on GitHub, but the **server
> hasn't pulled them in yet**. Run `/updates` and install the **13 pending commits
> in order** (26ca24c0 → 25171cab → 944ddbcb → bcd6986b → 044b6928 → f6d12ac8 →
> 68e77235 → 12e1bd9c → eca803fd → e3c2d97b → 0765297e → 1bc85dde → b8d9bb9f → c95f7aaa → 642eea79),
> **no database tool needed** (the referee tables self-create on first load), then
> re-test. The bugs keep reappearing only because the server is still on the old code.

---

## Support + GIA security hardening (separate batch — audit 2026-12-15)

These five fixes came out of a full file-by-file audit of the admin **Support** and
**GIA** modules. They are **PHP logic only — no database changes.** Deploy them the
same way (`/updates`, install in order). After installing, read the **⚠️ operator
action** below — one of them changes how cron endpoints must be called.

| Fix | What it does |
|---|---|
| Unauthenticated nudge cron | `GET /support_shift_nudge` (which WhatsApps staff) now requires the cron secret when one is configured — previously any anonymous caller could trigger it. |
| Cron-secret gate repaired (platform-wide) | The shared cron gate only read `getenv('CRON_SECRET')`, but the app never puts `.env` into the process environment — so the gate was **silently open on every cron** even with a secret set. It now also reads `CRON_SECRET` from `.env` directly. |
| Email no longer logged in the clear | Support-ticket notification logs now mask the customer email (`c***r@e***e.com`) instead of writing it in full to `error_log`. |
| GIA CSRF now fails closed | The GIA chat/payment endpoints skipped CSRF entirely if the guard class wasn't loaded; they now **deny** in that case. No effect in normal operation (the guard is always loaded) — it removes a fail-open edge on a money-capable endpoint. |
| Attachments no longer silently dropped | If a support-ticket attachment fails to save, the create/reply now returns an error instead of creating the ticket and reporting success with the file missing. |

> ### ⚠️ OPERATOR ACTION REQUIRED — cron secret
> Your `.env` **already contains a `CRON_SECRET`.** Before this batch, the cron gate
> never actually read it, so your scheduled cron URLs worked without presenting it.
> **After this batch, every cron endpoint that uses the shared gate is LOCKED** and
> will return **403** unless the request presents the secret. You must update your
> cron scheduler (crontab / cPanel cron / uptime pinger) to pass it, as either:
> - a query param: `…/support_shift_nudge?key=<CRON_SECRET>`, **or**
> - a header: `X-Cron-Secret: <CRON_SECRET>`
>
> The `<CRON_SECRET>` value is the one already in your `.env`. This affects **all**
> cron endpoints sharing the gate (credits reminders, the central `/cron/run`
> dispatcher, the shift nudge, etc.), not just the support one. If you would rather
> keep crons open for now, remove `CRON_SECRET` from `.env` — the gate then fails
> open by design so nothing breaks (but the endpoints are then unauthenticated again).

---

## Unified Care CRM (new — built 2026-12-15, 7 commits A–F)

A single **Care CRM** (admin sidebar → "Care CRM") now replaces the old split
**GIA Assistant** + **Support** menus. It unifies every customer conversation
(web/WhatsApp/Telegram/Messenger + a new shared **email** inbox), adds **Case IDs**
with full who-handled-what / who-resolved-when tracking, and reuses the existing
desk/tickets/campaigns/GIA engines. PHP logic + new tables only — **no manual DB
tool needed** (the tables self-heal on first page load via `APP_SCHEMA_ENSURE_VERSION`
26). Install the 7 `CRM Phase A…F` commits via `/updates` in order like the rest.

**What's live after deploy:** Overview, unified Inbox (all channels), Case records
(open/resolve + staff trail), Tickets, Contacts, Campaigns/Conversion, and the GIA
controls — all under one menu. Existing role grants keep working automatically
(the `crm_*` permissions alias to the old `support_*`/`gia` grants); **GIA controls
stay Admin-only** by design.

> ### ⚠️ OPERATOR ACTION — add your shared mailbox(es) to turn on email
> Add each shared mailbox once: **Care CRM → Email → Shared mailboxes**, enter the
> address + the **one username & password** (the full email address is the username;
> the same login is used for both IMAP receive and SMTP send). Click **Test
> connection** to confirm, pick which team/role it routes to and who's notified, and
> save. A cron (`crm_mailbox_poll`, every ~2 min — presents the same `CRON_SECRET` as
> the other crons) then imports new mail, threads it to a Case, and WhatsApps online
> agents. Until a mailbox is added, the email inbox is simply empty — nothing errors.
>
> **Real mail-server settings (goglobia.com — verified against the live server):**
>
> | Field | Value |
> |---|---|
> | IMAP host (receive) | `imap.goglobia.com` |
> | IMAP port | `993` (SSL) |
> | SMTP host (send) | `smtp.goglobia.com` |
> | SMTP port | `465` (SSL) |
> | Username | the full email address (e.g. `support@goglobia.com`) |
> | Password | that mailbox's password |
>
> The shared mailboxes to add: `hello@`, `hi@`, `reservation@`, `sales@`,
> `reservations@`, `careers@`, `internships@`, `support@` (all `@goglobia.com`).
>
> **Status — verified end-to-end (2026-12-15):** receive + send were both tested
> against the live `goglobia.com` server. 7 of the 8 mailboxes logged in and imported
> real mail into Cases; a real reply was sent `support@ → hi@` and confirmed delivered.
> Two notes for go-live:
> 1. **`reservation@goglobia.com` failed to authenticate** during testing — a wrong/
>    mistyped password (the server returned `AUTHENTICATIONFAILED`, so it's a
>    credential issue, not a code one). Use the correct password when you add it.
> 2. **TLS cert note:** the mail server's Sectigo cert couldn't be verified by a host
>    with a stale CA bundle, so the engine falls back to connecting without cert
>    validation *only* when it hits a cert-chain error (it validates normally
>    otherwise). The Test-connection result flags this. For the strongest security,
>    update the server's CA bundle so the cert validates — then the fallback never
>    triggers.
