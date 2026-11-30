<?php
/**
 * CRON JOB: Booking Manager stranded-issue auto-recovery
 * FILE: app/routes/crons/bmStrandedIssueRoutes.php
 *
 * PROBLEM:
 * A Booking Manager / Agent LIVE booking (eSIM, flights, stays, …) is marked
 * PAID, then the supplier issue is fired. If that issue FAILS (supplier down,
 * timeout, rate limit), the booking is left PAID-but-UNISSUED: money collected,
 * no PNR, booking_status != 'confirmed'. Until now recovery was only a MANUAL
 * senior click on the verify page — so a transient failure could sit stranded
 * until a human noticed.
 *
 * THIS CRON re-fires the supplier issue for every stranded booking, so a
 * transient failure self-heals. It is SAFE to run repeatedly:
 *   - bm_settle_booking_payment() takes the ISSUE-ONLY recovery path for an
 *     already-paid live booking with no PNR — it does NOT re-charge or re-audit
 *     (see app/lib/booking_manager.php: $needsIssueOnly).
 *   - the supplier issue.php holds a concurrency claim (issue_claimed_at), so an
 *     in-flight issue is not double-fired.
 * On success the booking becomes 'confirmed' with a PNR and drops out of the
 * stranded set. A still-failing booking stays stranded for the next run / a
 * senior to refund.
 *
 * STRANDED SIGNAL (identical to the verify page's ops queue):
 *   payment_status = 'paid' AND booking_status != 'confirmed'
 *   AND booking_channel LIKE '%admin_live%'  (BM/agent live bookings)
 *
 * CRON SETUP (every ~10 min on the server) — crontab line:
 *   every 10 min:  curl -s "https://yourdomain.com/cron/bm-stranded-issue" > /dev/null 2>&1
 *
 * ROUTE: GET /cron/bm-stranded-issue
 */

@$SECURE or die('Access Denied!');

$router->get('/cron/bm-stranded-issue', function () use ($SECURE, $db) {

    @set_time_limit(0);
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json');

    require_once dirname(__DIR__, 2) . '/lib/cron_jobs.php';
    echo json_encode(bm_stranded_issue_sweep($db), JSON_UNESCAPED_SLASHES);
    exit;
});
