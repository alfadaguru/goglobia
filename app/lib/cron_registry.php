<?php
/**
 * ============================================================================
 * cron_registry.php — THE single source of truth for every background job.
 * ============================================================================
 * One list. One dispatcher (cron_dispatch). Driven by BOTH the page-load
 * self-tick (notify_heartbeat_tick) AND a single /cron/run endpoint, so the
 * whole crontab collapses to one line:
 *     * * * * * curl -s "https://DOMAIN/cron/run" > /dev/null 2>&1
 *
 * Each job still runs only on its OWN interval (tracked per-key in the
 * cron_heartbeat table via notify_heartbeat_job_due), so hitting /cron/run every
 * minute does NOT run everything every minute.
 *
 * Every registered sweep was verified IDEMPOTENT in the 2026-11-30 audit
 * (claim-before-send / state-guards / unique keys / attempt counters), so it is
 * safe to call repeatedly and from a shared dispatcher.
 *
 * Registry entry fields:
 *   key      unique string (PRIMARY KEY in cron_heartbeat)
 *   label    human name for the admin dashboard
 *   interval seconds between runs (mirrors docs/CRON.md)
 *   lib      path (relative to app/) to require before calling — '' if already loaded
 *   run      a function NAME called as fn($db), OR a callable(($db)) for multi-sweep
 *            jobs / the campaign select-and-loop special case
 *   enabled  false => listed but not auto-run (the 3 optional PMS engines)
 *   secret   true  => requires CRON_SECRET even when driven via /cron/run
 *   legacy   the original standalone endpoint (for docs / backward-compat note)
 */

if (!function_exists('cron_registry')) {
    /**
     * Return the ordered registry of all background jobs.
     * @return array<int,array<string,mixed>>
     */
    function cron_registry(): array
    {
        return [
            // ---- notifications / customer comms ----
            ['key' => 'gia_payments', 'label' => 'GIA payment chase/expire', 'interval' => 60,
             'lib' => '/lib/ai/gia_booking_payment.php', 'run' => 'gia_bp_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/gia_payments_sweep'],

            ['key' => 'flight_reminders', 'label' => 'Flight reminders (pre/post)', 'interval' => 600,
             'lib' => '/lib/flight_reminders.php', 'run' => 'flight_reminders_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/cron/flight-reminders'],

            ['key' => 'gia_travel_reminders', 'label' => 'GIA chat flight reminders', 'interval' => 900,
             'lib' => '/lib/ai/gia_travel_reminders.php', 'run' => 'App\\lib\\ai\\gia_travel_reminders_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/gia_travel_sweep'],

            ['key' => 'service_comms', 'label' => 'Service pre/post comms', 'interval' => 1200,
             'lib' => '/lib/service_comms.php', 'run' => 'service_comms_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/cron/service-comms'],

            ['key' => 'pay_later', 'label' => 'Pay-Later reminders + deadlines', 'interval' => 300,
             'lib' => '/lib/paylater.php', 'run' => 'pay_later_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/pay_later_sweep'],

            ['key' => 'gia_nurture', 'label' => 'GIA lead nurture', 'interval' => 3600,
             'lib' => '/lib/ai/gia_notify.php', 'run' => 'App\\lib\\ai\\gia_nurture_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/gia_nurture_sweep'],

            ['key' => 'support_shift_nudge', 'label' => 'Support shift nudge', 'interval' => 900,
             'lib' => '/lib/support/shifts.php', 'run' => 'support_shift_nudge_due',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/support_shift_nudge'],

            ['key' => 'crm_mailbox_poll', 'label' => 'CRM shared-mailbox IMAP poll', 'interval' => 120,
             'lib' => '/lib/crm/mailbox.php', 'run' => 'crm_mailbox_poll_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/crm_mailbox_poll'],

            ['key' => 'ticket_sla', 'label' => 'Ticket SLA breach sweep', 'interval' => 600,
             'lib' => '/lib/support/tickets_ext.php', 'run' => 'support_ticket_sla_sweep',
             'enabled' => true, 'secret' => false, 'legacy' => '/ticket_sla_sweep'],

            // ---- email campaigns (select-and-loop special case) ----
            ['key' => 'campaigns', 'label' => 'Email campaign dispatch', 'interval' => 300,
             'lib' => '/lib/campaigns.php', 'run' => 'cron_run_campaigns',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/cron/campaigns/dispatch'],

            // ---- inventory holds / expiry ----
            ['key' => 'umrah_holds', 'label' => 'Umrah holds + expiry + installments', 'interval' => 300,
             'lib' => '/lib/umrah/services.php', 'run' => 'cron_run_umrah_holds',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/umrah_expire_holds'],

            ['key' => 'abandoned_bookings', 'label' => 'Abandoned booking expiry', 'interval' => 1800,
             'lib' => '/lib/cron_jobs.php', 'run' => 'abandoned_booking_sweep',
             'enabled' => true, 'secret' => false, 'legacy' => '/abandoned_booking_sweep'],

            // ---- money path ----
            ['key' => 'supplier_earnings', 'label' => 'Supplier earnings release', 'interval' => 900,
             'lib' => '/lib/supplier_settlement_ext.php', 'run' => 'cron_run_supplier_earnings',
             'enabled' => true, 'secret' => false, 'legacy' => '/supplier_release_earnings'],

            ['key' => 'referral_release', 'label' => 'Referral reward release', 'interval' => 3600,
             'lib' => '/lib/referrals.php', 'run' => 'referral_release_sweep',
             'enabled' => true, 'secret' => false, 'legacy' => '/referral_release_sweep'],

            ['key' => 'refund_retry', 'label' => 'Refund retry', 'interval' => 1200,
             'lib' => '/lib/cron_jobs.php', 'run' => 'refund_retry_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/refund_retry_sweep'],

            // ---- supplier booking reconciliation (money-path backstops) ----
            ['key' => 'bm_stranded_issue', 'label' => 'BM stranded-issue recovery', 'interval' => 600,
             'lib' => '/lib/cron_jobs.php', 'run' => 'bm_stranded_issue_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/cron/bm-stranded-issue'],

            ['key' => 'adivaha_reconcile', 'label' => 'Adivaha reconciliation', 'interval' => 600,
             'lib' => '/lib/cron_jobs.php', 'run' => 'adivaha_reconcile_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/cron/adivaha-reconcile'],

            ['key' => 'tiqwa_complete', 'label' => 'Tiqwa completion', 'interval' => 600,
             'lib' => '/lib/cron_jobs.php', 'run' => 'tiqwa_complete_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/cron/tiqwa-complete'],

            // ---- catalogue / rates ----
            ['key' => 'currency_rates', 'label' => 'Currency rate update', 'interval' => 900,
             'lib' => '', 'run' => 'updateCurrencyRatesFromApi',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/update_currency_rates'],

            ['key' => 'airalo_sync', 'label' => 'Airalo eSIM catalogue sync', 'interval' => 86400,
             'lib' => '/../modules/esim/airalo/api.php', 'run' => 'airalo_sync_countries',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/cron/airalo-sync'],

            // ---- price alerts ----
            ['key' => 'price_alerts', 'label' => 'Price alerts (own inventory)', 'interval' => 1800,
             'lib' => '/lib/price_alerts.php', 'run' => 'price_alerts_sweep',
             'enabled' => true, 'heavy' => true, 'secret' => false, 'legacy' => '/price_alerts_sweep'],

            // ---- credits (secret-gated) ----
            ['key' => 'credits_reminders', 'label' => 'Agent credits reminders', 'interval' => 86400,
             'lib' => '/lib/cron_jobs.php', 'run' => 'credits_reminders_sweep',
             'enabled' => true, 'secret' => true, 'legacy' => '/send_credits_reminders'],

            // ---- optional PMS engines (OFF by default — admin opts in) ----
            ['key' => 'supplier_webhooks', 'label' => 'Supplier webhook delivery (opt-in)', 'interval' => 300,
             'lib' => '/lib/supplier_api_ext.php', 'run' => 'supplier_webhook_dispatch_due',
             'enabled' => false, 'secret' => false, 'legacy' => '/crons/supplier-webhooks'],

            ['key' => 'supplier_notify_tick', 'label' => 'PMS alert-rule engine (opt-in)', 'interval' => 600,
             'lib' => '/lib/supplier_notify_ext.php', 'run' => 'notify_tick',
             'enabled' => false, 'secret' => false, 'legacy' => '/crons/notify-tick'],

            ['key' => 'supplier_workflow_tick', 'label' => 'PMS workflow engine (opt-in)', 'interval' => 600,
             'lib' => '/lib/supplier_workflow_ext.php', 'run' => 'workflow_tick',
             'enabled' => false, 'secret' => false, 'legacy' => '/crons/workflow-tick'],
        ];
    }
}

if (!function_exists('cron_run_campaigns')) {
    /**
     * Campaign dispatch has no single sweep fn: select DUE campaigns and loop
     * campaign_run_batch() (resume-safe, bounded). Mirrors the dispatch route and
     * the old heartbeat campaigns block.
     */
    function cron_run_campaigns($db): array
    {
        if (!function_exists('campaign_run_batch')) { return ['ran' => 0]; }
        $now = date('Y-m-d H:i:s');
        $due = $db->select('email_campaigns', '*', [
            'OR' => [
                'AND #scheduled' => ['status' => 'scheduled', 'scheduled_at[<=]' => $now],
                'status'         => 'sending',
            ],
            'ORDER' => ['scheduled_at' => 'ASC', 'id' => 'ASC'],
            'LIMIT' => 20,
        ]) ?: [];
        $ran = 0;
        foreach ($due as $campaign) {
            if (trim(strip_tags((string) ($campaign['body_html'] ?? ''))) === '') { continue; }
            try { campaign_run_batch($db, $campaign); $ran++; }
            catch (\Throwable $e) { error_log('[cron] campaign ' . (int) ($campaign['id'] ?? 0) . ': ' . $e->getMessage()); }
        }
        return ['ran' => $ran];
    }
}

if (!function_exists('cron_run_umrah_holds')) {
    /** Umrah endpoint runs 4 sub-sweeps; call each (all idempotent, state-guarded). */
    function cron_run_umrah_holds($db): array
    {
        $out = [];
        foreach (['umrah_hold_expire_sweep', 'umrah_booking_expire_sweep',
                  'umrah_installment_reminder_sweep', 'umrah_waitlist_notify_sweep'] as $fn) {
            if (function_exists($fn)) {
                try { $out[$fn] = $fn($db); } catch (\Throwable $e) { error_log('[cron] ' . $fn . ': ' . $e->getMessage()); }
            }
        }
        return $out;
    }
}

if (!function_exists('cron_run_supplier_earnings')) {
    /** Thin wrapper so the registry 'run' is a plain fn($db) (fn has extra args w/ defaults). */
    function cron_run_supplier_earnings($db): array
    {
        if (function_exists('supplier_settlement_run_release')) {
            return supplier_settlement_run_release($db, 500, 'cron');
        }
        if (function_exists('supplier_earning_release_due')) {
            return ['released' => supplier_earning_release_due($db)];
        }
        return ['ran' => 0];
    }
}

if (!function_exists('cron_dispatch')) {
    /**
     * Run every DUE job in the registry. The shared runner behind BOTH the page-load
     * self-tick and the /cron/run endpoint.
     *
     * @param object $db
     * @param array  $opts  only_key    => run just this one job, ignore its interval/enabled
     *                      force       => ignore per-job interval (still records last_run)
     *                      secret_ok   => true if the caller presented a valid CRON_SECRET
     *                                     (secret-gated jobs are SKIPPED unless this is true)
     *                      max_seconds => stop STARTING new jobs once this much wall-clock
     *                                     has elapsed this tick (the in-flight job finishes;
     *                                     remaining jobs stay "due" and run next tick). 0 =
     *                                     no budget. Default 50s. Caps the damage of one slow
     *                                     job (hung SMTP / slow supplier API) so it can't
     *                                     starve the rest or wedge /cron/run forever.
     * @return array<string,array> per-job summary: ['ran'=>bool,'skipped'=>?string,'ms'=>int,'result'=>mixed]
     */
    function cron_dispatch($db, array $opts = []): array
    {
        if (!($db ?? null)) { return []; }
        require_once __DIR__ . '/notify_heartbeat.php'; // notify_heartbeat_job_due()
        $root     = dirname(__DIR__, 1); // app/
        $onlyKey  = (string) ($opts['only_key'] ?? '');
        $force    = !empty($opts['force']) || $onlyKey !== '';
        $secretOk = !empty($opts['secret_ok']);
        // Is this the interactive PAGE-LOAD self-tick? If so, we must NOT run jobs that
        // do slow blocking external I/O (supplier curls, IMAP, bulk email/WhatsApp) —
        // they hold the request's PHP worker for up to their time limit (e.g. the
        // bm_stranded_issue 110-300s supplier issue loopback), starving the worker pool
        // so other pages 500. Those jobs are flagged 'heavy' and run ONLY on the real
        // cron (/cron/run) or an explicit admin "Run now" (only_key). A direct only_key
        // run is never treated as a page-load tick.
        $pageload = !empty($opts['pageload']) && $onlyKey === '';
        // Per-tick wall-clock budget. A single run_now (only_key) is never budget-capped.
        $maxSeconds = array_key_exists('max_seconds', $opts) ? (float) $opts['max_seconds'] : 50.0;
        if ($onlyKey !== '') { $maxSeconds = 0.0; }
        $startedAt = microtime(true);
        $summary  = [];

        foreach (cron_registry() as $job) {
            $key = $job['key'];
            if ($onlyKey !== '' && $key !== $onlyKey) { continue; }

            // enabled / secret gating (a direct only_key run overrides 'enabled'
            // so an admin can manually fire an opt-in job, but NEVER overrides secret).
            if ($onlyKey === '' && empty($job['enabled'])) {
                $summary[$key] = ['ran' => false, 'skipped' => 'disabled'];
                continue;
            }
            // Heavy jobs (slow blocking external I/O) are DEFERRED on the page-load
            // self-tick so a slow supplier/IMAP call can't hold the request worker and
            // starve the pool. They run on the real cron (/cron/run) instead.
            //
            // EXCEPTION — zero-crontab deployments: if /cron/run isn't running, a heavy
            // job would never fire (breaking the money path). So if it's SEVERELY overdue
            // (>= 5x its interval, i.e. nothing has run it for a long time), let the
            // page-load tick run it as a last-resort fallback — but HARD time-box it to a
            // few seconds (set_time_limit) so even then it can't wedge the request.
            if ($pageload && !empty($job['heavy']) && !$force) {
                $severelyOverdue = function_exists('notify_heartbeat_overdue')
                    && notify_heartbeat_overdue($db, $key, (int) $job['interval'] * 5);
                if (!$severelyOverdue) {
                    $summary[$key] = ['ran' => false, 'skipped' => 'heavy_deferred'];
                    continue;
                }
                // Fallback run: cap hard so a hung call still returns the request fast.
                $cur = (int) ini_get('max_execution_time');
                if ($cur === 0 || $cur > 8) { @set_time_limit(8); }
                $summary[$key] = ['heavy_fallback' => true];
            }
            if (!empty($job['secret']) && !$secretOk) {
                $summary[$key] = ['ran' => false, 'skipped' => 'secret_required'];
                continue;
            }

            // Budget guard: if we've already spent the tick's wall-clock, stop STARTING
            // new jobs. We check BEFORE claiming the interval, so a deferred job stays
            // "due" and is picked up on the next tick (no lost work, no double-claim).
            if ($maxSeconds > 0 && (microtime(true) - $startedAt) >= $maxSeconds) {
                $summary[$key] = ['ran' => false, 'skipped' => 'time_budget'];
                continue;
            }

            try {
                if (!$force && !notify_heartbeat_job_due($db, $key, (int) $job['interval'])) {
                    $summary[$key] = ['ran' => false, 'skipped' => 'not_due'];
                    continue;
                }
                // For only_key/force runs we still stamp last_run so the cadence resets.
                if ($force) { notify_heartbeat_job_due($db, $key, 0); }

                $run = $job['run'];
                if (is_string($run) && !function_exists($run) && !empty($job['lib'])) {
                    $p = $root . $job['lib'];
                    if (is_file($p)) { require_once $p; }
                }
                if (is_string($run) && !function_exists($run)) {
                    $summary[$key] = ['ran' => false, 'skipped' => 'fn_unavailable'];
                    error_log('[cron] ' . $key . ': run target unavailable (' . $run . ')');
                    continue;
                }
                // 'run' may be a function name (above) OR a callable. Guard the callable
                // case too so a mis-registered non-callable can't fatal the whole tick.
                if (!is_callable($run)) {
                    $summary[$key] = ['ran' => false, 'skipped' => 'fn_unavailable'];
                    error_log('[cron] ' . $key . ': run target not callable');
                    continue;
                }
                $t0 = microtime(true);
                $result = $run($db);
                $summary[$key] = ['ran' => true, 'ms' => (int) round((microtime(true) - $t0) * 1000), 'result' => $result];
            } catch (\Throwable $e) {
                $summary[$key] = ['ran' => false, 'skipped' => 'error', 'error' => $e->getMessage()];
                error_log('[cron] job ' . $key . ' failed: ' . $e->getMessage());
            }
        }
        return $summary;
    }
}
