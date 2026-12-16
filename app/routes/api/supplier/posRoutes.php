<?php
// ============================================================================
// app/routes/api/supplier/posRoutes.php
// GlobiaStay OS mobile — POS / F&B (P1).
//   GET  /api/supplier/stays/{id}/pos/outlets                 — outlets for a property
//   GET  /api/supplier/stays/{id}/pos/outlets/{oid}/menu      — an outlet's menu
//   GET  /api/supplier/stays/{id}/pos/charge-targets          — in-house guests (room charge)
//   POST /api/supplier/stays/{id}/pos/orders                  — open an order
//   GET  /api/supplier/stays/{id}/pos/orders/{orderId}        — order lines + total
//   POST /api/supplier/stays/{id}/pos/orders/{orderId}/items  — add a menu item
//   POST /api/supplier/stays/{id}/pos/orders/{orderId}/void   — void an open order
//   POST /api/supplier/stays/{id}/pos/orders/{orderId}/settle — cash OR charge-to-room
//
// Thin wrappers over the proven engine (supplier_pos.php + supplier_pos_ext.php):
// pos_order_create, pos_order_add_item, pos_order_total, pos_order_void,
// pos_order_settle_ext (superset — honours adjustments, handles cash + room),
// pos_checked_in_reservations. Charge-to-room posts the server-computed total to
// the guest folio via folio_add_item — the SAME money sink the desk uses. The
// client never supplies an amount. Every call is scoped by supplier_can('pos',…).
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_pos_guard')) {
    /** Authenticate + require pos/{action} on the stay, and return a validated outlet row
     *  when $outletId is given (owned by the stay) — else 403/404s itself. */
    function _supplier_api_pos_guard($db, int $stayId, string $action): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, 'pos', $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for POS on that property.'], 403);
        }
    }
}

if (!function_exists('_supplier_api_pos_order_view')) {
    /** An order with its line items + server-computed total, scoped to the stay. */
    function _supplier_api_pos_order_view($db, int $stayId, int $orderId): ?array
    {
        $order = $db->get('pos_orders',
            ['id', 'stay_id', 'outlet_id', 'table_label', 'status', 'currency', 'created_at'],
            ['id' => $orderId, 'stay_id' => $stayId]);
        if (!$order) { return null; }
        $items = $db->select('pos_order_items', ['id', 'menu_item_id', 'name', 'qty', 'unit_price'],
            ['order_id' => $orderId, 'ORDER' => ['id' => 'ASC']]) ?: [];
        $lines = array_map(fn($i) => [
            'id'         => (int) $i['id'],
            'name'       => (string) $i['name'],
            'qty'        => (int) $i['qty'],
            'unit_price' => round((float) $i['unit_price'], 2),
            'line_total' => round((int) $i['qty'] * (float) $i['unit_price'], 2),
        ], $items);
        return [
            'id'          => (int) $order['id'],
            'outlet_id'   => (int) $order['outlet_id'],
            'table_label' => (string) ($order['table_label'] ?? ''),
            'status'      => (string) $order['status'],
            'currency'    => (string) ($order['currency'] ?? ''),
            'items'       => $lines,
            'total'       => function_exists('pos_order_total') ? pos_order_total($db, $orderId) : 0.0,
        ];
    }
}

// ---- GET outlets -----------------------------------------------------------
$router->get('/api/supplier/stays/([0-9]+)/pos/outlets', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_pos_guard($db, $stayId, 'view');
    $rows = $db->select('stays_outlets', ['id', 'name', 'type', 'active'],
        ['stay_id' => $stayId, 'ORDER' => ['id' => 'DESC']]) ?: [];
    $types = function_exists('pos_outlet_types') ? pos_outlet_types() : [];
    $outlets = array_map(fn($o) => [
        'id'     => (int) $o['id'],
        'name'   => (string) $o['name'],
        'type'   => (string) $o['type'],
        'type_label' => (string) ($types[(string) $o['type']] ?? ucfirst((string) $o['type'])),
        'active' => (int) ($o['active'] ?? 0) === 1,
    ], $rows);
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'outlets' => $outlets]]);
});

// ---- GET outlet menu -------------------------------------------------------
$router->get('/api/supplier/stays/([0-9]+)/pos/outlets/([0-9]+)/menu', function ($stayId, $outletId) use ($SECURE, $db) {
    $stayId = (int) $stayId; $outletId = (int) $outletId;
    _supplier_api_pos_guard($db, $stayId, 'view');
    // Ownership: the outlet must belong to this stay.
    $outlet = $db->get('stays_outlets', ['id', 'name'], ['id' => $outletId, 'stay_id' => $stayId]);
    if (!$outlet) { supplier_api_json(['status' => false, 'message' => 'Outlet not found for this property.'], 404); }
    $items = $db->select('stays_menu_items', ['id', 'category', 'name', 'price', 'active'],
        ['outlet_id' => $outletId, 'ORDER' => ['category' => 'ASC', 'name' => 'ASC']]) ?: [];
    $menu = [];
    foreach ($items as $it) {
        if ((int) ($it['active'] ?? 0) !== 1) { continue; } // only sellable items on the handheld
        $menu[] = [
            'id'       => (int) $it['id'],
            'category' => (string) ($it['category'] ?? ''),
            'name'     => (string) $it['name'],
            'price'    => round((float) $it['price'], 2),
        ];
    }
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId, 'outlet_id' => $outletId, 'outlet_name' => (string) $outlet['name'], 'menu' => $menu,
    ]]);
});

// ---- GET charge-to-room targets (in-house guests) --------------------------
$router->get('/api/supplier/stays/([0-9]+)/pos/charge-targets', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_pos_guard($db, $stayId, 'view');
    $map = function_exists('pos_checked_in_reservations') ? pos_checked_in_reservations($db, $stayId) : [];
    $targets = [];
    foreach ($map as $inv => $label) { $targets[] = ['invoice_id' => (string) $inv, 'label' => (string) $label]; }
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'targets' => $targets]]);
});

// ---- POST open an order ----------------------------------------------------
// Body: { "outlet_id": <int>, "table_label": "<optional>", "currency": "<optional>" }
$router->post('/api/supplier/stays/([0-9]+)/pos/orders', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_pos_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    $outletId = (int) ($in['outlet_id'] ?? 0);
    if ($outletId <= 0) { supplier_api_json(['status' => false, 'message' => 'Pick an outlet.'], 422); }
    $orderId = function_exists('pos_order_create')
        ? pos_order_create($db, $stayId, $outletId, [
            'table_label' => (string) ($in['table_label'] ?? ''),
            'currency'    => (string) ($in['currency'] ?? 'USD'),
          ]) : 0;
    if ($orderId <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not open the order (outlet not yours?).'], 422); }
    supplier_api_json(['status' => true, 'data' => _supplier_api_pos_order_view($db, $stayId, $orderId)]);
});

// ---- GET an order ----------------------------------------------------------
$router->get('/api/supplier/stays/([0-9]+)/pos/orders/([0-9]+)', function ($stayId, $orderId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_pos_guard($db, $stayId, 'view');
    $view = _supplier_api_pos_order_view($db, $stayId, (int) $orderId);
    if ($view === null) { supplier_api_json(['status' => false, 'message' => 'Order not found.'], 404); }
    supplier_api_json(['status' => true, 'data' => $view]);
});

// ---- POST add a menu item --------------------------------------------------
// Body: { "menu_item_id": <int>, "qty": <int=1> }
$router->post('/api/supplier/stays/([0-9]+)/pos/orders/([0-9]+)/items', function ($stayId, $orderId) use ($SECURE, $db) {
    $stayId = (int) $stayId; $orderId = (int) $orderId;
    _supplier_api_pos_guard($db, $stayId, 'edit');
    // Scope: the order must belong to this stay.
    $own = $db->get('pos_orders', ['id'], ['id' => $orderId, 'stay_id' => $stayId]);
    if (!$own) { supplier_api_json(['status' => false, 'message' => 'Order not found for this property.'], 404); }
    $in = supplier_api_body();
    $menuItemId = (int) ($in['menu_item_id'] ?? 0);
    $qty = (int) ($in['qty'] ?? 1);
    $ok = function_exists('pos_order_add_item') && pos_order_add_item($db, $orderId, $menuItemId, $qty);
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not add that item (order closed, or item not on this outlet).'], 422); }
    supplier_api_json(['status' => true, 'data' => _supplier_api_pos_order_view($db, $stayId, $orderId)]);
});

// ---- POST void an open order -----------------------------------------------
$router->post('/api/supplier/stays/([0-9]+)/pos/orders/([0-9]+)/void', function ($stayId, $orderId) use ($SECURE, $db) {
    $stayId = (int) $stayId; $orderId = (int) $orderId;
    _supplier_api_pos_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    $res = function_exists('pos_order_void')
        ? pos_order_void($db, $orderId, $stayId, (string) ($in['reason'] ?? ''))
        : ['ok' => false, 'message' => 'Unavailable.'];
    supplier_api_json(['status' => !empty($res['ok']), 'data' => [
        'order_id' => $orderId, 'message' => (string) ($res['message'] ?? ''),
    ]], !empty($res['ok']) ? 200 : 422);
});

// ---- POST settle: cash OR charge-to-room -----------------------------------
// Body: { "tender": "cash"|"room", "invoice_id": "<required for room>" }
$router->post('/api/supplier/stays/([0-9]+)/pos/orders/([0-9]+)/settle', function ($stayId, $orderId) use ($SECURE, $db) {
    $stayId = (int) $stayId; $orderId = (int) $orderId;
    _supplier_api_pos_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    $tender = strtolower(trim((string) ($in['tender'] ?? '')));
    if (!in_array($tender, ['cash', 'room'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Tender must be cash or room.'], 422);
    }
    $invoiceId = $tender === 'room' ? (string) ($in['invoice_id'] ?? '') : null;
    if ($tender === 'room' && $invoiceId === '') {
        supplier_api_json(['status' => false, 'message' => 'Pick the room (reservation) to charge.'], 422);
    }
    // The engine recomputes the amount server-side and validates the charge-to-room
    // target (own property, checked_in, open folio). Posts to the folio via folio_add_item.
    $res = function_exists('pos_order_settle_ext')
        ? pos_order_settle_ext($db, $orderId, $stayId, $tender, $invoiceId)
        : ['ok' => false, 'message' => 'POS settlement unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => [
        'order_id' => $orderId,
        'tender'   => $tender,
        'amount'   => isset($res['amount']) ? round((float) $res['amount'], 2) : null,
        'message'  => (string) ($res['message'] ?? ($ok ? 'Settled.' : 'Could not settle.')),
    ]], $ok ? 200 : 422);
});
