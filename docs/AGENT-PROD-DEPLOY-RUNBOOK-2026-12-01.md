# Agent Portal — Production Deploy Runbook (2026-12-01)

Closes **Gate A** (deploy + verify) and the executed half of **Gate B** (hide
rail/ferries). Owner runs the deploy + the SQL; this runbook makes each step
mechanical with explicit pass/fail checks. Nothing here needs judgement — if a
check fails, STOP and roll back.

> Target state after this runbook: all 8 agent fixes live on prod, verified with
> real money, and rail/ferries hidden until their supplier creds are configured.

---

## 0. Pre-flight (do NOT skip)

- [ ] **Full DB backup** (`mysqldump` the whole schema) + a file-tree snapshot of
      the prod web root. This is money code — a rollback must be possible.
- [ ] Note the current prod HEAD / last-installed update SHA so you can confirm the
      jump.
- [ ] Pick (or create) ONE real pilot agent account with a fundable wallet for the
      smoke test. Do NOT use a customer account.

---

## 1. Deploy the file fixes  (owner — `/updates.php`)

Open `https://<prod-host>/updates` and install pending commits **in order** up to
`9de0da82`. The updater only offers the oldest-pending commit next, so order is
enforced. The 8 agent fixes you are shipping:

| SHA | What |
|---|---|
| `fac7ce7a` | Invoice "Wallet Balance" reads the ledger (unblocks agent pay, all services) |
| `142adb83` | Cars search `/modules/` prefix (fixes "0 Cars") |
| `2268d401` | Umrah stamps agent attribution |
| `b018588c` | Rail customer-facing error sanitised |
| `47344689` | Gitignore E2E shims |
| `52a7028e` | Refund recognises all internal-wallet labels (money-loss) |
| `c9923a4d` | Change fare-drop refund + retry auto-refund labels (money-loss) |
| `8b22f761` | Change-balance overcharge fixed (charge only the delta) |

- [ ] All installed; `/updates` shows nothing pending up to `9de0da82`.

**Note:** `install/db.sql` was also updated (rail/ferries seeded `status='0'` for
fresh installs) — this does NOT alter an existing prod DB; step 3 handles prod.

---

## 2. Schema / DB update  (owner — admin Database Update tool)

The agent money fixes add **no new column** (the change `settled` flag lives inside
the existing `bookings.booking_data` JSON). Run the tool anyway to apply any other
pending schema; it is idempotent.

- [ ] Admin → Updates → Database Update → Apply. No errors.

---

## 3. Hide rail + ferries on PROD  (owner — one SQL, Gate B)

A seed change does not touch an existing DB, so flip the two modules manually. This
removes them from BOTH the agent Booking Centre and the public site nav (the module
list is filtered on `status='1' AND active='1'`).

```sql
UPDATE modules SET status='0' WHERE name IN ('train','kikoto');
```

- [ ] Ran. Verify:
```sql
SELECT id, name, type, status FROM modules WHERE name IN ('train','kikoto');
-- expect status = 0 for both
```
- [ ] If the module cache is warm, wait ~60s (or clear app cache) before UI checks.
- [ ] Agent Booking Centre no longer shows Rail or Ferries; all other services do.

**Reverse later (when creds arrive):** set the real creds in admin module-edit, then
`UPDATE modules SET status='1' WHERE name='train';` (and/or `'kikoto'`).

---

## 4. Production smoke test  (owner — the GO/NO-GO gate)

Run as the pilot agent. After each action, run the SQL to confirm the money moved
correctly. **Any mismatch = NO-GO, roll back.** Replace `@A` with the agent's
`user_id` and `@INV` with the booking invoice_id as you go.

### 4.1 Wallet funds + read
- [ ] Fund the agent wallet (admin credit or the normal top-up), note the balance.
- [ ] On an invoice page, select "Wallet Balance" → the card shows the REAL balance
      and the **Make Payment button is enabled** (this is the `fac7ce7a` fix).

### 4.2 Book + pay (exact single debit)
- [ ] Book one own-inventory service (bus or stays) → pay from wallet → booking
      shows `paid` / `confirmed`.
```sql
-- confirm paid + attributed + exactly ONE wallet debit of the price
SELECT invoice_id, payment_status, booking_status, payment_gateway, agency_id,
       booking_channel, price_markup
  FROM bookings WHERE invoice_id='@INV';
-- payment_status=paid, agency_id=@A, booking_channel='agent'

SELECT direction, amount, idempotency_key
  FROM money_transactions
 WHERE invoice_id='@INV' AND method='wallet';
-- expect exactly ONE debit = price_markup, key AGT-BOOK-@INV-<service>
```
- [ ] Wallet balance dropped by exactly the price.

### 4.3 Cars search returns results (142adb83)
- [ ] Agent cars search for a route with published inventory returns ≥1 car
      (not "0 Cars found").

### 4.4 Umrah attribution (2268d401)
- [ ] An agent umrah booking appears in `/agent/bookings` and:
```sql
SELECT agency_id, booking_channel FROM bookings WHERE module='umrah'
 ORDER BY id DESC LIMIT 1;  -- agency_id=@A, booking_channel='agent'
```

### 4.5 Refund returns the money (52a7028e)
- [ ] Refund the §4.2 booking → wallet goes back UP by the full amount.
```sql
SELECT direction, amount FROM money_transactions
 WHERE invoice_id='@INV' AND reason='refund' AND method='wallet';
-- a credit = the price; booking refund_status='refunded'
```

### 4.6 Change-balance charges only the delta (8b22f761)
- [ ] On a fresh paid booking, apply a `+` fare change, then pay the balance.
```sql
SELECT direction, amount, idempotency_key FROM money_transactions
 WHERE invoice_id='@INV2' AND method='wallet';
-- two debits: the original price, AND a SEPARATE debit = the change delta only
-- (key AGT-BOOK-@INV2-<svc>-AGTCHG-@INV2-1). NOT a second full-price debit.
```
- [ ] Wallet dropped by exactly the delta (e.g. +3,000 change → −3,000), not the
      full new total.
- [ ] Pay again → no-op, wallet unchanged (idempotent).

### 4.7 Cross-agency isolation spot-check (optional but recommended)
- [ ] With a SECOND agent, attempt to open `/agent/booking/@INV/pay` for the first
      agent's booking → bounced, no data shown. (Full attack was proven in dev;
      this is a prod sanity check.)

---

## 5. Sign-off

- [ ] All §4 checks green → the agent money path is verified **on production**.
- [ ] Record who ran it + the date on the go-live checklist.
- [ ] Proceed to the **staged pilot** (a few trusted agencies, wallet caps, watch
      `money_transactions` for a week) — NOT a big-bang launch. See the go-live
      checklist Gates D/E for the fast-follows.

---

## Rollback

If any §4 check fails:
1. `UPDATE modules SET status='0' WHERE name IN ('train','kikoto');` stays (harmless).
2. Restore the file tree + DB from the §0 backup.
3. Capture the failing booking's `invoice_id` and its `money_transactions` rows
   before rolling back so the defect can be reproduced in dev.
```
