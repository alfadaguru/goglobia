<?php
// ============================================================================
// app/routes/api/supplier/housekeepingRoutes.php
// GlobiaStay OS mobile — housekeeping ACTIONS (P1).
//   GET  /api/supplier/stays/{id}/hk/statuses              — status model + transitions
//   POST /api/supplier/stays/{id}/hk/room/{prid}/status    — set clean/dirty/inspected/OOO
//   POST /api/supplier/reservations/{inv}/room-move        — move an in-house guest
//   GET  /api/supplier/stays/{id}/hk/tasks?date=           — task board (auto-generates)
//   POST /api/supplier/stays/{id}/hk/tasks/{taskId}/assign — assign an attendant
//   POST /api/supplier/stays/{id}/hk/tasks/{taskId}/status — pending→in_progress→done…
//   POST /api/supplier/stays/{id}/hk/tasks/{taskId}/inspect— supervisor pass/fail
//
// Thin wrappers over the proven engine (supplier_housekeeping.php +
// supplier_hk_ext.php): hk_room_set_status, hk_assign_room_to_booking,
// hk_generate_tasks, hk_tasks_for_board, hk_task_assign, hk_task_set_status,
// hk_task_inspect. Every write re-runs supplier_can() on the resolved stay.
// NOTE the deliberate RBAC split (mirrors the web): room STATUS is
// 'housekeeping','edit'; a guest ROOM-MOVE is 'reservations','edit'.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_hk_guard_stay')) {
    /** Authenticate, then require the given action on the stay (0 = orgwide). */
    function _supplier_api_hk_guard_stay($db, int $stayId, string $module, string $action): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, $module, $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
        }
    }
}

// ---- GET /api/supplier/stays/{id}/hk/statuses ------------------------------
// The housekeeping status model + the legal manual transitions, so the app only
// ever offers a button the engine will accept (it validates again server-side).
$router->get('/api/supplier/stays/([0-9]+)/hk/statuses', function ($stayId) use ($SECURE, $db) {
    _supplier_api_hk_guard_stay($db, (int) $stayId, 'housekeeping', 'view');
    $statuses = function_exists('hk_statuses') ? hk_statuses() : [];
    $transitions = [];
    foreach (array_keys($statuses) as $from) {
        $to = [];
        foreach (array_keys($statuses) as $cand) {
            if ($cand !== $from && function_exists('hk_status_transition_ok') && hk_status_transition_ok($from, $cand)) {
                $to[] = $cand;
            }
        }
        $transitions[$from] = $to;
    }
    supplier_api_json(['status' => true, 'data' => [
        'statuses'    => $statuses,       // key => label
        'transitions' => $transitions,    // from => [allowed to…]
    ]]);
});

// ---- POST /api/supplier/stays/{id}/hk/room/{prid}/status -------------------
// Body: { "to": "clean|dirty|inspected|out_of_order" }
$router->post('/api/supplier/stays/([0-9]+)/hk/room/([0-9]+)/status', function ($stayId, $prid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $prid = (int) $prid;
    _supplier_api_hk_guard_stay($db, $stayId, 'housekeeping', 'edit');
    $in = supplier_api_body();
    $to = strtolower(trim((string) ($in['to'] ?? '')));
    if (!function_exists('hk_statuses') || !isset(hk_statuses()[$to])) {
        supplier_api_json(['status' => false, 'message' => 'Unknown housekeeping status.'], 422);
    }
    $actor = (string) ($_SESSION['user_id'] ?? '');
    $ok = function_exists('hk_room_set_status') && hk_room_set_status($db, $prid, $stayId, $to, $actor);
    if (!$ok) {
        supplier_api_json(['status' => false,
            'message' => 'That status change isn’t allowed from the room’s current state (or the room isn’t yours).'], 422);
    }
    supplier_api_json(['status' => true, 'data' => [
        'physical_room_id' => $prid, 'hk_status' => $to, 'message' => 'Room marked ' . hk_statuses()[$to] . '.',
    ]]);
});

// ---- POST /api/supplier/reservations/{inv}/room-move -----------------------
// Body: { "to_room_id": <int> }. Moves an in-house guest to another physical
// room (and the engine marks the old room dirty). RBAC: reservations/edit.
$router->post('/api/supplier/reservations/([A-Za-z0-9]+)/room-move', function ($invoiceId) use ($SECURE, $db) {
    supplier_api_authenticate($db);
    $booking = $db->get('bookings', ['invoice_id', 'booking_data', 'module_type'], ['invoice_id' => $invoiceId]);
    if (!$booking) { supplier_api_json(['status' => false, 'message' => 'Reservation not found.'], 404); }
    $hid = function_exists('supplier_reservation_hotel_id')
        ? supplier_reservation_hotel_id($booking['booking_data'] ?? null) : 0;
    $moduleType = strtolower((string) ($booking['module_type'] ?? ''));
    if ($hid <= 0 || !in_array($moduleType, ['stays', 'hotels'], true)
        || !supplier_can($db, 'reservations', 'edit', $hid)) {
        supplier_api_json(['status' => false, 'message' => 'That reservation is not for one of your properties.'], 403);
    }

    $in = supplier_api_body();
    $toRoom = (int) ($in['to_room_id'] ?? 0);
    if ($toRoom <= 0) { supplier_api_json(['status' => false, 'message' => 'Pick a room to move to.'], 422); }

    // Record the old room so we can report + mark it dirty (same as the web route).
    $bd = json_decode((string) ($booking['booking_data'] ?? ''), true);
    $fromRoom = is_array($bd) ? (int) ($bd['pms_physical_room_id'] ?? 0) : 0;

    $ok = function_exists('hk_assign_room_to_booking') && hk_assign_room_to_booking($db, (string) $invoiceId, $toRoom, $hid);
    if (!$ok) {
        supplier_api_json(['status' => false,
            'message' => 'That room isn’t available (occupied, not ready, or has a date conflict).'], 422);
    }
    // Old room → dirty (unless out-of-order), mirroring supplierHousekeepingRoutes.php.
    if ($fromRoom > 0 && $fromRoom !== $toRoom) {
        try {
            $old = $db->get('stays_physical_rooms', ['hk_status'], ['id' => $fromRoom, 'stay_id' => $hid]);
            if ($old && (string) $old['hk_status'] !== 'out_of_order') {
                $db->update('stays_physical_rooms',
                    ['hk_status' => 'dirty', 'updated_at' => date('Y-m-d H:i:s')],
                    ['id' => $fromRoom, 'stay_id' => $hid]);
            }
        } catch (\Throwable $e) { error_log('api room-move old-room dirty ' . $invoiceId . ': ' . $e->getMessage()); }
    }
    supplier_api_json(['status' => true, 'data' => [
        'invoice_id' => (string) $invoiceId, 'from_room_id' => $fromRoom, 'to_room_id' => $toRoom,
        'message' => 'Guest moved. Previous room marked dirty.',
    ]]);
});

// ---- GET /api/supplier/stays/{id}/hk/tasks?date= ---------------------------
// The housekeeping task board for a date. Auto-generates today's tasks first
// (idempotent) when the caller can edit, exactly like the web board.
$router->get('/api/supplier/stays/([0-9]+)/hk/tasks', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_hk_guard_stay($db, $stayId, 'housekeeping', 'view');
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date'] ?? '')) ? (string) $_GET['date'] : date('Y-m-d');

    $generated = ['created' => 0, 'skipped' => 0];
    if (supplier_can($db, 'housekeeping', 'edit', $stayId) && function_exists('hk_generate_tasks')) {
        try { $generated = hk_generate_tasks($db, $stayId, $date); } catch (\Throwable $e) { error_log('api hk gen: ' . $e->getMessage()); }
    }
    $tasks = function_exists('hk_tasks_for_board') ? hk_tasks_for_board($db, $stayId, $date) : [];
    $out = array_map(function ($t) {
        return [
            'id'              => (int) ($t['id'] ?? 0),
            'physical_room_id'=> (int) ($t['physical_room_id'] ?? 0),
            'room_number'     => (string) ($t['room_number'] ?? ''),
            'floor'           => (string) ($t['floor'] ?? ''),
            'invoice_id'      => (string) ($t['invoice_id'] ?? ''),
            'task_type'       => (string) ($t['task_type'] ?? ''),
            'status'          => (string) ($t['status'] ?? ''),
            'priority'        => (string) ($t['priority'] ?? ''),
            'attendant'       => (string) ($t['attendant'] ?? ''),
            'checklist_total' => (int) ($t['checklist_total'] ?? 0),
            'checklist_done'  => (int) ($t['checklist_done'] ?? 0),
            'minutes'         => isset($t['minutes']) ? (int) $t['minutes'] : null,
            'notes'           => (string) ($t['notes'] ?? ''),
        ];
    }, $tasks);
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId, 'date' => $date, 'generated' => $generated, 'tasks' => $out,
    ]]);
});

// ---- POST /api/supplier/stays/{id}/hk/tasks/{taskId}/assign ----------------
// Body: { "attendant": "<name>" }  (empty string clears)
$router->post('/api/supplier/stays/([0-9]+)/hk/tasks/([0-9]+)/assign', function ($stayId, $taskId) use ($SECURE, $db) {
    $stayId = (int) $stayId; $taskId = (int) $taskId;
    _supplier_api_hk_guard_stay($db, $stayId, 'housekeeping', 'edit');
    $in = supplier_api_body();
    $attendant = trim((string) ($in['attendant'] ?? ''));
    $ok = function_exists('hk_task_assign') && hk_task_assign($db, $taskId, $stayId, $attendant);
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not assign the task.'], 422); }
    supplier_api_json(['status' => true, 'data' => [
        'task_id' => $taskId, 'attendant' => $attendant,
        'message' => $attendant === '' ? 'Attendant cleared.' : 'Assigned to ' . $attendant . '.',
    ]]);
});

// ---- POST /api/supplier/stays/{id}/hk/tasks/{taskId}/status ----------------
// Body: { "to": "pending|in_progress|done|dnd|refused|…" }
$router->post('/api/supplier/stays/([0-9]+)/hk/tasks/([0-9]+)/status', function ($stayId, $taskId) use ($SECURE, $db) {
    $stayId = (int) $stayId; $taskId = (int) $taskId;
    _supplier_api_hk_guard_stay($db, $stayId, 'housekeeping', 'edit');
    $in = supplier_api_body();
    $to = strtolower(trim((string) ($in['to'] ?? '')));
    if ($to === '') { supplier_api_json(['status' => false, 'message' => 'Missing target status.'], 422); }
    $actor = (string) ($_SESSION['user_id'] ?? '');
    $ok = function_exists('hk_task_set_status') && hk_task_set_status($db, $taskId, $stayId, $to, $actor);
    if (!$ok) {
        supplier_api_json(['status' => false, 'message' => 'That task status change isn’t allowed from its current state.'], 422);
    }
    supplier_api_json(['status' => true, 'data' => ['task_id' => $taskId, 'status' => $to, 'message' => 'Task updated.']]);
});

// ---- POST /api/supplier/stays/{id}/hk/tasks/{taskId}/inspect ---------------
// Body: { "result": "pass"|"fail", "fail_reason": "<text optional>" }
// A PASS moves the room to 'inspected'; a FAIL leaves it dirty for rework.
$router->post('/api/supplier/stays/([0-9]+)/hk/tasks/([0-9]+)/inspect', function ($stayId, $taskId) use ($SECURE, $db) {
    $stayId = (int) $stayId; $taskId = (int) $taskId;
    _supplier_api_hk_guard_stay($db, $stayId, 'housekeeping', 'edit');
    $in = supplier_api_body();
    $pass = strtolower(trim((string) ($in['result'] ?? ''))) === 'pass';
    $reason = (string) ($in['fail_reason'] ?? '');
    $inspector = (string) ($_SESSION['user_id'] ?? '');
    $ok = function_exists('hk_task_inspect') && hk_task_inspect($db, $taskId, $stayId, $pass, $inspector, $reason);
    if (!$ok) {
        supplier_api_json(['status' => false, 'message' => 'Inspection failed — the task must be marked done first.'], 422);
    }
    supplier_api_json(['status' => true, 'data' => [
        'task_id' => $taskId, 'result' => $pass ? 'pass' : 'fail',
        'message' => $pass ? 'Passed — room marked inspected.' : 'Failed — room stays dirty for rework.',
    ]]);
});
