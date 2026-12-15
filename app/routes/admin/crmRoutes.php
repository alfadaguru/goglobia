<?php
// app/routes/admin/crmRoutes.php
// UNIFIED CARE CRM — Phase A shell. One top-level section that will absorb the
// split GIA + Support menus. This phase ships: the CRM Overview landing, the
// crm_* RBAC namespace (keys + back-compat aliases live in app/lib/admin_rbac.php,
// so existing support_*/gia grants keep working with no re-granting), and
// redirects from the old /admin/support and /admin/gia landing paths into the CRM.
//
// Sub-pages (Inbox, Email, Cases, Contacts…) arrive in Phases B–F; until then the
// Overview links out to the existing (still-live) Support/GIA screens and marks the
// net-new areas "coming". Design-of-record: the CRM spec artifact (§4/§5/§9/§10).
//
// Every handler: ADMIN_AUTH() then a crm_* admin_can gate. GIA controls stay
// Admin-only by policy — no employee role is granted crm_gia.
@$SECURE or die('Access Denied!');

// ================================ CRM HOME / OVERVIEW ========================
$router->get(admin . '/crm', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (function_exists('ensureAdminRbacSchema')) { ensureAdminRbacSchema($db); }

    // Gate: anyone who may see the CRM at all. crm_dashboard aliases to
    // support_dashboard, so every current support role passes unchanged; Admin is
    // all-allow. A role with none of it bounces to the admin dashboard.
    if (!admin_can($db, 'crm_dashboard', 'view')) {
        header('Location: ' . root . admin . '/dashboard');
        exit;
    }

    // What this viewer may reach — drives which Overview tiles render as live vs
    // locked. Mirrors the §4 menu groups. All fail-soft booleans.
    $crm = [
        'can_inbox'     => admin_can($db, 'crm_inbox', 'view'),
        'can_email'     => admin_can($db, 'crm_email', 'view'),
        'can_tickets'   => admin_can($db, 'crm_tickets', 'view'),
        'can_contacts'  => admin_can($db, 'crm_contacts', 'view'),
        'can_cases'     => admin_can($db, 'crm_cases', 'view'),
        'can_campaigns' => admin_can($db, 'crm_campaigns', 'view'),
        'can_team'      => admin_can($db, 'crm_attendance', 'view') || admin_can($db, 'crm_targets', 'view') || admin_can($db, 'crm_shifts', 'view'),
        'can_gia'       => admin_can($db, 'crm_gia', 'view'), // Admin-only in practice
        'can_settings'  => admin_can($db, 'crm_settings', 'edit'),
        // Live counters — fail-soft; a helper error must never blank the page.
        'open_convos'   => null, 'needs_human' => null, 'agents_online' => null, 'open_tickets' => null,
    ];
    try {
        if (function_exists('support_who_online')) { $crm['agents_online'] = count(support_who_online($db)); }
    } catch (\Throwable $e) { error_log('[crm] overview agents_online: ' . $e->getMessage()); }
    try {
        $crm['needs_human'] = (int) $db->count('gia_conversations', ['needs_human' => 1, 'closed' => 0]);
        $crm['open_convos'] = (int) $db->count('gia_conversations', ['closed' => 0]);
    } catch (\Throwable $e) { error_log('[crm] overview convo counts: ' . $e->getMessage()); }
    try {
        $crm['open_tickets'] = (int) $db->count('tickets', ['AND' => ['type' => 'parent', 'status[!]' => 'close']]);
    } catch (\Throwable $e) { error_log('[crm] overview ticket count: ' . $e->getMessage()); }

    $title = 'Care CRM';
    require_once views . "includes/header.php";
    require_once views . "admin/crm/overview.php";
    require_once views . "includes/footer.php";
});

// ================================ OLD-PATH REDIRECTS =========================
// The old GIA + Support landing pages redirect into the CRM so bookmarks and
// in-flight links don't dead-end. The DEEP sub-routes (/support/desk,
// /support/tickets, /gia/channels, …) keep working untouched in Phase A — they are
// only re-homed under the CRM menu in later phases. We redirect only the bare
// landing paths here to avoid stealing a route that still has a live handler.
$router->get(admin . '/crm/support', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Location: ' . root . admin . '/support');
    exit;
});
$router->get(admin . '/crm/gia', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Location: ' . root . admin . '/gia');
    exit;
});

// ================================ UNIFIED INBOX =============================
// One queue over every channel (web/WhatsApp/Telegram/Messenger). Reads
// gia_conversations; each row shows its Case ID (if opened) and handoff state.
// Filters: all | unassigned | mine | needs_human | channel:<x>.
$router->get(admin . '/crm/inbox', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_inbox', 'view')) { header('Location: ' . root . admin . '/crm'); exit; }
    if (function_exists('crm_case_ensure_schema')) { crm_case_ensure_schema($db); }

    $me     = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    $filter = preg_replace('/[^a-z_:]/', '', strtolower((string) ($_GET['filter'] ?? 'all')));
    $where  = ['closed' => 0];
    if ($filter === 'unassigned')      { $where['assigned_staff_id'] = null; }
    elseif ($filter === 'mine')        { $where['assigned_staff_id'] = $me; }
    elseif ($filter === 'needs_human') { $where['needs_human'] = 1; }
    elseif (strpos($filter, 'channel:') === 0) {
        $ch = substr($filter, 8);
        if (in_array($ch, ['web', 'whatsapp', 'telegram', 'messenger', 'email'], true)) { $where['channel'] = $ch; }
    }
    $where['ORDER'] = ['last_at' => 'DESC'];
    $where['LIMIT'] = 100;

    $rows = [];
    try {
        $rows = $db->select('gia_conversations', [
            'id', 'channel', 'channel_user_id', 'last_message', 'last_at',
            'needs_human', 'staff_active', 'assigned_staff_id', 'case_ref', 'user_id',
        ], $where) ?: [];
    } catch (\Throwable $e) { error_log('[crm] inbox list: ' . $e->getMessage()); }

    $crmInbox = [
        'rows' => $rows, 'filter' => $filter, 'me' => $me,
        'can_edit' => admin_can($db, 'crm_inbox', 'edit'),
    ];
    $title = 'CRM Inbox';
    require_once views . "includes/header.php";
    require_once views . "admin/crm/inbox.php";
    require_once views . "includes/footer.php";
});

// ================================ CASE DETAIL ===============================
// A conversation's Case record: header + people-involved trail + a resolve action.
// Opens (idempotently) a case for the conversation if one isn't linked yet, and
// logs the viewing staff as a 'viewed' participant.
$router->get(admin . '/crm/case/([0-9]+)', function ($convId) use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_cases', 'view') && !admin_can($db, 'crm_inbox', 'view')) {
        header('Location: ' . root . admin . '/crm'); exit;
    }
    $convId = (int) $convId;
    $conv = $db->get('gia_conversations', '*', ['id' => $convId]);
    if (!$conv) { header('Location: ' . root . admin . '/crm/inbox'); exit; }

    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    // Ensure a case exists for this conversation (idempotent).
    $case = null;
    if (function_exists('crm_case_open')) {
        $case = crm_case_open($db, [
            'channel'         => (string) ($conv['channel'] ?? 'web'),
            'origin'          => 'chat',
            'conv_id'         => $convId,
            'contact_user_id' => (string) ($conv['user_id'] ?? '') ?: null,
            'subject'         => (string) ($conv['last_message'] ?? '') ?: null,
        ]);
    }
    if ($case && $me !== '' && function_exists('crm_case_participant_add')) {
        crm_case_participant_add($db, $case['case_ref'], $me, 'viewed');
        $case = crm_case_get($db, $case['case_ref']); // refresh trail
    }
    // Transcript (recent).
    $messages = [];
    try {
        $messages = $db->select('gia_messages', ['role', 'text', 'is_staff', 'staff_id', 'created_at'],
            ['conv_id' => $convId, 'ORDER' => ['id' => 'ASC'], 'LIMIT' => 200]) ?: [];
    } catch (\Throwable $e) { error_log('[crm] case transcript: ' . $e->getMessage()); }

    $crmCase = [
        'conv' => $conv, 'case' => $case, 'messages' => $messages, 'me' => $me,
        'can_resolve' => admin_can($db, 'crm_cases', 'edit'),
        'csrf' => class_exists('CSRF') ? CSRF::getToken() : '',
    ];
    $title = 'Case ' . ($case['case_ref'] ?? '');
    require_once views . "includes/header.php";
    require_once views . "admin/crm/case.php";
    require_once views . "includes/footer.php";
});

// POST resolve a case — stamps resolved_by + resolved_at + logs the participant.
$router->post(admin . '/crm/case/resolve', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) {
            echo json_encode(['ok' => false, 'message' => 'Session expired. Refresh and retry.']); return;
        }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_cases', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }
    $ref  = preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) ($_POST['case_ref'] ?? '')));
    $note = trim((string) ($_POST['note'] ?? ''));
    $me   = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if ($ref === '' || $me === '' || !function_exists('crm_case_resolve')) { echo json_encode(['ok' => false, 'message' => 'Missing case.']); return; }
    $ok = crm_case_resolve($db, $ref, $me, $note);
    echo json_encode(['ok' => $ok, 'message' => $ok ? 'Case resolved.' : 'Could not resolve.']);
});
