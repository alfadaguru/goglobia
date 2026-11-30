<?php
// app/routes/crons/refundRetryRoutes.php
// GAP FIX (Part 1 §1.4 HIGH "Refund-API failure is flagged but never retried",
// 2026-11-09). When _auto_refund_on_issue_failure -> refund_gateway_payment returns
// a non-refunded status, payment-gateway.php:2805 writes
//   booking_payment_issue = 'Issue failed; AUTO-REFUND NOT completed (...) — admin must refund manually.'
// and stops. Nothing re-attempts it, so a charged-but-unissued customer's money sits
// until a human reads the flag. This cron re-invokes refund_gateway_payment (which is
// idempotent via the refund_claimed_at claim and short-circuits an already-refunded
// booking), with BOUNDED retries + a hard-stop so an 'unsupported' gateway can't loop
// forever. Schedule ABOVE the 10-min refund_claimed_at stale window (e.g. every 20 min):
//   GET /refund_retry_sweep
@$SECURE or die('Access Denied!');

$router->get('/refund_retry_sweep', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    require_once dirname(__DIR__, 2) . '/lib/cron_jobs.php';
    echo json_encode(refund_retry_sweep($db));
});
