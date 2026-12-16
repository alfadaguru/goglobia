<?php
// ============================================================================
// app/routes/api/supplier/loyaltyServicesRoutes.php
// GlobiaStay OS mobile — P3 loyalty + packages + ancillary + resources.
//   LOYALTY (org-scoped, read)
//     GET  /loyalty                           config + benefits + analytics
//     GET  /guests/{id}/loyalty               a guest's points summary
//   PACKAGES
//     GET  /stays/{id}/packages               list + components + meal plans
//     POST /stays/{id}/packages/{pid}/toggle  enable/disable
//   ANCILLARY SERVICES
//     GET  /stays/{id}/services               list services + bookings
//     POST /stays/{id}/services               add a service
//     POST /stays/{id}/services/book          book a service (record, no folio)
//     POST /stays/{id}/services/bookings/{bid}/status
//   RESOURCES (finite capacity)
//     GET  /stays/{id}/resources              list + utilisation
//     POST /stays/{id}/resources/reserve      capacity-guarded reserve (no folio)
//     POST /stays/{id}/resources/slots/{sid}/status
//
// Thin wrappers over supplier_loyalty(_ext) / supplier_safety +
// supplier_packages_ext / supplier_ancillary / supplier_resources_ext. The
// folio-POST money ops (member-rate, package/meal folio-post, resource
// folio-post) are intentionally NOT exposed here — they are desktop-side upsell
// actions; service/resource BOOKINGS are plain records (verified: no
// folio_add_item). RBAC: loyalty=loyalty(orgwide), packages=packages,
// services=services, resources=resources.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_mod_stay_guard')) {
    function _supplier_api_mod_stay_guard($db, int $stayId, string $module, string $action): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, $module, $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
        }
    }
}

// ===== LOYALTY (read) ========================================================

$router->get('/api/supplier/loyalty', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can_orgwide($db, 'loyalty', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'You do not have access to loyalty.'], 403);
    }
    $org = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
    $cfg = ($org > 0 && function_exists('loyalty_config')) ? loyalty_config($db, $org) : ['enabled' => false];
    $benefits = ($org > 0 && function_exists('loyalty_benefits_get')) ? loyalty_benefits_get($db, $org)
        : (function_exists('loyalty_benefit_defaults') ? loyalty_benefit_defaults() : []);
    $analytics = ($org > 0 && function_exists('loyalty_analytics')) ? loyalty_analytics($db, $org) : [];
    supplier_api_json(['status' => true, 'data' => [
        'enabled'   => !empty($cfg['enabled']),
        'config'    => [
            'points_per_currency'    => (float) ($cfg['points_per_currency'] ?? 0),
            'redeem_value_per_point' => (float) ($cfg['redeem_value_per_point'] ?? 0),
        ],
        'benefits'  => $benefits,
        'analytics' => [
            'members'            => (int) ($analytics['members'] ?? 0),
            'points_outstanding' => (int) ($analytics['points_outstanding'] ?? 0),
            'cash_liability'     => round((float) ($analytics['cash_liability'] ?? 0), 2),
            'earned'             => (int) ($analytics['earned'] ?? 0),
            'redeemed'           => (int) ($analytics['redeemed'] ?? 0),
            'tier_counts'        => (array) ($analytics['tier_counts'] ?? []),
        ],
    ]]);
});

$router->get('/api/supplier/guests/([0-9]+)/loyalty', function ($gid) use ($SECURE, $db) {
    $gid = (int) $gid;
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can_orgwide($db, 'loyalty', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'Not authorised.'], 403);
    }
    $org = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
    $g = $org > 0 ? $db->get('stays_guests', ['id', 'display_name', 'email'], ['id' => $gid, 'org_id' => $org]) : null;
    if (!$g) { supplier_api_json(['status' => false, 'message' => 'Guest not found.'], 404); }
    $email = (string) ($g['email'] ?? '');
    $sum = ($email !== '' && function_exists('loyalty_guest_summary')) ? loyalty_guest_summary($db, $org, $email) : [];
    supplier_api_json(['status' => true, 'data' => [
        'guest_id' => $gid,
        'name'     => (string) ($g['display_name'] ?? ''),
        'tier'     => (string) ($sum['tier'] ?? 'Member'),
        'points'   => (int) ($sum['points'] ?? ($sum['balance'] ?? 0)),
        'earned'   => (int) ($sum['earned'] ?? 0),
        'redeemed' => (int) ($sum['redeemed'] ?? 0),
    ]]);
});

// ===== PACKAGES ==============================================================

$router->get('/api/supplier/stays/([0-9]+)/packages', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_mod_stay_guard($db, $stayId, 'packages', 'view');
    $packages = function_exists('package_list') ? package_list($db, [$stayId]) : [];
    $itemsMap = function_exists('pkg_items_map') ? pkg_items_map($db, [$stayId]) : [];
    $meals = function_exists('meal_plan_list') ? meal_plan_list($db, [$stayId]) : [];
    $out = array_map(function ($p) use ($itemsMap) {
        $pid = (int) ($p['id'] ?? 0);
        $comps = array_map(fn($i) => [
            'label'      => (string) ($i['label'] ?? ''),
            'category'   => (string) ($i['category'] ?? ''),
            'qty'        => (int) ($i['qty'] ?? 1),
            'unit_price' => round((float) ($i['unit_price'] ?? 0), 2),
        ], (array) ($itemsMap[$pid] ?? []));
        return [
            'id'          => $pid,
            'name'        => (string) ($p['name'] ?? ''),
            'description' => (string) ($p['description'] ?? ''),
            'price'       => round((float) ($p['price'] ?? 0), 2),
            'active'      => (int) ($p['active'] ?? 0) === 1,
            'components'  => $comps,
        ];
    }, $packages);
    $mealOut = array_map(fn($m) => [
        'id'              => (int) ($m['id'] ?? 0),
        'code'            => (string) ($m['code'] ?? ''),
        'price_per_night' => round((float) ($m['price_per_night'] ?? 0), 2),
        'active'          => (int) ($m['active'] ?? 0) === 1,
    ], $meals);
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'packages' => $out, 'meal_plans' => $mealOut]]);
});

$router->post('/api/supplier/stays/([0-9]+)/packages/([0-9]+)/toggle', function ($stayId, $pid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $pid = (int) $pid;
    _supplier_api_mod_stay_guard($db, $stayId, 'packages', 'edit');
    $cur = $db->get('stays_packages', ['active'], ['id' => $pid, 'stay_id' => $stayId]);
    if (!$cur) { supplier_api_json(['status' => false, 'message' => 'Package not found.'], 404); }
    $next = (int) ($cur['active'] ?? 1) === 1 ? false : true;
    $ok = function_exists('package_set_active') && package_set_active($db, $pid, $stayId, $next);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $pid, 'active' => $next, 'message' => $ok ? ($next ? 'Enabled.' : 'Disabled.') : 'Could not toggle.']], $ok ? 200 : 422);
});

// ===== ANCILLARY SERVICES ====================================================

$router->get('/api/supplier/stays/([0-9]+)/services', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_mod_stay_guard($db, $stayId, 'services', 'view');
    $services = function_exists('service_list') ? service_list($db, [$stayId]) : [];
    $bookings = function_exists('service_booking_list') ? service_booking_list($db, [$stayId]) : [];
    $svcOut = array_map(fn($s) => [
        'id'           => (int) ($s['id'] ?? 0),
        'kind'         => (string) ($s['kind'] ?? ''),
        'name'         => (string) ($s['name'] ?? ''),
        'duration_min' => (int) ($s['duration_min'] ?? 0),
        'price'        => round((float) ($s['price'] ?? 0), 2),
        'active'       => (int) ($s['active'] ?? 0) === 1,
    ], $services);
    $bkOut = array_map(fn($b) => [
        'id'           => (int) ($b['id'] ?? 0),
        'service_id'   => (int) ($b['service_id'] ?? 0),
        'guest_name'   => (string) ($b['guest_name'] ?? ''),
        'invoice_id'   => (string) ($b['invoice_id'] ?? ''),
        'scheduled_at' => (string) ($b['scheduled_at'] ?? ''),
        'status'       => (string) ($b['status'] ?? ''),
        'price'        => round((float) ($b['price'] ?? 0), 2),
    ], $bookings);
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'services' => $svcOut, 'bookings' => $bkOut]]);
});

$router->post('/api/supplier/stays/([0-9]+)/services', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_mod_stay_guard($db, $stayId, 'services', 'edit');
    $in = supplier_api_body();
    if (trim((string) ($in['name'] ?? '')) === '') { supplier_api_json(['status' => false, 'message' => 'A service name is required.'], 422); }
    $id = function_exists('service_add') ? service_add($db, $stayId, [
        'kind'         => (string) ($in['kind'] ?? 'other'),
        'name'         => (string) ($in['name'] ?? ''),
        'duration_min' => (int) ($in['duration_min'] ?? 0),
        'price'        => round((float) ($in['price'] ?? 0), 2),
    ]) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not add the service.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Service added.']]);
});

$router->post('/api/supplier/stays/([0-9]+)/services/book', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_mod_stay_guard($db, $stayId, 'services', 'edit');
    $in = supplier_api_body();
    $serviceId = (int) ($in['service_id'] ?? 0);
    if ($serviceId <= 0) { supplier_api_json(['status' => false, 'message' => 'Pick a service.'], 422); }
    $id = function_exists('service_booking_add') ? service_booking_add($db, $stayId, $serviceId, [
        'guest_name'   => (string) ($in['guest_name'] ?? ''),
        'invoice_id'   => (string) ($in['invoice_id'] ?? ''),
        'scheduled_at' => (string) ($in['scheduled_at'] ?? ''),
    ]) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not book the service.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Service booked.']]);
});

$router->post('/api/supplier/stays/([0-9]+)/services/bookings/([0-9]+)/status', function ($stayId, $bid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $bid = (int) $bid;
    _supplier_api_mod_stay_guard($db, $stayId, 'services', 'edit');
    $in = supplier_api_body();
    $status = strtolower(trim((string) ($in['status'] ?? '')));
    if (!in_array($status, ['booked', 'completed', 'cancelled'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Status must be booked, completed or cancelled.'], 422);
    }
    $ok = function_exists('service_booking_set_status') && service_booking_set_status($db, $bid, $stayId, $status);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $bid, 'status' => $status, 'message' => $ok ? 'Updated.' : 'Could not update.']], $ok ? 200 : 422);
});

// ===== RESOURCES =============================================================

$router->get('/api/supplier/stays/([0-9]+)/resources', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_mod_stay_guard($db, $stayId, 'resources', 'view');
    $resources = function_exists('resource_list') ? resource_list($db, [$stayId]) : [];
    $util = function_exists('resource_utilisation') ? resource_utilisation($db, [$stayId]) : [];
    $out = array_map(function ($r) use ($util) {
        $rid = (int) ($r['id'] ?? 0);
        $u = (array) ($util[$rid] ?? []);
        return [
            'id'         => $rid,
            'kind'       => (string) ($r['kind'] ?? ''),
            'name'       => (string) ($r['name'] ?? ''),
            'location'   => (string) ($r['location'] ?? ''),
            'capacity'   => (int) ($r['capacity'] ?? 0),
            'unit_price' => round((float) ($r['unit_price'] ?? 0), 2),
            'unit_label' => (string) ($r['unit_label'] ?? ''),
            'active'     => (int) ($r['active'] ?? 0) === 1,
            'units_held' => (int) ($u['units'] ?? 0),
        ];
    }, $resources);
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'resources' => $out]]);
});

$router->post('/api/supplier/stays/([0-9]+)/resources/reserve', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_mod_stay_guard($db, $stayId, 'resources', 'edit');
    $in = supplier_api_body();
    $resourceId = (int) ($in['resource_id'] ?? 0);
    if ($resourceId <= 0) { supplier_api_json(['status' => false, 'message' => 'Pick a resource.'], 422); }
    $res = function_exists('resource_reserve') ? resource_reserve($db, $stayId, $resourceId, [
        'start_at'   => (string) ($in['start_at'] ?? ''),
        'end_at'     => (string) ($in['end_at'] ?? ''),
        'units'      => (int) ($in['units'] ?? 1),
        'guest_name' => (string) ($in['guest_name'] ?? ''),
        'invoice_id' => (string) ($in['invoice_id'] ?? ''),
        'notes'      => (string) ($in['notes'] ?? ''),
    ]) : ['ok' => false, 'error' => 'Resource engine unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => [
        'id'      => (int) ($res['id'] ?? 0),
        'charge'  => round((float) ($res['charge'] ?? 0), 2),
        'message' => $ok ? 'Reserved.' : (string) ($res['error'] ?? 'Could not reserve (capacity?).'),
    ]], $ok ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/resources/slots/([0-9]+)/status', function ($stayId, $sid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $sid = (int) $sid;
    _supplier_api_mod_stay_guard($db, $stayId, 'resources', 'edit');
    $in = supplier_api_body();
    $status = strtolower(trim((string) ($in['status'] ?? '')));
    if (!in_array($status, ['reserved', 'dispatched', 'returned', 'completed', 'no_show', 'cancelled'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Unknown slot status.'], 422);
    }
    $ok = function_exists('resource_slot_set_status') && resource_slot_set_status($db, $sid, $stayId, $status);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $sid, 'status' => $status, 'message' => $ok ? 'Updated.' : 'Could not update.']], $ok ? 200 : 422);
});
