<?php
// ============================================================================
// FILE: app/routes/crons/tiqwaCompleteRoutes.php
// TIQWA PAID-BUT-UNTICKETED COMPLETION SWEEP  (/cron/tiqwa-complete)
// ----------------------------------------------------------------------------
// Audit CRITICAL-2 backstop. Tiqwa /pay is ASYNCHRONOUS: on a successful pay the
// booking is written paid + booking_status='pending' with pnr='' and the stored
// supplier reference (modules/flights/tiqwa/actions/issue.php). The real PNR /
// ticket number arrives LATER, and until now the ONLY things that filled it were
// (a) the inbound ticket.issued webhook and (b) a manual admin booking-details
// poll. If that webhook is never registered, or Tiqwa's delivery fails/retries
// exhaust, the customer is left CHARGED with NO ticket and NO auto-refund,
// stranded indefinitely with no automatic recovery.
//
// This cron removes the single-point webhook dependency: it periodically re-reads
// Tiqwa for every paid+pending Tiqwa booking that still has no PNR, using the SAME
// authenticated read-back helper the webhook uses (tiqwa_complete_from_booking_details
// -> GET /{reference}; status===issued => write pnr + confirm + notify). Idempotent:
// a booking that already has a pnr is skipped, and the helper no-ops if already done.
//
// Schedule every few minutes:  GET /cron/tiqwa-complete
// (Mirrors the cron-auth + loop shape of bmStrandedIssueRoutes.php.)
// ============================================================================
@$SECURE or die('Access Denied!');

$router->get('/cron/tiqwa-complete', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    require_once dirname(__DIR__, 2) . '/lib/cron_jobs.php';
    echo json_encode(tiqwa_complete_sweep($db));
    exit;
});
