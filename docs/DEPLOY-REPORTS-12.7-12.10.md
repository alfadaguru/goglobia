# Deploy instruction — fixes for Reports 12.7, 12.9, 12.10

**Date prepared:** 2026-12-10 · **Last updated:** 2026-12-10 (added the two 12.10 commits)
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

## What needs to be installed (8 commits, in this exact order)

The updater installs the **oldest pending commit first**, one at a time, and will
not let you skip or reorder — so you simply click Install once per commit, in the
order they appear. All eight are listed below for completeness.

| # | Commit  | What it fixes |
|---|---------|---------------|
| 1 | `26ca24c0` | **Report 12.7** — own-inventory rooms no longer get a silent 3% markup by default (supplier's listed rate = guest's charge). |
| 2 | `25171cab` | **Report 12.9** — (a) inclusive-tax exemption now actually lowers the bill; (b) group booking now applies tax exemption; (c) group invoice shows per-member bills instead of "No folio items". |
| 3 | `944ddbcb` | **Report 12.9 follow-up** — group invoice room-block shows the real count ("2 (2 booked)") instead of "0". |
| 4 | `bcd6986b` | *(Not a fix — an internal flight-booking test harness from another change. Harmless; it installs in sequence because the updater is strictly in-order. No action, nothing to test.)* |
| 5 | `044b6928` | **Report 12.10** — the group create screen now shows tax ("Taxes & markup are added by your pricing rules") + a "Customer is tax exempt" badge; and the exempt badge now recognises customers exempted via the **Tax-screen exemption list** (the registry), not just the per-customer flag (this affected single booking too). |
| 6 | `f6d12ac8` | **Report 12.10** — group tax exemption now **follows the group payer/organiser**: a tax-exempt organiser makes the whole group's rooms exempt, regardless of each guest. A normal organiser's group is still charged. |
| 7 | `12e1bd9c` | **Updates page usability** — adds a **search box** (find any update by name/author/commit id) and sorts the **Installed tab newest-first**, so you can quickly confirm whether a specific fix is installed or still pending. |
| 8 | `eca803fd` | **Report 12.10 — the WEBSITE booking gap.** The public customer-site stays booking never applied tax exemption at all (it ignored the customer). Now an exempt customer booking on the website is exempted too — **inclusive AND exclusive** — matching front-desk and group. |

> After #8 shows installed, the tax/exemption work for 12.7 → 12.10 is fully live on
> **all three booking surfaces** (front desk, group, and the public website).

---

## How to deploy (standard `/updates.php` flow)

1. Open **`https://<your-domain>/updates`** on the production server.
   (This is the standalone updater. It pulls the official commits from GitHub.)
2. You will see the pending commits listed **oldest-first**. The first one pending
   should be **`26ca24c0`** ("Own-inventory markup: default to ZERO…").
3. Click **Install** on it. Wait for it to complete.
4. The next pending commit becomes installable. Click **Install**.
5. Repeat until all eight (through `eca803fd`) show as installed.

> The updater only lets you install the **next** pending commit in order, so you
> cannot skip or reorder — just install eight times, top to bottom.

---

## Do I need to run the "Database Update" admin tool?

**No.** All eight commits are **PHP logic only — no new database columns.** The schema
columns they rely on (`stays.own_inventory_markup_pct` and the tax columns) were
added by earlier commits that are **already deployed** (`72d499d6`, `f988a564`), so
the database is already in the right shape. Nothing to migrate. (Verified: none of
these commits touch `config.php` or `install/db.sql`.)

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

6. **WEBSITE booking, exempt customer (new — commit `eca803fd`).**
   - On the public customer site, book a room as a customer whose phone/email is
     in the exemption list, under an inclusive OR exclusive tax profile.
   - **Expect:** the tax is **0**; for inclusive the total is the net
     (54,000 incl 7.5% → **50,232.56**); for exclusive the total is the listed
     rate (**54,000**, no tax added). A non-exempt customer still pays full tax.
   - (Before this commit the website path ignored exemption entirely.)

If any of these still fails **after** all eight commits (through `eca803fd`) show
installed in the updater, that is a genuine environment-specific issue to
investigate further. Based on the code and real-browser UI verification on a server
that has the fix, they should pass.

---

## One-line summary for the owner

> The fixes for Reports 12.7, 12.9 and 12.10 are done and on GitHub, but the
> **server hasn't pulled them in yet**. Run `/updates` and install the eight pending
> commits in order (26ca24c0 → 25171cab → 944ddbcb → bcd6986b → 044b6928 →
> f6d12ac8 → 12e1bd9c → eca803fd), **no database tool needed**, then re-test. The
> bugs keep reappearing only because the server is still on the old code.
