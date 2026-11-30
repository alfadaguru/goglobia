<?php
// ============================================================================
// FILE: app/routes/crons/adivahaReconcileRoutes.php
// ADIVAHA HELD-FOR-REVIEW RECONCILIATION SWEEP  (/cron/adivaha-reconcile)
// ----------------------------------------------------------------------------
// Audit HIGH-2 backstop. When a post-payment Adivaha /flights/book returns 5xx
// (500 = "airline confirmed a PNR but local persistence failed" => ticket IS
// issued; 502/503 = ambiguous upstream error => MAY or may not have booked) OR
// lands in Adivaha status on_hold, the issue action deliberately does NOT
// auto-refund (returns status:true) and holds the booking paid + pending for
// manual reconciliation (modules/flights/adivaha/actions/issue.php). Correct for
// the 500/issued case — but there was NO automated reconciliation, so a 502/503
// that did NOT actually book, or an on_hold that never confirmed, left the
// customer CHARGED with no ticket and no refund, stranded on manual ops.
//
// This cron re-reads Adivaha for each such held booking (booking-details read-back
// with OUR bearer — the authoritative source) and resolves it:
//   • airline PNR / ticketed  -> write pnr, booking_status='confirmed', notify.
//   • still on_hold / pending  -> leave for the next sweep (within max-age).
//   • Adivaha has NO such booking (confirmed not-booked, past grace) -> mark for
//     refund: set a refund marker the refund-retry sweep / ops will action, so a
//     genuinely-unbooked charged customer is not stranded forever.
//
// Schedule every few minutes:  GET /cron/adivaha-reconcile
// (Mirrors app/routes/crons/tiqwaCompleteRoutes.php.)
// ============================================================================
@$SECURE or die('Access Denied!');

$router->get('/cron/adivaha-reconcile', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    require_once dirname(__DIR__, 2) . '/lib/cron_jobs.php';
    echo json_encode(adivaha_reconcile_sweep($db));
    exit;
});
