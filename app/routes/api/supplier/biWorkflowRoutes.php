<?php
// ============================================================================
// app/routes/api/supplier/biWorkflowRoutes.php
// GlobiaStay OS mobile — P7 org-level: BI/insights + workflow tasks, plus the
// property-scoped night-audit (close + reports).
//
//   BI       GET  /insights                     portfolio rollup + per-property P&L + datasets + schedules
//            GET  /insights/report              run a whitelisted report (?dataset=&from=&to=)
//            POST /insights/schedule            save a report schedule (metadata)
//            POST /insights/schedule/{id}/delete
//   WORKFLOW GET  /tasks                         task board + analytics + templates
//            POST /tasks                         create a task
//            POST /tasks/{id}                    update fields
//            POST /tasks/{id}/status             set status
//            POST /tasks/{id}/approval           approve / reject  (needs finance perm)
//            GET  /tasks/{id}/trail              activity trail
//   NIGHTAUD GET  /stays/{id}/night-audit        history + exceptions + today's business date
//            POST /stays/{id}/night-audit/run    run the daily close (snapshot, NO GL)
//            GET  /stays/{id}/night-audit/report daily revenue + payment reconciliation (?date=)
//
// BI is entirely READ (+ schedule metadata CRUD; delivery is not wired, honest
// status surfaced). Workflow tasks are pure ops data (no money). night_audit_run
// is a SNAPSHOT roll — verified it posts NO GL (per-night charges already live on
// the folio from check-in). RBAC: bi/workflow = org-wide; approval = finance
// org-wide; night-audit = property-scoped 'nightaudit'.
//
// DELIBERATELY NOT exposed: na_reopen (owner-only ledger correction) stays desktop.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_bi_ctx')) {
    /** Resolve owner/org/stay-ids/prop-map for an org-level read (mirrors _biext_ctx). */
    function _supplier_api_bi_ctx($db): array
    {
        $auth  = supplier_api_authenticate($db);
        $owner = (string) $auth['ctx']['owner'];
        $orgId = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
        $stayIds = function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $owner) : [];
        $propMap = [];
        if (!empty($stayIds)) {
            try { foreach ($db->select('stays', ['id', 'name'], ['id' => $stayIds]) ?: [] as $p) { $propMap[(int) $p['id']] = $p['name']; } }
            catch (\Throwable $e) { error_log('supplier api bi propMap: ' . $e->getMessage()); }
        }
        return ['owner' => $owner, 'org_id' => $orgId, 'stay_ids' => $stayIds, 'prop_map' => $propMap];
    }
}

if (!function_exists('_supplier_api_biwf_guard')) {
    /** Require an org-wide permission; returns the bi ctx. */
    function _supplier_api_biwf_guard($db, string $module, string $action): array
    {
        $c = _supplier_api_bi_ctx($db);
        if (!supplier_can_orgwide($db, $module, $action)) {
            supplier_api_json(['status' => false, 'message' => 'You do not have access to this.'], 403);
        }
        return $c;
    }
}

// ============================================================================
// BI / INSIGHTS
// ============================================================================

$router->get('/api/supplier/insights', function () use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'bi', 'view');
    supplier_api_json(['status' => true, 'data' => [
        'portfolio' => function_exists('bi_ext_portfolio_rollup') ? bi_ext_portfolio_rollup($db, $c['stay_ids'], $c['prop_map']) : [],
        'pl'        => function_exists('bi_ext_property_pl') ? bi_ext_property_pl($db, $c['org_id'], $c['prop_map']) : [],
        'datasets'  => function_exists('bi_ext_report_datasets') ? bi_ext_report_datasets() : [],
        'schedules' => function_exists('bi_ext_schedules_list') ? bi_ext_schedules_list($db, $c['owner']) : [],
        'delivery'  => function_exists('bi_ext_delivery_status') ? bi_ext_delivery_status() : ['connected' => false, 'status' => 'not_connected', 'message' => ''],
    ]]);
});

$router->get('/api/supplier/insights/report', function () use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'bi', 'view');
    $datasets = function_exists('bi_ext_report_datasets') ? bi_ext_report_datasets() : [];
    $sel = (string) ($_GET['dataset'] ?? '');
    if ($sel === '' || !array_key_exists($sel, $datasets) || !function_exists('bi_ext_run_report')) {
        supplier_api_json(['status' => false, 'message' => 'Unknown report dataset.'], 422);
    }
    $range = bi_ext_clamp_range($_GET['from'] ?? null, $_GET['to'] ?? null);
    $report = bi_ext_run_report($db, $sel, $c['stay_ids'], $c['org_id'], $range, $c['prop_map']);
    supplier_api_json(['status' => true, 'data' => $report]);
});

$router->post('/api/supplier/insights/schedule', function () use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'bi', 'edit');
    $res = function_exists('bi_ext_schedule_create') ? bi_ext_schedule_create($db, $c['org_id'], $c['owner'], supplier_api_body()) : ['ok' => false, 'message' => 'Unavailable.'];
    if (empty($res['ok'])) { supplier_api_json(['status' => false, 'message' => (string) ($res['message'] ?? 'Could not save the schedule.')], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => (int) ($res['id'] ?? 0)], 'message' => 'Report schedule saved.']);
});

$router->post('/api/supplier/insights/schedule/([0-9]+)/delete', function ($id) use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'bi', 'edit');
    $res = function_exists('bi_ext_schedule_delete') ? bi_ext_schedule_delete($db, $c['owner'], (int) $id) : ['ok' => false];
    if (empty($res['ok'])) { supplier_api_json(['status' => false, 'message' => (string) ($res['message'] ?? 'Could not delete the schedule.')], 422); }
    supplier_api_json(['status' => true, 'message' => 'Schedule deleted.']);
});

// ============================================================================
// WORKFLOW / TASKS
// ============================================================================

$router->get('/api/supplier/tasks', function () use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'workflow', 'view');
    $filters = [];
    foreach (['status', 'category', 'priority', 'assignee_id'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') { $filters[$k] = $_GET[$k]; }
    }
    supplier_api_json(['status' => true, 'data' => [
        'tasks'      => function_exists('task_list') ? task_list($db, $c['org_id'], $filters) : [],
        'analytics'  => function_exists('task_analytics') ? task_analytics($db, $c['org_id']) : [],
        'templates'  => function_exists('task_template_list') ? task_template_list($db, $c['org_id']) : [],
        'statuses'   => function_exists('task_statuses') ? task_statuses() : [],
        'priorities' => function_exists('task_priorities') ? task_priorities() : [],
        'categories' => function_exists('task_categories') ? task_categories() : [],
    ]]);
});

$router->post('/api/supplier/tasks', function () use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'workflow', 'edit');
    $id = function_exists('task_create') ? task_create($db, $c['org_id'], $c['owner'], supplier_api_body()) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not create the task (a title is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Task created.']);
});

$router->post('/api/supplier/tasks/([0-9]+)', function ($id) use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'workflow', 'edit');
    $ok = function_exists('task_update_fields') ? task_update_fields($db, (int) $id, $c['owner'], supplier_api_body()) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update the task (nothing to change, terminal, or not yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Task updated.']);
});

$router->post('/api/supplier/tasks/([0-9]+)/status', function ($id) use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'workflow', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('task_set_status') ? task_set_status($db, (int) $id, $c['owner'], (string) ($in['status'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not set status (invalid value, approval pending, or not yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Task status updated.']);
});

$router->post('/api/supplier/tasks/([0-9]+)/approval', function ($id) use ($SECURE, $db) {
    // Approval authority is the finance org-wide permission (mirrors the web route).
    $c = _supplier_api_biwf_guard($db, 'finance', 'edit');
    $in = supplier_api_body();
    $decision = (string) ($in['decision'] ?? '');
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        supplier_api_json(['status' => false, 'message' => 'decision must be approved or rejected.'], 422);
    }
    $ok = function_exists('task_set_approval') ? task_set_approval($db, (int) $id, $c['owner'], $decision, (string) ($in['note'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not record the decision.'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Approval ' . $decision . '.']);
});

$router->get('/api/supplier/tasks/([0-9]+)/trail', function ($id) use ($SECURE, $db) {
    $c = _supplier_api_biwf_guard($db, 'workflow', 'view');
    // Ownership: the task must belong to this org before its trail is readable.
    $task = function_exists('task_get') ? task_get($db, (int) $id, $c['org_id']) : [];
    if (empty($task)) { supplier_api_json(['status' => false, 'message' => 'Task not found.'], 404); }
    supplier_api_json(['status' => true, 'data' => [
        'task'  => $task,
        'trail' => function_exists('task_activity_trail') ? task_activity_trail($db, (int) $id) : [],
    ]]);
});

// ============================================================================
// NIGHT AUDIT (property-scoped)
// ============================================================================

$router->get('/api/supplier/stays/([0-9]+)/night-audit', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    supplier_api_authenticate($db);
    if (!supplier_can($db, 'nightaudit', 'view', $stayId)) {
        supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
    }
    supplier_api_json(['status' => true, 'data' => [
        'stay_id'       => $stayId,
        'business_date' => function_exists('na_business_date') ? na_business_date($db, $stayId) : null,
        'history'       => function_exists('night_audit_history') ? night_audit_history($db, $stayId) : [],
        'exceptions'    => function_exists('night_audit_exceptions') ? night_audit_exceptions($db, $stayId) : [],
    ]]);
});

$router->post('/api/supplier/stays/([0-9]+)/night-audit/run', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    supplier_api_authenticate($db);
    if (!supplier_can($db, 'nightaudit', 'edit', $stayId)) {
        supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
    }
    // Snapshot roll — idempotent per (stay, business date). Posts NO GL (verified).
    $res = function_exists('night_audit_run') ? night_audit_run($db, $stayId) : ['ok' => false, 'message' => 'Unavailable.'];
    if (empty($res['ok'])) { supplier_api_json(['status' => false, 'message' => (string) ($res['message'] ?? 'Could not run the night audit.')], 422); }
    supplier_api_json(['status' => true, 'data' => $res, 'message' => (string) ($res['message'] ?? 'Night audit complete.')]);
});

$router->get('/api/supplier/stays/([0-9]+)/night-audit/report', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    supplier_api_authenticate($db);
    if (!supplier_can($db, 'nightaudit', 'view', $stayId)) {
        supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
    }
    $date = (string) ($_GET['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = function_exists('na_business_date') ? na_business_date($db, $stayId) : date('Y-m-d');
    }
    supplier_api_json(['status' => true, 'data' => [
        'date'           => $date,
        'daily_revenue'  => function_exists('na_daily_revenue') ? na_daily_revenue($db, $stayId, $date) : [],
        'payment_recon'  => function_exists('na_payment_reconciliation') ? na_payment_reconciliation($db, $stayId, $date) : [],
    ]]);
});
