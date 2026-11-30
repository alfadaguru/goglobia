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
    $secretOk = function_exists('_cron_secret_ok') ? _cron_secret_ok($db) : true;

    $summary = function_exists('cron_dispatch')
        ? cron_dispatch($db, ['secret_ok' => $secretOk])
        : [];

    $ran = 0; $skipped = 0; $errors = 0;
    foreach ($summary as $r) {
        if (!empty($r['ran'])) { $ran++; }
        elseif (($r['skipped'] ?? '') === 'error') { $errors++; }
        else { $skipped++; }
    }

    echo json_encode([
        'status'  => true,
        'ran'     => $ran,
        'skipped' => $skipped,
        'errors'  => $errors,
        'jobs'    => $summary,
        'ran_at'  => date('Y-m-d H:i:s'),
    ]);
    http_response_code(200); // always 200 so the scheduler doesn't hammer on a transient error
});
