<?php
// ============================================================================
// SUPPLIER STAFF ACTIVITY LOG — central auto-logger.
//
// Goal (owner request 2026-11-29): a supplier must see EVERYTHING their staff do —
// a complete, detailed audit of every staff WRITE action (who · what · to what ·
// when · from which IP), without having to instrument dozens of route handlers by
// hand (and risk missing some).
//
// HOW: one register_shutdown_function, wired ONCE in the supplier bootstrap
// (supplierDashboardRoutes.php). At the end of EVERY request it checks:
//   • was this a POST to /supplier/* (a state-change)?           — writes only, not reads
//   • did it finish with a non-error status (< 400)?             — don't log failed/denied
//   • is the actor an authenticated supplier STAFF member?       — owner's own actions are
//     logged too (useful), but this is primarily for staff oversight
// …and if so, records one audit_events row via the existing audit_log() helper,
// mapping the URL path to a human-readable action + subject.
//
// This reuses the EXISTING audit_events table + audit_log()/audit_recent() in
// supplier_events.php — no new table. Reads/searches/page-views are intentionally
// NOT logged (owner decision: writes only, to keep the log signal-rich).
//
// Fail-safe: everything is wrapped so a logging error can never break a request or
// corrupt a response (it runs at shutdown, after output).
// ============================================================================

if (!function_exists('supplier_activity_action_map')) {
    /**
     * Map a supplier POST path to a [event, subject_type, friendly] triple.
     * Ordered longest/most-specific first; the first regex that matches wins.
     * `friendly` is a human sentence shown in the Staff Activity log.
     * {n} placeholders capture path segments (e.g. an id) for the subject.
     */
    function supplier_activity_action_map(): array
    {
        return [
            // ---- Reservations / front desk ------------------------------------
            ['#^/supplier/stays/(\d+)/reservations/new$#',          'reservation.create',  'reservation', 'Created a reservation'],
            ['#^/supplier/reservations/[^/]+/directbill$#',         'reservation.directbill','reservation','Set up direct billing on a reservation'],
            ['#^/supplier/reservations/[^/]+/action$#',             'reservation.action',  'reservation', 'Actioned a reservation (payment / status / folio)'],
            ['#^/supplier/reservations/[^/]+/cancel$#',             'reservation.cancel',  'reservation', 'Cancelled a reservation'],
            // ---- Guests / customers -------------------------------------------
            ['#^/supplier/guests/quick-create$#',                   'guest.create',        'guest',       'Created a guest'],
            ['#^/supplier/guests/(\d+)/make-customer$#',            'guest.make_customer', 'guest',       'Promoted a guest to a customer'],
            ['#^/supplier/guests/[^/]+/note$#',                     'guest.note',          'guest',       'Added a note to a guest'],
            ['#^/supplier/guests/loyalty/config$#',                 'loyalty.config',      'loyalty',     'Changed loyalty configuration'],
            ['#^/supplier/customers/quick-create$#',               'customer.create',     'customer',    'Created a customer'],
            ['#^/supplier/customers/\d+/note$#',                    'customer.note',       'customer',    'Edited a customer (note / status / tax-exempt)'],
            ['#^/supplier/customers/[^/]+/save$#',                  'customer.save',       'customer',    'Saved a customer'],
            // ---- Cashier -------------------------------------------------------
            ['#^/supplier/cashier/open$#',                          'cashier.open',        'shift',       'Opened a cash shift'],
            ['#^/supplier/cashier/movement$#',                      'cashier.movement',    'shift',       'Recorded a cash movement'],
            ['#^/supplier/cashier/close$#',                         'cashier.close',       'shift',       'Closed a cash shift'],
            // ---- Housekeeping / rooms -----------------------------------------
            ['#^/supplier/housekeeping/tasks?/[^/]+$#',             'hk.task',             'room',        'Updated a housekeeping task'],
            ['#^/supplier/housekeeping/[^/]+$#',                    'hk.status',           'room',        'Updated housekeeping / room status'],
            ['#^/supplier/stays/\d+/rooms?[^/]*$#',                 'room.edit',           'room',        'Edited rooms / rates'],
            // ---- Facilities ----------------------------------------------------
            ['#^/supplier/lost-found/add$#',                        'lostfound.add',       'item',        'Logged a lost & found item'],
            ['#^/supplier/lost-found/[^/]+$#',                      'lostfound.update',    'item',        'Updated a lost & found item'],
            ['#^/supplier/laundry/[^/]+$#',                         'laundry.update',      'laundry',     'Updated a laundry record'],
            ['#^/supplier/minibar/[^/]+$#',                         'minibar.update',      'minibar',     'Updated a minibar record'],
            ['#^/supplier/apartment/[^/]+$#',                       'apartment.update',    'unit',        'Updated an apartment / unit'],
            ['#^/supplier/maintenance/[^/]+$#',                     'maintenance.update',  'workorder',   'Updated a maintenance / engineering record'],
            ['#^/supplier/assets/[^/]+$#',                          'asset.update',        'asset',       'Updated an asset'],
            ['#^/supplier/safety/[^/]+$#',                          'safety.update',       'safety',      'Updated a safety / compliance record'],
            // ---- Groups / POS / events ----------------------------------------
            ['#^/supplier/groups/member/[^/]+$#',                   'group.member',        'group',       'Updated a group member'],
            ['#^/supplier/groups/[^/]+$#',                          'group.update',        'group',       'Updated a group / block'],
            ['#^/supplier/pos/outlet$#',                            'pos.outlet',          'outlet',      'Created a POS outlet'],
            ['#^/supplier/pos/order[^/]*$#',                        'pos.order',           'order',       'Updated a POS order'],
            ['#^/supplier/pos/[^/]+$#',                             'pos.update',          'pos',         'Updated POS data'],
            ['#^/supplier/guest-messages/add$#',                    'guestmsg.add',        'message',     'Sent a guest message'],
            ['#^/supplier/service-tickets?/[^/]+$#',                'service.ticket',      'ticket',      'Updated a service ticket'],
            // ---- Money / folio / payments -------------------------------------
            ['#^/supplier/payments/[^/]+$#',                        'payment.action',      'payment',     'Actioned a payment'],
            ['#^/supplier/tax/exemption/[^/]+$#',                   'tax.exemption',       'tax',         'Managed a tax exemption'],
            // ---- People / RBAC / roles ----------------------------------------
            ['#^/supplier/roles/save$#',                            'role.save',           'role',        'Created / edited a staff role'],
            ['#^/supplier/roles/delete$#',                          'role.delete',         'role',        'Deleted a staff role'],
            ['#^/supplier/staff/[^/]+$#',                           'staff.manage',        'staff',       'Managed a staff member'],
            ['#^/supplier/stays/add$#',                             'property.create',     'property',    'Created a property'],
            ['#^/supplier/stays/edit/\d+$#',                        'property.edit',       'property',    'Edited a property'],
            ['#^/supplier/stays/delete$#',                          'property.delete',     'property',    'Deleted a property'],
        ];
    }
}

if (!function_exists('supplier_activity_autolog_register')) {
    /**
     * Wire the shutdown auto-logger ONCE per request. Call early in the supplier
     * bootstrap. Idempotent (a static guard prevents double-registration).
     */
    function supplier_activity_autolog_register($db): void
    {
        static $registered = false;
        if ($registered) { return; }
        $registered = true;

        // Snapshot the request facts now (REQUEST_* is stable; session may be closed
        // by the time shutdown runs on some handlers, so capture the actor too).
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path   = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $qpos   = strpos($path, '?');
        if ($qpos !== false) { $path = substr($path, 0, $qpos); }
        // Normalise to a leading-slash /supplier/... path regardless of the app's
        // base dir (strip everything up to and including '/supplier').
        $sp = strpos($path, '/supplier/');
        if ($sp === false) {
            // not a /supplier/ sub-path POST → nothing to log
            return;
        }
        $path = substr($path, $sp); // '/supplier/...'

        // Only log state-changing writes (POST/PUT/DELETE), never reads.
        if (!in_array($method, ['POST', 'PUT', 'DELETE'], true)) { return; }

        register_shutdown_function(function () use ($db, $method, $path) {
            try {
                // Don't log requests that errored out or were denied (4xx/5xx) — a
                // denied action is not something the staffer actually DID.
                $code = function_exists('http_response_code') ? (int) http_response_code() : 200;
                if ($code >= 400) { return; }

                // Resolve the acting context (owner vs staff). Only log when there IS
                // an authenticated supplier actor; skip admin.
                if (!function_exists('supplier_acting_context')) { return; }
                $ctx = supplier_acting_context($db);
                if (!is_array($ctx) || !empty($ctx['is_admin'])) { return; }
                $actor = (string) ($ctx['actor'] ?? ($_SESSION['user_id'] ?? ''));
                if ($actor === '') { return; }
                $owner = (string) ($ctx['owner'] ?? '');
                $isOwner = !empty($ctx['is_owner']);
                $orgId = ($owner !== '' && function_exists('supplier_org_for_owner'))
                    ? (int) supplier_org_for_owner($db, $owner) : 0;

                // Map the path to an action; unmapped supplier POSTs log a generic row
                // (so nothing is silently missed) with the raw path as the subject.
                $event = 'supplier.action'; $subjectType = 'action'; $friendly = 'Performed an action';
                $matchedId = null;
                foreach (supplier_activity_action_map() as [$rx, $ev, $st, $fr]) {
                    if (preg_match($rx, $path, $m)) {
                        $event = $ev; $subjectType = $st; $friendly = $fr;
                        if (isset($m[1])) { $matchedId = $m[1]; }
                        break;
                    }
                }

                // Subject id: prefer a captured path id, else a posted invoice_id / id /
                // stay_id (best-effort, read-only from $_POST).
                $subjectId = $matchedId
                    ?? ($_POST['invoice_id'] ?? $_POST['id'] ?? $_POST['stay_id'] ?? $_POST['guest_id'] ?? null);

                // Meta: the friendly label + the raw path + actor role + the posted
                // stay_id (property) for per-property filtering. NEVER store secrets
                // (passwords / tokens / card data) — we only keep a safe allow-list.
                $meta = [
                    'label'     => $friendly,
                    'path'      => $path,
                    'method'    => $method,
                    'actor_role'=> $isOwner ? 'owner' : 'staff',
                ];
                $pStay = (int) ($_POST['stay_id'] ?? 0);
                if ($pStay > 0) { $meta['stay_id'] = $pStay; }

                if (function_exists('audit_log')) {
                    audit_log($db, $event, $subjectType, $subjectId, $meta, $orgId ?: null, $actor);
                }
            } catch (\Throwable $e) {
                error_log('supplier_activity_autolog: ' . $e->getMessage());
            }
        });
    }
}

if (!function_exists('supplier_activity_actor_names')) {
    /**
     * Resolve a set of actor user_ids → display names for the Staff Activity viewer.
     * Returns [user_id => 'First Last (email)']. Owner is labelled '(owner)'.
     */
    function supplier_activity_actor_names($db, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('strval', $userIds))));
        if (empty($userIds)) { return []; }
        $out = [];
        try {
            $rows = $db->select('users', ['user_id', 'first_name', 'last_name', 'email', 'role'],
                ['user_id' => $userIds]) ?: [];
            foreach ($rows as $r) {
                $name = trim((string) ($r['first_name'] ?? '') . ' ' . (string) ($r['last_name'] ?? ''));
                if ($name === '') { $name = (string) ($r['email'] ?? $r['user_id']); }
                if (($r['role'] ?? '') === 'supplier') { $name .= ' (owner)'; }
                $out[(string) $r['user_id']] = $name;
            }
        } catch (\Throwable $e) { error_log('supplier_activity_actor_names: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('supplier_activity_actor_details')) {
    /**
     * Full actor details for the Staff Activity log — name, email, whether they are the
     * OWNER or STAFF, and (for staff) their assigned ROLE NAME (e.g. "Front Desk") +
     * property scope. Returns [user_id => ['name','email','is_owner','role_name','scope']].
     * Used by the detailed table + CSV export so every row carries who + their role.
     */
    function supplier_activity_actor_details($db, array $userIds, string $owner = ''): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('strval', $userIds))));
        if (empty($userIds)) { return []; }
        $out = [];
        try {
            $users = $db->select('users', ['user_id', 'first_name', 'last_name', 'email', 'role'],
                ['user_id' => $userIds]) ?: [];
            // Resolve each staffer's active role_id → role name + scope in one pass.
            $staffRows = $db->select('supplier_staff', ['staff_user_id', 'role_id'],
                ['staff_user_id' => $userIds, 'status' => 'active']) ?: [];
            $roleByUser = [];
            $roleIds = [];
            foreach ($staffRows as $s) { $roleByUser[(string) $s['staff_user_id']] = (int) $s['role_id']; if ((int) $s['role_id'] > 0) { $roleIds[] = (int) $s['role_id']; } }
            $roleMeta = [];
            if (!empty($roleIds)) {
                foreach ($db->select('supplier_roles', ['id', 'name', 'scope_type'], ['id' => array_values(array_unique($roleIds))]) ?: [] as $rr) {
                    $roleMeta[(int) $rr['id']] = ['name' => (string) $rr['name'], 'scope' => (string) ($rr['scope_type'] ?? 'all')];
                }
            }
            foreach ($users as $u) {
                $uid = (string) $u['user_id'];
                $name = trim((string) ($u['first_name'] ?? '') . ' ' . (string) ($u['last_name'] ?? ''));
                if ($name === '') { $name = (string) ($u['email'] ?? $uid); }
                $isOwner = (($u['role'] ?? '') === 'supplier') || ($owner !== '' && $uid === $owner);
                $roleName = ''; $scope = '';
                if (!$isOwner) {
                    $rid = $roleByUser[$uid] ?? 0;
                    if ($rid > 0 && isset($roleMeta[$rid])) { $roleName = $roleMeta[$rid]['name']; $scope = $roleMeta[$rid]['scope']; }
                }
                $out[$uid] = [
                    'name'      => $name,
                    'email'     => (string) ($u['email'] ?? ''),
                    'is_owner'  => $isOwner,
                    'role_name' => $isOwner ? 'Owner' : ($roleName ?: 'No role'),
                    'scope'     => $scope,
                ];
            }
        } catch (\Throwable $e) { error_log('supplier_activity_actor_details: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('supplier_activity_query')) {
    /**
     * Fetch staff-activity rows for an org with optional filters, for the viewer.
     * Filters: actor (user_id), event (exact), from/to (Y-m-d), stay_id (via meta),
     * q (free-text over event/subject/meta). Returns up to $limit rows, newest first.
     */
    function supplier_activity_query($db, int $orgId, array $f = [], int $limit = 300): array
    {
        if ($orgId <= 0) { return []; }
        $where = ['org_id' => $orgId];
        if (!empty($f['actor'])) { $where['actor_user_id'] = (string) $f['actor']; }
        if (!empty($f['event'])) { $where['event'] = (string) $f['event']; }
        $and = [];
        if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['from'])) {
            $and['created_at[>=]'] = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['to'])) {
            $and['created_at[<=]'] = $f['to'] . ' 23:59:59';
        }
        if (!empty($f['q'])) {
            $q = (string) $f['q'];
            $where['OR'] = ['event[~]' => $q, 'subject_type[~]' => $q, 'subject_id[~]' => $q, 'meta[~]' => $q];
        }
        if (!empty($and)) { $where['AND'] = $and; }
        $where['ORDER'] = ['id' => 'DESC'];
        $where['LIMIT'] = max(1, min(2000, $limit));
        try {
            $rows = $db->select('audit_events',
                ['id', 'org_id', 'actor_user_id', 'event', 'subject_type', 'subject_id', 'meta', 'ip', 'created_at'],
                $where) ?: [];
        } catch (\Throwable $e) { error_log('supplier_activity_query: ' . $e->getMessage()); return []; }

        // Post-filter by stay_id (lives inside meta JSON) when requested.
        if (!empty($f['stay_id'])) {
            $sid = (int) $f['stay_id'];
            $rows = array_values(array_filter($rows, static function ($r) use ($sid) {
                $m = json_decode((string) ($r['meta'] ?? ''), true);
                return is_array($m) && (int) ($m['stay_id'] ?? 0) === $sid;
            }));
        }
        return $rows;
    }
}

if (!function_exists('supplier_activity_event_labels')) {
    /** event-key → friendly label, for the filter dropdown + rows missing a meta label. */
    function supplier_activity_event_labels(): array
    {
        $labels = [];
        foreach (supplier_activity_action_map() as [$rx, $ev, $st, $fr]) {
            if (!isset($labels[$ev])) { $labels[$ev] = $fr; }
        }
        return $labels;
    }
}
