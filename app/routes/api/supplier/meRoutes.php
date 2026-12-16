<?php
// ============================================================================
// app/routes/api/supplier/meRoutes.php
// GlobiaStay OS mobile — identity + properties (Phase 1).
//   GET /api/supplier/me          — who am I, role, status, permission map
//   GET /api/supplier/properties  — the hotels this login may act on
//   GET /api/supplier/analytics   — Owner 360°: earnings + today across all stays
//
// Both are JWT-authenticated and reuse the EXISTING supplier context + ownership
// helpers — the property list is strictly scoped to what the web would show.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

// ---- GET /api/supplier/me --------------------------------------------------
$router->get('/api/supplier/me', function () use ($SECURE, $db) {
    $auth = supplier_api_authenticate($db);      // 401/403s itself on failure
    $ctx  = $auth['ctx'];
    $u    = $auth['user'];

    $ownerActive = !array_key_exists('owner_active', $ctx) || $ctx['owner_active'] !== false;

    supplier_api_json([
        'status' => true,
        'data'   => [
            'user_id'     => (string) $u['user_id'],
            'first_name'  => (string) ($u['first_name'] ?? ''),
            'last_name'   => (string) ($u['last_name'] ?? ''),
            'email'       => (string) ($u['email'] ?? ''),
            'account_status' => (string) ($u['status'] ?? ''),
            'is_owner'    => (bool) ($ctx['is_owner'] ?? false),
            'is_staff'    => empty($ctx['is_owner']),
            'owner_id'    => (string) ($ctx['owner'] ?? ''),
            'owner_active' => (bool) $ownerActive,
            'can_write'   => (bool) $ownerActive,   // pending owners are read-only
            'permissions' => supplier_api_permissions($db),
        ],
    ]);
});

// ---- GET /api/supplier/properties ------------------------------------------
$router->get('/api/supplier/properties', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $ctx   = $auth['ctx'];
    $owner = (string) $ctx['owner'];

    // Scope to the hotels this login can act on — the SAME helper the web uses
    // (owner → all their stays; a 'selected'-scope staffer → only whitelisted).
    $ids = function_exists('supplier_owned_stay_ids')
        ? supplier_owned_stay_ids($db, $owner)
        : array_map(fn($r) => (int) $r['id'], $db->select('stays', ['id'], ['user_id' => $owner]) ?: []);

    $properties = [];
    if (!empty($ids)) {
        $rows = $db->select('stays',
            ['id', 'name', 'location', 'address', 'stars', 'status', 'listing_status', 'img', 'logo', 'currency', 'accommodation_type'],
            ['id' => $ids, 'ORDER' => ['id' => 'DESC']]) ?: [];

        foreach ($rows as $r) {
            $ls   = (string) ($r['listing_status'] ?? 'draft');
            $live = ($ls === 'approved' && (int) ($r['status'] ?? 0) === 1);

            // stays.img is a gallery JSON ([{url, thumb, default}, …]) — resolve the
            // default (or first) to a clean absolute URL the app can show directly.
            $image = '';
            $raw = (string) ($r['img'] ?? '');
            if ($raw !== '') {
                $gallery = json_decode($raw, true);
                if (is_array($gallery) && $gallery) {
                    $pick = null;
                    foreach ($gallery as $g) { if (!empty($g['default'])) { $pick = $g; break; } }
                    if ($pick === null) { $pick = $gallery[0]; }
                    $image = (string) ($pick['url'] ?? '');
                } else {
                    $image = $raw; // legacy plain-string path
                }
            }
            $abs = function (string $p): string {
                if ($p === '' || preg_match('#^https?://#i', $p)) { return $p; }
                return rtrim((string) root, '/') . '/' . ltrim($p, '/');
            };

            $properties[] = [
                'id'            => (int) $r['id'],
                'name'          => (string) ($r['name'] ?? ''),
                'location'      => (string) ($r['location'] ?? ''),
                'address'       => (string) ($r['address'] ?? ''),
                'stars'         => (int) ($r['stars'] ?? 0),
                'type'          => (string) ($r['accommodation_type'] ?? ''),
                'currency'      => (string) ($r['currency'] ?? ''),
                'image'         => $abs($image),
                'logo'          => $abs((string) ($r['logo'] ?? '')),
                'listing_status'=> $ls,
                'is_live'       => $live,
            ];
        }
    }

    // Approved stays quota so the app can show "x of y properties" + add-eligibility.
    $quota = function_exists('supplier_service_quota')
        ? supplier_service_quota($db, $owner, 'stays')
        : ['max' => null, 'used' => count($properties), 'approved' => false];

    supplier_api_json([
        'status' => true,
        'data'   => [
            'properties' => $properties,
            'count'      => count($properties),
            'quota'      => [
                'approved' => (bool) ($quota['approved'] ?? false),
                'max'      => $quota['max'],
                'used'     => (int) ($quota['used'] ?? count($properties)),
            ],
        ],
    ]);
});

// ---- GET /api/supplier/analytics (Owner 360°) ------------------------------
// A portfolio view: earnings by currency (pending/available/paid) + today's
// arrivals/departures/in-house + occupancy, aggregated across ALL owned stays.
// Thin wrapper over supplier_earning_summary() + the same front-desk helpers
// the overview uses. Owner-scoped; a 'selected' staffer sees only their stays.
$router->get('/api/supplier/analytics', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can($db, 'reservations', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'You do not have access to analytics.'], 403);
    }

    $stayIds = function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $owner) : [];
    $date    = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date'] ?? ''))
        ? (string) $_GET['date'] : date('Y-m-d');

    // Earnings by currency (net; excludes voided). Keyed string→{pending,available,paid,count}.
    $earnings = function_exists('supplier_earning_summary') ? supplier_earning_summary($db, $owner) : [];
    $earnList = [];
    foreach ($earnings as $cur => $v) {
        $earnList[] = [
            'currency'  => (string) $cur,
            'pending'   => round((float) ($v['pending'] ?? 0), 2),
            'available' => round((float) ($v['available'] ?? 0), 2),
            'paid'      => round((float) ($v['paid'] ?? 0), 2),
            'count'     => (int) ($v['count'] ?? 0),
        ];
    }

    // Today, across the whole portfolio: one fetch, bucketed, then occupancy.
    $reservations = function_exists('supplier_fetch_reservations')
        ? supplier_fetch_reservations($db, $stayIds, ['stay_id' => 0], 2000) : [];
    $buckets = function_exists('resv_dashboard_buckets') ? resv_dashboard_buckets($reservations, $date) : [];
    $roomStatus = function_exists('fd_room_status') ? fd_room_status($db, $stayIds) : [];
    $occ = function_exists('fd_occupancy') ? fd_occupancy($buckets, $roomStatus) : [];

    supplier_api_json([
        'status' => true,
        'data'   => [
            'date'        => $date,
            'properties'  => count($stayIds),
            'earnings'    => $earnList,
            'today'       => [
                'arrivals'      => (int) ($buckets['arrivals_n'] ?? 0),
                'departures'    => (int) ($buckets['departures_n'] ?? 0),
                'in_house'      => (int) ($buckets['in_house_n'] ?? 0),
                'held'          => (int) ($buckets['held_n'] ?? 0),
                'occupancy_pct' => (int) ($occ['pct'] ?? 0),
                'sellable'      => (int) ($occ['sellable'] ?? 0),
                'available'     => (int) ($occ['available'] ?? 0),
            ],
        ],
    ]);
});
