<?php
// ============================================================================
// app/routes/api/supplier/groupsReviewsRoutes.php
// GlobiaStay OS mobile — P2 groups + reviews.
//   GROUPS
//     GET  /stays/{id}/groups                      list group bookings
//     GET  /groups/{gid}                           detail: blocks, members, totals, pickup
//     POST /groups/{gid}/status                    enquiry→confirmed→completed|cancelled
//     POST /groups/members/{mid}/mark-paid         mark a member's booking paid
//     POST /groups/members/{mid}/check-in          check a member in
//     POST /groups/members/{mid}/check-out         check a member out
//   REVIEWS
//     GET  /reviews?status=                        moderation queue (owner-scoped)
//     POST /reviews/{rid}/status                   publish / hide / pending
//     POST /reviews/{rid}/reply                    owner reply
//     GET  /reputation                             NPS + sentiment + dept scorecard
//     POST /reputation/suggest                     AI/template reply suggestion
//
// Thin wrappers over supplier_groups.php + supplier_reviews(_ext).php. Group
// member actions delegate to the SAME folio_checkin/folio_checkout the desk uses
// (member check-out finalises the folio → GL → earning). GROUP CREATE is NOT
// exposed on mobile yet (it is a multi-step, customer-linked desktop flow).
// RBAC: groups=groups, reviews=reviews, reputation=reputation.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_group_resolve')) {
    /** Authenticate, load a group, resolve its stay, enforce groups/{action}.
     *  Returns [$group(array), $stayId(int)] or emits JSON error + exits. */
    function _supplier_api_group_resolve($db, int $groupId, string $action): array
    {
        supplier_api_authenticate($db);
        $group = $db->get('stays_groups',
            ['id', 'stay_id', 'reference', 'name', 'company', 'arrival', 'departure', 'currency', 'status'],
            ['id' => $groupId]);
        if (!$group) { supplier_api_json(['status' => false, 'message' => 'Group not found.'], 404); }
        $stayId = (int) $group['stay_id'];
        if (!supplier_can($db, 'groups', $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'That group is not for one of your properties.'], 403);
        }
        return [$group, $stayId];
    }
}

if (!function_exists('_supplier_api_group_member_resolve')) {
    /** Authenticate, load a member → its group → stay, enforce groups/edit.
     *  Returns [$memberId, $stayId] or emits error. */
    function _supplier_api_group_member_resolve($db, int $memberId): array
    {
        supplier_api_authenticate($db);
        $m = $db->get('stays_group_members', ['id', 'group_id'], ['id' => $memberId]);
        if (!$m) { supplier_api_json(['status' => false, 'message' => 'Group member not found.'], 404); }
        $g = $db->get('stays_groups', ['stay_id'], ['id' => (int) $m['group_id']]);
        $stayId = $g ? (int) $g['stay_id'] : 0;
        if ($stayId <= 0 || !supplier_can($db, 'groups', 'edit', $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for that group.'], 403);
        }
        return [$memberId, $stayId];
    }
}

// ===== GROUPS ================================================================

$router->get('/api/supplier/stays/([0-9]+)/groups', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    supplier_api_authenticate($db);
    if (!supplier_can($db, 'groups', 'view', $stayId)) {
        supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
    }
    // Self-healing cutoff sweep, same as the web list.
    if (function_exists('group_cutoff_sweep')) { try { group_cutoff_sweep($db, $stayId); } catch (\Throwable $e) {} }
    $groups = function_exists('groups_for_property') ? groups_for_property($db, $stayId) : [];
    $out = [];
    foreach ($groups as $g) {
        $gid = (int) $g['id'];
        $totals = function_exists('group_totals') ? group_totals($db, $gid) : ['charges' => 0, 'payments' => 0, 'balance' => 0];
        $pickup = function_exists('group_pickup_summary') ? group_pickup_summary($db, $gid, $stayId) : [];
        $out[] = [
            'id'        => $gid,
            'reference' => (string) ($g['reference'] ?? ''),
            'name'      => (string) ($g['name'] ?? ''),
            'company'   => (string) ($g['company'] ?? ''),
            'arrival'   => (string) ($g['arrival'] ?? ''),
            'departure' => (string) ($g['departure'] ?? ''),
            'currency'  => (string) ($g['currency'] ?? ''),
            'status'    => (string) ($g['status'] ?? ''),
            'balance'   => round((float) ($totals['balance'] ?? 0), 2),
            'members'   => (int) ($pickup['members_total'] ?? 0),
            'held'      => (int) ($pickup['held_total'] ?? 0),
            'pickup_pct'=> round((float) ($pickup['pickup_pct'] ?? 0), 1),
        ];
    }
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'groups' => $out]]);
});

$router->get('/api/supplier/groups/([0-9]+)', function ($gid) use ($SECURE, $db) {
    $gid = (int) $gid;
    [$group, $stayId] = _supplier_api_group_resolve($db, $gid, 'view');
    $totals = function_exists('group_totals') ? group_totals($db, $gid) : ['charges' => 0, 'payments' => 0, 'balance' => 0];
    $pickup = function_exists('group_pickup_summary') ? group_pickup_summary($db, $gid, $stayId) : [];

    // Room names + physical room numbers for display.
    $roomNameById = [];
    foreach ($db->select('stays_rooms', ['id', 'room_name'], ['stay_id' => $stayId]) ?: [] as $rr) {
        $roomNameById[(int) $rr['id']] = (string) ($rr['room_name'] ?? '');
    }
    $roomNoById = [];
    foreach ($db->select('stays_physical_rooms', ['id', 'room_number'], ['stay_id' => $stayId]) ?: [] as $pr) {
        $roomNoById[(int) $pr['id']] = (string) $pr['room_number'];
    }

    $blocks = $db->select('stays_group_blocks',
        ['id', 'room_id', 'option_id', 'date_from', 'date_to', 'qty', 'cutoff_date', 'rate', 'state'],
        ['group_id' => $gid, 'ORDER' => ['id' => 'ASC']]) ?: [];
    $blockOut = []; $members = [];
    foreach ($blocks as $blk) {
        $bid = (int) $blk['id'];
        $blockOut[] = [
            'id'        => $bid,
            'room_name' => $roomNameById[(int) $blk['room_id']] ?? ('Room #' . (int) $blk['room_id']),
            'date_from' => (string) $blk['date_from'],
            'date_to'   => (string) $blk['date_to'],
            'qty'       => (int) $blk['qty'],
            'rate'      => $blk['rate'] === null ? null : round((float) $blk['rate'], 2),
            'state'     => (string) $blk['state'],
        ];
        foreach ($db->select('stays_group_members',
            ['id', 'guest_name', 'email', 'phone', 'physical_room_id', 'invoice_id'],
            ['block_id' => $bid, 'ORDER' => ['id' => 'ASC']]) ?: [] as $m) {
            $inv = (string) ($m['invoice_id'] ?? '');
            $payStatus = ''; $stayState = '';
            if ($inv !== '') {
                $bk = $db->get('bookings', ['payment_status', 'booking_data'], ['invoice_id' => $inv]);
                if ($bk) {
                    $payStatus = (string) ($bk['payment_status'] ?? '');
                    $bd = json_decode((string) ($bk['booking_data'] ?? ''), true);
                    $stayState = is_array($bd) ? (string) ($bd['pms_stay_state'] ?? '') : '';
                }
            }
            $prid = (int) ($m['physical_room_id'] ?? 0);
            $members[] = [
                'id'          => (int) $m['id'],
                'guest_name'  => (string) $m['guest_name'],
                'block_id'    => $bid,
                'room_number' => $prid > 0 ? ($roomNoById[$prid] ?? '') : '',
                'invoice_id'  => $inv,
                'booked'      => $inv !== '',
                'payment_status' => $payStatus,
                'stay_state'  => $stayState,
            ];
        }
    }

    supplier_api_json(['status' => true, 'data' => [
        'id'        => $gid,
        'reference' => (string) ($group['reference'] ?? ''),
        'name'      => (string) ($group['name'] ?? ''),
        'company'   => (string) ($group['company'] ?? ''),
        'arrival'   => (string) ($group['arrival'] ?? ''),
        'departure' => (string) ($group['departure'] ?? ''),
        'currency'  => (string) ($group['currency'] ?? ''),
        'status'    => (string) ($group['status'] ?? ''),
        'totals'    => [
            'charges'  => round((float) ($totals['charges'] ?? 0), 2),
            'payments' => round((float) ($totals['payments'] ?? 0), 2),
            'balance'  => round((float) ($totals['balance'] ?? 0), 2),
        ],
        'pickup'    => [
            'held_total'    => (int) ($pickup['held_total'] ?? 0),
            'members_total' => (int) ($pickup['members_total'] ?? 0),
            'pickup_pct'    => round((float) ($pickup['pickup_pct'] ?? 0), 1),
        ],
        'blocks'    => $blockOut,
        'members'   => $members,
    ]]);
});

$router->post('/api/supplier/groups/([0-9]+)/status', function ($gid) use ($SECURE, $db) {
    $gid = (int) $gid;
    [, $stayId] = _supplier_api_group_resolve($db, $gid, 'edit');
    $in = supplier_api_body();
    $to = strtolower(trim((string) ($in['to'] ?? '')));
    if (!in_array($to, ['enquiry', 'confirmed', 'completed', 'cancelled'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Unknown group status.'], 422);
    }
    $ok = function_exists('group_set_status') && group_set_status($db, $gid, $stayId, $to);
    supplier_api_json(['status' => $ok, 'data' => [
        'group_id' => $gid, 'status' => $to,
        'message'  => $ok ? 'Group marked ' . $to . '.' : 'Could not change the group status.',
    ]], $ok ? 200 : 422);
});

$router->post('/api/supplier/groups/members/([0-9]+)/mark-paid', function ($mid) use ($SECURE, $db) {
    [$memberId, $stayId] = _supplier_api_group_member_resolve($db, (int) $mid);
    $res = function_exists('group_member_mark_paid') ? group_member_mark_paid($db, $memberId, $stayId) : ['ok' => false, 'message' => 'Unavailable.'];
    supplier_api_json(['status' => !empty($res['ok']), 'data' => [
        'member_id' => $memberId, 'already' => !empty($res['already']), 'message' => (string) ($res['message'] ?? ''),
    ]], !empty($res['ok']) ? 200 : 422);
});

$router->post('/api/supplier/groups/members/([0-9]+)/check-in', function ($mid) use ($SECURE, $db) {
    [$memberId, $stayId] = _supplier_api_group_member_resolve($db, (int) $mid);
    $res = function_exists('group_member_checkin') ? group_member_checkin($db, $memberId, $stayId) : ['ok' => false, 'message' => 'Unavailable.'];
    supplier_api_json(['status' => !empty($res['ok']), 'data' => [
        'member_id' => $memberId, 'already' => !empty($res['already']), 'message' => (string) ($res['message'] ?? ''),
    ]], !empty($res['ok']) ? 200 : 422);
});

$router->post('/api/supplier/groups/members/([0-9]+)/check-out', function ($mid) use ($SECURE, $db) {
    [$memberId, $stayId] = _supplier_api_group_member_resolve($db, (int) $mid);
    $res = function_exists('group_member_checkout') ? group_member_checkout($db, $memberId, $stayId) : ['ok' => false, 'message' => 'Unavailable.'];
    supplier_api_json(['status' => !empty($res['ok']), 'data' => [
        'member_id' => $memberId, 'already' => !empty($res['already']), 'message' => (string) ($res['message'] ?? ''),
    ]], !empty($res['ok']) ? 200 : 422);
});

// ===== REVIEWS ===============================================================

$router->get('/api/supplier/reviews', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can($db, 'reviews', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'You do not have access to reviews.'], 403);
    }
    $stayIds = function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $owner) : [];
    $status = (string) ($_GET['status'] ?? '');
    if ($status !== '' && !in_array($status, ['pending', 'published', 'hidden'], true)) { $status = ''; }
    $rows = (function_exists('review_list_for_org') && !empty($stayIds))
        ? review_list_for_org($db, $stayIds, $status) : [];
    $out = array_map(fn($r) => [
        'id'          => (int) ($r['id'] ?? 0),
        'stay_id'     => (int) ($r['stay_id'] ?? 0),
        'invoice_id'  => (string) ($r['invoice_id'] ?? ''),
        'guest_name'  => (string) ($r['guest_name'] ?? ''),
        'rating'      => (int) ($r['rating'] ?? 0),
        'comment'     => (string) ($r['comment'] ?? ''),
        'status'      => (string) ($r['status'] ?? ''),
        'owner_reply' => (string) ($r['owner_reply'] ?? ''),
        'created_at'  => (string) ($r['created_at'] ?? ''),
    ], $rows);
    supplier_api_json(['status' => true, 'data' => ['count' => count($out), 'reviews' => $out]]);
});

if (!function_exists('_supplier_api_review_resolve')) {
    /** Authenticate, load a review → stay, enforce reviews/edit. Returns [$reviewId,$stayId]. */
    function _supplier_api_review_resolve($db, int $reviewId): array
    {
        supplier_api_authenticate($db);
        $r = $db->get('stays_reviews', ['id', 'stay_id'], ['id' => $reviewId]);
        if (!$r) { supplier_api_json(['status' => false, 'message' => 'Review not found.'], 404); }
        $stayId = (int) $r['stay_id'];
        if (!supplier_can($db, 'reviews', 'edit', $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'That review is not for one of your properties.'], 403);
        }
        return [$reviewId, $stayId];
    }
}

$router->post('/api/supplier/reviews/([0-9]+)/status', function ($rid) use ($SECURE, $db) {
    [$reviewId, $stayId] = _supplier_api_review_resolve($db, (int) $rid);
    $in = supplier_api_body();
    $to = strtolower(trim((string) ($in['to'] ?? '')));
    if (!in_array($to, ['published', 'hidden', 'pending'], true)) {
        supplier_api_json(['status' => false, 'message' => 'Status must be published, hidden, or pending.'], 422);
    }
    $ok = function_exists('review_set_status') && review_set_status($db, $reviewId, $stayId, $to);
    supplier_api_json(['status' => $ok, 'data' => [
        'review_id' => $reviewId, 'status' => $to, 'message' => $ok ? 'Review ' . $to . '.' : 'Could not update the review.',
    ]], $ok ? 200 : 422);
});

$router->post('/api/supplier/reviews/([0-9]+)/reply', function ($rid) use ($SECURE, $db) {
    [$reviewId, $stayId] = _supplier_api_review_resolve($db, (int) $rid);
    $in = supplier_api_body();
    $reply = (string) ($in['reply'] ?? '');
    $ok = function_exists('review_set_reply') && review_set_reply($db, $reviewId, $stayId, $reply);
    supplier_api_json(['status' => $ok, 'data' => [
        'review_id' => $reviewId, 'message' => $ok ? ($reply === '' ? 'Reply cleared.' : 'Reply saved.') : 'Could not save the reply.',
    ]], $ok ? 200 : 422);
});

$router->get('/api/supplier/reputation', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can($db, 'reputation', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'You do not have access to reputation.'], 403);
    }
    $stayIds = function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $owner) : [];
    $dash = (function_exists('reputation_dashboard') && !empty($stayIds)) ? reputation_dashboard($db, $stayIds) : [];
    supplier_api_json(['status' => true, 'data' => $dash]);
});

$router->post('/api/supplier/reputation/suggest', function () use ($SECURE, $db) {
    supplier_api_authenticate($db);
    if (!supplier_can($db, 'reputation', 'edit')) {
        supplier_api_json(['status' => false, 'message' => 'Not authorised.'], 403);
    }
    $in = supplier_api_body();
    $rating = (int) ($in['rating'] ?? 0);
    $comment = isset($in['comment']) ? (string) $in['comment'] : null;
    $res = function_exists('review_ai_reply_suggestion')
        ? review_ai_reply_suggestion($db, $rating, $comment, (string) ($in['property_name'] ?? ''))
        : ['text' => '', 'source' => 'template'];
    supplier_api_json(['status' => true, 'data' => [
        'text' => (string) ($res['text'] ?? ''), 'source' => (string) ($res['source'] ?? 'template'),
    ]]);
});
