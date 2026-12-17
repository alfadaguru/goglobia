<?php
// ============================================================================
// app/routes/api/supplier/eventsSafetyRoutes.php
// GlobiaStay OS mobile — P7 property-scoped: events/MICE + safety/compliance.
//
//   EVENTS  GET  /stays/{id}/events                   spaces + events + enums
//           POST /stays/{id}/events/space             create a space
//           POST /stays/{id}/events/create            create an event (enquiry)
//           POST /stays/{id}/events/{eventId}/status  confirm / cancel (NOT complete)
//           GET  /stays/{id}/events/{eventId}         totals + BEO sheet
//   SAFETY  GET  /stays/{id}/safety                   incidents+visitors+docs+inspections+shifts+damage
//           POST /stays/{id}/safety/incident                  + {incidentId}/status, /escalate, /close
//           POST /stays/{id}/safety/visitor                   + {visitorId}/checkout
//           POST /stays/{id}/safety/document
//           POST /stays/{id}/safety/inspection
//           POST /stays/{id}/safety/shift                     + {shiftId}/close
//           POST /stays/{id}/safety/damage                    + {claimId}/status
//
// RBAC: events -> 'events'; safety -> 'safety' (incidents/inspections/etc.),
// property-scoped (supplier_can with $stayId). DELIBERATELY NOT exposed (money):
//   - event COMPLETION (mice_event_set_status 'completed' posts GL),
//   - mice folio/quote-accept/menu/equipment/staff/deposit (all folio lines),
//   - sfx_damage_bill_folio (posts a folio charge).
// Those stay on desktop. Creating events, filing damage claims (status 'open',
// billed=0), and all registers here move NO money.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_ps_guard')) {
    /** Authenticate + require a property-scoped permission on $stayId. */
    function _supplier_api_ps_guard($db, int $stayId, string $module, string $action): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, $module, $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
        }
    }
}

// ============================================================================
// EVENTS / MICE
// ============================================================================

$router->get('/api/supplier/stays/([0-9]+)/events', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'events', 'view');
    $spaces = [];
    try { $spaces = $db->select('stays_event_spaces', ['id', 'name', 'capacity', 'status'], ['stay_id' => $stayId, 'ORDER' => ['name' => 'ASC']]) ?: []; }
    catch (\Throwable $e) { error_log('supplier api event spaces: ' . $e->getMessage()); }
    $events = function_exists('mice_events_for_org') ? mice_events_for_org($db, [$stayId]) : [];
    supplier_api_json(['status' => true, 'data' => [
        'stay_id' => $stayId,
        'spaces' => array_map(fn($s) => [
            'id' => (int) ($s['id'] ?? 0), 'name' => (string) ($s['name'] ?? ''),
            'capacity' => (int) ($s['capacity'] ?? 0), 'active' => (int) ($s['status'] ?? 0) === 1,
        ], (array) $spaces),
        'events' => array_map(fn($e) => [
            'id' => (int) ($e['id'] ?? 0), 'reference' => (string) ($e['reference'] ?? ''),
            'title' => (string) ($e['title'] ?? ''), 'space_id' => (int) ($e['space_id'] ?? 0),
            'client_name' => $e['client_name'] ?? null, 'event_date' => $e['event_date'] ?? null,
            'pax' => (int) ($e['pax'] ?? 0), 'currency' => (string) ($e['currency'] ?? ''),
            'status' => (string) ($e['status'] ?? ''),
        ], (array) $events),
        'item_types' => function_exists('mice_item_types') ? mice_item_types() : [],
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/events/space', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'events', 'edit');
    $in = supplier_api_body();
    $id = function_exists('mice_space_create') ? mice_space_create($db, $stayId, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not create the space (a name is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Space created.']);
});

$router->post('/api/supplier/stays/([0-9]+)/events/create', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'events', 'edit');
    $in = supplier_api_body();
    $spaceId = (int) ($in['space_id'] ?? 0);
    $id = function_exists('mice_event_create') ? mice_event_create($db, $stayId, $spaceId, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not create the event (valid space + event_date YYYY-MM-DD required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Event enquiry created.']);
});

$router->post('/api/supplier/stays/([0-9]+)/events/([0-9]+)/status', function ($stayId, $eventId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'events', 'edit');
    $in = supplier_api_body();
    $to = (string) ($in['status'] ?? '');
    // 'completed' posts event revenue to the GL — that settlement stays on desktop.
    if ($to === 'completed') {
        supplier_api_json(['status' => false, 'message' => 'Completing an event posts revenue to the ledger — do that on desktop.'], 422);
    }
    if (!in_array($to, ['confirmed', 'cancelled'], true)) {
        supplier_api_json(['status' => false, 'message' => 'status must be confirmed or cancelled.'], 422);
    }
    $ok = function_exists('mice_event_set_status') ? mice_event_set_status($db, (int) $eventId, $stayId, $to) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not change status (invalid transition, space clash, or not your event).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Event ' . $to . '.']);
});

$router->get('/api/supplier/stays/([0-9]+)/events/([0-9]+)', function ($stayId, $eventId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'events', 'view');
    $totals = function_exists('mice_event_totals') ? mice_event_totals($db, (int) $eventId) : [];
    $beo = function_exists('mice_beo_build') ? mice_beo_build($db, (int) $eventId, $stayId) : [];
    supplier_api_json(['status' => true, 'data' => ['totals' => $totals, 'beo' => $beo]]);
});

// ============================================================================
// SAFETY / COMPLIANCE
// ============================================================================

$router->get('/api/supplier/stays/([0-9]+)/safety', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'view');
    supplier_api_json(['status' => true, 'data' => [
        'stay_id'     => $stayId,
        'incidents'   => function_exists('incident_list') ? incident_list($db, [$stayId]) : [],
        'visitors'    => function_exists('visitor_list') ? visitor_list($db, [$stayId]) : [],
        'documents'   => function_exists('document_list') ? document_list($db, [$stayId]) : [],
        'inspections' => function_exists('sfx_inspection_list') ? sfx_inspection_list($db, [$stayId]) : [],
        'shifts'      => function_exists('sfx_shift_list') ? sfx_shift_list($db, [$stayId]) : [],
        'damage'      => function_exists('sfx_damage_list') ? sfx_damage_list($db, [$stayId]) : [],
        'procedures'  => function_exists('sfx_procedure_list') ? sfx_procedure_list($db, [$stayId]) : [],
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/incident', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $id = function_exists('incident_add') ? incident_add($db, $stayId, supplier_api_body()) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not log the incident (a summary is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Incident logged.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/incident/([0-9]+)/status', function ($stayId, $incId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('incident_set_status') ? incident_set_status($db, (int) $incId, $stayId, (string) ($in['status'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update (status must be open|investigating|closed, and yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Incident updated.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/incident/([0-9]+)/escalate', function ($stayId, $incId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('sfx_incident_escalate') ? sfx_incident_escalate($db, (int) $incId, $stayId, (string) ($in['escalated_to'] ?? ''), (string) ($in['note'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not escalate the incident.'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Incident escalated.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/incident/([0-9]+)/close', function ($stayId, $incId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('sfx_incident_close') ? sfx_incident_close($db, (int) $incId, $stayId, (string) ($in['resolution'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not close the incident.'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Incident closed.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/visitor', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $id = function_exists('visitor_add') ? visitor_add($db, $stayId, supplier_api_body()) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not log the visitor (a visitor_name is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Visitor logged.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/visitor/([0-9]+)/checkout', function ($stayId, $visId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $ok = function_exists('visitor_checkout') ? visitor_checkout($db, (int) $visId, $stayId) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not check out (already out, or not yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Visitor checked out.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/document', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $id = function_exists('document_add') ? document_add($db, $stayId, supplier_api_body()) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not add the document (a title is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Document recorded.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/inspection', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $id = function_exists('sfx_inspection_add') ? sfx_inspection_add($db, $stayId, supplier_api_body()) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not record the inspection.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Inspection recorded.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/shift', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $id = function_exists('sfx_shift_open') ? sfx_shift_open($db, $stayId, supplier_api_body()) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not open the security shift.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Security shift opened.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/shift/([0-9]+)/close', function ($stayId, $shiftId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('sfx_shift_close') ? sfx_shift_close($db, (int) $shiftId, $stayId, (string) ($in['handover'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not close the shift.'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Security shift closed.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/damage', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    // Files a damage CLAIM (status 'open', billed 0). Billing it to a folio
    // (sfx_damage_bill_folio) posts a charge and stays on desktop.
    $id = function_exists('sfx_damage_add') ? sfx_damage_add($db, $stayId, supplier_api_body()) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not file the claim (an item is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Damage claim filed.']);
});

$router->post('/api/supplier/stays/([0-9]+)/safety/damage/([0-9]+)/status', function ($stayId, $claimId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_ps_guard($db, $stayId, 'safety', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('sfx_damage_set_status') ? sfx_damage_set_status($db, (int) $claimId, $stayId, (string) ($in['status'] ?? ''), (string) ($in['note'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update the claim.'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Damage claim updated.']);
});
