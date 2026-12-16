<?php
// ============================================================================
// app/routes/api/supplier/facilitiesRoutes.php
// GlobiaStay OS mobile — P5 property-scoped: kitchen, laundry, spa, assets,
// lost & found, minibar.
//   KITCHEN   GET  /stays/{id}/kitchen                ingredients + recipes
//             POST /stays/{id}/kitchen/wastage        log wastage (internal cost)
//   LAUNDRY   GET  /stays/{id}/linen                  linen items + moves
//             POST /stays/{id}/linen/move             stock move (receive/issue/…)
//   SPA       GET  /stays/{id}/spa                    services + resources + appts
//             POST /stays/{id}/spa/book               book an appointment
//             POST /stays/{id}/spa/appointments/{id}/status
//   ASSETS    GET  /stays/{id}/assets                 fixed assets
//             POST /stays/{id}/assets                 add
//             POST /stays/{id}/assets/{id}/condition  set condition
//   LOST&FOUND GET /stays/{id}/lost-found             + POST add / {id}/status
//   MINIBAR   GET  /stays/{id}/minibar                items + par + movements
//             POST /stays/{id}/minibar/par            set a room par
//             POST /stays/{id}/minibar/consume        charge a consumed item (folio)
//             POST /stays/{id}/minibar/replenish      restock (stock)
//
// Thin wrappers. The ONE folio charge exposed — minibar consume — was verified:
// price always from the catalogue row, folio re-confirmed to belong to the stay,
// open-only, charge-then-record. Spa/laundry charge-to-room are DESKTOP-ONLY.
// Kitchen wastage/requisition are internal cost records (no GL/stock decrement).
// RBAC per module (kitchen/laundry/spa/assets/lostfound/minibar), property-scoped.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_fac_guard')) {
    function _supplier_api_fac_guard($db, int $stayId, string $module, string $action): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, $module, $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
        }
    }
}

// ===== KITCHEN ===============================================================

$router->get('/api/supplier/stays/([0-9]+)/kitchen', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'kitchen', 'view');
    $ingredients = function_exists('kitchen_ingredient_list') ? kitchen_ingredient_list($db, [$stayId]) : [];
    $recipes = function_exists('recipe_list') ? recipe_list($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'ingredients' => array_map(fn($i) => [
            'id' => (int) ($i['id'] ?? 0), 'name' => (string) ($i['name'] ?? ''), 'unit' => (string) ($i['unit'] ?? ''),
            'unit_cost' => round((float) ($i['unit_cost'] ?? 0), 2), 'active' => (int) ($i['active'] ?? 0) === 1,
        ], (array) $ingredients),
        'recipes' => array_map(fn($r) => [
            'id' => (int) ($r['id'] ?? 0), 'name' => (string) ($r['name'] ?? ''),
            'sell_price' => round((float) ($r['sell_price'] ?? 0), 2),
        ], (array) $recipes),
        'waste_reasons' => function_exists('kitchen_waste_reasons') ? kitchen_waste_reasons() : [],
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/kitchen/wastage', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'kitchen', 'edit');
    $in = supplier_api_body();
    $id = function_exists('kitchen_waste_post') ? kitchen_waste_post($db, $stayId,
        (int) ($in['ingredient_id'] ?? 0), round((float) ($in['qty'] ?? 0), 3),
        (string) ($in['reason'] ?? 'other'), (string) ($in['note'] ?? '')) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not log wastage.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Wastage logged.']]);
});

// ===== LAUNDRY / LINEN =======================================================

$router->get('/api/supplier/stays/([0-9]+)/linen', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'laundry', 'view');
    $items = function_exists('linen_items_list') ? linen_items_list($db, [$stayId]) : [];
    $moves = function_exists('linen_moves_list') ? linen_moves_list($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'items' => array_map(fn($i) => [
            'id' => (int) ($i['id'] ?? 0), 'name' => (string) ($i['name'] ?? ''),
            'par_level' => (int) ($i['par_level'] ?? 0), 'on_hand' => (int) ($i['on_hand'] ?? 0),
        ], (array) $items),
        'move_types' => function_exists('linen_move_types') ? linen_move_types() : [],
        'moves' => array_map(fn($m) => [
            'item' => (string) ($m['item_name'] ?? ($m['name'] ?? '')), 'type' => (string) ($m['move_type'] ?? ($m['type'] ?? '')),
            'qty' => (int) ($m['qty'] ?? 0), 'created_at' => (string) ($m['created_at'] ?? ''),
        ], array_slice((array) $moves, 0, 30)),
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/linen/move', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'laundry', 'edit');
    $in = supplier_api_body();
    $type = strtolower(trim((string) ($in['type'] ?? '')));
    $ok = function_exists('linen_move') && linen_move($db, $stayId, (int) ($in['item_id'] ?? 0), $type, (int) ($in['qty'] ?? 0), []);
    supplier_api_json(['status' => $ok, 'data' => ['message' => $ok ? 'Linen move recorded.' : 'Could not record the move.']], $ok ? 200 : 422);
});

// ===== SPA ===================================================================

$router->get('/api/supplier/stays/([0-9]+)/spa', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'spa', 'view');
    $services = function_exists('service_list') ? service_list($db, [$stayId]) : [];
    $resources = function_exists('spa_resource_list') ? spa_resource_list($db, [$stayId]) : [];
    $appts = function_exists('spa_appointment_list') ? spa_appointment_list($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'services' => array_map(fn($s) => [
            'id' => (int) ($s['id'] ?? 0), 'name' => (string) ($s['name'] ?? ''), 'price' => round((float) ($s['price'] ?? 0), 2),
            'duration_min' => (int) ($s['duration_min'] ?? 0),
        ], (array) $services),
        'resources' => array_map(fn($r) => [
            'id' => (int) ($r['id'] ?? 0), 'name' => (string) ($r['name'] ?? ''), 'active' => (int) ($r['active'] ?? 0) === 1,
        ], (array) $resources),
        'appointments' => array_map(fn($a) => [
            'id' => (int) ($a['id'] ?? 0), 'guest_name' => (string) ($a['guest_name'] ?? ''),
            'start_time' => (string) ($a['start_time'] ?? ''), 'status' => (string) ($a['status'] ?? ''),
        ], array_slice((array) $appts, 0, 50)),
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/spa/book', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'spa', 'edit');
    $in = supplier_api_body();
    $res = function_exists('spa_appointment_book') ? spa_appointment_book($db, $stayId,
        (int) ($in['service_id'] ?? 0), (int) ($in['resource_id'] ?? 0), [
            'start_time' => (string) ($in['start_time'] ?? ''),
            'end_time'   => (string) ($in['end_time'] ?? ''),
            'guest_name' => (string) ($in['guest_name'] ?? ''),
            'invoice_id' => (string) ($in['invoice_id'] ?? ''),
        ]) : ['ok' => false, 'error' => 'Unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => ['id' => (int) ($res['id'] ?? 0),
        'message' => $ok ? 'Appointment booked.' : (string) ($res['error'] ?? 'Could not book.')]], $ok ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/spa/appointments/([0-9]+)/status', function ($stayId, $aid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $aid = (int) $aid;
    _supplier_api_fac_guard($db, $stayId, 'spa', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('spa_appointment_set_status') && spa_appointment_set_status($db, $aid, $stayId, (string) ($in['status'] ?? ''));
    supplier_api_json(['status' => $ok, 'data' => ['id' => $aid, 'message' => $ok ? 'Updated.' : 'Could not update.']], $ok ? 200 : 422);
});

// ===== ASSETS ================================================================

$router->get('/api/supplier/stays/([0-9]+)/assets', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'assets', 'view');
    $assets = function_exists('asset_list') ? asset_list($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'assets' => array_map(fn($a) => [
            'id' => (int) ($a['id'] ?? 0), 'name' => (string) ($a['name'] ?? ''), 'category' => (string) ($a['category'] ?? ''),
            'location' => (string) ($a['location'] ?? ''), 'condition' => (string) ($a['condition_status'] ?? ''),
            'status' => (string) ($a['status'] ?? ''), 'asset_tag' => (string) ($a['asset_tag'] ?? ''),
            'purchase_cost' => round((float) ($a['purchase_cost'] ?? 0), 2),
        ], (array) $assets),
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/assets', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'assets', 'edit');
    $in = supplier_api_body();
    if (trim((string) ($in['name'] ?? '')) === '') { supplier_api_json(['status' => false, 'message' => 'An asset name is required.'], 422); }
    $id = function_exists('asset_add') ? asset_add($db, $stayId, [
        'name' => (string) ($in['name'] ?? ''), 'category' => (string) ($in['category'] ?? ''),
        'location' => (string) ($in['location'] ?? ''), 'purchase_cost' => round((float) ($in['purchase_cost'] ?? 0), 2),
        'purchase_date' => (string) ($in['purchase_date'] ?? ''),
    ]) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not add the asset.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Asset added.']]);
});

$router->post('/api/supplier/stays/([0-9]+)/assets/([0-9]+)/condition', function ($stayId, $aid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $aid = (int) $aid;
    _supplier_api_fac_guard($db, $stayId, 'assets', 'edit');
    $in = supplier_api_body();
    $cond = strtolower(trim((string) ($in['condition'] ?? '')));
    if (!in_array($cond, ['in_service', 'maintenance', 'retired'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Condition must be in_service, maintenance or retired.'], 422);
    }
    $ok = function_exists('asset_set_condition') && asset_set_condition($db, $aid, $stayId, $cond);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $aid, 'condition' => $cond, 'message' => $ok ? 'Updated.' : 'Could not update.']], $ok ? 200 : 422);
});

// ===== LOST & FOUND ==========================================================

$router->get('/api/supplier/stays/([0-9]+)/lost-found', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'lostfound', 'view');
    $items = function_exists('lostfound_list') ? lostfound_list($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'items' => array_map(fn($x) => [
            'id' => (int) ($x['id'] ?? 0), 'name' => (string) ($x['item'] ?? ''),
            'found_location' => (string) ($x['found_location'] ?? ''), 'status' => (string) ($x['status'] ?? ''),
            'guest_name' => (string) ($x['guest_name'] ?? ''), 'created_at' => (string) ($x['created_at'] ?? ''),
        ], (array) $items),
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/lost-found', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'lostfound', 'edit');
    $in = supplier_api_body();
    if (trim((string) ($in['name'] ?? '')) === '') { supplier_api_json(['status' => false, 'message' => 'Describe the item.'], 422); }
    // Engine field names: item / found_location / found_date / guest_name / notes.
    $id = function_exists('lostfound_add') ? lostfound_add($db, $stayId, [
        'item' => (string) ($in['name'] ?? ''),
        'found_location' => (string) ($in['location_found'] ?? ($in['found_location'] ?? '')),
        'guest_name' => (string) ($in['guest_name'] ?? ''), 'notes' => (string) ($in['notes'] ?? ''),
    ]) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not log the item.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Item logged.']]);
});

$router->post('/api/supplier/stays/([0-9]+)/lost-found/([0-9]+)/status', function ($stayId, $lid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $lid = (int) $lid;
    _supplier_api_fac_guard($db, $stayId, 'lostfound', 'edit');
    $in = supplier_api_body();
    $status = strtolower(trim((string) ($in['status'] ?? '')));
    if (!in_array($status, ['stored', 'claimed', 'returned', 'disposed'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Status must be stored, claimed, returned or disposed.'], 422);
    }
    $ok = function_exists('lostfound_set_status') && lostfound_set_status($db, $lid, $stayId, $status);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $lid, 'status' => $status, 'message' => $ok ? 'Updated.' : 'Could not update.']], $ok ? 200 : 422);
});

// ===== MINIBAR ===============================================================

$router->get('/api/supplier/stays/([0-9]+)/minibar', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'minibar', 'view');
    $items = function_exists('minibar_list') ? minibar_list($db, [$stayId]) : [];
    $pars  = function_exists('minibar_par_list') ? minibar_par_list($db, [$stayId]) : [];
    $moves = function_exists('minibar_movements_list') ? minibar_movements_list($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'items' => array_map(fn($i) => [
            'id' => (int) ($i['id'] ?? 0), 'name' => (string) ($i['name'] ?? ''),
            'price' => round((float) ($i['price'] ?? 0), 2), 'active' => (int) ($i['active'] ?? 0) === 1,
        ], (array) $items),
        'par' => array_map(fn($p) => [
            'room_number' => (string) ($p['room_number'] ?? ''), 'item_id' => (int) ($p['item_id'] ?? 0),
            'par_qty' => (int) ($p['par_qty'] ?? 0),
        ], (array) $pars),
        'movements' => array_map(fn($m) => [
            'kind' => (string) ($m['move_type'] ?? ''), 'qty' => (int) ($m['qty'] ?? 0),
            'room_number' => (string) ($m['room_number'] ?? ''), 'amount' => round((float) ($m['amount'] ?? 0), 2),
            'created_at' => (string) ($m['created_at'] ?? ''),
        ], array_slice((array) $moves, 0, 30)),
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/minibar/par', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'minibar', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('minibar_set_par') && minibar_set_par($db, $stayId, (int) ($in['item_id'] ?? 0),
        (string) ($in['room_number'] ?? ''), (int) ($in['par_qty'] ?? 0));
    supplier_api_json(['status' => $ok, 'data' => ['message' => $ok ? 'Par set.' : 'Could not set par.']], $ok ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/minibar/consume', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'minibar', 'edit');
    $in = supplier_api_body();
    $invoiceId = (string) ($in['invoice_id'] ?? '');
    if ($invoiceId === '') { supplier_api_json(['status' => false, 'message' => 'Pick the guest (reservation) to charge.'], 422); }
    $res = function_exists('minibar_post_consumption') ? minibar_post_consumption($db, $stayId,
        (int) ($in['item_id'] ?? 0), $invoiceId, (int) ($in['qty'] ?? 1), (string) ($in['room_number'] ?? ''), 1)
        : ['ok' => false, 'message' => 'Unavailable.', 'amount' => 0];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => ['amount' => round((float) ($res['amount'] ?? 0), 2),
        'message' => (string) ($res['message'] ?? '')]], $ok ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/minibar/replenish', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_fac_guard($db, $stayId, 'minibar', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('minibar_replenish') && minibar_replenish($db, $stayId, (int) ($in['item_id'] ?? 0),
        (string) ($in['room_number'] ?? ''), (int) ($in['qty'] ?? 0));
    supplier_api_json(['status' => $ok, 'data' => ['message' => $ok ? 'Replenished.' : 'Could not replenish.']], $ok ? 200 : 422);
});
