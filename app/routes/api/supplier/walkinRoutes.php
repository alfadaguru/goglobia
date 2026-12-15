<?php
// ============================================================================
// app/routes/api/supplier/walkinRoutes.php
// GlobiaStay OS mobile — walk-in create (Phase 3).
//   GET  /api/supplier/stays/{id}/sellable-rooms   — room types + rate options
//   POST /api/supplier/walk-in                      — create a walk-in booking
//
// Faithful wrapper over the web walk-in handler
// (supplierReservationsRoutes.php:1216-1400). It preserves every OWNER RULE:
//   • reservations:edit gate on the target property (IDOR)
//   • COMPULSORY physical-room assignment (validated: property-owned, active,
//     assignable status, not in use) BEFORE creating the booking
//   • one booking = one room (qty forced to 1; groups are a different desk)
//   • submit_action: reserve | reserve_checkin | hold
//   • pricing/tax/exemption/markup resolved SERVER-SIDE by resv_create_walkin()
//     (client-sent prices are never trusted)
//   • post-create: hk_assign_room_to_booking() → optional folio_checkin()
// Auth is the Bearer JWT.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_validate_owned_stay')) {
    /** Authenticate, then confirm this login may create reservations for $stayId. */
    function _supplier_api_validate_owned_stay($db, int $stayId): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, 'reservations', 'edit', $stayId)) {
            supplier_api_json(['status' => false,
                'message' => 'You are not authorised to create reservations for that property.'], 403);
        }
    }
}

// ---- GET /api/supplier/stays/{id}/sellable-rooms ---------------------------
// The sellable room types for a property + their rate options, so the app can
// build the walk-in form (which room / which rate). Owner-scoped.
$router->get('/api/supplier/stays/([0-9]+)/sellable-rooms', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_validate_owned_stay($db, $stayId);

    $out = [];
    try {
        $rows = $db->select('stays_rooms',
            ['id', 'room_type_id', 'room_name', 'bed_config', 'view_type', 'room_options'],
            ['stay_id' => $stayId]) ?: [];
        $roomTypes = [];
        try {
            foreach ($db->select('stays_settings', ['id', 'name'], ['setting_type' => 'room_type']) ?: [] as $rt) {
                $roomTypes[(int) $rt['id']] = (string) $rt['name'];
            }
        } catch (\Throwable $e) { /* ignore */ }

        foreach ($rows as $r) {
            $opts = json_decode((string) ($r['room_options'] ?? ''), true);
            $options = [];
            if (is_array($opts)) {
                foreach ($opts as $o) {
                    if (!is_array($o)) { continue; }
                    $oid = (int) ($o['id'] ?? ($o['option_id'] ?? 0));
                    if ($oid <= 0) { continue; }
                    $options[] = [
                        'id'    => $oid,
                        'name'  => (string) ($o['name'] ?? ($o['option_name'] ?? 'Rate')),
                        'price' => round((float) ($o['price'] ?? ($o['rate'] ?? 0)), 2),
                        'board' => (string) ($o['board'] ?? ($o['meal'] ?? '')),
                    ];
                }
            }
            $out[] = [
                'room_id'   => (int) ($r['id'] ?? 0),
                'room_name' => (string) ($r['room_name'] ?? ''),
                'room_type' => $roomTypes[(int) $r['room_type_id']] ?? ('Room type ' . (int) $r['room_type_id']),
                'bed_config'=> (string) ($r['bed_config'] ?? ''),
                'view_type' => (string) ($r['view_type'] ?? ''),
                'options'   => $options,
            ];
        }
    } catch (\Throwable $e) { error_log('supplier api sellable-rooms ' . $stayId . ': ' . $e->getMessage()); }

    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'rooms' => $out]]);
});

// ---- GET /api/supplier/stays/{id}/assignable-rooms?room_type_id= -----------
// Physical rooms that can be assigned for a given room TYPE at this property
// (walk-in room picker). Same owner-scoped helper the web walk-in form uses.
$router->get('/api/supplier/stays/([0-9]+)/assignable-rooms', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_validate_owned_stay($db, $stayId);
    $roomTypeId = (int) ($_GET['room_type_id'] ?? 0);

    $rooms = [];
    if ($roomTypeId > 0 && function_exists('hk_assignable_rooms')) {
        foreach (hk_assignable_rooms($db, $stayId, $roomTypeId) as $r) {
            $rooms[] = [
                'id'          => (int) ($r['id'] ?? 0),
                'room_number' => (string) ($r['room_number'] ?? ''),
                'floor'       => (string) ($r['floor'] ?? ''),
                'hk_status'   => (string) ($r['hk_status'] ?? ''),
            ];
        }
    }
    supplier_api_json(['status' => true,
        'data' => ['stay_id' => $stayId, 'room_type_id' => $roomTypeId, 'rooms' => $rooms]]);
});

// ---- POST /api/supplier/walk-in --------------------------------------------
// Body (JSON): stay_id, room_id, option_id, physical_room_id (REQUIRED),
//   checkin, checkout, first_name, last_name, phone, email, adults, children,
//   submit_action (reserve|reserve_checkin|hold), tender, pay_type, pay_amount,
//   pay_percent, discount_value, discount_type, notes, customer_id, guest_id.
$router->post('/api/supplier/walk-in', function () use ($SECURE, $db) {
    $in     = supplier_api_body();
    $stayId = (int) ($in['stay_id'] ?? 0);
    _supplier_api_validate_owned_stay($db, $stayId);

    if (!function_exists('resv_create_walkin')) {
        supplier_api_json(['status' => false, 'message' => 'Reservation engine unavailable.'], 503);
    }

    // One booking = one room (owner rule). More than one room is a group booking.
    if ((int) ($in['qty'] ?? 1) > 1) {
        supplier_api_json(['status' => false,
            'message' => 'More than one room is a group booking — use the group desk.'], 422);
    }

    // COMPULSORY room assignment (owner rule) — validate the room BEFORE booking,
    // identically to the web handler (property-owned, active, assignable, not in use).
    $prid = (int) ($in['physical_room_id'] ?? 0);
    if ($prid <= 0) {
        supplier_api_json(['status' => false,
            'message' => 'Pick a room number — every walk-in must be assigned a room.'], 422);
    }
    $physRoom = $db->get('stays_physical_rooms', ['id', 'hk_status'],
        ['id' => $prid, 'stay_id' => $stayId, 'active' => 1]);
    if (!$physRoom) {
        supplier_api_json(['status' => false,
            'message' => 'That room is not available for this property. Pick another.'], 422);
    }
    $assignable = function_exists('hk_assignable_statuses') ? hk_assignable_statuses() : ['clean', 'inspected', 'vacant'];
    $inUse = function_exists('hk_rooms_in_use') ? hk_rooms_in_use($db, $stayId) : [];
    if (!in_array((string) ($physRoom['hk_status'] ?? ''), $assignable, true) || isset($inUse[$prid])) {
        supplier_api_json(['status' => false,
            'message' => 'That room is occupied or not ready. Pick an available room.'], 422);
    }

    $submitAction = (string) ($in['submit_action'] ?? 'reserve');
    $isHold      = ($submitAction === 'hold');
    $wantCheckin = ($submitAction === 'reserve_checkin');

    // Create the booking — the engine owns pricing, markup, tax, exemptions,
    // oversell hold, and desk settlement. We pass desk inputs through verbatim.
    $res = resv_create_walkin($db, $stayId, [
        'hold'        => $isHold,
        'room_id'     => (int) ($in['room_id'] ?? 0),
        'option_id'   => (int) ($in['option_id'] ?? 0),
        'qty'         => 1,
        'checkin'     => (string) ($in['checkin'] ?? ''),
        'checkout'    => (string) ($in['checkout'] ?? ''),
        'first_name'  => (string) ($in['first_name'] ?? ''),
        'last_name'   => (string) ($in['last_name'] ?? ''),
        'email'       => (string) ($in['email'] ?? ''),
        'phone'       => (string) ($in['phone'] ?? ''),
        'phone_country_code' => (string) ($in['phone_country_code'] ?? ''),
        'adults'      => (int) ($in['adults'] ?? 1),
        'children'    => (int) ($in['children'] ?? 0),
        'source'      => (string) ($in['source'] ?? 'walk_in'),
        'notes'       => (string) ($in['notes'] ?? ''),
        'customer_id' => (int) ($in['customer_id'] ?? 0),
        'guest_id'    => (int) ($in['guest_id'] ?? 0),
        'discount_value'    => (float) ($in['discount_value'] ?? 0),
        'discount_type'     => (($in['discount_type'] ?? 'amount') === 'percent') ? 'percent' : 'amount',
        'discount_override' => !empty($in['discount_override']),
        'payment_method_id' => (int) ($in['payment_method_id'] ?? 0),
        'tender'            => (string) ($in['tender'] ?? ''),
        'pay_type'          => (string) ($in['pay_type'] ?? ''),
        'pay_amount'        => (float) ($in['pay_amount'] ?? 0),
        'pay_percent'       => (float) ($in['pay_percent'] ?? 0),
        'mark_paid'         => !empty($in['mark_paid']),
    ]);

    if (empty($res['ok']) || empty($res['invoice_id'])) {
        supplier_api_json(['status' => false,
            'message' => (string) ($res['message'] ?? 'Could not create the reservation.')], 422);
    }
    $invoiceId = (string) $res['invoice_id'];

    // Assign the (validated) physical room via the canonical helper — it re-checks
    // availability, so the only failure now is a race (room taken meanwhile).
    $assignedOk = false; $assignNote = '';
    if (function_exists('hk_assign_room_to_booking')) {
        $assignedOk = (bool) hk_assign_room_to_booking($db, $invoiceId, $prid, $stayId);
        $assignNote = $assignedOk ? '' : ' That room was just taken — assign another from the booking.';
    }

    // Check in only AFTER a successful room assignment (a guest can't be checked
    // in without a room), honouring the one-room-per-guest conflict guard.
    $stayState = $isHold ? 'held' : 'confirmed';
    $checkinNote = '';
    if ($wantCheckin && $assignedOk && function_exists('folio_checkin')) {
        $conflict = function_exists('guest_active_checkin_conflict')
            ? guest_active_checkin_conflict($db, $invoiceId) : null;
        if ($conflict !== null) {
            $where = !empty($conflict['room_number']) ? ' (room ' . $conflict['room_number'] . ')' : '';
            $checkinNote = ' This guest is already checked into another room' . $where . '.';
        } elseif (folio_checkin($db, $invoiceId)) {
            $stayState = 'checked_in';
        }
    }

    supplier_api_json([
        'status' => true,
        'data'   => [
            'invoice_id'      => $invoiceId,
            'stay_id'         => $stayId,
            'is_hold'         => (bool) ($res['is_hold'] ?? $isHold),
            'hold_expires_at' => (string) ($res['hold_expires_at'] ?? ''),
            'stay_state'      => $stayState,
            'room_assigned'   => $assignedOk,
            'physical_room_id'=> $prid,
            'balance'         => isset($res['balance']) ? round((float) $res['balance'], 2) : null,
            'message'         => 'Reservation created.' . $assignNote . $checkinNote,
        ],
    ]);
});
