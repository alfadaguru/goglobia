<?php
// ============================================================================
// app/routes/api/supplier/guestServiceRoutes.php
// GlobiaStay OS mobile — P3 guest experience: service tickets, guests CRM, comms.
//   SERVICE TICKETS
//     GET  /stays/{id}/tickets?status=            list
//     POST /stays/{id}/tickets                    add
//     POST /stays/{id}/tickets/{tid}/update       status/assignee/resolution
//     POST /stays/{id}/tickets/{tid}/respond      stamp first response (SLA)
//     POST /stays/{id}/tickets/{tid}/escalate     bump escalation
//     POST /stays/{id}/tickets/{tid}/recovery     service recovery (credit→folio)
//   GUESTS CRM (org-scoped)
//     GET  /guests?q=                             list/search
//     GET  /guests/{id}                           profile + stay history
//     POST /guests/{id}/note                      vip / note / tags
//   GUEST COMMS
//     GET  /stays/{id}/comms/templates            list templates
//     POST /stays/{id}/comms/templates            add
//     POST /stays/{id}/comms/templates/{tid}/delete
//     POST /stays/{id}/comms/send                 send a message (real dispatch)
//
// Thin wrappers over supplier_guestservice / supplier_service_ext /
// supplier_guests / supplier_comms_ext. The ONE money path here —
// svc_recovery_add (kind=credit posts a credit_note to the folio) — was verified
// by hand: amount clamped 0..100000 server-side, posts only to an own-inventory
// OPEN folio, else just records. RBAC: tickets+comms = guestservice,
// guests = guests (org-wide).
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_gs_stay_guard')) {
    function _supplier_api_gs_stay_guard($db, int $stayId, string $action): void
    {
        supplier_api_authenticate($db);
        if ($stayId <= 0 || !supplier_can($db, 'guestservice', $action, $stayId)) {
            supplier_api_json(['status' => false, 'message' => 'Not authorised for that property.'], 403);
        }
    }
}

if (!function_exists('_supplier_api_owned_stay_ids')) {
    /** The owned stay ids for the authenticated owner (for org-wide lists). */
    function _supplier_api_owned_stay_ids($db, array $auth): array
    {
        $owner = (string) ($auth['ctx']['owner'] ?? '');
        return function_exists('supplier_owned_stay_ids') ? supplier_owned_stay_ids($db, $owner) : [];
    }
}

// ===== SERVICE TICKETS =======================================================

$router->get('/api/supplier/stays/([0-9]+)/tickets', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_gs_stay_guard($db, $stayId, 'view');
    $status = (string) ($_GET['status'] ?? '');
    if ($status !== '' && !preg_match('/^[a-z_]+$/', $status)) { $status = ''; }
    $rows = function_exists('ticket_list') ? ticket_list($db, [$stayId], $status) : [];
    $out = array_map(fn($t) => [
        'id'          => (int) ($t['id'] ?? 0),
        'subject'     => (string) ($t['subject'] ?? ''),
        'guest_name'  => (string) ($t['guest_name'] ?? ''),
        'invoice_id'  => (string) ($t['invoice_id'] ?? ''),
        'category'    => (string) ($t['category'] ?? ''),
        'priority'    => (string) ($t['priority'] ?? ''),
        'status'      => (string) ($t['status'] ?? ''),
        'detail'      => (string) ($t['detail'] ?? ''),
        'assigned_to' => (string) ($t['assigned_to'] ?? ''),
        'resolution'  => (string) ($t['resolution'] ?? ''),
        'created_at'  => (string) ($t['created_at'] ?? ''),
    ], $rows);
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'tickets' => $out]]);
});

$router->post('/api/supplier/stays/([0-9]+)/tickets', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_gs_stay_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    if (trim((string) ($in['subject'] ?? '')) === '') {
        supplier_api_json(['status' => false, 'message' => 'A subject is required.'], 422);
    }
    $id = function_exists('ticket_add') ? ticket_add($db, $stayId, [
        'subject'    => (string) ($in['subject'] ?? ''),
        'category'   => (string) ($in['category'] ?? 'request'),
        'priority'   => (string) ($in['priority'] ?? 'normal'),
        'guest_name' => (string) ($in['guest_name'] ?? ''),
        'invoice_id' => (string) ($in['invoice_id'] ?? ''),
        'detail'     => (string) ($in['detail'] ?? ''),
    ]) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not create the ticket.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Ticket created.']]);
});

$router->post('/api/supplier/stays/([0-9]+)/tickets/([0-9]+)/update', function ($stayId, $tid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $tid = (int) $tid;
    _supplier_api_gs_stay_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    $d = [];
    foreach (['status', 'assigned_to', 'resolution'] as $k) { if (isset($in[$k])) { $d[$k] = (string) $in[$k]; } }
    $ok = function_exists('ticket_update') && ticket_update($db, $tid, $stayId, $d);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $tid, 'message' => $ok ? 'Ticket updated.' : 'Could not update the ticket.']], $ok ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/tickets/([0-9]+)/respond', function ($stayId, $tid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $tid = (int) $tid;
    _supplier_api_gs_stay_guard($db, $stayId, 'edit');
    $ok = function_exists('svc_first_response') && svc_first_response($db, $tid, $stayId);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $tid, 'message' => $ok ? 'First response logged.' : 'Could not log a response.']], $ok ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/tickets/([0-9]+)/escalate', function ($stayId, $tid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $tid = (int) $tid;
    _supplier_api_gs_stay_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    $ok = function_exists('svc_escalate') && svc_escalate($db, $tid, $stayId, (string) ($in['reason'] ?? ''));
    supplier_api_json(['status' => $ok, 'data' => ['id' => $tid, 'message' => $ok ? 'Escalated.' : 'Could not escalate.']], $ok ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/tickets/([0-9]+)/recovery', function ($stayId, $tid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $tid = (int) $tid;
    _supplier_api_gs_stay_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    $kind = (string) ($in['kind'] ?? 'goodwill');
    if (function_exists('svc_recovery_kinds') && !isset(svc_recovery_kinds()[$kind])) { $kind = 'goodwill'; }
    $rid = function_exists('svc_recovery_add') ? svc_recovery_add($db, $tid, $stayId, [
        'kind'   => $kind,
        'amount' => round((float) ($in['amount'] ?? 0), 2),
        'note'   => (string) ($in['note'] ?? ''),
    ]) : 0;
    if ($rid <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not record the recovery.'], 422); }
    supplier_api_json(['status' => true, 'data' => [
        'id' => $rid, 'kind' => $kind,
        'message' => $kind === 'credit' ? 'Recovery recorded — credit posted to the folio if the guest is in-house.' : 'Recovery recorded.',
    ]]);
});

// ===== GUESTS CRM (org-scoped) ==============================================

$router->get('/api/supplier/guests', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can_orgwide($db, 'guests', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'You do not have access to guests.'], 403);
    }
    $org = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
    $q = trim((string) ($_GET['q'] ?? ''));
    // One-time idempotent backfill so the book reflects existing bookings.
    if ($org > 0 && function_exists('guests_backfill_from_bookings')) {
        try { guests_backfill_from_bookings($db, $org, _supplier_api_owned_stay_ids($db, $auth)); } catch (\Throwable $e) {}
    }
    $rows = ($org > 0 && function_exists('guests_stored_list')) ? guests_stored_list($db, $org, ['q' => $q, 'limit' => 200]) : [];
    $out = array_map(fn($g) => [
        'id'          => (int) ($g['id'] ?? 0),
        'name'        => (string) ($g['display_name'] ?? ''),
        'phone'       => (string) ($g['phone'] ?? ''),
        'email'       => (string) ($g['email'] ?? ''),
        'nationality' => (string) ($g['nationality'] ?? ''),
        'stays'       => (int) ($g['stays'] ?? 0),
        'last_seen'   => (string) ($g['last_seen'] ?? ''),
    ], $rows);
    supplier_api_json(['status' => true, 'data' => ['count' => count($out), 'guests' => $out]]);
});

$router->get('/api/supplier/guests/([0-9]+)', function ($gid) use ($SECURE, $db) {
    $gid = (int) $gid;
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can_orgwide($db, 'guests', 'view')) {
        supplier_api_json(['status' => false, 'message' => 'Not authorised.'], 403);
    }
    $org = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
    $g = $org > 0 ? $db->get('stays_guests', ['id', 'display_name', 'phone', 'email', 'nationality', 'id_doc'], ['id' => $gid, 'org_id' => $org]) : null;
    if (!$g) { supplier_api_json(['status' => false, 'message' => 'Guest not found.'], 404); }
    $stayIds = _supplier_api_owned_stay_ids($db, $auth);
    $email = (string) ($g['email'] ?? '');
    $history = ($email !== '' && function_exists('guest_history')) ? guest_history($db, $stayIds, $email) : ['profile' => [], 'stays' => []];
    $stays = array_map(fn($s) => [
        'invoice_id' => (string) ($s['invoice_id'] ?? ''),
        'checkin'    => (string) ($s['checkin'] ?? ($s['_checkin'] ?? '')),
        'checkout'   => (string) ($s['checkout'] ?? ($s['_checkout'] ?? '')),
        'revenue'    => round((float) ($s['revenue'] ?? ($s['price_markup'] ?? 0)), 2),
        'status'     => (string) ($s['status'] ?? ($s['booking_status'] ?? '')),
    ], ($history['stays'] ?? []));
    $profile = (array) ($history['profile'] ?? []);
    supplier_api_json(['status' => true, 'data' => [
        'id'    => $gid,
        'name'  => (string) ($g['display_name'] ?? ''),
        'phone' => (string) ($g['phone'] ?? ''),
        'email' => $email,
        'nationality' => (string) ($g['nationality'] ?? ''),
        'vip'   => !empty($profile['vip']),
        'note'  => (string) ($profile['note'] ?? ''),
        'tags'  => (string) ($profile['tags'] ?? ''),
        'total_spent' => round((float) ($profile['total_spent'] ?? 0), 2),
        'stays' => $stays,
    ]]);
});

$router->post('/api/supplier/guests/([0-9]+)/note', function ($gid) use ($SECURE, $db) {
    $gid = (int) $gid;
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (!supplier_can_orgwide($db, 'guests', 'edit')) {
        supplier_api_json(['status' => false, 'message' => 'Not authorised.'], 403);
    }
    $org = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
    $g = $org > 0 ? $db->get('stays_guests', ['id', 'email'], ['id' => $gid, 'org_id' => $org]) : null;
    if (!$g) { supplier_api_json(['status' => false, 'message' => 'Guest not found.'], 404); }
    $email = (string) ($g['email'] ?? '');
    if ($email === '') { supplier_api_json(['status' => false, 'message' => 'This guest has no email on file — a profile note is keyed by email.'], 422); }
    $in = supplier_api_body();
    $ok = function_exists('guest_profile_save') && guest_profile_save($db, $org, $email, [
        'vip'  => !empty($in['vip']),
        'note' => (string) ($in['note'] ?? ''),
        'tags' => (string) ($in['tags'] ?? ''),
    ]);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $gid, 'message' => $ok ? 'Guest profile saved.' : 'Could not save the profile.']], $ok ? 200 : 422);
});

// ===== GUEST COMMS ===========================================================

$router->get('/api/supplier/stays/([0-9]+)/comms/templates', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_gs_stay_guard($db, $stayId, 'view');
    $rows = function_exists('msgtpl_list') ? msgtpl_list($db, [$stayId]) : [];
    $out = array_map(fn($t) => [
        'id'      => (int) ($t['id'] ?? 0),
        'name'    => (string) ($t['name'] ?? ''),
        'channel' => (string) ($t['channel'] ?? ''),
        'subject' => (string) ($t['subject'] ?? ''),
        'body'    => (string) ($t['body'] ?? ''),
        'active'  => (int) ($t['active'] ?? 0) === 1,
    ], $rows);
    // Which channels can actually dispatch (provider configured).
    $channels = [];
    foreach (['email', 'sms', 'whatsapp'] as $ch) {
        $channels[$ch] = function_exists('guestmsg_channel_ready') ? (bool) guestmsg_channel_ready($db, $ch) : false;
    }
    supplier_api_json(['status' => true, 'data' => ['stay_id' => $stayId, 'templates' => $out, 'channels_ready' => $channels]]);
});

$router->post('/api/supplier/stays/([0-9]+)/comms/templates', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_gs_stay_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    if (trim((string) ($in['name'] ?? '')) === '' || trim((string) ($in['body'] ?? '')) === '') {
        supplier_api_json(['status' => false, 'message' => 'A name and a message body are required.'], 422);
    }
    $id = function_exists('msgtpl_add') ? msgtpl_add($db, $stayId, [
        'name'    => (string) ($in['name'] ?? ''),
        'channel' => (string) ($in['channel'] ?? 'any'),
        'subject' => (string) ($in['subject'] ?? ''),
        'body'    => (string) ($in['body'] ?? ''),
        'active'  => true,
    ]) : 0;
    if ($id <= 0) { supplier_api_json(['status' => false, 'message' => 'Could not add the template.'], 422); }
    supplier_api_json(['status' => true, 'data' => ['id' => $id, 'message' => 'Template added.']]);
});

$router->post('/api/supplier/stays/([0-9]+)/comms/templates/([0-9]+)/delete', function ($stayId, $tid) use ($SECURE, $db) {
    $stayId = (int) $stayId; $tid = (int) $tid;
    _supplier_api_gs_stay_guard($db, $stayId, 'edit');
    $ok = function_exists('msgtpl_delete') && msgtpl_delete($db, $tid, $stayId);
    supplier_api_json(['status' => $ok, 'data' => ['id' => $tid, 'message' => $ok ? 'Template removed.' : 'Could not remove the template.']], $ok ? 200 : 422);
});

$router->post('/api/supplier/stays/([0-9]+)/comms/send', function ($stayId) use ($SECURE, $db) {
    $stayId = (int) $stayId;
    _supplier_api_gs_stay_guard($db, $stayId, 'edit');
    $in = supplier_api_body();
    $channel = strtolower(trim((string) ($in['channel'] ?? 'email')));
    if (!in_array($channel, ['email', 'sms', 'whatsapp', 'note', 'phone'], true)) { $channel = 'email'; }
    $body = trim((string) ($in['body'] ?? ''));
    if ($body === '') { supplier_api_json(['status' => false, 'message' => 'The message body is empty.'], 422); }
    $res = function_exists('guestmsg_send') ? guestmsg_send($db, $stayId, [
        'channel'     => $channel,
        'guest_email' => (string) ($in['guest_email'] ?? ''),
        'guest_phone' => (string) ($in['guest_phone'] ?? ''),
        'guest_name'  => (string) ($in['guest_name'] ?? ''),
        'subject'     => (string) ($in['subject'] ?? ''),
        'body'        => $body,
    ]) : ['message_id' => 0, 'delivery' => 'failed'];
    $delivered = (string) ($res['delivery'] ?? 'failed');
    supplier_api_json(['status' => $delivered !== 'failed', 'data' => [
        'message_id' => (int) ($res['message_id'] ?? 0),
        'delivery'   => $delivered,
        'message'    => 'Message ' . $delivered . '.',
    ]], $delivered !== 'failed' ? 200 : 422);
});
