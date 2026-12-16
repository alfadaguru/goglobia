<?php
// ============================================================================
// app/routes/api/supplier/frontdeskRoutes.php
// GlobiaStay OS mobile — front desk read surface (Phase 2).
//   GET /api/supplier/frontdesk/overview?stay_id=&date=  — today's KPIs + buckets
//   GET /api/supplier/reservations?stay_id=&filter=&q=   — reservation list
//   GET /api/supplier/reservations/{invoiceId}           — detail + folio
//
// Thin wrappers over the EXISTING engine: supplier_owned_stay_ids(),
// supplier_fetch_reservations(), resv_dashboard_buckets(), fd_room_status()/
// fd_occupancy(), folio_get_or_create(). Every read is owner-scoped; the detail
// route re-runs supplier_can() on the resolved hotel_id (IDOR guard).
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_serialize_resv')) {
    /** A compact, app-friendly view of one reservation row (from the enriched fetch). */
    function _supplier_api_serialize_resv(array $r, array $propMap = []): array
    {
        $hid = (int) ($r['_hotel_id'] ?? 0);
        $first = trim((string) ($r['first_name'] ?? ''));
        $last  = trim((string) ($r['last_name'] ?? ''));
        return [
            'invoice_id'    => (string) ($r['invoice_id'] ?? ''),
            'guest_name'    => trim("$first $last") ?: 'Guest',
            'phone'         => (string) ($r['phone'] ?? ''),
            'email'         => (string) ($r['email'] ?? ''),
            'adults'        => (int) ($r['adults'] ?? 0),
            'children'      => (int) ($r['childs'] ?? 0),
            'checkin'       => (string) ($r['_checkin'] ?? ''),
            'checkout'      => (string) ($r['_checkout'] ?? ''),
            'amount'        => round((float) ($r['price_markup'] ?? 0), 2),
            'currency'      => (string) ($r['currency_markup'] ?? ''),
            'booking_status'=> (string) ($r['booking_status'] ?? ''),
            'payment_status'=> (string) ($r['payment_status'] ?? ''),
            'stay_state'    => (string) ($r['_stay_state'] ?? ''), // '', confirmed, checked_in, checked_out
            'no_show'       => (bool) ($r['_no_show'] ?? false),
            'hotel_id'      => $hid,
            'hotel_name'    => (string) ($propMap[$hid] ?? ''),
            'created_at'    => (string) ($r['created_at'] ?? ''),
        ];
    }
}

if (!function_exists('_supplier_api_prop_map')) {
    /** id => name for a set of stay ids (for labelling reservations). */
    function _supplier_api_prop_map($db, array $stayIds): array
    {
        $map = [];
        if (!empty($stayIds)) {
            try {
                foreach ($db->select('stays', ['id', 'name'], ['id' => $stayIds]) ?: [] as $p) {
                    $map[(int) $p['id']] = (string) $p['name'];
                }
            } catch (\Throwable $e) { /* ignore */ }
        }
        return $map;
    }
}

if (!function_exists('_supplier_api_validate_stay')) {
    /** Resolve the ?stay_id to a value this login actually manages (0 = all). */
    function _supplier_api_validate_stay(array $stayIds): int
    {
        $req = (int) ($_GET['stay_id'] ?? 0);
        // Default to the single property when the user manages exactly one.
        if ($req <= 0 && count($stayIds) === 1) { return (int) $stayIds[0]; }
        if ($req > 0 && !in_array($req, array_map('intval', $stayIds), true)) { return 0; }
        return $req;
    }
}

// ---- GET /api/supplier/frontdesk/overview ----------------------------------
$router->get('/api/supplier/frontdesk/overview', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can($db, 'reservations', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'You do not have access to the front desk.'], 403);
    }

    $stayIds    = function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $owner) : [];
    $stayFilter = _supplier_api_validate_stay($stayIds);
    $date       = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date'] ?? ''))
        ? (string) $_GET['date'] : date('Y-m-d');

    $reservations = function_exists('supplier_fetch_reservations')
        ? supplier_fetch_reservations($db, $stayIds, ['stay_id' => $stayFilter], 1000) : [];
    $buckets = function_exists('resv_dashboard_buckets') ? resv_dashboard_buckets($reservations, $date) : [];

    $boardStayIds = $stayFilter > 0 ? [$stayFilter] : $stayIds;
    $roomStatus   = function_exists('fd_room_status') ? fd_room_status($db, $boardStayIds) : [];
    $occ          = function_exists('fd_occupancy') ? fd_occupancy($buckets, $roomStatus) : [];

    $propMap = _supplier_api_prop_map($db, $stayIds);
    $ser = fn(array $list) => array_map(fn($r) => _supplier_api_serialize_resv($r, $propMap), $list);

    supplier_api_json([
        'status' => true,
        'data'   => [
            'date'       => $date,
            'stay_id'    => $stayFilter,
            'kpi'        => [
                'arrivals'   => (int) ($buckets['arrivals_n'] ?? 0),
                'departures' => (int) ($buckets['departures_n'] ?? 0),
                'in_house'   => (int) ($buckets['in_house_n'] ?? 0),
                'held'       => (int) ($buckets['held_n'] ?? 0),
                'occupancy_pct' => (int) ($occ['pct'] ?? 0),
                'sellable'   => (int) ($occ['sellable'] ?? 0),
                'available'  => (int) ($occ['available'] ?? 0),
            ],
            'arrivals'   => $ser($buckets['arrivals'] ?? []),
            'departures' => $ser($buckets['departures'] ?? []),
            'in_house'   => $ser($buckets['in_house'] ?? []),
        ],
    ]);
});

// ---- GET /api/supplier/stays/{id}/room-board -------------------------------
// The tape chart / room grid for one property: a tile per physical room with
// its housekeeping state + who's in it (occupant) or holds it (reserved).
// Thin wrapper over fd_room_board(); owner-scoped via supplier_can on the stay.
$router->get('/api/supplier/stays/([0-9]+)/room-board', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    supplier_api_authenticate($db);
    if ($stayId <= 0 || !supplier_can($db, 'reservations', 'view', $stayId)) {
        supplier_api_json(['status' => false, 'message' => 'That property is not yours.'], 403);
    }

    $board = function_exists('fd_room_board') ? fd_room_board($db, $stayId) : [];
    // Compact status tally for the header strip.
    $tally = ['clean' => 0, 'dirty' => 0, 'inspected' => 0, 'out_of_order' => 0, 'occupied' => 0, 'reserved' => 0, 'total' => 0];
    $rooms = [];
    foreach ($board as $r) {
        $hk = (string) ($r['hk_status'] ?? 'clean');
        $occupied = ($r['occupant_invoice'] ?? '') !== '';
        $reserved = !$occupied && (($r['reserved_invoice'] ?? '') !== '');
        $tally['total']++;
        if ($occupied) { $tally['occupied']++; }
        elseif ($reserved) { $tally['reserved']++; }
        if (isset($tally[$hk])) { $tally[$hk]++; }
        $rooms[] = [
            'id'               => (int) ($r['id'] ?? 0),
            'room_number'      => (string) ($r['room_number'] ?? ''),
            'room_type'        => (string) ($r['room_type'] ?? ''),
            'room_name'        => (string) ($r['room_name'] ?? ''),
            'floor'            => (string) ($r['floor'] ?? ''),
            'hk_status'        => $hk,
            'occupant_name'    => (string) ($r['occupant_name'] ?? ''),
            'occupant_invoice' => (string) ($r['occupant_invoice'] ?? ''),
            'reserved_name'    => (string) ($r['reserved_name'] ?? ''),
            'reserved_invoice' => (string) ($r['reserved_invoice'] ?? ''),
            'state'            => $occupied ? 'occupied' : ($reserved ? 'reserved' : 'vacant'),
        ];
    }
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'tally' => $tally, 'rooms' => $rooms]]);
});

// ---- GET /api/supplier/reservations ----------------------------------------
$router->get('/api/supplier/reservations', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can($db, 'reservations', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'You do not have access to reservations.'], 403);
    }

    $stayIds    = function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $owner) : [];
    $stayFilter = _supplier_api_validate_stay($stayIds);

    $filters = ['stay_id' => $stayFilter];
    $status  = (string) ($_GET['status'] ?? '');     // e.g. confirmed / pending
    if ($status !== '' && preg_match('/^[a-z_]+$/i', $status)) { $filters['status'] = $status; }

    $rows = function_exists('supplier_fetch_reservations')
        ? supplier_fetch_reservations($db, $stayIds, $filters, 200) : [];

    // Optional free-text filter on guest name / phone / invoice (applied in PHP so
    // we don't widen the owner-scoped query).
    $q = strtolower(trim((string) ($_GET['q'] ?? '')));
    if ($q !== '') {
        $rows = array_values(array_filter($rows, function ($r) use ($q) {
            $hay = strtolower(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')
                . ' ' . ($r['phone'] ?? '') . ' ' . ($r['invoice_id'] ?? '')));
            return strpos($hay, $q) !== false;
        }));
    }

    $propMap = _supplier_api_prop_map($db, $stayIds);
    supplier_api_json([
        'status' => true,
        'data'   => [
            'stay_id'      => $stayFilter,
            'count'        => count($rows),
            'reservations' => array_map(fn($r) => _supplier_api_serialize_resv($r, $propMap), $rows),
        ],
    ]);
});

// ---- GET /api/supplier/reservations/{invoiceId} ----------------------------
$router->get('/api/supplier/reservations/([A-Za-z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    supplier_api_authenticate($db);

    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
    if (!$booking) {
        supplier_api_json(['status' => false, 'message' => 'Reservation not found.'], 404);
    }
    // Resolve the hotel from the booking and run the ownership/IDOR guard on it.
    $hid = function_exists('supplier_reservation_hotel_id')
        ? supplier_reservation_hotel_id($booking['booking_data'] ?? null) : 0;
    if ($hid <= 0 || !supplier_can($db, 'reservations', 'view', $hid)) {
        supplier_api_json(['status' => false, 'message' => 'That reservation does not belong to your hotel.'], 403);
    }

    $bd = json_decode((string) ($booking['booking_data'] ?? ''), true);
    if (!is_array($bd)) { $bd = []; }
    $booking['_hotel_id'] = $hid;
    $booking['_checkin']  = (string) ($bd['checkin'] ?? '');
    $booking['_checkout'] = (string) ($bd['checkout'] ?? '');
    $booking['_no_show']  = !empty($bd['supplier_no_show']);
    $booking['_stay_state'] = (string) ($bd['pms_stay_state'] ?? '');

    $property = $db->get('stays', ['id', 'name', 'location', 'currency'], ['id' => $hid]);
    $canEdit  = supplier_can($db, 'reservations', 'edit', $hid);

    // Assigned physical room (if any).
    $assignedRoom = null;
    $assignedRoomId = (int) ($bd['pms_physical_room_id'] ?? 0);
    if ($assignedRoomId > 0) {
        $pr = $db->get('stays_physical_rooms', ['room_number', 'floor', 'hk_status'],
            ['id' => $assignedRoomId, 'stay_id' => $hid]);
        if ($pr) {
            $assignedRoom = [
                'room_number' => (string) ($pr['room_number'] ?? ''),
                'floor'       => (string) ($pr['floor'] ?? ''),
                'hk_status'   => (string) ($pr['hk_status'] ?? ''),
            ];
        }
    }

    // Folio (built on first view) — line items + running balance, via the existing helper.
    $folioItems = [];
    $folioTotals = ['charges' => 0.0, 'payments' => 0.0, 'balance' => 0.0];
    if (function_exists('folio_get_or_create')) {
        try {
            $folio = folio_get_or_create($db, (string) $invoiceId);
            $fid = is_array($folio) ? (int) ($folio['id'] ?? 0) : (int) $folio;
            if ($fid > 0) {
                $items = $db->select('stays_folio_items',
                    ['type', 'description', 'amount', 'void', 'created_at'],
                    ['folio_id' => $fid, 'ORDER' => ['id' => 'ASC']]) ?: [];
                foreach ($items as $it) {
                    if ((int) ($it['void'] ?? 0) === 1) { continue; }
                    $amt = round((float) $it['amount'], 2);
                    $type = (string) $it['type'];
                    $folioItems[] = [
                        'type'        => $type,
                        'description' => (string) ($it['description'] ?? ''),
                        'amount'      => $amt,
                        'created_at'  => (string) ($it['created_at'] ?? ''),
                    ];
                    // Payments reduce the balance; charges increase it.
                    if (in_array($type, ['payment', 'refund'], true)) { $folioTotals['payments'] += $amt; }
                    else { $folioTotals['charges'] += $amt; }
                }
                $folioTotals['balance'] = round($folioTotals['charges'] - $folioTotals['payments'], 2);
            }
        } catch (\Throwable $e) { error_log('supplier api folio ' . $invoiceId . ': ' . $e->getMessage()); }
    }

    $first = trim((string) ($booking['first_name'] ?? ''));
    $last  = trim((string) ($booking['last_name'] ?? ''));

    supplier_api_json([
        'status' => true,
        'data'   => [
            'invoice_id'    => (string) $invoiceId,
            'guest' => [
                'name'  => trim("$first $last") ?: 'Guest',
                'email' => (string) ($booking['email'] ?? ''),
                'phone' => (string) ($booking['phone'] ?? ''),
                'adults'=> (int) ($booking['adults'] ?? 0),
                'children' => (int) ($booking['childs'] ?? 0),
            ],
            'hotel' => [
                'id'       => $hid,
                'name'     => (string) ($property['name'] ?? ''),
                'location' => (string) ($property['location'] ?? ''),
            ],
            'checkin'        => (string) $booking['_checkin'],
            'checkout'       => (string) $booking['_checkout'],
            'stay_state'     => (string) $booking['_stay_state'],
            'no_show'        => (bool) $booking['_no_show'],
            'booking_status' => (string) ($booking['booking_status'] ?? ''),
            'payment_status' => (string) ($booking['payment_status'] ?? ''),
            'amount'         => round((float) ($booking['price_markup'] ?? 0), 2),
            'currency'       => (string) ($booking['currency_markup'] ?? ($property['currency'] ?? '')),
            'assigned_room'  => $assignedRoom,
            'can_edit'       => (bool) $canEdit,
            'folio' => [
                'items'   => $folioItems,
                'charges' => $folioTotals['charges'],
                'payments'=> $folioTotals['payments'],
                'balance' => $folioTotals['balance'],
            ],
        ],
    ]);
});
