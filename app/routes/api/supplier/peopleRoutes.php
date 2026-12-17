<?php
// ============================================================================
// app/routes/api/supplier/peopleRoutes.php
// GlobiaStay OS mobile — P6 people (ORG-LEVEL): staff, roles, HR, owners,
// referees, chain/portfolio. These are org-wide concerns gated with
// supplier_can_orgwide() (people/money are not per-property).
//
//   STAFF     GET  /supplier/team                      team + pending invites + roles
//             POST /supplier/team/invite               invite by email (+optional role)
//             POST /supplier/team/revoke               revoke invite / deactivate member
//             POST /supplier/team/role                 reassign a member's role
//   ROLES     GET  /supplier/roles                     owner's roles + permission catalog
//   HR        GET  /supplier/hr                        employees + leave + departments + positions
//             POST /supplier/hr/employee               add employee
//             POST /supplier/hr/employee/{id}/status   set employee status
//             POST /supplier/hr/leave                  request leave
//             POST /supplier/hr/leave/{id}/status      approve/reject leave
//             GET  /supplier/hr/shifts                 shift roster
//             POST /supplier/hr/shift                  add a shift
//             POST /supplier/hr/clock                  clock in / out (by employee)
//   OWNERS    GET  /supplier/owners                    property owners + agreements + statements
//             POST /supplier/owners                    create an owner record
//   REFEREES  GET  /supplier/referees                  referee registry + summary
//             POST /supplier/referees                  register a referee
//             POST /supplier/referees/{id}             edit (incl. active/inactive)
//   CHAIN     GET  /supplier/chain                     portfolio rollup (read-only)
//
// EVERY write here was source-verified. DELIBERATELY NOT exposed (desktop-only):
//   - staff ACCEPT flow (public password-set — belongs on the web link, not the app)
//   - payroll POST to GL (hrx_payrun_post), owner/referee statement GENERATE +
//     mark-paid (money settlement — desktop), owner agreement/expense edits.
// The staff invite/revoke/role logic is re-implemented here as JSON with the SAME
// guards the web route enforces (account-takeover guard, role-ownership, re-invite
// lockout); the mobile JWT replaces the web CSRF.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_people_auth')) {
    /** Authenticate, require an org-wide people permission, return [owner, org]. */
    function _supplier_api_people_auth($db, string $module, string $action): array
    {
        $auth  = supplier_api_authenticate($db);
        $owner = (string) $auth['ctx']['owner'];
        if (!supplier_can_orgwide($db, $module, $action)) {
            supplier_api_json(['status' => false, 'message' => 'You do not have access to this.'], 403);
        }
        $org = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
        return [$owner, $org];
    }
}

// ============================================================================
// STAFF
// ============================================================================

$router->get('/api/supplier/team', function () use ($SECURE, $db) {
    [$owner] = _supplier_api_people_auth($db, 'staff', 'view');

    $staff = $db->select('supplier_staff',
        ['id', 'staff_user_id', 'role_id', 'invited_email', 'status', 'invite_expires', 'accepted_at', 'created_at'],
        ['owner_user_id' => $owner, 'ORDER' => ['id' => 'DESC']]) ?: [];

    $roles = $db->select('supplier_roles', ['id', 'name', 'permissions', 'scope_type'], ['owner_user_id' => $owner]) ?: [];
    $moduleLabels = function_exists('supplier_role_modules') ? supplier_role_modules() : [];
    $roleOut = [];
    foreach ($roles as $r) {
        $decoded = json_decode((string) ($r['permissions'] ?? ''), true);
        $parts = [];
        if (is_array($decoded)) {
            foreach ($decoded as $mod => $acts) {
                if (!is_array($acts) || !$acts) { continue; }
                $label = $moduleLabels[$mod]['label'] ?? ucfirst((string) $mod);
                $parts[] = $label . ' (' . implode(', ', array_keys($acts)) . ')';
            }
        }
        $scopeTag = (($r['scope_type'] ?? 'all') === 'selected') ? ' · selected properties' : '';
        $roleOut[] = [
            'id'      => (int) $r['id'],
            'name'    => (string) $r['name'],
            'summary' => $parts ? (implode(' · ', $parts) . $scopeTag) : 'No permissions',
        ];
    }
    $roleNames = [];
    foreach ($roleOut as $r) { $roleNames[$r['id']] = $r['name']; }

    // Resolve member display names for accepted staff (best-effort).
    $userIds = array_values(array_filter(array_map(fn($s) => (string) ($s['staff_user_id'] ?? ''), $staff)));
    $names = [];
    if ($userIds) {
        foreach ($db->select('users', ['user_id', 'first_name', 'last_name', 'email'], ['user_id' => $userIds]) ?: [] as $u) {
            $names[(string) $u['user_id']] = trim((string) ($u['first_name'] ?? '') . ' ' . (string) ($u['last_name'] ?? '')) ?: (string) ($u['email'] ?? '');
        }
    }

    supplier_api_json(['status' => true, 'data' => [
        'team' => array_map(fn($s) => [
            'id'             => (int) ($s['id'] ?? 0),
            'email'          => (string) ($s['invited_email'] ?? ''),
            'name'           => $names[(string) ($s['staff_user_id'] ?? '')] ?? null,
            'role_id'        => isset($s['role_id']) ? (int) $s['role_id'] : null,
            'role_name'      => isset($s['role_id']) ? ($roleNames[(int) $s['role_id']] ?? null) : null,
            'status'         => (string) ($s['status'] ?? ''),
            'invite_expires' => $s['invite_expires'] ?? null,
            'accepted_at'    => $s['accepted_at'] ?? null,
            'created_at'     => $s['created_at'] ?? null,
        ], (array) $staff),
        'roles' => $roleOut,
    ]]);
});

$router->post('/api/supplier/team/invite', function () use ($SECURE, $db) {
    [$owner] = _supplier_api_people_auth($db, 'staff', 'add');
    $in = supplier_api_body();

    $email  = trim((string) ($in['email'] ?? ''));
    $roleId = (int) ($in['role_id'] ?? 0);

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        supplier_api_json(['status' => false, 'message' => 'Please enter a valid email address.'], 422);
    }
    if ($roleId > 0) {
        if (!$db->get('supplier_roles', ['id'], ['id' => $roleId, 'owner_user_id' => $owner])) {
            supplier_api_json(['status' => false, 'message' => 'That role is not yours.'], 422);
        }
    } else {
        $roleId = null;
    }

    // Account-takeover guard: only a new email OR an existing plain customer.
    $existing = $db->get('users', ['role'], ['email' => $email]);
    if ($existing && !in_array(($existing['role'] ?? ''), ['customer', ''], true)) {
        supplier_api_json(['status' => false, 'message' => 'That email already belongs to a ' . (string) $existing['role'] . ' account and cannot be invited as staff.'], 422);
    }

    $token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', time() + 7 * 24 * 3600);

    // Re-invite lockout (UNIQUE owner+email): active/invited → refuse; else reuse.
    $prior = $db->get('supplier_staff', ['id', 'status'], ['owner_user_id' => $owner, 'invited_email' => $email]);
    try {
        if ($prior) {
            if (in_array((string) $prior['status'], ['active', 'invited'], true)) {
                supplier_api_json(['status' => false, 'message' => 'That email is already a member or has a pending invitation.'], 409);
            }
            $db->update('supplier_staff', [
                'staff_user_id'  => null,
                'role_id'        => $roleId,
                'invite_token'   => $token,
                'invite_expires' => $expires,
                'status'         => 'invited',
                'accepted_at'    => null,
                'created_by'     => $owner,
                'updated_at'     => date('Y-m-d H:i:s'),
            ], ['id' => (int) $prior['id'], 'owner_user_id' => $owner]);
        } else {
            $db->insert('supplier_staff', [
                'owner_user_id' => $owner,
                'staff_user_id' => null,
                'role_id'       => $roleId,
                'invited_email' => $email,
                'invite_token'  => $token,
                'invite_expires'=> $expires,
                'status'        => 'invited',
                'created_by'    => $owner,
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
        }
    } catch (\Throwable $e) {
        error_log('supplier api team invite: ' . $e->getMessage());
        supplier_api_json(['status' => false, 'message' => 'Could not create the invitation.'], 500);
    }

    // Best-effort invite email (identical to the web flow).
    if (function_exists('SENDEMAIL')) {
        try {
            $companyName = $GLOBALS['app']['business_name'] ?? ($GLOBALS['app']['app_name'] ?? 'Our Platform');
            $acceptUrl = root . 'supplier/staff/accept?token=' . urlencode($token);
            SENDEMAIL($email, $email, 'You have been invited to join a supplier team',
                '<p>Hello,</p><p>You have been invited to join a supplier team on ' . htmlspecialchars($companyName)
                . '. Click the link below to set your password and accept — the link expires in 7 days.</p>'
                . '<p><a href="' . $acceptUrl . '">Accept invitation</a></p>', null);
        } catch (\Throwable $e) { error_log('supplier api team invite email: ' . $e->getMessage()); }
    }

    supplier_api_json(['status' => true, 'message' => 'Invitation sent to ' . $email . '.']);
});

$router->post('/api/supplier/team/revoke', function () use ($SECURE, $db) {
    [$owner] = _supplier_api_people_auth($db, 'staff', 'delete');
    $in = supplier_api_body();
    $id = (int) ($in['id'] ?? 0);

    if (!$id || !$db->get('supplier_staff', ['id'], ['id' => $id, 'owner_user_id' => $owner])) {
        supplier_api_json(['status' => false, 'message' => 'That staff record is not yours.'], 404);
    }
    try {
        $db->update('supplier_staff',
            ['status' => 'revoked', 'invite_token' => null, 'invite_expires' => null],
            ['id' => $id, 'owner_user_id' => $owner]);
    } catch (\Throwable $e) {
        error_log('supplier api team revoke: ' . $e->getMessage());
        supplier_api_json(['status' => false, 'message' => 'Could not revoke access.'], 500);
    }
    supplier_api_json(['status' => true, 'message' => 'Access revoked.']);
});

$router->post('/api/supplier/team/role', function () use ($SECURE, $db) {
    [$owner] = _supplier_api_people_auth($db, 'staff', 'edit');
    $in = supplier_api_body();
    $id     = (int) ($in['id'] ?? 0);
    $roleId = (int) ($in['role_id'] ?? 0);

    $row = $id ? $db->get('supplier_staff', ['id', 'status'], ['id' => $id, 'owner_user_id' => $owner]) : null;
    if (!$row) { supplier_api_json(['status' => false, 'message' => 'That staff record is not yours.'], 404); }
    if (in_array((string) $row['status'], ['revoked', 'rejected'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Re-invite this person to grant access again.'], 409);
    }
    if ($roleId > 0) {
        if (!$db->get('supplier_roles', ['id'], ['id' => $roleId, 'owner_user_id' => $owner])) {
            supplier_api_json(['status' => false, 'message' => 'That role is not yours.'], 422);
        }
    } else {
        $roleId = null;
    }
    try {
        $db->update('supplier_staff', ['role_id' => $roleId, 'updated_at' => date('Y-m-d H:i:s')],
            ['id' => $id, 'owner_user_id' => $owner]);
    } catch (\Throwable $e) {
        error_log('supplier api team role: ' . $e->getMessage());
        supplier_api_json(['status' => false, 'message' => 'Could not update the role.'], 500);
    }
    supplier_api_json(['status' => true, 'message' => $roleId === null ? 'Role cleared.' : 'Role updated.']);
});

// ============================================================================
// ROLES (read-only on mobile; the builder is a desktop screen)
// ============================================================================

$router->get('/api/supplier/roles', function () use ($SECURE, $db) {
    [$owner] = _supplier_api_people_auth($db, 'staff', 'view');
    $roles = $db->select('supplier_roles', ['id', 'name', 'permissions', 'scope_type', 'created_at'], ['owner_user_id' => $owner, 'ORDER' => ['name' => 'ASC']]) ?: [];
    $catalog = function_exists('supplier_role_modules') ? supplier_role_modules() : [];
    $moduleLabels = $catalog;
    // Build the same human-readable permission summary the /team endpoint emits, so
    // the SupplierRole model (which reads 'summary') shows it on the Roles screen too.
    $summaryFor = function (array $r) use ($moduleLabels): string {
        $decoded = json_decode((string) ($r['permissions'] ?? ''), true);
        $parts = [];
        if (is_array($decoded)) {
            foreach ($decoded as $mod => $acts) {
                if (!is_array($acts) || !$acts) { continue; }
                $label = $moduleLabels[$mod]['label'] ?? ucfirst((string) $mod);
                $parts[] = $label . ' (' . implode(', ', array_keys($acts)) . ')';
            }
        }
        $scopeTag = (($r['scope_type'] ?? 'all') === 'selected') ? ' · selected properties' : '';
        return $parts ? (implode(' · ', $parts) . $scopeTag) : 'No permissions';
    };
    supplier_api_json(['status' => true, 'data' => [
        'roles' => array_map(fn($r) => [
            'id'          => (int) ($r['id'] ?? 0),
            'name'        => (string) ($r['name'] ?? ''),
            'scope_type'  => (string) ($r['scope_type'] ?? 'all'),
            'summary'     => $summaryFor($r),
            'permissions' => json_decode((string) ($r['permissions'] ?? '{}'), true) ?: new stdClass(),
            'created_at'  => $r['created_at'] ?? null,
        ], (array) $roles),
        'catalog' => $catalog,
    ]]);
});

// ============================================================================
// HR
// ============================================================================

$router->get('/api/supplier/hr', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'hr', 'view');
    $employees = function_exists('hr_employee_list') ? hr_employee_list($db, $org) : [];
    $leave     = function_exists('hr_leave_list') ? hr_leave_list($db, $org) : [];
    $depts     = function_exists('hrx_departments') ? hrx_departments($db, $org) : [];
    $positions = function_exists('hrx_positions') ? hrx_positions($db, $org) : [];
    supplier_api_json(['status' => true, 'data' => [
        'employees' => array_map(fn($e) => [
            'id'              => (int) ($e['id'] ?? 0),
            'name'            => (string) ($e['name'] ?? ''),
            'role_title'      => $e['role_title'] ?? null,
            'department'      => $e['department'] ?? null,
            'email'           => $e['email'] ?? null,
            'phone'           => $e['phone'] ?? null,
            'employment_type' => (string) ($e['employment_type'] ?? ''),
            'pay_rate'        => isset($e['pay_rate']) && $e['pay_rate'] !== null ? round((float) $e['pay_rate'], 2) : null,
            'status'          => (string) ($e['status'] ?? ''),
            'started_on'      => $e['started_on'] ?? null,
        ], (array) $employees),
        'leave' => array_map(fn($l) => [
            'id'          => (int) ($l['id'] ?? 0),
            'employee_id' => (int) ($l['employee_id'] ?? 0),
            'kind'        => (string) ($l['kind'] ?? ''),
            'from_date'   => $l['from_date'] ?? null,
            'to_date'     => $l['to_date'] ?? null,
            'status'      => (string) ($l['status'] ?? ''),
            'notes'       => $l['notes'] ?? null,
        ], (array) $leave),
        'departments' => array_map(fn($d) => ['id' => (int) ($d['id'] ?? 0), 'name' => (string) ($d['name'] ?? ''), 'code' => $d['code'] ?? null], (array) $depts),
        'positions'   => array_map(fn($p) => ['id' => (int) ($p['id'] ?? 0), 'title' => (string) ($p['title'] ?? ''), 'department_id' => isset($p['department_id']) ? (int) $p['department_id'] : null], (array) $positions),
        'employment_types' => function_exists('hr_employment_types') ? hr_employment_types() : [],
        'employee_statuses'=> function_exists('hr_employee_statuses') ? hr_employee_statuses() : [],
        'leave_kinds'      => function_exists('hr_leave_kinds') ? hr_leave_kinds() : [],
    ]]);
});

$router->post('/api/supplier/hr/employee', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'hr', 'add');
    $in = supplier_api_body();
    $id = function_exists('hr_employee_add') ? hr_employee_add($db, $org, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not add employee (a name is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Employee added.']);
});

$router->post('/api/supplier/hr/employee/([0-9]+)/status', function ($empId) use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'hr', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('hr_employee_set_status') ? hr_employee_set_status($db, $org, (int) $empId, (string) ($in['status'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update status (check the value / that the employee is yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Status updated.']);
});

$router->post('/api/supplier/hr/leave', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'hr', 'add');
    $in = supplier_api_body();
    $id = function_exists('hr_leave_add') ? hr_leave_add($db, $org, (int) ($in['employee_id'] ?? 0), $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not request leave (check employee + from/to dates YYYY-MM-DD).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Leave requested.']);
});

$router->post('/api/supplier/hr/leave/([0-9]+)/status', function ($leaveId) use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'hr', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('hr_leave_set_status') ? hr_leave_set_status($db, $org, (int) $leaveId, (string) ($in['status'] ?? '')) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update leave (check value / that it is yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Leave updated.']);
});

$router->get('/api/supplier/hr/shifts', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'hr', 'view');
    $shifts = function_exists('hrx_shifts') ? hrx_shifts($db, $org) : [];
    supplier_api_json(['status' => true, 'data' => ['shifts' => array_map(fn($s) => [
        'id'          => (int) ($s['id'] ?? 0),
        'employee_id' => (int) ($s['employee_id'] ?? 0),
        'stay_id'     => isset($s['stay_id']) ? (int) $s['stay_id'] : null,
        'shift_date'  => $s['shift_date'] ?? null,
        'start_time'  => $s['start_time'] ?? null,
        'end_time'    => $s['end_time'] ?? null,
        'hours'       => round((float) ($s['hours'] ?? 0), 2),
        'notes'       => $s['notes'] ?? null,
    ], (array) $shifts)]]);
});

$router->post('/api/supplier/hr/shift', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'hr', 'add');
    $in = supplier_api_body();
    $id = function_exists('hrx_shift_add') ? hrx_shift_add($db, $org, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not add shift (employee + date + start/end required; no overlap on the same day).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Shift added.']);
});

$router->post('/api/supplier/hr/clock', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'hr', 'edit');
    $in = supplier_api_body();
    $empId = (int) ($in['employee_id'] ?? 0);
    $dir   = (string) ($in['direction'] ?? '');
    if ($dir === 'in') {
        $id = function_exists('hrx_clock_in') ? hrx_clock_in($db, $org, $empId) : 0;
        if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not clock in (already clocked in, or not your employee).'], 422); }
        supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Clocked in.']);
    } elseif ($dir === 'out') {
        $ok = function_exists('hrx_clock_out') ? hrx_clock_out($db, $org, $empId) : false;
        if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not clock out (no open attendance, or not your employee).'], 422); }
        supplier_api_json(['status' => true, 'message' => 'Clocked out.']);
    }
    supplier_api_json(['status' => false, 'message' => 'direction must be "in" or "out".'], 422);
});

// ============================================================================
// OWNERS (property owners / management agreements). Read + create only;
// statement generate/mark-paid is money settlement → desktop.
// ============================================================================

$router->get('/api/supplier/owners', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'owneracct', 'view');
    $owners = $org > 0 ? ($db->select('stays_owners', ['id', 'name', 'email', 'phone', 'status'], ['org_id' => $org, 'ORDER' => ['name' => 'ASC']]) ?: []) : [];
    $agreements = $org > 0 ? ($db->select('stays_management_agreements',
        ['stay_id', 'owner_id', 'manager_commission_pct', 'fixed_fee'],
        ['org_id' => $org, 'active' => 1]) ?: []) : [];
    $statements = $org > 0 ? ($db->select('stays_owner_statements',
        ['id', 'stay_id', 'owner_id', 'period_from', 'period_to', 'gross', 'owner_payout', 'currency', 'status', 'created_at'],
        ['org_id' => $org, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 100]) ?: []) : [];
    supplier_api_json(['status' => true, 'data' => [
        'owners' => array_map(fn($o) => [
            'id' => (int) ($o['id'] ?? 0), 'name' => (string) ($o['name'] ?? ''),
            'email' => $o['email'] ?? null, 'phone' => $o['phone'] ?? null,
            'status' => (int) ($o['status'] ?? 0),
        ], (array) $owners),
        'agreements' => array_map(fn($a) => [
            'stay_id' => (int) ($a['stay_id'] ?? 0),
            'owner_id' => (int) ($a['owner_id'] ?? 0),
            'manager_commission_pct' => round((float) ($a['manager_commission_pct'] ?? 0), 2),
            'fixed_fee' => round((float) ($a['fixed_fee'] ?? 0), 2),
        ], (array) $agreements),
        'statements' => array_map(fn($s) => [
            'id' => (int) ($s['id'] ?? 0), 'stay_id' => (int) ($s['stay_id'] ?? 0),
            'owner_id' => (int) ($s['owner_id'] ?? 0),
            'period_from' => $s['period_from'] ?? null, 'period_to' => $s['period_to'] ?? null,
            'gross' => round((float) ($s['gross'] ?? 0), 2),
            'owner_payout' => round((float) ($s['owner_payout'] ?? 0), 2),
            'currency' => (string) ($s['currency'] ?? ''), 'status' => (string) ($s['status'] ?? ''),
            'created_at' => $s['created_at'] ?? null,
        ], (array) $statements),
    ]]);
});

$router->post('/api/supplier/owners', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'owneracct', 'add');
    $in = supplier_api_body();
    $id = function_exists('owner_create') ? owner_create($db, $org, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not create owner (a name is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Owner created.']);
});

// ============================================================================
// REFEREES (commission registry). Create + edit; statement generate/mark-paid
// (money settlement) stays desktop.
// ============================================================================

$router->get('/api/supplier/referees', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'owneracct', 'view');
    $list = function_exists('referee_list') ? referee_list($db, $org) : [];
    $summary = function_exists('referee_summary') ? referee_summary($db, $org) : [];
    supplier_api_json(['status' => true, 'data' => [
        'referees' => array_map(fn($r) => [
            'id'                 => (int) ($r['id'] ?? 0),
            'name'               => (string) ($r['name'] ?? ''),
            'phone'              => $r['phone'] ?? null,
            'email'              => $r['email'] ?? null,
            'default_rate_type'  => (string) ($r['default_rate_type'] ?? 'percent'),
            'default_rate_value' => round((float) ($r['default_rate_value'] ?? 0), 2),
            'currency'           => $r['currency'] ?? null,
            'status'             => (string) ($r['status'] ?? 'active'),
            'notes'              => $r['notes'] ?? null,
        ], (array) $list),
        'summary' => $summary,
    ]]);
});

$router->post('/api/supplier/referees', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'owneracct', 'add');
    $in = supplier_api_body();
    $id = function_exists('referee_create') ? referee_create($db, $org, $in) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not register referee (a name is required).'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id], 'message' => 'Referee registered.']);
});

$router->post('/api/supplier/referees/([0-9]+)', function ($refId) use ($SECURE, $db) {
    [, $org] = _supplier_api_people_auth($db, 'owneracct', 'edit');
    $in = supplier_api_body();
    $ok = function_exists('referee_update') ? referee_update($db, $org, (int) $refId, $in) : false;
    if (!$ok) { supplier_api_json(['status' => false, 'message' => 'Could not update referee (nothing to change, or not yours).'], 422); }
    supplier_api_json(['status' => true, 'message' => 'Referee updated.']);
});

// ============================================================================
// CHAIN / PORTFOLIO (read-only rollup)
// ============================================================================

$router->get('/api/supplier/chain', function () use ($SECURE, $db) {
    [$owner, $org] = _supplier_api_people_auth($db, 'rms', 'view');
    $properties = function_exists('chain_property_rows') ? chain_property_rows($db, $org, $owner) : [];
    $summary    = function_exists('chain_portfolio_summary') ? chain_portfolio_summary($db, $org, $owner) : [];
    supplier_api_json(['status' => true, 'data' => [
        'properties' => array_map(fn($p) => [
            'id'                 => (int) ($p['id'] ?? 0),
            'name'               => (string) ($p['name'] ?? ''),
            'location'           => (string) ($p['location'] ?? ''),
            'region'             => (string) ($p['region'] ?? '—'),
            'brand_name'         => $p['brand_name'] ?? null,
            'accommodation_type' => $p['accommodation_type'] ?? null,
            'status'             => (string) ($p['status'] ?? ''),
            'listing_status'     => $p['listing_status'] ?? null,
            'currency'           => $p['currency'] ?? null,
        ], (array) $properties),
        'summary' => $summary,
    ]]);
});
