<?php
// app/routes/crons/cronRunRoutes.php
// THE single cron entry point. One scheduled line drives every background job:
//   * * * * * curl -s "https://DOMAIN/cron/run" > /dev/null 2>&1
// Each job in cron_registry.php still runs only on its own interval (per-key guard
// in cron_dispatch), so hitting this every minute does NOT run everything every
// minute. Secret-gated jobs (credits reminders) run here only when a valid
// CRON_SECRET is presented (?key= or X-Cron-Secret) — same gate as their own route.
// The legacy per-job endpoints remain for backward compatibility.
@$SECURE or die('Access Denied!');

$router->get('/cron/run', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    // Hard ceiling so a wedged job (hung SMTP / slow supplier API) can't block this
    // request forever. cron_dispatch also self-limits (max_seconds, default 50s) by
    // not STARTING new jobs past its budget; this is the backstop for a job already
    // in flight. 120s > the 50s dispatch budget so the budget normally wins.
    @set_time_limit(120);
    require_once 'app/lib/cron_registry.php';

    // Reuse the shared cron-secret gate (defined in creditsRemindersRoutes.php,
    // always loaded). If it's unavailable for any reason, treat as no-secret.
    // $secretOk controls whether SECRET-GATED JOBS run (fail-open when no secret is
    // configured, so an existing schedule keeps working).
    $secretOk = function_exists('_cron_secret_ok') ? _cron_secret_ok($db) : true;

    // $verbose controls RESPONSE DETAIL and is STRICTER: full per-job result/error is
    // only emitted when a secret was ACTUALLY PRESENTED in this request (?key= or
    // X-Cron-Secret). It must NOT piggyback on $secretOk, because with no CRON_SECRET
    // configured $secretOk is always true (fail-open) — which would hand full detail,
    // incl. any record-level data or raw exception text, to every anonymous caller of
    // this PUBLIC endpoint. No secret presented => sanitized summary only.
    $verbose = (
        trim((string) ($_SERVER['HTTP_X_CRON_SECRET'] ?? '')) !== ''
        || trim((string) ($_GET['key'] ?? ($_GET['cron_secret'] ?? ''))) !== ''
    ) && $secretOk;

    $summary = function_exists('cron_dispatch')
        ? cron_dispatch($db, ['secret_ok' => $secretOk])
        : [];

    $ran = 0; $skipped = 0; $errors = 0;
    // SECURITY: this endpoint is PUBLIC + unauthenticated. The per-job 'result' can
    // carry record-level data (e.g. bm_stranded_issue returns invoice_ids) and the
    // 'error' field can carry raw exception text (DB host, paths). Emit a SANITIZED
    // per-job view to anonymous callers — status + timing only, NO result bodies, NO
    // raw errors. Full detail is only included when a valid CRON_SECRET was presented
    // (same trust level as the admin "Run now" dashboard).
    $safeJobs = [];
    foreach ($summary as $key => $r) {
        if (!empty($r['ran'])) { $ran++; }
        elseif (($r['skipped'] ?? '') === 'error') { $errors++; }
        else { $skipped++; }

        if ($verbose) {
            $safeJobs[$key] = $r; // secret actually presented — full detail
        } else {
            $safeJobs[$key] = [
                'ran'     => !empty($r['ran']),
                'skipped' => $r['skipped'] ?? null,   // a short reason token ('not_due'/'disabled'/'error'), never the exception text
                'ms'      => $r['ms'] ?? null,
            ];
        }
    }

    echo json_encode([
        'status'  => true,
        'ran'     => $ran,
        'skipped' => $skipped,
        'errors'  => $errors,
        'jobs'    => $safeJobs,
        'ran_at'  => date('Y-m-d H:i:s'),
    ]);
    http_response_code(200); // always 200 so the scheduler doesn't hammer on a transient error
});
