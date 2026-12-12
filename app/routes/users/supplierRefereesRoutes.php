<?php
// FILE: app/routes/users/supplierRefereesRoutes.php
// Referee commissions (owner feature 2026-12-12). A supplier registers their own
// referees (booking introducers) and settles their per-booking commission.
// OWNER-GRADE (like Owners/Payouts): org-scoped, CSRF-guarded writes. Engine =
// app/lib/supplier_referees.php. Attaching a referee to a booking happens on the
// reservation form; this file owns the REGISTRY + STATEMENTS.

@$SECURE or die('Access Denied!');

if (!function_exists('_referees_org')) {
    /** The acting supplier-owner's org id (0 if not a resolvable owner). */
    function _referees_org($db): int
    {
        $ctx = supplier_acting_context($db);
        if ($ctx === null || !empty($ctx['is_admin']) || empty($ctx['is_owner'])) { return 0; }
        return function_exists('supplier_org_for_owner') ? supplier_org_for_owner($db, (string) $ctx['owner']) : 0;
    }
}

// GET /supplier/referees — the referee registry + earnings summary + statement tool.
$router->get('/supplier/referees', function () use ($SECURE, $db) {
    SUPPLIER_AUTH();
    $orgId = _referees_org($db);
    if ($orgId <= 0) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'Only the supplier account owner can manage referees.'];
        header('Location: ' . root . 'supplier/dashboard'); exit;
    }
    $referees  = function_exists('referee_list') ? referee_list($db, $orgId) : [];
    $summary   = function_exists('referee_summary') ? referee_summary($db, $orgId) : [];
    $statements = $db->select('supplier_referee_statements', '*',
        ['org_id' => $orgId, 'ORDER' => ['created_at' => 'DESC'], 'LIMIT' => 50]) ?: [];
    // Referee names for the statement list.
    $refNames = [];
    foreach ($referees as $r) { $refNames[(int) $r['id']] = (string) $r['name']; }
    $title = 'Referees & commissions'; $description = ''; $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/referees.php";
    require_once views . "includes/footer.php";
});

// POST /supplier/referees/create — register a referee.
$router->post('/supplier/referees/create', function () use ($SECURE, $db) {
    SUPPLIER_AUTH(); CSRF::guard();
    $orgId = _referees_org($db);
    $back = root . 'supplier/referees';
    if ($orgId <= 0) { $_SESSION['message'] = ['type' => 'error', 'text' => 'Not authorised.']; header('Location: ' . $back); exit; }
    $id = function_exists('referee_create') ? referee_create($db, $orgId, [
        'name'               => $_POST['name'] ?? '',
        'phone'              => $_POST['phone'] ?? '',
        'email'              => $_POST['email'] ?? '',
        'default_rate_type'  => $_POST['default_rate_type'] ?? 'percent',
        'default_rate_value' => $_POST['default_rate_value'] ?? 0,
        'currency'           => $_POST['currency'] ?? '',
        'notes'              => $_POST['notes'] ?? '',
    ]) : 0;
    $_SESSION['message'] = ['type' => $id > 0 ? 'success' : 'error',
        'text' => $id > 0 ? 'Referee added.' : 'Could not add the referee — a name is required.'];
    header('Location: ' . $back); exit;
});

// POST /supplier/referees/update — edit a referee (incl. activate/deactivate).
$router->post('/supplier/referees/update', function () use ($SECURE, $db) {
    SUPPLIER_AUTH(); CSRF::guard();
    $orgId = _referees_org($db);
    $back = root . 'supplier/referees';
    if ($orgId <= 0) { $_SESSION['message'] = ['type' => 'error', 'text' => 'Not authorised.']; header('Location: ' . $back); exit; }
    $ok = function_exists('referee_update') && referee_update($db, $orgId, (int) ($_POST['referee_id'] ?? 0), [
        'name'               => $_POST['name'] ?? '',
        'phone'              => $_POST['phone'] ?? '',
        'email'              => $_POST['email'] ?? '',
        'default_rate_type'  => $_POST['default_rate_type'] ?? 'percent',
        'default_rate_value' => $_POST['default_rate_value'] ?? 0,
        'status'             => $_POST['status'] ?? 'active',
        'notes'              => $_POST['notes'] ?? '',
    ]);
    $_SESSION['message'] = ['type' => $ok ? 'success' : 'error', 'text' => $ok ? 'Referee updated.' : 'Could not update the referee.'];
    header('Location: ' . $back); exit;
});

// POST /supplier/referees/statement — generate a statement for one referee's earned commissions.
$router->post('/supplier/referees/statement', function () use ($SECURE, $db) {
    SUPPLIER_AUTH(); CSRF::guard();
    $orgId = _referees_org($db);
    $back = root . 'supplier/referees';
    if ($orgId <= 0) { $_SESSION['message'] = ['type' => 'error', 'text' => 'Not authorised.']; header('Location: ' . $back); exit; }
    $res = function_exists('referee_statement_generate')
        ? referee_statement_generate($db, $orgId, (int) ($_POST['referee_id'] ?? 0))
        : ['ok' => false, 'message' => 'Unavailable.'];
    $_SESSION['message'] = ['type' => !empty($res['ok']) ? 'success' : 'error',
        'text' => !empty($res['ok'])
            ? ('Statement generated: ' . ($res['count'] ?? 0) . ' booking(s), total ' . number_format((float) ($res['total'] ?? 0), 2) . '.')
            : ($res['message'] ?? 'Could not generate the statement.')];
    header('Location: ' . $back); exit;
});

// POST /supplier/referees/statement/pay — mark a referee statement as paid.
$router->post('/supplier/referees/statement/pay', function () use ($SECURE, $db) {
    SUPPLIER_AUTH(); CSRF::guard();
    $orgId = _referees_org($db);
    $back = root . 'supplier/referees';
    if ($orgId <= 0) { $_SESSION['message'] = ['type' => 'error', 'text' => 'Not authorised.']; header('Location: ' . $back); exit; }
    $res = function_exists('referee_statement_mark_paid')
        ? referee_statement_mark_paid($db, $orgId, (int) ($_POST['statement_id'] ?? 0), (string) ($_POST['payment_reference'] ?? ''))
        : ['ok' => false, 'message' => 'Unavailable.'];
    $_SESSION['message'] = ['type' => !empty($res['ok']) ? 'success' : 'error', 'text' => $res['message'] ?? 'Could not mark paid.'];
    header('Location: ' . $back); exit;
});
