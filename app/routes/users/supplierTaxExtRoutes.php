<?php
// FILE: app/routes/users/supplierTaxExtRoutes.php
// TAX & FISCAL MANAGEMENT — DEEPENING routes (PMS #38). Tax profiles (rates/types,
// inclusive vs exclusive), exemptions, and the output-tax report. Sits alongside
// supplierFinanceRoutes.php and reuses the supplier auth/owner helpers + the GL in
// supplier_ledger.php (the report READS GL 2100; nothing here posts a journal).
//
// Tax configuration is WHOLE-BUSINESS money config, not property-scoped — so, like
// /supplier/finance, these are OWNER-ONLY. Every POST: SUPPLIER_OR_STAFF_AUTH +
// CSRF::guard() + supplier_can($db,'finance','edit'). No client-supplied tax amounts
// are ever trusted — rates come from the stored profile via tax_ext_compute/quote.

@$SECURE or die('Access Denied!');

if (!function_exists('_tax_ext_owner_org')) {
    /**
     * Resolve the acting OWNER + their org id for the tax screens, or redirect.
     * Owner-only (tax config is business-wide); staff are bounced with a message.
     * Returns ['owner'=>string,'org'=>int].
     */
    function _tax_ext_owner_org($db, string $action = 'view'): array
    {
        $ctx = supplier_acting_context($db);
        if ($ctx === null || !empty($ctx['is_admin'])) { header('Location: ' . root . 'login'); exit; }
        // Tax/fiscal is finance — delegatable to a 'finance' staffer (org-wide; a property-
        // restricted 'selected' staffer is denied). Owner always passes.
        if (!supplier_can_orgwide($db, 'tax', $action === 'edit' ? 'edit' : 'view')) {
            _supplier_stays_deny('You are not authorised to manage tax settings.');
        }
        $owner = (string) $ctx['owner'];
        $org = function_exists('supplier_org_for_owner') ? supplier_org_for_owner($db, $owner) : 0;
        return ['owner' => $owner, 'org' => (int) $org];
    }
}

// GET /supplier/tax — tax profiles, exemptions, report + fiscal-device status
$router->get('/supplier/tax', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $oo = _tax_ext_owner_org($db);
    $orgId = $oo['org'];

    $to   = date('Y-m-d');
    $from = date('Y-m-01');
    if (!empty($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['from'])) { $from = (string) $_GET['from']; }
    if (!empty($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['to'])) { $to = (string) $_GET['to']; }

    $profiles   = ($orgId > 0 && function_exists('tax_ext_profiles')) ? tax_ext_profiles($db, $orgId) : [];
    $exemptions = ($orgId > 0 && function_exists('tax_ext_exemptions')) ? tax_ext_exemptions($db, $orgId) : [];
    $report     = ($orgId > 0 && function_exists('tax_ext_report')) ? tax_ext_report($db, $orgId, $from, $to)
                  : ['from' => $from, 'to' => $to, 'output_tax' => 0, 'remitted' => 0, 'net_payable' => 0, 'payable_now' => 0, 'profiles' => []];
    $einvoice   = function_exists('tax_ext_einvoice_status') ? tax_ext_einvoice_status($db, $orgId) : ['connected' => false, 'message' => ''];
    $kinds      = function_exists('tax_ext_kinds') ? tax_ext_kinds() : [];
    // Owner's properties for the per-property tax target dropdown.
    $properties = [];
    try { foreach ($db->select('stays', ['id', 'name'], ['user_id' => $oo['owner']]) ?: [] as $p) { $properties[(int) $p['id']] = (string) $p['name']; } } catch (\Throwable $e) {}

    $title = 'Tax & fiscal'; $description = ''; $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/tax-ext.php";
    require_once views . "includes/footer.php";
});

// POST /supplier/tax/profile/save — create or update a tax profile
$router->post('/supplier/tax/profile/save', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    if (!supplier_can_orgwide($db, 'tax', 'edit')) { _supplier_stays_deny('Not authorised to manage tax.'); }
    $oo = _tax_ext_owner_org($db, 'edit');
    $back = root . 'supplier/tax';
    // Per-property target (optional). A positive stay_id must belong to THIS owner (IDOR
    // guard) — else it is dropped to 0 (org-wide), never applied to a foreign property.
    $__stayId = (int) ($_POST['stay_id'] ?? 0);
    if ($__stayId > 0) {
        try {
            $ownsStay = $db->has('stays', ['id' => $__stayId, 'user_id' => $oo['owner']]);
            if (!$ownsStay) { $__stayId = 0; }
        } catch (\Throwable $e) { $__stayId = 0; }
    }
    $res = ($oo['org'] > 0 && function_exists('tax_ext_profile_save'))
        ? tax_ext_profile_save($db, $oo['org'], [
            'name'       => (string) ($_POST['name'] ?? ''),
            'kind'       => (string) ($_POST['kind'] ?? 'vat'),
            'rate_pct'   => (float) ($_POST['rate_pct'] ?? 0),
            'mode'       => (string) ($_POST['mode'] ?? 'exclusive'),
            'applies_to' => (string) ($_POST['applies_to'] ?? 'all'),
            'stay_id'    => $__stayId,
            'is_default' => !empty($_POST['is_default']),
            'active'     => !empty($_POST['active']),
            'start_date' => (string) ($_POST['start_date'] ?? ''),
            'end_date'   => (string) ($_POST['end_date'] ?? ''),
        ], (int) ($_POST['profile_id'] ?? 0))
        : ['ok' => false, 'message' => 'No organisation on file yet.'];
    $_SESSION['message'] = ['type' => !empty($res['ok']) ? 'success' : 'error', 'text' => $res['message'] ?? ($res['ok'] ? 'Saved.' : 'Could not save.')];
    if (!empty($res['ok']) && empty($res['message'])) { $_SESSION['message']['text'] = 'Tax profile saved.'; }
    header('Location: ' . $back); exit;
});

// POST /supplier/tax/profile/toggle — activate / deactivate a profile
$router->post('/supplier/tax/profile/toggle', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    if (!supplier_can_orgwide($db, 'tax', 'edit')) { _supplier_stays_deny('Not authorised to manage tax.'); }
    $oo = _tax_ext_owner_org($db, 'edit');
    $back = root . 'supplier/tax';
    $ok = ($oo['org'] > 0 && function_exists('tax_ext_profile_set_active'))
        && tax_ext_profile_set_active($db, $oo['org'], (int) ($_POST['profile_id'] ?? 0), !empty($_POST['active']));
    $_SESSION['message'] = ['type' => $ok ? 'success' : 'error', 'text' => $ok ? 'Profile updated.' : 'Could not update profile.'];
    header('Location: ' . $back); exit;
});

// POST /supplier/tax/exemption/save — register an exemption
$router->post('/supplier/tax/exemption/save', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    if (!supplier_can_orgwide($db, 'tax', 'edit')) { _supplier_stays_deny('Not authorised to manage tax.'); }
    $oo = _tax_ext_owner_org($db, 'edit');
    $back = root . 'supplier/tax';
    $res = ($oo['org'] > 0 && function_exists('tax_ext_exemption_save'))
        ? tax_ext_exemption_save($db, $oo['org'], [
            'profile_id' => (int) ($_POST['profile_id'] ?? 0),
            'ref'        => (string) ($_POST['ref'] ?? ''),
            'label'      => (string) ($_POST['label'] ?? ''),
            'reason'     => (string) ($_POST['reason'] ?? ''),
            'start_date' => (string) ($_POST['start_date'] ?? ''),
            'end_date'   => (string) ($_POST['end_date'] ?? ''),
        ])
        : ['ok' => false, 'message' => 'No organisation on file yet.'];
    // When the exemption was tied to an existing CUSTOMER (picked via the typeahead), also
    // flag that customer tax_exempt so the reservation engine (tax_ext_customer_exemption)
    // zeroes their tax — this is the connection the report (11.25 #3) found missing. The
    // customer must belong to this org (IDOR guard). Free-text refs (no customer_id) skip this.
    $__exCustId = (int) ($_POST['customer_id'] ?? 0);
    if (!empty($res['ok']) && $__exCustId > 0 && (int) $oo['org'] > 0) {
        try {
            $owns = $db->has('stays_contacts', ['id' => $__exCustId, 'org_id' => (int) $oo['org']]);
            if ($owns) { $db->update('stays_contacts', ['tax_exempt' => 1], ['id' => $__exCustId, 'org_id' => (int) $oo['org']]); }
        } catch (\Throwable $e) { error_log('exemption save flag customer: ' . $e->getMessage()); }
    }
    $_SESSION['message'] = ['type' => !empty($res['ok']) ? 'success' : 'error', 'text' => $res['message'] ?? ($res['ok'] ? 'Exemption added.' : 'Could not add exemption.')];
    if (!empty($res['ok']) && empty($res['message'])) { $_SESSION['message']['text'] = 'Exemption added.'; }
    header('Location: ' . $back); exit;
});

// POST /supplier/tax/exemption/toggle — activate / deactivate an exemption
$router->post('/supplier/tax/exemption/toggle', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    if (!supplier_can_orgwide($db, 'tax', 'edit')) { _supplier_stays_deny('Not authorised to manage tax.'); }
    $oo = _tax_ext_owner_org($db, 'edit');
    $back = root . 'supplier/tax';
    $ok = ($oo['org'] > 0 && function_exists('tax_ext_exemption_set_active'))
        && tax_ext_exemption_set_active($db, $oo['org'], (int) ($_POST['exempt_id'] ?? 0), !empty($_POST['active']));
    $_SESSION['message'] = ['type' => $ok ? 'success' : 'error', 'text' => $ok ? 'Exemption updated.' : 'Could not update exemption.'];
    header('Location: ' . $back); exit;
});

// POST /supplier/tax/profile/delete — hard-delete a tax profile (complete CRUD)
$router->post('/supplier/tax/profile/delete', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    if (!supplier_can_orgwide($db, 'tax', 'edit')) { _supplier_stays_deny('Not authorised to manage tax.'); }
    $oo = _tax_ext_owner_org($db, 'edit');
    $back = root . 'supplier/tax';
    $ok = ($oo['org'] > 0 && function_exists('tax_ext_profile_delete'))
        && tax_ext_profile_delete($db, $oo['org'], (int) ($_POST['profile_id'] ?? 0));
    $_SESSION['message'] = ['type' => $ok ? 'success' : 'error', 'text' => $ok ? 'Tax profile deleted.' : 'Could not delete profile.'];
    header('Location: ' . $back); exit;
});

// POST /supplier/tax/exemption/update — edit an existing exemption (label/reason/scope/dates)
$router->post('/supplier/tax/exemption/update', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    if (!supplier_can_orgwide($db, 'tax', 'edit')) { _supplier_stays_deny('Not authorised to manage tax.'); }
    $oo = _tax_ext_owner_org($db, 'edit');
    $back = root . 'supplier/tax';
    $res = ($oo['org'] > 0 && function_exists('tax_ext_exemption_update'))
        ? tax_ext_exemption_update($db, $oo['org'], (int) ($_POST['exempt_id'] ?? 0), [
            'ref'        => (string) ($_POST['ref'] ?? ''),
            'label'      => (string) ($_POST['label'] ?? ''),
            'reason'     => (string) ($_POST['reason'] ?? ''),
            'profile_id' => (int) ($_POST['profile_id'] ?? 0),
            'start_date' => (string) ($_POST['start_date'] ?? ''),
            'end_date'   => (string) ($_POST['end_date'] ?? ''),
        ])
        : ['ok' => false, 'message' => 'No organisation on file yet.'];
    $_SESSION['message'] = ['type' => !empty($res['ok']) ? 'success' : 'error', 'text' => !empty($res['ok']) ? 'Exemption updated.' : ($res['message'] ?? 'Could not update exemption.')];
    header('Location: ' . $back); exit;
});

// POST /supplier/tax/exemption/delete — hard-delete an exemption (complete CRUD)
$router->post('/supplier/tax/exemption/delete', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    if (!supplier_can_orgwide($db, 'tax', 'edit')) { _supplier_stays_deny('Not authorised to manage tax.'); }
    $oo = _tax_ext_owner_org($db, 'edit');
    $back = root . 'supplier/tax';
    $ok = ($oo['org'] > 0 && function_exists('tax_ext_exemption_delete'))
        && tax_ext_exemption_delete($db, $oo['org'], (int) ($_POST['exempt_id'] ?? 0));
    $_SESSION['message'] = ['type' => $ok ? 'success' : 'error', 'text' => $ok ? 'Exemption deleted.' : 'Could not delete exemption.'];
    header('Location: ' . $back); exit;
});
