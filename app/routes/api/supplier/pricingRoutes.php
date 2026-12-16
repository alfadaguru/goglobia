<?php
// ============================================================================
// app/routes/api/supplier/pricingRoutes.php
// GlobiaStay OS mobile — P2 pricing & inventory levers.
//   RATES
//     GET  /stays/{id}/rate-rules                 list rules + types
//     POST /stays/{id}/rate-rules                 add a rule
//     POST /stays/{id}/rate-rules/{rid}/toggle    enable/disable
//     POST /stays/{id}/rate-rules/{rid}/delete    remove
//   CALENDAR
//     GET  /stays/{id}/calendar?start=&nights=    availability + price grid
//     POST /stays/{id}/calendar/set               availability / stop-sell / min-stay
//     POST /stays/{id}/rooms/{rid}/bulk-price      seasonal / weekday pricing
//   RMS
//     GET  /stays/{id}/rms                         revenue dashboard (read-only)
//   CHANNEL
//     GET  /stays/{id}/channels                    OTA mappings + iCal token
//     POST /stays/{id}/channels/map                add a mapping
//     POST /stays/{id}/channels/map/{mid}/delete   remove a mapping
//
// Thin wrappers over the proven engine (supplier_rates/stays_calendar/
// stays_inventory/supplier_rms/supplier_channel). Rate add/toggle/delete
// replicate the exact DB shape the web route writes (that route does direct DB,
// no engine fn — verified at supplierRatesRoutes.php:41-52). RBAC: rates=rates,
// calendar+bulk-price=calendar, rms=rms(view only), channel=channels.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_price_guard')) {
    /** Authenticate + require {module}/{action} on the stay. */
    function _supplier_api_price_guard($db, int $stayId, string $module, string $action): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, $module, $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
        }
    }
}

// ===== RATES =================================================================

$router->get('/api/supplier/stays/([0-9]+)/rate-rules', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_price_guard($db, $stayId, 'rates', 'view');
    $types = function_exists('rate_rule_types') ? rate_rule_types() : [];
    $rules = $db->select('stays_rate_rules',
        ['id', 'name', 'rule_type', 'scope_room_id', 'scope_option_id', 'threshold',
         'adjust_mode', 'adjust_value', 'weekdays', 'priority', 'active'],
        ['stay_id' => $stayId, 'ORDER' => ['priority' => 'DESC', 'id' => 'ASC']]) ?: [];
    $out = array_map(fn($r) => [
        'id'           => (int) $r['id'],
        'name'         => (string) $r['name'],
        'rule_type'    => (string) $r['rule_type'],
        'type_label'   => (string) ($types[(string) $r['rule_type']] ?? $r['rule_type']),
        'threshold'    => $r['threshold'] === null ? null : (float) $r['threshold'],
        'adjust_mode'  => (string) $r['adjust_mode'],
        'adjust_value' => (float) $r['adjust_value'],
        'weekdays'     => (string) ($r['weekdays'] ?? ''),
        'priority'     => (int) $r['priority'],
        'active'       => (int) ($r['active'] ?? 0) === 1,
    ], $rules);
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'types' => $types, 'rules' => $out]]);
});

$router->post('/api/supplier/stays/([0-9]+)/rate-rules', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_price_guard($db, $stayId, 'rates', 'edit');
    $in = supplier_api_body();
    $type = (string) ($in['rule_type'] ?? '');
    $name = trim((string) ($in['name'] ?? ''));
    if ($name === '' || !function_exists('rate_rule_types') || !isset(rate_rule_types()[$type])) {
        supplier_api_json(['status' => false, 'message' => 'A name and a valid rule type are required.'], 422);
    }
    try {
        $org = function_exists('supplier_property_org') ? (int) supplier_property_org($db, $stayId) : 0;
        $db->insert('stays_rate_rules', [
            'org_id'          => $org ?: null,
            'stay_id'         => $stayId,
            'name'            => substr($name, 0, 120),
            'rule_type'       => $type,
            'scope_room_id'   => ($v = (int) ($in['scope_room_id'] ?? 0)) > 0 ? $v : null,
            'scope_option_id' => ($v = (int) ($in['scope_option_id'] ?? 0)) > 0 ? $v : null,
            'threshold'       => (isset($in['threshold']) && $in['threshold'] !== '') ? (float) $in['threshold'] : null,
            'adjust_mode'     => in_array(($in['adjust_mode'] ?? 'pct'), ['pct', 'amount'], true) ? $in['adjust_mode'] : 'pct',
            'adjust_value'    => (float) ($in['adjust_value'] ?? 0),
            'weekdays'        => trim((string) ($in['weekdays'] ?? '')) ?: null,
            'priority'        => (int) ($in['priority'] ?? 0),
            'active'          => 1,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
        $id = (int) $db->id();
        if ($id <= 0) { throw new \RuntimeException('insert failed'); }
        supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Rate rule added.']]);
    } catch (\Throwable $e) {
        error_log('supplier api rate-rule add ' . $stayId . ': ' . $e->getMessage());
        supplier_api_json(['status' => false, 'message' => 'Could not add the rate rule.'], 500);
    }
});

$router->post('/api/supplier/stays/([0-9]+)/rate-rules/([0-9]+)/toggle', function ($stayId, $rid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $rid = (int) $rid;
    _supplier_api_price_guard($db, $stayId, 'rates', 'edit');
    $cur = $db->get('stays_rate_rules', ['active'], ['id' => $rid, 'stay_id' => $stayId]);
    if (!$cur) { supplier_api_json(['status' => false, 'message' => 'Rate rule not found.'], 404); }
    $next = (int) ($cur['active'] ?? 1) === 1 ? 0 : 1;
    $db->update('stays_rate_rules', ['active' => $next, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $rid, 'stay_id' => $stayId]);
    supplier_api_json(['status' => true, 'data' => ['id' => $rid, 'active' => $next === 1, 'message' => $next === 1 ? 'Enabled.' : 'Disabled.']]);
});

$router->post('/api/supplier/stays/([0-9]+)/rate-rules/([0-9]+)/delete', function ($stayId, $rid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $rid = (int) $rid;
    _supplier_api_price_guard($db, $stayId, 'rates', 'edit');
    $db->delete('stays_rate_rules', ['id' => $rid, 'stay_id' => $stayId]);
    supplier_api_json(['status' => true, 'data' => ['id' => $rid, 'message' => 'Rate rule deleted.']]);
});

// ===== CALENDAR ==============================================================

$router->get('/api/supplier/stays/([0-9]+)/calendar', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_price_guard($db, $stayId, 'calendar', 'view');
    $start = (string) ($_GET['start'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) { $start = date('Y-m-d'); }
    $nights = (int) ($_GET['nights'] ?? 14);
    if ($nights <= 0) { $nights = 14; }
    $taxonomy = function_exists('_supplier_room_taxonomy') ? _supplier_room_taxonomy($db) : ['room_type' => [], 'board' => []];
    $grid = function_exists('stays_calendar_grid')
        ? stays_calendar_grid($db, $stayId, $start, $nights, $taxonomy)
        : ['window' => [], 'rooms' => []];
    supplier_api_json(['status' => true, 'data' => $grid]);
});

$router->post('/api/supplier/stays/([0-9]+)/calendar/set', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_price_guard($db, $stayId, 'calendar', 'edit');
    $in = supplier_api_body();
    $roomId = (int) ($in['room_id'] ?? 0);
    $optionId = (int) ($in['option_id'] ?? 0);
    $from = (string) ($in['date_from'] ?? '');
    $to   = (string) ($in['date_to'] ?? '');
    $fields = [];
    if (isset($in['available_count']) && $in['available_count'] !== '') { $fields['available_count'] = (int) $in['available_count']; }
    if (isset($in['closed'])) { $fields['closed'] = ((string) $in['closed'] === '1' || $in['closed'] === true) ? 1 : 0; }
    if (array_key_exists('min_stay', $in)) { $fields['min_stay'] = ($in['min_stay'] === '' || $in['min_stay'] === null) ? null : (int) $in['min_stay']; }
    if (isset($in['reason']) && trim((string) $in['reason']) !== '') { $fields['reason'] = trim((string) $in['reason']); }
    if (empty($fields)) {
        supplier_api_json(['status' => false, 'message' => 'Nothing to change — set availability, stop-sell, or min-stay.'], 422);
    }
    $res = function_exists('stays_inventory_set')
        ? stays_inventory_set($db, $stayId, $roomId, $optionId, $from, $to, $fields)
        : ['ok' => false, 'message' => 'Calendar engine unavailable.'];
    supplier_api_json(['status' => !empty($res['ok']), 'data' => [
        'updated' => (int) ($res['updated'] ?? 0), 'message' => (string) ($res['message'] ?? ''),
    ]], !empty($res['ok']) ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/rooms/([0-9]+)/bulk-price', function ($stayId, $roomId) use ($SECURE, $db) {
    $stayId = (int) $stayId; $roomId = (int) $roomId;
    _supplier_api_price_guard($db, $stayId, 'calendar', 'edit');
    $in = supplier_api_body();
    if (!function_exists('stays_bulk_price_set')) {
        supplier_api_json(['status' => false, 'message' => 'Pricing engine unavailable.'], 503);
    }
    $res = stays_bulk_price_set($db, $stayId, $roomId,
        (int) ($in['option_id'] ?? 0),
        (string) ($in['date_from'] ?? ''), (string) ($in['date_to'] ?? ''),
        (string) ($in['mode'] ?? 'flat'),
        round((float) ($in['weekday_price'] ?? 0), 2),
        round((float) ($in['weekend_price'] ?? 0), 2),
        round((float) ($in['percent'] ?? 0), 2));
    supplier_api_json(['status' => !empty($res['ok']), 'data' => [
        'updated' => (int) ($res['updated'] ?? 0), 'message' => (string) ($res['message'] ?? ''),
    ]], !empty($res['ok']) ? 200 : 422);
});

// ===== RMS (read-only) =======================================================

$router->get('/api/supplier/stays/([0-9]+)/rms', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_price_guard($db, $stayId, 'rms', 'view');
    $today = date('Y-m-d');
    $trend = function_exists('bi_audit_trend') ? bi_audit_trend($db, $stayId, 30) : [];
    $fnb = function_exists('bi_fnb_sales') ? bi_fnb_sales($db, [$stayId]) : ['total' => 0.0];
    $kpis = function_exists('rms_revenue_kpis') ? rms_revenue_kpis($trend, (float) ($fnb['total'] ?? 0), 0.0) : [];
    $forecast = function_exists('rms_forward_occupancy') ? rms_forward_occupancy($db, $stayId, $today, 30) : [];
    $pace = function_exists('rms_lead_time') ? rms_lead_time($db, $stayId, $today, 30) : [];
    $competitor = function_exists('rms_competitor_status') ? rms_competitor_status() : 'not_connected';
    supplier_api_json(['status' => true, 'data' => [
        'stay_id'    => $stayId,
        'kpis'       => $kpis,
        'forecast'   => array_map(fn($f) => [
            'date' => (string) ($f['date'] ?? ''),
            'committed' => (int) ($f['committed'] ?? 0),
            'capacity' => (int) ($f['capacity'] ?? 0),
            'occupancy_pct' => $f['occupancy_pct'] === null ? null : round((float) $f['occupancy_pct'], 1),
        ], $forecast),
        'pace'       => $pace,
        'competitor' => $competitor,
    ]]);
});

// ===== CHANNEL ===============================================================

$router->get('/api/supplier/stays/([0-9]+)/channels', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_price_guard($db, $stayId, 'channels', 'view');
    $token = function_exists('channel_ical_token_ensure') ? channel_ical_token_ensure($db, $stayId) : '';
    $maps = function_exists('channel_map_list') ? channel_map_list($db, $stayId) : [];
    $out = array_map(fn($m) => [
        'id'             => (int) ($m['id'] ?? 0),
        'channel'        => (string) ($m['channel'] ?? ''),
        'room_id'        => (int) ($m['room_id'] ?? 0),
        'remote_room_id' => (string) ($m['remote_room_id'] ?? ''),
        'ical_import_url'=> (string) ($m['ical_import_url'] ?? ''),
        'active'         => (int) ($m['active'] ?? 0) === 1,
    ], $maps);
    $icalUrl = $token !== '' ? rtrim((string) root, '/') . '/ical/' . $token . '.ics' : '';
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId, 'ical_url' => $icalUrl, 'mappings' => $out,
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/channels/map', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_price_guard($db, $stayId, 'channels', 'edit');
    $in = supplier_api_body();
    if (!function_exists('channel_map_add')) {
        supplier_api_json(['status' => false, 'message' => 'Channel engine unavailable.'], 503);
    }
    $org = function_exists('supplier_property_org') ? (int) supplier_property_org($db, $stayId) : 0;
    $id = channel_map_add($db, $org, $stayId, [
        'channel'        => (string) ($in['channel'] ?? ''),
        'room_id'        => (int) ($in['room_id'] ?? 0),
        'remote_room_id' => (string) ($in['remote_room_id'] ?? ''),
        'ical_import_url'=> (string) ($in['ical_import_url'] ?? ''),
    ]);
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not add the mapping (channel required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Channel mapping added.']]);
});

$router->post('/api/supplier/stays/([0-9]+)/channels/map/([0-9]+)/delete', function ($stayId, $mid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $mid = (int) $mid;
    _supplier_api_price_guard($db, $stayId, 'channels', 'edit');
    $ok = function_exists('channel_map_delete') && channel_map_delete($db, $stayId, $mid);
    supplier_api_json(['status' => $ok, 'data' => [
        'id' => $mid, 'message' => $ok ? 'Mapping removed.' : 'Could not remove the mapping.',
    ]], $ok ? 200 : 422);
});
