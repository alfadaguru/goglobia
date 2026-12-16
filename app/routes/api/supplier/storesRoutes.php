<?php
// ============================================================================
// app/routes/api/supplier/storesRoutes.php
// GlobiaStay OS mobile — P5 supply chain (org-scoped): procurement + stores.
//   PROCUREMENT
//     GET  /procurement                       vendors + items + POs + low-stock
//     POST /procurement/requisitions          raise a requisition (record)
//     POST /procurement/requisitions/{id}/decide  approve / reject
//     POST /procurement/stock-adjust          adjust an item's on-hand (stock)
//   STORES
//     GET  /stores                            stock matrix (per-store on-hand + value)
//     POST /stores/receive                    receive stock into a store (stock)
//     POST /stores/count                      record a physical count (variance)
//     POST /stores/transfer                   move stock store→store (stock)
//
// Thin wrappers over supplier_procurement(_ext) + supplier_stores_ext. The
// STOCK writes exposed here move internal inventory only (no guest money, no GL):
// proc_stock_adjust, stores_receive_into (weighted-avg, verified), stores_count,
// stores_transfer. The GL-posting PO receive/GRN, vendor-invoice pay and
// return-to-vendor are DESKTOP-ONLY (ledger consequences) and not exposed.
// RBAC: procurement=procurement (view/add/approve/edit), stores=stores.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_org_guard')) {
    /** Authenticate + require an orgwide permission, return the org id. */
    function _supplier_api_org_guard($db, string $module, string $action): int
    {
        $auth  = supplier_api_authenticate($db);
        $owner = (string) $auth['ctx']['owner'];
        if (!supplier_can_orgwide($db, $module, $action)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised.'], 403);
        }
        return function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
    }
}

// ===== PROCUREMENT ===========================================================

$router->get('/api/supplier/procurement', function () use ($SECURE, $db) {
    $org = _supplier_api_org_guard($db, 'procurement', 'view');
    $vendors = $db->select('stays_vendors', ['id', 'name', 'email', 'phone', 'verified', 'payment_terms'],
        ['org_id' => $org, 'ORDER' => ['name' => 'ASC']]) ?: [];
    $items = $db->select('stays_stock_items', ['id', 'name', 'unit', 'on_hand', 'reorder_level'],
        ['org_id' => $org, 'ORDER' => ['name' => 'ASC']]) ?: [];
    $pos = $db->select('stays_purchase_orders', ['id', 'vendor_id', 'reference', 'currency', 'status', 'total', 'created_at'],
        ['org_id' => $org, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 50]) ?: [];
    $reqs = function_exists('proc_req_list') ? proc_req_list($db, $org) : [];
    $low = function_exists('proc_low_stock') ? proc_low_stock($db, $org) : [];
    supplier_api_json(['status' => true, 'data' => [
        'vendors' => array_map(fn($v) => [
            'id' => (int) $v['id'], 'name' => (string) $v['name'], 'phone' => (string) ($v['phone'] ?? ''),
            'verified' => (int) ($v['verified'] ?? 0) === 1, 'payment_terms' => (string) ($v['payment_terms'] ?? ''),
        ], $vendors),
        'items' => array_map(fn($i) => [
            'id' => (int) $i['id'], 'name' => (string) $i['name'], 'unit' => (string) ($i['unit'] ?? ''),
            'on_hand' => (float) ($i['on_hand'] ?? 0), 'reorder_level' => (float) ($i['reorder_level'] ?? 0),
        ], $items),
        'purchase_orders' => array_map(fn($p) => [
            'id' => (int) $p['id'], 'reference' => (string) $p['reference'], 'currency' => (string) ($p['currency'] ?? ''),
            'status' => (string) $p['status'], 'total' => round((float) ($p['total'] ?? 0), 2), 'created_at' => (string) $p['created_at'],
        ], $pos),
        'requisitions' => array_map(fn($r) => [
            'id' => (int) ($r['id'] ?? 0), 'reference' => (string) ($r['reference'] ?? ''),
            'title' => (string) ($r['title'] ?? ''), 'status' => (string) ($r['status'] ?? ''),
            'estimated_cost' => round((float) ($r['estimated_cost'] ?? 0), 2), 'currency' => (string) ($r['currency'] ?? ''),
        ], (array) $reqs),
        'low_stock' => array_map(fn($l) => [
            'name' => (string) ($l['name'] ?? ''), 'on_hand' => (float) ($l['on_hand'] ?? 0), 'reorder_level' => (float) ($l['reorder_level'] ?? 0),
        ], (array) $low),
    ]]);
});

$router->post('/api/supplier/procurement/requisitions', function () use ($SECURE, $db) {
    $org = _supplier_api_org_guard($db, 'procurement', 'add');
    $in = supplier_api_body();
    if (trim((string) ($in['title'] ?? '')) === '') { supplier_api_json(['status' => false, 'message' => 'A title is required.'], 422); }
    $id = function_exists('proc_req_create') ? proc_req_create($db, $org, [
        'title' => (string) ($in['title'] ?? ''),
        'justification' => (string) ($in['justification'] ?? ''),
        'estimated_cost' => round((float) ($in['estimated_cost'] ?? 0), 2),
        'currency' => (string) ($in['currency'] ?? 'NGN'),
        'vendor_id' => (int) ($in['vendor_id'] ?? 0),
    ]) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not raise the requisition.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Requisition raised.']]);
});

$router->post('/api/supplier/procurement/requisitions/([0-9]+)/decide', function ($reqId) use ($SECURE, $db) {
    $org = _supplier_api_org_guard($db, 'procurement', 'approve');
    $in = supplier_api_body();
    $decision = strtolower(trim((string) ($in['decision'] ?? '')));
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Decision must be approved or rejected.'], 422);
    }
    $ok = function_exists('proc_req_decide') && proc_req_decide($db, $org, (int) $reqId, $decision, (string) ($in['note'] ?? ''));
    supplier_api_json(['status' => $ok, 'data' => ['id' => (int) $reqId, 'decision' => $decision,
        'message' => $ok ? 'Requisition ' . $decision . '.' : 'Could not record the decision.']], $ok ? 200 : 422);
});

$router->post('/api/supplier/procurement/stock-adjust', function () use ($SECURE, $db) {
    $org = _supplier_api_org_guard($db, 'procurement', 'edit');
    $in = supplier_api_body();
    $itemId = (int) ($in['item_id'] ?? 0);
    $type = strtolower(trim((string) ($in['type'] ?? 'adjust')));
    if (!in_array($type, ['adjust', 'issue', 'wastage', 'count'], true)) { $type = 'adjust'; }
    $delta = round((float) ($in['delta'] ?? 0), 3);
    if ($itemId <= 0) { supplier_api_json(['status' => false, 'message' => 'Pick an item.'], 422); }
    $res = function_exists('proc_stock_adjust') ? proc_stock_adjust($db, $org, $itemId, $type, $delta, (string) ($in['reason'] ?? '')) : ['ok' => false, 'message' => 'Unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => ['item_id' => $itemId, 'on_hand' => (float) ($res['on_hand'] ?? 0),
        'message' => (string) ($res['message'] ?? '')]], $ok ? 200 : 422);
});

// ===== STORES ================================================================

$router->get('/api/supplier/stores', function () use ($SECURE, $db) {
    $org = _supplier_api_org_guard($db, 'stores', 'view');
    if (function_exists('stores_uom_seed_defaults')) { try { stores_uom_seed_defaults($db, $org); } catch (\Throwable $e) {} }
    $stores = function_exists('stores_store_list') ? stores_store_list($db, $org) : [];
    $matrix = function_exists('stores_stock_matrix') ? stores_stock_matrix($db, $org) : ['rows' => [], 'total_value' => 0];
    supplier_api_json(['status' => true, 'data' => [
        'stores' => array_map(fn($s) => [
            'id' => (int) ($s['id'] ?? 0), 'name' => (string) ($s['name'] ?? ''), 'location' => (string) ($s['location'] ?? ''),
            'is_default' => (int) ($s['is_default'] ?? 0) === 1,
        ], (array) $stores),
        'stock' => array_map(fn($r) => [
            'item_id' => (int) ($r['item_id'] ?? 0), 'name' => (string) ($r['name'] ?? ''), 'unit' => (string) ($r['unit'] ?? ''),
            'store_id' => (int) ($r['store_id'] ?? 0), 'store' => (string) ($r['store'] ?? ''),
            'on_hand' => (float) ($r['on_hand'] ?? 0), 'avg_cost' => round((float) ($r['avg_cost'] ?? 0), 2),
            'value' => round((float) ($r['value'] ?? 0), 2),
        ], (array) ($matrix['rows'] ?? [])),
        'total_value' => round((float) ($matrix['total_value'] ?? 0), 2),
    ]]);
});

$router->post('/api/supplier/stores/receive', function () use ($SECURE, $db) {
    $org = _supplier_api_org_guard($db, 'stores', 'edit');
    $in = supplier_api_body();
    $res = function_exists('stores_receive_into') ? stores_receive_into($db, $org,
        (int) ($in['store_id'] ?? 0), (int) ($in['item_id'] ?? 0),
        round((float) ($in['qty'] ?? 0), 3), round((float) ($in['unit_cost'] ?? 0), 4),
        (string) ($in['reason'] ?? 'receipt')) : ['ok' => false, 'message' => 'Unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => ['on_hand' => (float) ($res['on_hand'] ?? 0),
        'avg_cost' => round((float) ($res['avg_cost'] ?? 0), 2), 'message' => (string) ($res['message'] ?? '')]], $ok ? 200 : 422);
});

$router->post('/api/supplier/stores/count', function () use ($SECURE, $db) {
    $org = _supplier_api_org_guard($db, 'stores', 'edit');
    $in = supplier_api_body();
    $res = function_exists('stores_record_count') ? stores_record_count($db, $org,
        (int) ($in['store_id'] ?? 0), (int) ($in['item_id'] ?? 0), round((float) ($in['counted'] ?? 0), 3),
        (string) ($in['note'] ?? '')) : ['ok' => false, 'message' => 'Unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => ['variance' => (float) ($res['variance'] ?? 0), 'message' => (string) ($res['message'] ?? '')]], $ok ? 200 : 422);
});

$router->post('/api/supplier/stores/transfer', function () use ($SECURE, $db) {
    $org = _supplier_api_org_guard($db, 'stores', 'edit');
    $in = supplier_api_body();
    $res = function_exists('stores_transfer') ? stores_transfer($db, $org,
        (int) ($in['from_store'] ?? 0), (int) ($in['to_store'] ?? 0), (int) ($in['item_id'] ?? 0),
        round((float) ($in['qty'] ?? 0), 3), (string) ($in['note'] ?? '')) : ['ok' => false, 'message' => 'Unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => ['message' => (string) ($res['message'] ?? '')]], $ok ? 200 : 422);
});
