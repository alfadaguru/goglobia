<?php
// app/routes/crons/abandonedBookingSweepRoutes.php
// GAP FIX (Part 1 §1.4 MEDIUM "No generic expiry sweep for ordinary abandoned
// bookings", 2026-11-09). Scoped sweeps already exist for Pay-Later
// (/pay_later_sweep), Umrah holds (/umrah_expire_holds) and GIA (/gia_payments_sweep).
// Missing was a sweep for ORDINARY card/Paystack-checkout bookings on
// flights/stays/cars/tours/visa/esim/ferries/rail/bus that are abandoned before
// payment and sit payment_status='unpaid' / booking_status='pending' forever,
// holding own-inventory seats. This cron cancels them after a generous grace and
// releases any stays hold.
//
// HARD EXCLUSIONS (doc "risk of the fix" — never touch an in-flight or opt-in order):
//   - Pay-Later          : payment_due_at IS NOT NULL   (pay_later_sweep owns these)
//   - Umrah              : module_type = 'umrah'        (umrah_booking_expire_sweep)
//   - GIA                : module_type = 'ai_trip'      (gia_payments_sweep)
//   - Installment / PSS  : installments_active_for()    (per-row belt-and-braces)
//   - In-flight payment  : covered by the GRACE window (default 180 min) — a customer
//                          mid-checkout / on a slow 3-DS redirect is well inside it.
//   - Already terminal   : only payment_status='unpaid' + booking_status='pending'.
// booking_status enum is ('confirmed','pending','cancelled') — there is no 'expired'
// value, so an expired order is set 'cancelled' with a cancellation_response note.
// Schedule e.g. every 30-60 min: GET /abandoned_booking_sweep
@$SECURE or die('Access Denied!');

$router->get('/abandoned_booking_sweep', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    require_once dirname(__DIR__, 2) . '/lib/cron_jobs.php';
    echo json_encode(abandoned_booking_sweep($db));
});
