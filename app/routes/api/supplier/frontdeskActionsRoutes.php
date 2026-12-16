<?php
// ============================================================================
// app/routes/api/supplier/frontdeskActionsRoutes.php
// GlobiaStay OS mobile — front desk WRITE surface (Phase 3).
//   GET  /api/supplier/reservations/{inv}/assignable-rooms  — room picker list
//   POST /api/supplier/reservations/{inv}/check-in          — + optional room
//   POST /api/supplier/reservations/{inv}/check-out         — finalize folio→GL
//   POST /api/supplier/reservations/{inv}/payment           — take a desk payment
//   POST /api/supplier/walk-in                              — create a walk-in
//
// Every write is a THIN wrapper over the proven engine, calling the SAME
// functions the web front desk uses (so business rules, GL, earnings, holds,
// cash drawer stay identical):
//   folio_checkin(), folio_get_or_create(), hk_assign_room_to_booking(),
//   folio_checkout(), folio_add_item(), desk_cash_to_shift(), resv_create_walkin().
// Auth is the Bearer JWT (no CSRF — there is no cookie/session to forge against);
// every write re-resolves the hotel from the booking and re-runs
//   supplier_can($db, 'reservations', 'edit', $hid)
// as its IDOR + RBAC gate — never trusting a client-supplied hotel/stay id.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_load_owned_booking')) {
    /**
     * Authenticate, load the booking, resolve its hotel, and enforce the
     * reservations:edit gate on THAT hotel (IDOR stop). Returns
     * [$booking(array), $hid(int), $bd(array)] or emits the right JSON error+exits.
     * Mirrors the web handler preamble at supplierReservationsRoutes.php:563-574.
     */
    function _supplier_api_load_owned_booking($db, string $invoiceId): array
    {
        supplier_api_authenticate($db);

        $booking = $db->get('bookings',
            ['invoice_id', 'booking_status', 'payment_status', 'booking_data',
             'module_type', 'price_markup', 'currency_markup', 'email', 'phone',
             'first_name', 'last_name', 'adults', 'childs'],
            ['invoice_id' => $invoiceId]);
        if (!$booking) {
            supplier_api_json(['status' => false, 'message' => 'Reservation not found.'], 404);
        }

        $hid = function_exists('supplier_reservation_hotel_id')
            ? supplier_reservation_hotel_id($booking['booking_data'] ?? null) : 0;
        $moduleType = strtolower((string) ($booking['module_type'] ?? ''));
        if ($hid <= 0 || !in_array($moduleType, ['stays', 'hotels'], true)
            || !supplier_can($db, 'reservations', 'edit', $hid)) {
            supplier_api_json(['status' => false,
                'message' => 'That reservation is not for one of your properties.'], 403);
        }

        $bd = json_decode((string) ($booking['booking_data'] ?? ''), true);
        if (!is_array($bd)) { $bd = []; }
        return [$booking, $hid, $bd];
    }
}

if (!function_exists('_supplier_api_folio_snapshot')) {
    /** Current folio balance snapshot for an invoice, via the canonical helper. */
    function _supplier_api_folio_snapshot($db, string $invoiceId): array
    {
        $out = ['charges' => 0.0, 'payments' => 0.0, 'balance' => 0.0];
        try {
            if (!function_exists('folio_get_or_create')) { return $out; }
            $fid = (int) folio_get_or_create($db, $invoiceId);
            if ($fid > 0 && function_exists('folio_totals')) {
                $t = folio_totals($db, $fid);
                $out['charges']  = round((float) ($t['charges'] ?? 0), 2);
                $out['payments'] = round((float) ($t['payments'] ?? 0), 2);
                $out['balance']  = round((float) ($t['balance'] ?? ($out['charges'] - $out['payments'])), 2);
            }
        } catch (\Throwable $e) { error_log('supplier api folio snapshot ' . $invoiceId . ': ' . $e->getMessage()); }
        return $out;
    }
}

// ---- GET /api/supplier/reservations/{inv}/assignable-rooms -----------------
// The physical rooms a guest can be put in for THIS booking's room type:
// active, clean/inspected, not already in use. Drives the check-in room picker.
$router->get('/api/supplier/reservations/([A-Za-z0-9]+)/assignable-rooms', function ($invoiceId) use ($SECURE, $db) {
    [, $hid, $bd] = _supplier_api_load_owned_booking($db, (string) $invoiceId);

    // The booked room type is rooms_data[0].room_id (same source as the web picker,
    // supplierReservationsRoutes.php:400-401).
    $roomTypeId = 0;
    $rd0 = $bd['rooms_data'][0] ?? null;
    if (is_array($rd0)) { $roomTypeId = (int) ($rd0['room_id'] ?? 0); }

    $rooms = [];
    if ($roomTypeId > 0 && function_exists('hk_assignable_rooms')) {
        foreach (hk_assignable_rooms($db, $hid, $roomTypeId) as $r) {
            $rooms[] = [
                'id'          => (int) ($r['id'] ?? 0),
                'room_number' => (string) ($r['room_number'] ?? ''),
                'floor'       => (string) ($r['floor'] ?? ''),
                'hk_status'   => (string) ($r['hk_status'] ?? ''),
            ];
        }
    }

    $assignedId = (int) ($bd['pms_physical_room_id'] ?? 0);
    supplier_api_json([
        'status' => true,
        'data'   => [
            'invoice_id'     => (string) $invoiceId,
            'room_type_id'   => $roomTypeId,
            'assigned_room_id' => $assignedId,
            'rooms'          => $rooms,
        ],
    ]);
});

// ---- POST /api/supplier/reservations/{inv}/check-in ------------------------
// Body: { "physical_room_id": <int optional> }
// Mirrors supplierReservationsRoutes.php:644-668 exactly:
//  guest-conflict guard → folio_checkin → folio_get_or_create → optional room.
$router->post('/api/supplier/reservations/([A-Za-z0-9]+)/check-in', function ($invoiceId) use ($SECURE, $db) {
    [, $hid] = _supplier_api_load_owned_booking($db, (string) $invoiceId);
    $in = supplier_api_body();

    // One-room-per-guest (2026-12-12): refuse if the guest is checked in elsewhere.
    if (function_exists('guest_active_checkin_conflict')) {
        $conflict = guest_active_checkin_conflict($db, (string) $invoiceId);
        if ($conflict !== null) {
            $where = !empty($conflict['room_number']) ? ' (room ' . $conflict['room_number'] . ')' : '';
            supplier_api_json(['status' => false,
                'message' => 'This guest is already checked into another room' . $where
                    . '. Check them out there first, or use a different guest.'], 409);
        }
    }

    $checkedIn = function_exists('folio_checkin') ? folio_checkin($db, (string) $invoiceId) : false;
    if (!$checkedIn) {
        supplier_api_json(['status' => false, 'message' => 'Could not check in (already checked in, or folio unavailable).'], 422);
    }
    if (function_exists('folio_get_or_create')) { folio_get_or_create($db, (string) $invoiceId); }

    // Optional physical-room assignment — validated inside the helper (belongs to
    // $hid, assignable, not in use). Silent/ok when none supplied.
    $roomAssigned = null;
    $prid = (int) ($in['physical_room_id'] ?? 0);
    if ($prid > 0 && function_exists('hk_assign_room_to_booking')) {
        $roomAssigned = (bool) hk_assign_room_to_booking($db, (string) $invoiceId, $prid, $hid);
    }

    $msg = $prid > 0
        ? ($roomAssigned ? 'Guest checked in and room assigned.'
                         : 'Checked in, but that room could not be assigned (not available?).')
        : 'Guest checked in.';
    supplier_api_json([
        'status' => true,
        'data'   => [
            'invoice_id'    => (string) $invoiceId,
            'stay_state'    => 'checked_in',
            'room_assigned' => $roomAssigned,
            'message'       => $msg,
        ],
    ]);
});

// ---- POST /api/supplier/reservations/{inv}/check-out -----------------------
// Finalize the folio → post to GL → release the supplier earning. Idempotent.
$router->post('/api/supplier/reservations/([A-Za-z0-9]+)/check-out', function ($invoiceId) use ($SECURE, $db) {
    _supplier_api_load_owned_booking($db, (string) $invoiceId);

    if (!function_exists('folio_checkout')) {
        supplier_api_json(['status' => false, 'message' => 'Folio engine unavailable.'], 503);
    }
    $res = folio_checkout($db, (string) $invoiceId);
    $ok  = !empty($res['ok']);
    supplier_api_json([
        'status' => $ok,
        'data'   => [
            'invoice_id' => (string) $invoiceId,
            'stay_state' => $ok ? 'checked_out' : null,
            'already'    => !empty($res['already']),
            'balance'    => isset($res['balance']) ? round((float) $res['balance'], 2) : null,
            'message'    => (string) ($res['message'] ?? ($ok ? 'Checked out.' : 'Could not check out.')),
        ],
    ], $ok ? 200 : 422);
});

// ---- POST /api/supplier/reservations/{inv}/payment -------------------------
// Body: { "amount": <float optional, default outstanding>, "tender": "cash|card|transfer|..." }
// Records a desk payment the SAME way the web mark_paid/folio_add actions do:
//  folio_add_item(type=payment) with a stable idempotency ref, then (cash only)
//  desk_cash_to_shift(); and flips bookings.payment_status→paid once the folio is
//  settled. Mirrors supplierReservationsRoutes.php:690-727.
$router->post('/api/supplier/reservations/([A-Za-z0-9]+)/payment', function ($invoiceId) use ($SECURE, $db) {
    [$booking, $hid] = _supplier_api_load_owned_booking($db, (string) $invoiceId);
    $in = supplier_api_body();

    if (strtolower((string) ($booking['booking_status'] ?? '')) === 'cancelled') {
        supplier_api_json(['status' => false, 'message' => 'A cancelled reservation can’t take a payment.'], 422);
    }

    $tender = strtolower(trim((string) ($in['tender'] ?? 'cash')));
    if (!preg_match('/^[a-z_]+$/', $tender)) { $tender = 'cash'; }
    $tenderLabel = function_exists('desk_tender_label') ? desk_tender_label($tender) : ucfirst($tender);
    if ($tenderLabel === '') { $tenderLabel = 'Desk'; }

    // Amount: explicit, else the current outstanding folio balance, else the
    // booking total (first-payment-in-full, matching mark_paid's price_markup).
    $snap = _supplier_api_folio_snapshot($db, (string) $invoiceId);
    $amt  = isset($in['amount']) ? round((float) $in['amount'], 2) : 0.0;
    if ($amt <= 0) {
        $amt = $snap['balance'] > 0 ? $snap['balance'] : round((float) ($booking['price_markup'] ?? 0), 2);
    }
    if ($amt <= 0) {
        supplier_api_json(['status' => false, 'message' => 'Nothing to pay — the folio balance is already clear.'], 422);
    }

    if (!function_exists('folio_get_or_create') || !function_exists('folio_add_item')) {
        supplier_api_json(['status' => false, 'message' => 'Folio engine unavailable.'], 503);
    }

    $actor = (string) ($_SESSION['user_id'] ?? '');
    $posted = false; $duplicate = false;
    try {
        $fid = (int) folio_get_or_create($db, (string) $invoiceId);
        if ($fid <= 0) {
            supplier_api_json(['status' => false, 'message' => 'Could not open the folio.'], 422);
        }
        // Stable ref so a retried request (flaky mobile network) never double-posts
        // or double-feeds the cash drawer. Scoped to invoice + amount + tender.
        $ref = 'apipay:' . $invoiceId . ':' . number_format($amt, 2, '.', '') . ':' . $tender;
        $st  = 'fail';
        $posted = folio_add_item($db, $fid, 'payment', $amt, 'Payment — ' . $tenderLabel, $actor, 1, $ref, $st);
        $duplicate = ($st === 'duplicate');

        // Cash feeds the cashier shift/drawer — but only on a genuinely NEW post
        // (never on an idempotent retry), exactly as the web handler guards.
        if ($posted && $st === 'ok' && $tender === 'cash' && function_exists('desk_cash_to_shift')) {
            $org = function_exists('supplier_property_org') ? (int) supplier_property_org($db, $hid) : 0;
            desk_cash_to_shift($db, $org, $actor, $amt, (string) $invoiceId);
        }
    } catch (\Throwable $e) {
        error_log('supplier api payment ' . $invoiceId . ': ' . $e->getMessage());
        supplier_api_json(['status' => false, 'message' => 'The payment could not be recorded.'], 500);
    }

    if (!$posted) {
        supplier_api_json(['status' => false, 'message' => 'The payment could not be recorded (folio closed?).'], 422);
    }

    // Re-read the balance after the post; if the guest bill is now fully covered,
    // flip the booking to paid (same columns the web mark_paid writes).
    $after = _supplier_api_folio_snapshot($db, (string) $invoiceId);
    $nowFullyPaid = $after['balance'] <= 0.009;
    if ($nowFullyPaid && strtolower((string) ($booking['payment_status'] ?? '')) !== 'paid') {
        try {
            $now = date('Y-m-d H:i:s');
            $db->update('bookings', [
                'payment_status'  => 'paid',
                'payment_gateway' => $tenderLabel,
                'paid_at'         => $now,
                'updated_at'      => $now,
            ], ['invoice_id' => (string) $invoiceId]);
        } catch (\Throwable $e) { error_log('supplier api payment mark-paid ' . $invoiceId . ': ' . $e->getMessage()); }
    }

    supplier_api_json([
        'status' => true,
        'data'   => [
            'invoice_id'     => (string) $invoiceId,
            'amount'         => $amt,
            'tender'         => $tenderLabel,
            'duplicate'      => $duplicate,
            'payment_status' => $nowFullyPaid ? 'paid' : (string) ($booking['payment_status'] ?? 'partially_paid'),
            'folio'          => $after,
            'message'        => $duplicate ? 'Payment already recorded.' : 'Payment recorded (' . $tenderLabel . ').',
        ],
    ]);
});
