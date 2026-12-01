<?php
// FILE: app/routes/users/supplierDashboardRoutes.php
// Supplier dashboard — the supplier's own area.
//
// First build: login + a read-only overview. The supplier sees their account
// status/profile and the inventory an admin has assigned to them (rows in
// flights/stays/tours/cars whose user_id is this supplier). Self-service upload
// of inventory is a later phase; this area intentionally does not write.

@$SECURE or die('Access Denied!');

// STAFF ACTIVITY AUTO-LOGGER (owner oversight): register the shutdown hook that records
// every supplier staff WRITE (POST/PUT/DELETE to /supplier/*) to audit_events. Gated to
// real /supplier/ requests so it adds no overhead elsewhere. Fail-safe + idempotent.
if (function_exists('supplier_activity_autolog_register')
    && strpos((string) ($_SERVER['REQUEST_URI'] ?? ''), '/supplier/') !== false) {
    supplier_activity_autolog_register($db);
}

$router->get('/supplier/dashboard', function () use ($SECURE, $db) {
    // Gate: a supplier OWNER or an active STAFF member (or admin). The acting
    // context resolves staff → their parent owner, so the dashboard always shows
    // the OWNER's identity + inventory regardless of who is viewing.
    SUPPLIER_OR_STAFF_AUTH($db);

    $ctx = supplier_acting_context($db);
    if ($ctx === null || !empty($ctx['is_admin'])) {
        // Admins use the admin panel; no single owner to show here.
        header('Location: ' . root . ($ctx && $ctx['is_admin'] ? 'admin/dashboard' : 'login'));
        exit;
    }
    $viewingAsStaff = empty($ctx['is_owner']);
    $user_id  = (string) $ctx['owner'];                 // inventory is the OWNER's
    $supplier = $db->get('users', '*', ['user_id' => $user_id]);
    if (!$supplier) {
        header('Location: ' . root . 'login');
        exit;
    }

    // Owned inventory across the four service tables that carry an owner
    // user_id. Each lookup is defensive: a table/column a given install lacks
    // must not fatal the dashboard (mirrors the codebase's try/catch style).
    $inventory = [
        'flights' => ['count' => 0, 'items' => [], 'label' => 'Flights', 'icon' => 'flight'],
        'stays'   => ['count' => 0, 'items' => [], 'label' => 'Stays',   'icon' => 'hotel'],
        'tours'   => ['count' => 0, 'items' => [], 'label' => 'Tours',   'icon' => 'tour'],
        'cars'    => ['count' => 0, 'items' => [], 'label' => 'Cars',    'icon' => 'directions_car'],
    ];

    // stays/tours/cars have a `name` column; flights does not (airline/route ids).
    $nameCols = [
        'flights' => ['id', 'status'],
        'stays'   => ['id', 'name', 'status'],
        'tours'   => ['id', 'name', 'status'],
        'cars'    => ['id', 'name', 'status'],
    ];

    foreach ($inventory as $table => &$info) {
        try {
            $info['count'] = (int) $db->count($table, ['user_id' => $user_id]);
            if ($info['count'] > 0) {
                $info['items'] = $db->select($table, $nameCols[$table], [
                    'user_id' => $user_id,
                    'ORDER'   => ['id' => 'DESC'],
                    'LIMIT'   => 5,
                ]) ?: [];
            }
        } catch (\Throwable $e) {
            // Table missing on this install, or column mismatch — leave at zero.
            error_log('supplier dashboard inventory (' . $table . '): ' . $e->getMessage());
        }
    }
    unset($info);

    $totalInventory = array_sum(array_map(fn($i) => $i['count'], $inventory));

    // Go-live onboarding state (inc S13) — derived from real data, shown as a
    // checklist + progress meter until the supplier has a live listing.
    $onboarding = function_exists('supplier_onboarding_state')
        ? supplier_onboarding_state($db, $user_id)
        : null;

    // Earnings summary (inc S18) — read-only pending/available/paid totals per
    // currency. Payouts (S19) are not built yet; this is visibility only.
    $earnings = function_exists('supplier_earning_summary')
        ? supplier_earning_summary($db, $user_id)
        : [];

    // STAFF PROPERTY CONTEXT (Report 12.1 #3): a staff member lands here with no
    // property selected, so the sidebar shows only the ORG menu — the per-property PMS
    // menu (Front desk, Room rack, SHIFT & WAKE-UPS, Housekeeping…) never appears, and
    // a front-desk/shift staffer can't reach the one screen they clock in/out on. When
    // the staffer can view exactly ONE property, auto-enter it (set supplierActiveStay)
    // so the sidebar renders that property's PMS. Each sidebar item is still individually
    // permission-gated, so this only decides WHICH menu shows — never grants access.
    if ($viewingAsStaff && empty($GLOBALS['supplierActiveStay'])) {
        try {
            $__ownerStayIds = array_map(
                static fn($r) => (int) $r['id'],
                $db->select('stays', ['id'], ['user_id' => $user_id]) ?: []
            );
            $__staffStays = [];
            foreach ($__ownerStayIds as $__sid) {
                // 'reservations:view' is the front-desk/shift gate; honours selected-scope.
                if (supplier_can($db, 'reservations', 'view', $__sid)) { $__staffStays[] = $__sid; }
            }
            // Exactly one accessible property → drop the staffer straight into it.
            if (count($__staffStays) === 1) {
                $GLOBALS['supplierActiveStay'] = $__staffStays[0];
            }
        } catch (\Throwable $e) {
            // Non-fatal: fall back to the org dashboard view if scope can't be resolved.
            error_log('supplier dashboard staff-stay context: ' . $e->getMessage());
        }
    }

    $title = 'Supplier Dashboard';
    $description = 'Your supplier account overview';
    $header = true;
    $footer = true;

    require_once views . "includes/header.php";
    require_once views . "supplier/dashboard.php";
    require_once views . "includes/footer.php";
});

// ============================================================================
// GET-STARTED WIZARD — GET /supplier/get-started  (inc S13)
// A focused page that walks a newly-approved supplier through the go-live steps.
// Pure read of supplier_onboarding_state() (same truth as the dashboard checklist).
// ============================================================================
$router->get('/supplier/get-started', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);

    $ctx = supplier_acting_context($db);
    if ($ctx === null || !empty($ctx['is_admin'])) {
        header('Location: ' . root . ($ctx && !empty($ctx['is_admin']) ? 'admin/dashboard' : 'login'));
        exit;
    }
    $user_id  = (string) $ctx['owner'];
    $supplier = $db->get('users', ['first_name', 'last_name'], ['user_id' => $user_id]);
    if (!$supplier) { header('Location: ' . root . 'login'); exit; }

    $onboarding = function_exists('supplier_onboarding_state')
        ? supplier_onboarding_state($db, $user_id)
        : null;

    $title = 'Get started';
    $description = 'Set up your supplier account';
    $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/get-started.php";
    require_once views . "includes/footer.php";
});

// ============================================================================
// GET /supplier/insights — read-only BI / operations dashboard (inc S28)
// ============================================================================
$router->get('/supplier/insights', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $ctx = supplier_acting_context($db);
    if ($ctx === null || !empty($ctx['is_admin'])) {
        header('Location: ' . root . ($ctx && !empty($ctx['is_admin']) ? 'admin/dashboard' : 'login'));
        exit;
    }
    $user_id = (string) $ctx['owner'];
    if (!supplier_can($db, 'bi', 'view')) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'You are not authorised to view insights.'];
        header('Location: ' . root . 'supplier/dashboard'); exit;
    }

    $stayIds = function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $user_id) : [];
    $focus = (int) ($_GET['stay_id'] ?? 0);
    if ($focus > 0 && !in_array($focus, $stayIds, true)) { $focus = 0; }

    $bi = function_exists('bi_dashboard') ? bi_dashboard($db, $user_id, $stayIds, $focus) : [];
    // Property names for the trend selector.
    $propMap = [];
    if (!empty($stayIds)) {
        try { foreach ($db->select('stays', ['id', 'name'], ['id' => $stayIds]) ?: [] as $p) { $propMap[(int) $p['id']] = $p['name']; } } catch (\Throwable $e) {}
    }

    $title = 'Insights'; $description = 'Your performance at a glance';
    $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/insights.php";
    require_once views . "includes/footer.php";
});

// GET /supplier/insights/export — CSV of the dashboard figures (PMS #56)
$router->get('/supplier/insights/export', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $ctx = supplier_acting_context($db);
    if ($ctx === null || !empty($ctx['is_admin'])) { header('Location: ' . root . 'login'); exit; }
    $user_id = (string) $ctx['owner'];
    if (!supplier_can($db, 'bi', 'view')) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'Not authorised.'];
        header('Location: ' . root . 'supplier/dashboard'); exit;
    }
    $stayIds = function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $user_id) : [];
    $bi = function_exists('bi_dashboard') ? bi_dashboard($db, $user_id, $stayIds) : [];

    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="insights_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    $w = function (array $row) use ($out) { fputcsv($out, $row); };

    // Earnings by currency/state.
    $w(['Section', 'Key', 'Value']);
    foreach (($bi['earnings'] ?? []) as $cur => $st) {
        if (!is_array($st)) { continue; }
        foreach ($st as $k => $v) { $w(['Earnings (' . $cur . ')', (string) $k, is_scalar($v) ? (string) $v : json_encode($v)]); }
    }
    // Reservations by status.
    foreach (($bi['reservations']['status'] ?? []) as $k => $v) { $w(['Reservations', (string) $k, (string) $v]); }
    // F&B.
    $fnb = $bi['fnb'] ?? [];
    $w(['F&B', 'total', (string) ($fnb['total'] ?? 0)]);
    $w(['F&B', 'orders', (string) ($fnb['orders'] ?? 0)]);
    // Ops.
    foreach (($bi['ops']['hk'] ?? []) as $k => $v) { $w(['Housekeeping', (string) $k, (string) $v]); }
    // Night-audit trend (one row per day).
    $w([]);
    $w(['Trend date', 'Occupancy %', 'ADR', 'RevPAR', 'Room revenue']);
    foreach (($bi['trend'] ?? []) as $t) {
        $w([(string) ($t['business_date'] ?? ''), (string) ($t['occupancy_pct'] ?? ''), (string) ($t['adr'] ?? ''), (string) ($t['revpar'] ?? ''), (string) ($t['room_revenue'] ?? '')]);
    }
    fclose($out);
    exit;
});

// GET /supplier/activity — in-app activity / notifications feed (PMS #58). Consumes the
// audit_events bus (previously had no consumer) for the acting owner's org.
$router->get('/supplier/activity', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $ctx = supplier_acting_context($db);
    if ($ctx === null || !empty($ctx['is_admin'])) { header('Location: ' . root . 'login'); exit; }
    $owner = (string) $ctx['owner'];
    $orgId = function_exists('supplier_org_for_owner') ? supplier_org_for_owner($db, $owner) : 0;
    $events = ($orgId > 0 && function_exists('audit_recent')) ? audit_recent($db, $orgId, 200) : [];
    $title = 'Activity'; $description = ''; $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/activity.php";
    require_once views . "includes/footer.php";
});

// GET /supplier/staff-activity — STAFF ACTIVITY LOG (owner oversight, 2026-11-29).
// A detailed, filterable audit of everything the owner's staff have DONE (writes),
// recorded by the central auto-logger (supplier_activity_log.php). OWNER/admin-level
// only: gated on rbac:view (owners pass; a staffer needs the Access-control grant) —
// so regular front-desk staff cannot see who-did-what. Filters: staff, action, date,
// property + free-text. Read-only.
$router->get('/supplier/staff-activity', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $ctx = supplier_acting_context($db);
    if ($ctx === null || !empty($ctx['is_admin'])) { header('Location: ' . root . 'login'); exit; }
    // Oversight data — owner, or a staffer explicitly granted Access control (rbac:view).
    if (!function_exists('supplier_can') || !supplier_can($db, 'rbac', 'view')) {
        if (function_exists('_supplier_stays_deny')) { _supplier_stays_deny('You are not authorised to view the staff activity log.'); }
        header('Location: ' . root . 'supplier/dashboard'); exit;
    }
    $owner = (string) $ctx['owner'];
    $orgId = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;

    $filters = [
        'actor'   => trim((string) ($_GET['actor'] ?? '')),
        'event'   => trim((string) ($_GET['event'] ?? '')),
        'from'    => trim((string) ($_GET['from'] ?? '')),
        'to'      => trim((string) ($_GET['to'] ?? '')),
        'stay_id' => (int) ($_GET['stay_id'] ?? 0),
        'q'       => trim((string) ($_GET['q'] ?? '')),
    ];
    $events = ($orgId > 0 && function_exists('supplier_activity_query'))
        ? supplier_activity_query($db, $orgId, $filters, 500) : [];

    // Full actor DETAILS (name + email + role name + owner/staff) for every actor in the
    // results — so each row shows WHO + their ROLE. Includes all active staff + owner so
    // the filter dropdown lists everyone, even a staffer with no rows yet.
    $actorIds = array_map(static fn($e) => (string) ($e['actor_user_id'] ?? ''), $events);
    $staffIds = [];
    try {
        foreach ($db->select('supplier_staff', ['staff_user_id'], ['owner_user_id' => $owner, 'status' => 'active']) ?: [] as $r) { $staffIds[] = (string) $r['staff_user_id']; }
    } catch (\Throwable $e) {}
    $allIds = array_values(array_unique(array_merge($actorIds, $staffIds, [$owner])));
    $actorDetails = function_exists('supplier_activity_actor_details') ? supplier_activity_actor_details($db, $allIds, $owner) : [];
    // Dropdown list: user_id => "Name — Role".
    $staffList = [];
    foreach ($actorDetails as $uid => $d) { $staffList[$uid] = $d['name'] . ' — ' . $d['role_name']; }
    $eventLabels = function_exists('supplier_activity_event_labels') ? supplier_activity_event_labels() : [];
    // Properties for the property filter.
    $propList = [];
    try {
        foreach ($db->select('stays', ['id', 'name'], ['user_id' => $owner]) ?: [] as $p) { $propList[(int) $p['id']] = (string) $p['name']; }
    } catch (\Throwable $e) {}

    $title = 'Staff Activity'; $description = ''; $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/staff-activity.php";
    require_once views . "includes/footer.php";
});

// GET /supplier/staff-activity/export.csv — CSV download of the staff activity log.
// Same owner/rbac gate + same filters as the viewer, so you export EXACTLY what the
// current filter view shows (just a higher row cap). One row per action:
// Date/time, Staff member, Role, Action, Subject type, Subject id, Property, IP.
$router->get('/supplier/staff-activity/export.csv', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $ctx = supplier_acting_context($db);
    if ($ctx === null || !empty($ctx['is_admin'])) { header('Location: ' . root . 'login'); exit; }
    if (!function_exists('supplier_can') || !supplier_can($db, 'rbac', 'view')) {
        if (function_exists('_supplier_stays_deny')) { _supplier_stays_deny('You are not authorised to export the staff activity log.'); }
        header('Location: ' . root . 'supplier/dashboard'); exit;
    }
    $owner = (string) $ctx['owner'];
    $orgId = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;

    $filters = [
        'actor'   => trim((string) ($_GET['actor'] ?? '')),
        'event'   => trim((string) ($_GET['event'] ?? '')),
        'from'    => trim((string) ($_GET['from'] ?? '')),
        'to'      => trim((string) ($_GET['to'] ?? '')),
        'stay_id' => (int) ($_GET['stay_id'] ?? 0),
        'q'       => trim((string) ($_GET['q'] ?? '')),
    ];
    // Export a larger slice than the on-screen 500 (cap is 2000 in the query helper).
    $events = ($orgId > 0 && function_exists('supplier_activity_query'))
        ? supplier_activity_query($db, $orgId, $filters, 2000) : [];

    // Full actor details (name + email + ROLE NAME + owner/staff) + property names.
    $actorDetails = function_exists('supplier_activity_actor_details')
        ? supplier_activity_actor_details($db, array_map(static fn($e) => (string) ($e['actor_user_id'] ?? ''), $events), $owner) : [];
    $eventLabels = function_exists('supplier_activity_event_labels') ? supplier_activity_event_labels() : [];
    $propMap = [];
    try { foreach ($db->select('stays', ['id', 'name'], ['user_id' => $owner]) ?: [] as $p) { $propMap[(int) $p['id']] = (string) $p['name']; } } catch (\Throwable $e) {}

    // Stream the CSV. Filename carries the date so multiple exports don't collide.
    $fname = 'staff-activity-' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM so Excel opens accented names correctly.
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date/time', 'Staff member', 'Email', 'Role', 'Type', 'Action', 'Subject', 'Subject ID', 'Property', 'IP']);
    foreach ($events as $e) {
        $meta = json_decode((string) ($e['meta'] ?? ''), true); if (!is_array($meta)) { $meta = []; }
        $actor = (string) ($e['actor_user_id'] ?? '');
        $d = $actorDetails[$actor] ?? ['name' => $actor, 'email' => '', 'role_name' => '', 'is_owner' => false];
        $ev   = (string) ($e['event'] ?? '');
        $stay = (int) ($meta['stay_id'] ?? 0);
        fputcsv($out, [
            (string) ($e['created_at'] ?? ''),
            (string) $d['name'],
            (string) $d['email'],
            (string) $d['role_name'],
            !empty($d['is_owner']) ? 'Owner' : 'Staff',
            function_exists('supplier_activity_label')
                ? supplier_activity_label($e, (string) ($_SESSION['app_language'] ?? 'en'))
                : (string) ($meta['label'] ?? ($eventLabels[$ev] ?? $ev)),
            (string) ($e['subject_type'] ?? ''),
            (string) ($e['subject_id'] ?? ''),
            $stay > 0 ? ($propMap[$stay] ?? ('#' . $stay)) : '',
            (string) ($e['ip'] ?? ''),
        ]);
    }
    fclose($out);
    exit;
});

// GET /supplier/integrations — read-only integrations & API info (PMS #59). Honest
// surface: the platform manages API credentials + adapters centrally, so this shows a
// supplier what IS available to them (branded booking URL, activity feed), not a fake
// credential manager.
$router->get('/supplier/integrations', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $ctx = supplier_acting_context($db);
    if ($ctx === null || !empty($ctx['is_admin'])) { header('Location: ' . root . 'login'); exit; }
    // OWNER-ONLY (matches the sidebar): branded-site / API integration config is account-level
    // setup, not a delegatable staff duty (RBAC/front-desk audit 2026-11-15).
    if (empty($ctx['is_owner'])) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'Only the account owner can manage integrations.'];
        header('Location: ' . root . 'supplier/dashboard'); exit;
    }
    $owner = (string) $ctx['owner'];
    // The owner's properties + their public branded slugs (live only).
    $sites = [];
    try {
        $sites = $db->select('stays', ['id', 'name', 'slug', 'status', 'listing_status'],
            ['user_id' => $owner, 'ORDER' => ['name' => 'ASC']]) ?: [];
    } catch (\Throwable $e) { error_log('integrations sites: ' . $e->getMessage()); }
    $title = 'Integrations & API'; $description = ''; $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/integrations.php";
    require_once views . "includes/footer.php";
});
