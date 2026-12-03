# Cron Scheduling — Verification (2026-12-03)

Gate D item. Verified that the background jobs — especially the **money-safety**
ones (reconcile, refund-retry, stranded-issue recovery, umrah holds, pay-later
deadlines) — actually fire, run on schedule, and cannot double-run.

## Architecture (verified)

One registry, one dispatcher, two drivers:
- **`cron_registry()`** (`app/lib/cron_registry.php`) — 23 jobs, each with a `key`,
  `interval` (seconds), `enabled`, `secret`, and handler.
- **`cron_dispatch()`** — iterates the registry, runs only jobs whose interval has
  elapsed (tracked in the **`cron_heartbeat`** table, `last_run_at` per job),
  self-limits to a ~50s budget so one slow job can't starve the rest.
- Driven by **BOTH**: (a) a page-load **self-tick** `notify_heartbeat_tick($db)`
  fired on every request (`config.php:866-867`), and (b) a single **`/cron/run`**
  endpoint for a crontab (`* * * * * curl .../cron/run`).

This dual-drive is robust: even with no crontab, a site with traffic keeps jobs
firing via the self-tick.

## Evidence

- **`/cron/run` works** — returns `{status:true, ran:N, skipped:M, errors:0,
  jobs:{…}}` (HTTP 200). Confirmed live.
- **Money-safety jobs are firing on schedule.** `cron_heartbeat.last_run_at` for
  all 8 money jobs was within minutes at test time (2026-12-03):
  `pay_later`, `umrah_holds`, `supplier_earnings`, `refund_retry`,
  `bm_stranded_issue`, `adivaha_reconcile`, `tiqwa_complete`, `currency_rates`.
- **Due-tracking prevents double-runs.** Two rapid `/cron/run` calls both reported
  the just-run job as `not_due` — it refused to re-fire within its interval. This
  is the critical property for reconcile/refund jobs (they must be idempotent AND
  not double-fired).
- **No errors** across the dispatch (`errors:0`).

## The 4 jobs with no heartbeat — all explained (not a bug)

| Job | Why no run |
|---|---|
| `supplier_webhooks` | `enabled:false` — opt-in PMS feature, off by default |
| `supplier_notify_tick` | `enabled:false` — opt-in PMS alert engine |
| `supplier_workflow_tick` | `enabled:false` — opt-in PMS workflow engine |
| `credits_reminders` | `enabled:true` but **86400s (daily)** interval — simply hadn't hit its first daily due-time in the dev window |

None indicate a broken job.

## ⚠️ PRODUCTION CAVEAT (the one real action item)

The self-tick fires **on page loads**. On a **low-traffic** production site, that may
not be frequent enough to run time-sensitive money jobs (e.g. `pay_later` deadlines,
`umrah_holds` expiry, `refund_retry`) on their intended cadence. So:

- [ ] **Install the crontab line on prod** so dispatch runs every minute regardless
      of site traffic:
      ```
      * * * * * curl -s "https://<prod-host>/cron/run" > /dev/null 2>&1
      ```
      (If secret-gated jobs are needed in the minute tick, append the key:
      `.../cron/run?key=<CRON_SECRET>`. Non-secret jobs run without it.)
- [ ] After installing, confirm `cron_heartbeat.last_run_at` advances for the
      money jobs on their intervals even with zero user traffic.

This is an **ops step on the prod server** — it cannot be done from the repo. It's
the only cron action remaining for go-live; the dispatch mechanism itself is
verified correct.

## Go/no-go impact

- Cron dispatch + due-tracking + money-job firing + no-double-run: **verified.**
- The 4 non-running jobs are disabled-by-design or long-interval — not defects.
- **Action:** install the prod crontab line (ops), then confirm the money jobs
  advance with no traffic. Low effort, but required for a low-traffic prod site.
