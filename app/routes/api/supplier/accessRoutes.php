<?php
// ============================================================================
// app/routes/api/supplier/accessRoutes.php
// GlobiaStay OS mobile — P6 PROPERTY-SCOPED: smart locks, IoT devices,
// apartment units (long-stay), lease (read). Property-scoped → supplier_can().
//
//   LOCKS   GET  /stays/{id}/locks                     locks + adapter status
//           POST /stays/{id}/locks                     register a lock
//           POST /stays/{id}/locks/{lockId}            update a lock
//           GET  /stays/{id}/locks/{lockId}/credentials
//           POST /stays/{id}/locks/{lockId}/credentials        issue PIN/mobile/card
//           POST /stays/{id}/locks/credentials/{credId}/revoke
//           POST /stays/{id}/locks/{lockId}/event      log a manual access event
//           GET  /stays/{id}/locks/log                 access log
//   IOT     GET  /stays/{id}/iot                       devices + live status + rules
//           POST /stays/{id}/iot/device                register a device
//           POST /stays/{id}/iot/device/{devId}/toggle active on/off
//           POST /stays/{id}/iot/device/{devId}/reading log a reading (fires rules)
//           GET  /stays/{id}/iot/device/{devId}/readings
//           POST /stays/{id}/iot/rule                  add an automation rule
//           POST /stays/{id}/iot/rule/{ruleId}/toggle
//   APTS    GET  /stays/{id}/apartments                units + turnover board + damage
//           POST /stays/{id}/apartments/{unitId}/config
//           POST /stays/{id}/apartments/{unitId}/checkin   self-check-in instructions
//           POST /stays/{id}/apartments/{unitId}/turnover  create turnover task
//           POST /stays/{id}/apartments/turnover/{taskId}/status
//           POST /stays/{id}/apartments/{unitId}/damage    FILE a damage report (NO charge)
//           POST /stays/{id}/apartments/damage/{reportId}/status  waive/resolve
//   LEASE   GET  /stays/{id}/leases                    long-stay leases (read)
//           GET  /stays/{id}/leases/{leaseId}          lease detail + charges + statement
//
// HONEST about the hardware: issuing/revoking a lock credential and toggling an
// IoT device record the INTENT — no physical adapter is shipped, the row is the
// source of truth (verified in supplier_locks_ext.php / supplier_iot_ext.php).
// Every write re-checks ownership (IDOR) inside the engine.
//
// DELIBERATELY NOT exposed (money → desktop): apartment_damage_charge (folio+GL),
// lease rent-raise / late-fee / tenant-receive (all post GL), inspections billing.
// Those remain on the desktop ledger per the P4/P5 money discipline.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_access_guard')) {
    /** Authenticate + require a property-scoped permission on $stayId. */
    function _supplier_api_access_guard($db, int $stayId, string $module, string $action): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, $module, $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
        }
    }
}

// ============================================================================
// SMART LOCKS
// ============================================================================

$router->get('/api/supplier/stays/([0-9]+)/locks', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'locks', 'view');
    $locks = function_exists('locks_for_stay') ? locks_for_stay($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'locks' => array_map(fn($l) => [
            'id'               => (int) ($l['id'] ?? 0),
            'name'             => (string) ($l['name'] ?? ''),
            'kind'             => (string) ($l['kind'] ?? ''),
            'physical_room_id' => isset($l['physical_room_id']) ? (int) $l['physical_room_id'] : null,
            'location_label'   => $l['location_label'] ?? null,
            'provider'         => $l['provider'] ?? null,
            'device_status'    => (string) ($l['device_status'] ?? 'unknown'),
            'battery_pct'      => isset($l['battery_pct']) && $l['battery_pct'] !== null ? (int) $l['battery_pct'] : null,
            'active'           => (int) ($l['active'] ?? 0) === 1,
        ], (array) $locks),
        'kinds'           => function_exists('locks_kinds') ? locks_kinds() : [],
        'credential_types'=> function_exists('locks_credential_types') ? locks_credential_types() : [],
        'adapter'         => function_exists('locks_adapter_status') ? locks_adapter_status($db, $stayId) : [],
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/locks', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'locks', 'add');
    $in = supplier_api_body();
    $id = function_exists('lock_create') ? lock_create($db, $stayId, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not register the lock (a name is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Lock registered.']);
});

$router->post('/api/supplier/stays/([0-9]+)/locks/([0-9]+)', function ($stayId, $lockId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'locks', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('lock_update') ? lock_update($db, (int) $lockId, $stayId, $in) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update the lock (not yours, or nothing to change).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Lock updated.']);
});

$router->get('/api/supplier/stays/([0-9]+)/locks/([0-9]+)/credentials', function ($stayId, $lockId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'locks', 'view');
    $creds = function_exists('locks_credentials_for_lock') ? locks_credentials_for_lock($db, (int) $lockId, $stayId) : [];
    supplier_api_json(['status' => true, 'data' => [
        'lock_id' => (int) $lockId,
        'credentials' => array_map(fn($c) => [
            'id'             => (int) ($c['id'] ?? 0),
            'cred_type'      => (string) ($c['cred_type'] ?? ''),
            'label'          => $c['label'] ?? null,
            'pin_code'       => $c['pin_code'] ?? null,
            'mobile_handle'  => $c['mobile_handle'] ?? null,
            'reservation_id' => isset($c['reservation_id']) ? (int) $c['reservation_id'] : null,
            'status'         => (string) ($c['status'] ?? ''),
            'valid_from'     => $c['valid_from'] ?? null,
            'valid_until'    => $c['valid_until'] ?? null,
            'created_at'     => $c['created_at'] ?? null,
        ], (array) $creds),
        'statuses' => function_exists('locks_credential_statuses') ? locks_credential_statuses() : [],
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/locks/([0-9]+)/credentials', function ($stayId, $lockId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'locks', 'edit');
    $in = supplier_api_body();
    $res = function_exists('lock_credential_issue') ? lock_credential_issue($db, (int) $lockId, $stayId, $in) : ['ok' => false, 'message' => 'Unavailable.'];
    if (empty($res['ok'])) { supplier_api_json(['status' => false, 'message' => (string) ($res['message'] ?? 'Could not issue credential.')], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => (int) ($res['id'] ?? 0), 'pin' => $res['pin'] ?? null], 'message' => (string) ($res['message'] ?? 'Credential issued.')]);
});

$router->post('/api/supplier/stays/([0-9]+)/locks/credentials/([0-9]+)/revoke', function ($stayId, $credId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'locks', 'edit');
    $ok = function_exists('lock_credential_revoke') ? lock_credential_revoke($db, (int) $credId, $stayId) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not revoke (already revoked/expired, or not yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Credential revoked.']);
});

$router->post('/api/supplier/stays/([0-9]+)/locks/([0-9]+)/event', function ($stayId, $lockId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'locks', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('lock_log_manual_event')
        ? lock_log_manual_event($db, (int) $lockId, $stayId, (string) ($in['event'] ?? ''), (string) ($in['detail'] ?? ''))
        : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not log the event (lock not yours, or event missing).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Event logged.']);
});

$router->get('/api/supplier/stays/([0-9]+)/locks/log', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'locks', 'view');
    $log = function_exists('locks_access_log') ? locks_access_log($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => ['log' => array_map(fn($e) => [
        'id'       => (int) ($e['id'] ?? 0),
        'lock_id'  => isset($e['lock_id']) ? (int) $e['lock_id'] : null,
        'event'    => (string) ($e['event'] ?? ''),
        'detail'   => $e['detail'] ?? null,
        'source'   => $e['source'] ?? null,
        'created_at' => $e['created_at'] ?? null,
    ], (array) $log)]]);
});

// ============================================================================
// IOT
// ============================================================================

$router->get('/api/supplier/stays/([0-9]+)/iot', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'iot', 'view');
    $devices = [];
    $rules = [];
    try {
        $devices = $db->select('stays_iot_devices', '*', ['stay_id' => $stayId, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 500]) ?: [];
        $rules   = $db->select('stays_iot_rules', '*', ['stay_id' => $stayId, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 500]) ?: [];
    } catch (\Throwable $e) { error_log('supplier api iot list: ' . $e->getMessage()); }
    $live = function_exists('iot_live_status') ? iot_live_status($db, $stayId) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id'      => $stayId,
        'devices' => array_map(fn($d) => [
            'id'          => (int) ($d['id'] ?? 0),
            'name'        => (string) ($d['name'] ?? ''),
            'device_type' => (string) ($d['device_type'] ?? ''),
            'metric'      => $d['metric'] ?? null,
            'conn_state'  => (string) ($d['conn_state'] ?? ''),
            'location'    => $d['location'] ?? null,
            'last_value'  => isset($d['last_value']) && $d['last_value'] !== null ? round((float) $d['last_value'], 4) : null,
            'last_unit'   => $d['last_unit'] ?? null,
            'active'      => (int) ($d['active'] ?? 0) === 1,
        ], (array) $devices),
        'rules' => array_map(fn($r) => [
            'id'        => (int) ($r['id'] ?? 0),
            'device_id' => (int) ($r['device_id'] ?? 0),
            'name'      => (string) ($r['name'] ?? ''),
            'operator'  => (string) ($r['operator'] ?? ''),
            'threshold' => round((float) ($r['threshold'] ?? 0), 4),
            'action'    => (string) ($r['action'] ?? ''),
            'active'    => (int) ($r['active'] ?? 0) === 1,
        ], (array) $rules),
        'live'         => is_array($live) ? $live : [],
        'device_types' => function_exists('iot_device_types') ? iot_device_types() : [],
        'metrics'      => function_exists('iot_metrics') ? iot_metrics() : [],
        'operators'    => function_exists('iot_rule_operators') ? iot_rule_operators() : [],
        'actions'      => function_exists('iot_rule_actions') ? iot_rule_actions() : [],
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/iot/device', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'iot', 'add');
    $org = function_exists('_locks_ext_org') ? _locks_ext_org($db, $stayId) : 0;
    $in = supplier_api_body();
    $ok = function_exists('iot_device_add') ? iot_device_add($db, $stayId, (int) $org, $in) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not add device (name + valid device_type required).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Device added.']);
});

$router->post('/api/supplier/stays/([0-9]+)/iot/device/([0-9]+)/toggle', function ($stayId, $devId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'iot', 'edit');
    $ok = function_exists('iot_device_toggle') ? iot_device_toggle($db, (int) $devId, $stayId) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not toggle (device not yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Device toggled.']);
});

$router->post('/api/supplier/stays/([0-9]+)/iot/device/([0-9]+)/reading', function ($stayId, $devId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'iot', 'edit');
    $in = supplier_api_body();
    $id = function_exists('iot_reading_log') ? iot_reading_log($db, (int) $devId, $stayId, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not log reading (device not yours, or value not numeric).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Reading logged.']);
});

$router->get('/api/supplier/stays/([0-9]+)/iot/device/([0-9]+)/readings', function ($stayId, $devId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'iot', 'view');
    $readings = function_exists('iot_device_readings') ? iot_device_readings($db, (int) $devId, $stayId) : [];
    supplier_api_json(['status' => true, 'data' => ['readings' => array_map(fn($r) => [
        'id'         => (int) ($r['id'] ?? 0),
        'metric'     => $r['metric'] ?? null,
        'value'      => round((float) ($r['value'] ?? 0), 4),
        'unit'       => $r['unit'] ?? null,
        'reading_at' => $r['reading_at'] ?? null,
    ], (array) $readings)]]);
});

$router->post('/api/supplier/stays/([0-9]+)/iot/rule', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'iot', 'add');
    $org = function_exists('_locks_ext_org') ? _locks_ext_org($db, $stayId) : 0;
    $in = supplier_api_body();
    $ok = function_exists('iot_rule_add') ? iot_rule_add($db, $stayId, (int) $org, $in) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not add rule (device + name + operator + action + numeric threshold required).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Rule added.']);
});

$router->post('/api/supplier/stays/([0-9]+)/iot/rule/([0-9]+)/toggle', function ($stayId, $ruleId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'iot', 'edit');
    $ok = function_exists('iot_rule_toggle') ? iot_rule_toggle($db, (int) $ruleId, $stayId) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not toggle (rule not yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Rule toggled.']);
});

// ============================================================================
// APARTMENT UNITS (long-stay)
// ============================================================================

$router->get('/api/supplier/stays/([0-9]+)/apartments', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'apartments', 'view');
    $units    = function_exists('apartment_units_for_stay') ? apartment_units_for_stay($db, $stayId) : [];
    $turnover = function_exists('apartment_turnover_board') ? apartment_turnover_board($db, [$stayId]) : [];
    $damage   = function_exists('apartment_damage_list') ? apartment_damage_list($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id'           => $stayId,
        'units'             => $units,
        'turnover'          => $turnover,
        'damage'            => $damage,
        'checkin_methods'   => function_exists('apartment_checkin_methods') ? apartment_checkin_methods() : [],
        'turnover_statuses' => function_exists('apartment_turnover_statuses') ? apartment_turnover_statuses() : [],
        'damage_statuses'   => function_exists('apartment_damage_statuses') ? apartment_damage_statuses() : [],
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/apartments/([0-9]+)/config', function ($stayId, $unitId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'apartments', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('apartment_unit_config_save') ? apartment_unit_config_save($db, (int) $unitId, $stayId, $in) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not save unit config (unit not in this property).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Unit configuration saved.']);
});

$router->post('/api/supplier/stays/([0-9]+)/apartments/([0-9]+)/checkin', function ($stayId, $unitId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'apartments', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('apartment_checkin_save') ? apartment_checkin_save($db, (int) $unitId, $stayId, $in) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not save (valid access_method required; device methods need an access_code).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Self-check-in instructions saved.']);
});

$router->post('/api/supplier/stays/([0-9]+)/apartments/([0-9]+)/turnover', function ($stayId, $unitId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'apartments', 'add');
    $in = supplier_api_body();
    $id = function_exists('apartment_turnover_create') ? apartment_turnover_create($db, (int) $unitId, $stayId, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not create turnover task (unit not in this property).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Turnover task created.']);
});

$router->post('/api/supplier/stays/([0-9]+)/apartments/turnover/([0-9]+)/status', function ($stayId, $taskId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'apartments', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('apartment_turnover_set_status') ? apartment_turnover_set_status($db, (int) $taskId, $stayId, (string) ($in['status'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update turnover status (bad value, or not yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Turnover status updated.']);
});

$router->post('/api/supplier/stays/([0-9]+)/apartments/([0-9]+)/damage', function ($stayId, $unitId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'apartments', 'add');
    $in = supplier_api_body();
    // Files a damage REPORT only. Charging it to a folio (apartment_damage_charge)
    // posts to the GL and stays on desktop.
    $id = function_exists('apartment_damage_report') ? apartment_damage_report($db, (int) $unitId, $stayId, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not file damage report (unit not in this property; a description is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Damage report filed.']);
});

$router->post('/api/supplier/stays/([0-9]+)/apartments/damage/([0-9]+)/status', function ($stayId, $reportId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'apartments', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('apartment_damage_set_status') ? apartment_damage_set_status($db, (int) $reportId, $stayId, (string) ($in['status'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update (only waived/resolved; must be yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Damage report updated.']);
});

// ============================================================================
// LEASE (read-only on mobile — all lease billing posts GL → desktop)
// ============================================================================

$router->get('/api/supplier/stays/([0-9]+)/leases', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'leases', 'view');
    $leases = function_exists('lease_list') ? lease_list($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'leases'  => array_map(fn($l) => [
            'id'           => (int) ($l['id'] ?? 0),
            'unit_label'   => $l['unit_label'] ?? null,
            'tenant_name'  => (string) ($l['tenant_name'] ?? ''),
            'tenant_email' => $l['tenant_email'] ?? null,
            'tenant_phone' => $l['tenant_phone'] ?? null,
            'start_date'   => $l['start_date'] ?? null,
            'end_date'     => $l['end_date'] ?? null,
            'rent_amount'  => round((float) ($l['rent_amount'] ?? 0), 2),
            'rent_cycle'   => (string) ($l['rent_cycle'] ?? ''),
            'deposit'      => isset($l['deposit']) && $l['deposit'] !== null ? round((float) $l['deposit'], 2) : null,
            'currency'     => $l['currency'] ?? null,
            'status'       => (string) ($l['status'] ?? ''),
        ], (array) $leases),
        'cycles'       => function_exists('lease_cycles') ? lease_cycles() : [],
        'charge_kinds' => function_exists('lease_ext_charge_kinds') ? lease_ext_charge_kinds() : [],
    ]]);
});

$router->get('/api/supplier/stays/([0-9]+)/leases/([0-9]+)', function ($stayId, $leaseId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_access_guard($db, $stayId, 'leases', 'view');
    $lease = function_exists('lease_ext_row') ? lease_ext_row($db, (int) $leaseId, [$stayId]) : null;
    if (!$lease) { supplier_api_json(['status' => false, 'message' => 'Lease not found for this property.'], 404); }
    $statement = function_exists('lease_ext_statement') ? lease_ext_statement($db, (int) $leaseId, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'lease'       => $lease,
        'charges'     => function_exists('lease_ext_charges') ? lease_ext_charges($db, (int) $leaseId) : [],
        'receipts'    => function_exists('lease_ext_receipts') ? lease_ext_receipts($db, (int) $leaseId) : [],
        'outstanding' => function_exists('lease_ext_outstanding') ? lease_ext_outstanding($db, (int) $leaseId) : [],
        'statement'   => $statement,
    ]]);
});
