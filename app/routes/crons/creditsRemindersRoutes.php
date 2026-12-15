<?php
/**
 * CRON JOB: Credit Payment Reminders
 * FILE: app/routes/crons/creditsRemindersRoutes.php
 *
 * HOW IT WORKS:
 * -------------
 * Reminds active agents when EITHER:
 *   A) used credits >= (assigned * credit_usage_reminder_percent / 100), or
 *   B) payment window expired: first_credit_usage_date + credit_payment_days
 * Amount due is always SUM(debits) — actual credits used.
 *
 * CRON SETUP (on the server run this daily):
 *   0 9 * * * curl -s -H "X-Cron-Secret: <value>" "https://yourdomain.com/send_credits_reminders" > /dev/null 2>&1
 *   (or append ?key=<value>)
 *
 * SECURITY (AG-F1): this endpoint SENDS real reminder emails to agents + admins
 * and (previously) echoed every overdue agent's name/email/amount-due in its JSON
 * response — so unauthenticated it was both a notification-spam primitive and a
 * PII/financial info leak. Two fixes:
 *   (1) gate on a cron secret (CRON_SECRET in .env, or settings.cron_secret). If a
 *       secret IS configured, the request MUST present it (X-Cron-Secret header or
 *       ?key=). If NONE is configured it still runs (so an existing live schedule
 *       does not silently break on deploy) — set CRON_SECRET to fully lock it.
 *   (2) the JSON response NEVER returns per-agent rows — counts only.
 *
 * ROUTE: GET /send_credits_reminders
 */

@$SECURE or die('Access Denied!');

if (!function_exists('_cron_secret_ok')) {
    /**
     * Shared cron gate. Returns true when the request is authorised to run a cron
     * endpoint: either no secret is configured (fail-OPEN, so existing schedules
     * keep working) OR the presented secret matches (constant-time). Accepts the
     * X-Cron-Secret header or a ?key= query param. Reusable by other cron routes.
     */
    function _cron_secret_ok($db = null): bool
    {
        $expected = (string) (getenv('CRON_SECRET') ?: '');
        if ($expected === '') {
            // The app never putenv()s .env (see functions.php), so getenv() is blank
            // even when CRON_SECRET IS set in .env — which silently left this gate
            // fail-open on real deployments. Read .env the way the rest of the app
            // does (parse_ini_file) before giving up.
            try {
                $__cronEnv = @parse_ini_file(__DIR__ . '/../../../.env') ?: [];
                $expected = (string) ($__cronEnv['CRON_SECRET'] ?? '');
            } catch (\Throwable $e) { $expected = ''; }
        }
        if ($expected === '') {
            // Fallback to a DB-held secret (settings.cron_secret) if present.
            try {
                $expected = (string) ($GLOBALS['app']['cron_secret']
                    ?? ($db ? ($db->get('settings', 'cron_secret', ['id' => 1]) ?? '') : ''));
            } catch (\Throwable $e) { $expected = ''; }
        }
        if ($expected === '') {
            return true; // no secret configured → do not break an existing schedule
        }
        $presented = (string) (
            $_SERVER['HTTP_X_CRON_SECRET']
            ?? ($_GET['key'] ?? ($_GET['cron_secret'] ?? ''))
        );
        return $presented !== '' && hash_equals($expected, $presented);
    }
}

$router->get('/send_credits_reminders', function () use ($SECURE, $db) {

    // AG-F1 gate: require the cron secret when one is configured. (Stays at the
    // ENDPOINT — the extracted function does the work only; the secret guards the
    // public HTTP surface.)
    if (!_cron_secret_ok($db)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Forbidden']);
        exit;
    }

    header('Content-Type: application/json');
    require_once dirname(__DIR__, 2) . '/lib/cron_jobs.php';
    echo json_encode(credits_reminders_sweep($db));
    exit;
});
