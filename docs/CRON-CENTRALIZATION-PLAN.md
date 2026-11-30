# Cron Centralization Plan

**Goal:** one job registry, one dispatcher, one `/cron/run` endpoint (+ the existing
page-load self-tick), plus an admin dashboard — replacing ~25 separately-scheduled
cron endpoints with a single scheduler.

## Ground truth (from the 3-agent audit, 2026-11-30)

- **~25 jobs / ~32 functions.** Not 50-100 (the feel comes from jobs with multiple
  sub-sweeps — umrah alone has 4).
- **Every sweep is idempotent** (claim-before-send, state-guards, unique keys,
  attempt counters). Auditor found **zero** non-idempotent jobs → all safe to
  share-dispatch.
- Existing dispatcher `notify_heartbeat_tick()` already drives 6 jobs on page load,
  throttled 1/min (`settings.heartbeat_last_at`), per-job intervals in
  `cron_heartbeat` table. Extending it = add rows to a list.
- **6 jobs have logic trapped inline in their route** (no callable fn): abandoned
  booking, adivaha-reconcile, tiqwa-complete, refund-retry, send-credits-reminders,
  bm-stranded-issue. Must be extracted to `fn($db)` wrappers before centralizing.

## Design

### A. `app/lib/cron_registry.php` — THE registry (single source of truth)
`cron_registry()` returns an ordered array; each entry:
```
[ 'key'=>'flight_reminders', 'interval'=>600, 'lib'=>'/lib/flight_reminders.php',
  'run'=>'flight_reminders_sweep', 'enabled'=>true, 'label'=>'Flight reminders',
  'secret'=>false ]
```
- `run` is a function NAME (called as `fn($db)`) OR a `callable` (for campaigns'
  select-and-loop special case and the extracted-inline jobs).
- `enabled=false` for the 3 optional PMS jobs (notify-tick/workflow-tick/webhooks).
- `secret=true` for credits reminders (still require CRON_SECRET even via /cron/run).

### B. `cron_dispatch($db, $opts)` — the shared runner
Loops the registry, honors per-job `cron_heartbeat` interval (reuse
`notify_heartbeat_job_due`), lazy-loads lib, calls `run`, per-job try/catch, returns
a per-job result summary `[key=>['ran'=>bool,'skipped'=>reason,'ms'=>int]]`.
`notify_heartbeat_tick()` becomes a thin wrapper: claim global slot → `cron_dispatch`.

### C. `GET /cron/run` — the one endpoint
Calls `cron_dispatch($db, ['force_slot'=>true])` (skip the 1/min page-load throttle;
per-job intervals still apply). Returns JSON summary. Crontab collapses to:
```
* * * * * curl -s "https://DOMAIN/cron/run" >/dev/null 2>&1
```

### D. Extract the 6 inline jobs
Each existing route's inline body → a `*_sweep($db)` in a lib file; the route then
just calls it (keeps the old endpoint working = backward compatible). No behavior
change — pure move.

### E. Admin dashboard — `/admin/reports/cron` (reuse reports:view gate)
Table: every job | interval | last_run (cron_heartbeat) | due? | enabled | [Run now].
"Run now" POSTs `/admin/reports/cron/run/{key}` (ADMIN_AUTH + CSRF) → runs one job.

### F. Backward compatibility
All existing `/cron/*` endpoints stay (call their extracted fn). Existing crontab or
uptime pingers keep working. New single line is additive.

## Build order (each step verified before commit)
1. Registry file + `cron_dispatch`; rewire `notify_heartbeat_tick` to use it. Verify
   existing 6 jobs still run (parity).
2. Add the already-callable jobs to the registry (referral, supplier earnings,
   support nudge, currency, airalo, umrah holds, gia_travel, price alerts, webhooks,
   notify/workflow tick). Verify each is due-checked + runs.
3. Extract the 6 inline jobs → functions; register them. Verify each runs unchanged.
4. `/cron/run` endpoint. Verify it runs all due jobs.
5. Admin dashboard + run-now. Verify over the stack.
6. Regenerate docs/CRON.md from the registry (single crontab line).

## Safety
- Money-path jobs idempotent (audit) → safe shared-dispatch.
- Secret-gated jobs keep CRON_SECRET.
- Optional PMS jobs `enabled=false`.
- Per-job interval guard prevents double-run even if both /cron/run AND page-ticks fire.
