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
    $footer = false; // CRM is a staff tool — no public marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/overview.php";
    require_once views . "includes/footer.php";
});

// ================================ REPORTS / ANALYTICS =======================
// Read-only dashboard over data the CRM already captures (cases/participants/
// tickets). Gated crm_dashboard.view (aliases to support_dashboard — the whole
// care team + admin). Window via ?from=YYYY-MM-DD&to=YYYY-MM-DD (default 30d).
$router->get(admin . '/crm/reports', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_dashboard', 'view')) { header('Location: ' . root . admin . '/crm'); exit; }
    [$fromSql, $toSql, $fromD, $toD] = crm_reports_window($_GET['from'] ?? null, $_GET['to'] ?? null);
    $rep = [
        'from' => $fromD, 'to' => $toD,
        'summary'    => function_exists('crm_reports_summary')    ? crm_reports_summary($db, $fromSql, $toSql)    : [],
        'by_channel' => function_exists('crm_reports_by_channel') ? crm_reports_by_channel($db, $fromSql, $toSql) : [],
        'by_agent'   => function_exists('crm_reports_by_agent')   ? crm_reports_by_agent($db, $fromSql, $toSql)   : [],
        'trend'      => function_exists('crm_reports_trend')      ? crm_reports_trend($db, $fromSql, $toSql, $fromD, $toD) : [],
        'status_mix' => function_exists('crm_reports_status_mix') ? crm_reports_status_mix($db) : [],
        'csat'       => function_exists('crm_csat_summary')       ? crm_csat_summary($db, $fromSql, $toSql) : [],
    ];
    $title = 'CRM Reports';
    $footer = false; // CRM is a staff tool — no public marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/reports.php";
    require_once views . "includes/footer.php";
});

// ================================ KNOWLEDGE BASE (admin) ====================
$router->get(admin . '/crm/kb', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_dashboard', 'view')) { header('Location: ' . root . admin . '/crm'); exit; }
    $q = trim((string) ($_GET['q'] ?? ''));
    $crmKb = [
        'articles' => function_exists('crm_kb_list') ? crm_kb_list($db, false, $q, 200) : [], // admin sees drafts too
        'q' => $q, 'can_edit' => admin_can($db, 'crm_settings', 'edit'),
        'edit' => null, 'csrf' => class_exists('CSRF') ? CSRF::getToken() : '',
    ];
    if (!empty($_GET['edit'])) { $crmKb['edit'] = function_exists('crm_kb_get') ? crm_kb_get($db, (string) $_GET['edit'], false) : null; }
    $title = 'Knowledge base';
    $footer = false; // CRM is a staff tool — no public marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/kb.php";
    require_once views . "includes/footer.php";
});
$router->post(admin . '/crm/kb/save', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_settings', 'edit')) { http_response_code(403); die('Access Denied!'); }
    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    $id = function_exists('crm_kb_save') ? crm_kb_save($db, (int) ($_POST['id'] ?? 0), (string) ($_POST['title'] ?? ''), (string) ($_POST['body'] ?? ''), (string) ($_POST['category'] ?? ''), !empty($_POST['published']), $me) : 0;
    $_SESSION['message'] = ['type' => $id ? 'success' : 'error', 'text' => $id ? 'Article saved.' : 'Title and body are required.'];
    header('Location: ' . root . admin . '/crm/kb'); exit;
});
$router->post(admin . '/crm/kb/delete', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_settings', 'edit')) { http_response_code(403); die('Access Denied!'); }
    if (function_exists('crm_kb_delete')) { crm_kb_delete($db, (int) ($_POST['id'] ?? 0)); }
    header('Location: ' . root . admin . '/crm/kb'); exit;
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

    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    // The REAL care queue: open tickets + inbound emails + genuine chat hand-offs,
    // each resolved to a named customer + booking + a tracked Case ID. The old
    // inbox listed raw gia_conversations (bot log) — replaced by crm_queue_items.
    $allowed = ['all', 'tickets', 'emails', 'chats', 'unassigned', 'mine', 'breaching'];
    $reqFilter = (string) ($_GET['filter'] ?? 'all');
    $filter  = in_array($reqFilter, $allowed, true) ? $reqFilter : 'all';

    // ONE conversation per customer-contact (groups a WhatsApp number's many
    // messages into a single thread, rolls up tickets/emails/chats of one person).
    $convos = function_exists('crm_queue_conversations') ? crm_queue_conversations($db, $filter, $me, 200) : [];
    $counts = function_exists('crm_queue_counts') ? crm_queue_counts($db) : ['tickets' => 0, 'emails' => 0, 'chats' => 0, 'breaching' => 0];

    // Tags per conversation — keyed on each group's primary case_ref.
    $rowTags = [];
    foreach ($convos as $g) {
        $cr = (string) ($g['primary_case'] ?? '');
        if ($cr !== '' && function_exists('crm_case_tags')) { $rowTags[$cr] = crm_case_tags($db, $cr); }
    }
    $crmInbox = [
        'convos' => $convos, 'counts' => $counts, 'filter' => $filter, 'me' => $me,
        'can_edit' => admin_can($db, 'crm_inbox', 'edit'),
        'can_email' => admin_can($db, 'crm_email', 'edit'),
        'row_tags' => $rowTags,
        'saved_views' => function_exists('crm_views_for') ? crm_views_for($db, $me) : [],
        'csrf' => class_exists('CSRF') ? CSRF::getToken() : '',
    ];
    $title = 'Care Inbox';
    $footer = false; // CRM is a staff tool — no public marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/inbox.php";
    require_once views . "includes/footer.php";
});

// ================================ CASES LIST ================================
// The unified tracking screen: every conversation (any channel) as a Case, with
// customer, channel, owner, status and response/resolution timing — "who handled
// what, who solved it and when". Previously /admin/crm/cases was a 404.
$router->get(admin . '/crm/cases', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_cases', 'view') && !admin_can($db, 'crm_inbox', 'view')) { header('Location: ' . root . admin . '/crm'); exit; }
    if (function_exists('crm_case_ensure_schema')) { crm_case_ensure_schema($db); }
    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    $allowed = ['all', 'open', 'pending', 'resolved', 'closed', 'unassigned', 'mine'];
    $reqFilter = (string) ($_GET['filter'] ?? 'all');
    $filter  = in_array($reqFilter, $allowed, true) ? $reqFilter : 'all';
    $q = trim((string) ($_GET['q'] ?? ''));
    $crmCases = [
        'cases'  => function_exists('crm_cases_list') ? crm_cases_list($db, $filter, $me, $q, 300) : [],
        'counts' => function_exists('crm_cases_counts') ? crm_cases_counts($db) : [],
        'filter' => $filter, 'q' => $q, 'me' => $me,
        'can_merge' => admin_can($db, 'crm_cases', 'edit'),
        'csrf' => class_exists('CSRF') ? CSRF::getToken() : '',
    ];
    $title = 'Cases';
    $footer = false; // CRM is a staff tool — no public marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/cases.php";
    require_once views . "includes/footer.php";
});

// POST merge cases — fold loser cases into a survivor (one conversation). JSON.
// crm_cases.edit + CSRF. Combines email + ticket + chat for the same issue, or a
// WhatsApp number split across several cases, into one tracked thread.
$router->post(admin . '/crm/cases/merge', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Session expired. Refresh and retry.']); return; }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_cases', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }
    $survivor = preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) ($_POST['survivor'] ?? '')));
    $losersRaw = $_POST['losers'] ?? '';
    $losers = is_array($losersRaw) ? $losersRaw : array_filter(array_map('trim', explode(',', (string) $losersRaw)));
    $losers = array_map(fn($r) => preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) $r)), $losers);
    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if ($survivor === '' || empty($losers) || !function_exists('crm_cases_merge')) { echo json_encode(['ok' => false, 'message' => 'Pick a survivor case + at least one to merge in.']); return; }
    $res = crm_cases_merge($db, $survivor, $losers, $me);
    echo json_encode(['ok' => !empty($res['ok']), 'merged' => $res['merged'] ?? 0, 'survivor' => $survivor,
        'message' => !empty($res['ok']) ? ($res['merged'] . ' case(s) merged into ' . $survivor) : ('Could not merge' . (!empty($res['reason']) ? ' — ' . $res['reason'] : '') . '.')]);
});

// ---- Saved inbox views (per agent) ----
$router->post(admin . '/crm/inbox/view/save', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_inbox', 'view')) { http_response_code(403); die('Access Denied!'); }
    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    $ok = function_exists('crm_view_save') && crm_view_save($db, $me, (string) ($_POST['name'] ?? ''), (string) ($_POST['filter'] ?? ''));
    $_SESSION['message'] = ['type' => $ok ? 'success' : 'error', 'text' => $ok ? 'View saved.' : 'Could not save view (name + a valid filter required).'];
    header('Location: ' . root . admin . '/crm/inbox' . (!empty($_POST['filter']) ? '?filter=' . urlencode((string) $_POST['filter']) : '')); exit;
});
$router->post(admin . '/crm/inbox/view/delete', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_inbox', 'view')) { http_response_code(403); die('Access Denied!'); }
    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if (function_exists('crm_view_delete')) { crm_view_delete($db, (int) ($_POST['id'] ?? 0), $me); }
    header('Location: ' . root . admin . '/crm/inbox'); exit;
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

    // Email thread for this case (if any) + whether the viewer may reply by email.
    $emails = [];
    $replyTo = '';
    $draft = ['subject' => '', 'body' => ''];
    if ($case && !empty($case['case_ref'])) {
        try {
            // Exclude drafts from the displayed thread (direction in/out only).
            $emails = $db->select('crm_email_messages', ['direction', 'from_email', 'to_email', 'subject', 'body_text', 'staff_id', 'sent_at', 'created_at'],
                ['AND' => ['case_ref' => $case['case_ref'], 'direction' => ['in', 'out']], 'ORDER' => ['id' => 'ASC'], 'LIMIT' => 100]) ?: [];
            $lastIn = $db->get('crm_email_messages', ['from_email'], ['AND' => ['case_ref' => $case['case_ref'], 'direction' => 'in'], 'ORDER' => ['id' => 'DESC']]);
            if ($lastIn) { $replyTo = (string) $lastIn['from_email']; }
            // This staff's saved draft for the case, if any.
            $dr = $db->get('crm_email_messages', ['subject', 'body_text'], ['AND' => ['case_ref' => $case['case_ref'], 'direction' => 'draft', 'staff_id' => $me]]);
            if ($dr) { $draft = ['subject' => (string) ($dr['subject'] ?? ''), 'body' => (string) ($dr['body_text'] ?? '')]; }
        } catch (\Throwable $e) { error_log('[crm] case emails: ' . $e->getMessage()); }
    }
    // Chat workspace: a real conversation (web/WhatsApp/Telegram/Messenger GIA
    // chat) can be answered + taken over RIGHT HERE via the existing Live Desk
    // engine — so a support agent never has to leave the inbox. Gated support_desk.edit.
    $isChat = !empty($conv['id']) && in_array((string) ($conv['channel'] ?? ''), ['web', 'whatsapp', 'telegram', 'messenger'], true);
    $canChat = $isChat && admin_can($db, 'support_desk', 'edit');
    $staffActive = !empty($conv['staff_active']);

    // Who are they? Resolve the contact to a REAL registered user (by email or the
    // chat's phone/handle) and load their bookings — so the agent instantly sees who
    // they're talking to + their full history, even from a WhatsApp-only chat.
    $contactEmail = (string) ($case['contact_email'] ?? '');
    $contactPhone = (string) ($case['contact_phone'] ?? ($conv['channel'] === 'whatsapp' ? ($conv['channel_user_id'] ?? '') : ''));
    $linkedUser = function_exists('crm_user_resolve') ? crm_user_resolve($db, $contactEmail, $contactPhone) : [];
    $userBookings = function_exists('crm_user_bookings') ? crm_user_bookings($db, $linkedUser['user_id'] ?? '', $contactEmail, $contactPhone, 25) : ['items' => [], 'count' => 0];

    $crmCase = [
        'conv' => $conv, 'case' => $case, 'messages' => $messages, 'me' => $me,
        'emails' => $emails, 'reply_to' => $replyTo, 'draft' => $draft,
        'linked_user' => $linkedUser, 'user_bookings' => $userBookings,
        'can_resolve' => admin_can($db, 'crm_cases', 'edit'),
        'can_edit' => admin_can($db, 'crm_cases', 'edit'),
        'can_email' => admin_can($db, 'crm_email', 'edit'),
        'can_chat' => $canChat, 'is_chat' => $isChat, 'staff_active' => $staffActive,
        'staff' => (admin_can($db, 'crm_cases', 'edit') && function_exists('crm_staff_list')) ? crm_staff_list($db) : [],
        'macros' => (admin_can($db, 'crm_inbox', 'edit') && function_exists('crm_macros_list')) ? crm_macros_list($db) : [],
        'csrf' => class_exists('CSRF') ? CSRF::getToken() : '',
    ];
    $title = 'Case ' . ($case['case_ref'] ?? '');
    $footer = false; // full-height conversation workspace — suppress the marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/case.php";
    require_once views . "includes/footer.php";
});

// Case detail by CASE-REF — for EMAIL-origin cases that have NO gia_conversation
// (conv_id IS NULL), so the numeric /crm/case/{convId} route can't reach them.
// Renders the same case view with the email thread + reply composer.
$router->get(admin . '/crm/case/ref/([A-Za-z0-9\-]{4,40})', function ($ref) use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_cases', 'view') && !admin_can($db, 'crm_inbox', 'view')) {
        header('Location: ' . root . admin . '/crm'); exit;
    }
    $ref = preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) $ref));
    $case = function_exists('crm_case_get') ? crm_case_get($db, $ref) : $db->get('crm_cases', '*', ['case_ref' => $ref]);
    if (!$case) { header('Location: ' . root . admin . '/crm/inbox'); exit; }
    // If this case actually has a conversation, defer to the numeric route (one canonical URL).
    if (!empty($case['conv_id'])) { header('Location: ' . root . admin . '/crm/case/' . (int) $case['conv_id']); exit; }

    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if ($me !== '' && function_exists('crm_case_participant_add')) {
        crm_case_participant_add($db, $ref, $me, 'viewed');
        if (function_exists('crm_case_get')) { $case = crm_case_get($db, $ref); }
    }
    // Synthetic conv stub so the shared view (which reads $conv for header bits) is safe.
    $conv = ['id' => 0, 'channel' => (string) ($case['channel'] ?? 'email'), 'last_message' => (string) ($case['subject'] ?? ''), 'case_ref' => $ref];
    $messages = []; // email cases have no gia_messages transcript — the email thread stands in
    $emails = []; $replyTo = ''; $draft = ['subject' => '', 'body' => ''];
    try {
        $emails = $db->select('crm_email_messages', ['direction', 'from_email', 'to_email', 'subject', 'body_text', 'staff_id', 'sent_at', 'created_at'],
            ['AND' => ['case_ref' => $ref, 'direction' => ['in', 'out']], 'ORDER' => ['id' => 'ASC'], 'LIMIT' => 100]) ?: [];
        $lastIn = $db->get('crm_email_messages', ['from_email'], ['AND' => ['case_ref' => $ref, 'direction' => 'in'], 'ORDER' => ['id' => 'DESC']]);
        if ($lastIn) { $replyTo = (string) $lastIn['from_email']; }
        $dr = $db->get('crm_email_messages', ['subject', 'body_text'], ['AND' => ['case_ref' => $ref, 'direction' => 'draft', 'staff_id' => $me]]);
        if ($dr) { $draft = ['subject' => (string) ($dr['subject'] ?? ''), 'body' => (string) ($dr['body_text'] ?? '')]; }
    } catch (\Throwable $e) { error_log('[crm] case(ref) emails: ' . $e->getMessage()); }
    // Resolve the contact to a registered user + load their bookings (email/phone).
    $contactEmail = (string) ($case['contact_email'] ?? '');
    $contactPhone = (string) ($case['contact_phone'] ?? '');
    $linkedUser = function_exists('crm_user_resolve') ? crm_user_resolve($db, $contactEmail, $contactPhone) : [];
    $userBookings = function_exists('crm_user_bookings') ? crm_user_bookings($db, $linkedUser['user_id'] ?? '', $contactEmail, $contactPhone, 25) : ['items' => [], 'count' => 0];
    $crmCase = [
        'conv' => $conv, 'case' => $case, 'messages' => $messages, 'me' => $me,
        'emails' => $emails, 'reply_to' => $replyTo, 'draft' => $draft,
        'linked_user' => $linkedUser, 'user_bookings' => $userBookings,
        'can_resolve' => admin_can($db, 'crm_cases', 'edit'),
        'can_edit' => admin_can($db, 'crm_cases', 'edit'),
        'can_email' => admin_can($db, 'crm_email', 'edit'),
        'can_chat' => false, 'is_chat' => false, 'staff_active' => false,
        'staff' => (admin_can($db, 'crm_cases', 'edit') && function_exists('crm_staff_list')) ? crm_staff_list($db) : [],
        'macros' => (admin_can($db, 'crm_inbox', 'edit') && function_exists('crm_macros_list')) ? crm_macros_list($db) : [],
        'csrf' => class_exists('CSRF') ? CSRF::getToken() : '',
    ];
    $title = 'Case ' . $ref;
    $footer = false; // full-height conversation workspace — suppress the marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/case.php";
    require_once views . "includes/footer.php";
});

// POST merge a duplicate contact into a survivor (crm_contacts.edit + CSRF).
$router->post(admin . '/crm/contact/merge', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_contacts', 'edit')) { http_response_code(403); die('Access Denied!'); }
    $loser    = strtolower(trim((string) ($_POST['loser_email'] ?? '')));
    $survivor = strtolower(trim((string) ($_POST['survivor_email'] ?? '')));
    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    $res = function_exists('crm_contact_merge') ? crm_contact_merge($db, $loser, $survivor, $me) : ['ok' => false];
    $_SESSION['message'] = ['type' => !empty($res['ok']) ? 'success' : 'error',
        'text' => !empty($res['ok']) ? ('Merged — ' . (int) $res['cases'] . ' case(s), ' . (int) $res['emails'] . ' email(s) moved to ' . htmlspecialchars($survivor) . '.') : 'Could not merge (check both emails are valid and different).'];
    header('Location: ' . root . admin . '/crm/contact?email=' . urlencode($survivor)); exit;
});

// ================================ SETTINGS ==================================
// Canned replies (team answer snippets) + SLA policy (hours per priority). SLA
// policy is stored in settings.crm_sla_policy JSON; canned replies in a table.
$router->get(admin . '/crm/settings', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_settings', 'edit')) { header('Location: ' . root . admin . '/crm'); exit; }
    if (function_exists('crm_mailbox_ensure_schema')) { crm_mailbox_ensure_schema($db); }
    $canned = [];
    try { $canned = $db->select('crm_canned_replies', '*', ['ORDER' => ['id' => 'DESC'], 'LIMIT' => 200]) ?: []; } catch (\Throwable $e) {}
    $sla = ['high' => 4, 'urgent' => 4, 'normal' => 24, 'low' => 72];
    try {
        $raw = $db->get('settings', ['crm_sla_policy'], ['id' => 1]);
        if ($raw && !empty($raw['crm_sla_policy'])) { $j = json_decode((string) $raw['crm_sla_policy'], true); if (is_array($j)) { $sla = array_merge($sla, $j); } }
    } catch (\Throwable $e) { /* column may not exist yet — defaults shown */ }
    $crmSettings = ['canned' => $canned, 'sla' => $sla, 'macros' => function_exists('crm_macros_list') ? crm_macros_list($db) : [], 'csrf' => class_exists('CSRF') ? CSRF::getToken() : ''];
    $title = 'CRM Settings';
    $footer = false; // CRM is a staff tool — no public marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/settings.php";
    require_once views . "includes/footer.php";
});

$router->post(admin . '/crm/settings/canned/save', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_settings', 'edit')) { http_response_code(403); die('Access Denied!'); }
    if (function_exists('crm_mailbox_ensure_schema')) { crm_mailbox_ensure_schema($db); }
    $id = (int) ($_POST['id'] ?? 0);
    $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 120);
    $body  = (string) ($_POST['body'] ?? '');
    if ($title !== '' && $body !== '') {
        try {
            if ($id > 0) { $db->update('crm_canned_replies', ['title' => $title, 'body' => $body], ['id' => $id]); }
            else { $db->insert('crm_canned_replies', ['title' => $title, 'body' => $body, 'created_at' => date('Y-m-d H:i:s')]); }
            $_SESSION['message'] = ['type' => 'success', 'text' => 'Canned reply saved.'];
        } catch (\Throwable $e) { error_log('[crm] canned save: ' . $e->getMessage()); }
    }
    header('Location: ' . root . admin . '/crm/settings'); exit;
});

$router->post(admin . '/crm/settings/canned/delete', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_settings', 'edit')) { http_response_code(403); die('Access Denied!'); }
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0) { try { $db->delete('crm_canned_replies', ['id' => $id]); } catch (\Throwable $e) {} }
    header('Location: ' . root . admin . '/crm/settings'); exit;
});

$router->post(admin . '/crm/settings/sla/save', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_settings', 'edit')) { http_response_code(403); die('Access Denied!'); }
    // Self-heal the settings column (idempotent).
    try {
        $has = $db->query("SHOW COLUMNS FROM `settings` LIKE 'crm_sla_policy'")->fetchAll();
        if (!$has) { $db->query("ALTER TABLE `settings` ADD COLUMN `crm_sla_policy` TEXT DEFAULT NULL"); }
    } catch (\Throwable $e) { error_log('[crm] sla col: ' . $e->getMessage()); }
    $pol = [];
    foreach (['high', 'urgent', 'normal', 'low'] as $p) {
        $v = (int) ($_POST['sla_' . $p] ?? 0);
        if ($v > 0) { $pol[$p] = $v; }
    }
    try { $db->update('settings', ['crm_sla_policy' => json_encode($pol)], ['id' => 1]); $_SESSION['message'] = ['type' => 'success', 'text' => 'SLA policy saved.']; }
    catch (\Throwable $e) { error_log('[crm] sla save: ' . $e->getMessage()); }
    header('Location: ' . root . admin . '/crm/settings'); exit;
});

// Canned replies as JSON (for the case reply composer to pull).
$router->get(admin . '/crm/canned/list', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (!admin_can($db, 'crm_inbox', 'view') && !admin_can($db, 'crm_email', 'view')) { echo json_encode([]); return; }
    try { echo json_encode($db->select('crm_canned_replies', ['id', 'title', 'body'], ['ORDER' => ['title' => 'ASC'], 'LIMIT' => 200]) ?: []); }
    catch (\Throwable $e) { echo json_encode([]); }
});

// ================================ CONTACT 360 ===============================
// Everything about one contact (keyed by email): their cases, conversations,
// email threads, tickets and bookings — the 360° history on one page.
$router->get(admin . '/crm/contact', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_contacts', 'view')) { header('Location: ' . root . admin . '/crm'); exit; }
    if (function_exists('crm_case_ensure_schema')) { crm_case_ensure_schema($db); }
    if (function_exists('crm_mailbox_ensure_schema')) { crm_mailbox_ensure_schema($db); }

    $email = strtolower(trim((string) ($_GET['email'] ?? '')));
    $c = ['email' => $email, 'name' => '', 'phone' => '', 'user_id' => ''];
    $cases = $convos = $emails = $tickets = $bookings = [];
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        try {
            $u = $db->get('users', ['user_id', 'first_name', 'last_name', 'phone'], ['email' => $email]);
            if ($u) {
                $c['user_id'] = (string) $u['user_id'];
                $c['name'] = trim(((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? '')));
                $c['phone'] = (string) ($u['phone'] ?? '');
            }
        } catch (\Throwable $e) {}
        try { $cases = $db->select('crm_cases', ['case_ref', 'channel', 'status', 'resolved_at', 'created_at', 'conv_id'], ['contact_email' => $email, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 50]) ?: []; } catch (\Throwable $e) {}
        try { $emails = $db->select('crm_email_messages', ['direction', 'subject', 'from_email', 'sent_at', 'created_at', 'case_ref'], ['OR' => ['from_email' => $email, 'to_email' => $email], 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 50]) ?: []; } catch (\Throwable $e) {}
        try { $tickets = $db->select('tickets', ['ticket_id', 'subject', 'status', 'priority', 'date', 'assigned_to'], ['AND' => ['user_id' => $c['user_id'] ?: '__none__', 'type' => 'parent'], 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 50]) ?: []; } catch (\Throwable $e) {}
        try { $bookings = $db->select('bookings', ['invoice_id', 'module', 'booking_status', 'payment_status', 'created_at'], ['email' => $email, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 50]) ?: []; } catch (\Throwable $e) {}
        if (!empty($c['user_id'])) {
            try { $convos = $db->select('gia_conversations', ['id', 'channel', 'last_message', 'last_at', 'case_ref'], ['user_id' => $c['user_id'], 'ORDER' => ['last_at' => 'DESC'], 'LIMIT' => 50]) ?: []; } catch (\Throwable $e) {}
        }
    }
    $deep = ($email !== '' && function_exists('crm_contact_360')) ? crm_contact_360($db, $email) : [];
    $canMerge = admin_can($db, 'crm_contacts', 'edit');
    $csrf = class_exists('CSRF') ? CSRF::getToken() : '';
    $crmContact = compact('c', 'cases', 'convos', 'emails', 'tickets', 'bookings', 'deep', 'canMerge', 'csrf');
    $title = 'Contact 360';
    $footer = false; // CRM is a staff tool — no public marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/contact.php";
    require_once views . "includes/footer.php";
});

// ================================ EMAIL: MAILBOX ADMIN ======================
// Where the admin adds + configures shared mailboxes (one username+password used
// for IMAP pull AND SMTP send), routes each to a team, picks notified roles, and
// tests the connection. Admin-level: crm_email_admin.edit (no alias => admins only
// unless explicitly granted).
$router->get(admin . '/crm/email/settings', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (!admin_can($db, 'crm_email_admin', 'edit')) { header('Location: ' . root . admin . '/crm'); exit; }
    if (function_exists('crm_mailbox_ensure_schema')) { crm_mailbox_ensure_schema($db); }
    $boxes = [];
    try { $boxes = $db->select('crm_mailboxes', ['id', 'label', 'email', 'imap_host', 'imap_port', 'smtp_host', 'smtp_port', 'username', 'team_role', 'notify_roles', 'signature', 'poll_seconds', 'active', 'last_poll_at', 'last_error'], ['ORDER' => ['id' => 'ASC']]) ?: []; }
    catch (\Throwable $e) { error_log('[crm] mailbox list: ' . $e->getMessage()); }
    $roles = [];
    try { $roles = $db->select('users_roles', ['slug', 'type_name'], ['base_type' => 'employee']) ?: []; } catch (\Throwable $e) {}
    $crmMail = ['boxes' => $boxes, 'roles' => $roles, 'csrf' => class_exists('CSRF') ? CSRF::getToken() : '', 'imap' => function_exists('imap_open')];
    $title = 'CRM Mailboxes';
    $footer = false; // CRM is a staff tool — no public marketing footer
    require_once views . "includes/header.php";
    require_once views . "admin/crm/email-settings.php";
    require_once views . "includes/footer.php";
});

// POST save/add a mailbox. The password is only re-encrypted when a new one is
// typed (blank = keep existing), so editing other fields never loses the secret.
$router->post(admin . '/crm/email/settings/save', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_email_admin', 'edit')) { http_response_code(403); die('Access Denied!'); }
    if (function_exists('crm_mailbox_ensure_schema')) { crm_mailbox_ensure_schema($db); }

    $id    = (int) ($_POST['id'] ?? 0);
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $row = [
        'label'        => mb_substr(trim((string) ($_POST['label'] ?? '')), 0, 80),
        'email'        => mb_substr($email, 0, 255),
        'imap_host'    => mb_substr(trim((string) ($_POST['imap_host'] ?? '')), 0, 190),
        'imap_port'    => (int) ($_POST['imap_port'] ?? 993) ?: 993,
        'smtp_host'    => mb_substr(trim((string) ($_POST['smtp_host'] ?? '')), 0, 190) ?: null,
        'smtp_port'    => (int) ($_POST['smtp_port'] ?? 465) ?: 465,
        'username'     => mb_substr(trim((string) ($_POST['username'] ?? '')), 0, 255),
        'team_role'    => mb_substr(trim((string) ($_POST['team_role'] ?? '')), 0, 60) ?: null,
        'notify_roles' => mb_substr(trim((string) (is_array($_POST['notify_roles'] ?? null) ? implode(',', $_POST['notify_roles']) : ($_POST['notify_roles'] ?? ''))), 0, 255) ?: null,
        'poll_seconds' => max(60, (int) ($_POST['poll_seconds'] ?? 120)),
        'active'       => !empty($_POST['active']) ? 1 : 0,
        'updated_at'   => date('Y-m-d H:i:s'),
    ];
    if ($row['email'] === '' || $row['imap_host'] === '' || $row['username'] === '') {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'Email, IMAP host and username are required.'];
        header('Location: ' . root . admin . '/crm/email/settings'); exit;
    }
    $newPass = (string) ($_POST['password'] ?? '');
    if ($newPass !== '' && function_exists('crm_mailbox_enc')) { $row['password_enc'] = crm_mailbox_enc($newPass); }
    // Signature: blank = KEEP existing (mirrors password), so editing other fields
    // can't wipe a previously-set signature (N4). Only write it when the field was
    // actually submitted non-empty.
    $newSig = (string) ($_POST['signature'] ?? '');
    if ($newSig !== '') { $row['signature'] = $newSig; }
    elseif ($id <= 0) { $row['signature'] = null; } // new mailbox with no sig = null

    try {
        if ($id > 0) { $db->update('crm_mailboxes', $row, ['id' => $id]); }
        else { $row['created_at'] = date('Y-m-d H:i:s'); $db->insert('crm_mailboxes', $row); }
        $_SESSION['message'] = ['type' => 'success', 'text' => 'Mailbox saved.'];
    } catch (\Throwable $e) {
        error_log('[crm] mailbox save: ' . $e->getMessage());
        $_SESSION['message'] = ['type' => 'error', 'text' => 'Could not save (is the email already configured?).'];
    }
    header('Location: ' . root . admin . '/crm/email/settings'); exit;
});

// POST test a mailbox's IMAP login (JSON). Tests the typed password if given, else
// the stored one — so you can verify BEFORE saving.
$router->post(admin . '/crm/email/settings/test', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Session expired.']); return; }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_email_admin', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }
    if (!function_exists('crm_mailbox_test')) { echo json_encode(['ok' => false, 'message' => 'Mailbox engine unavailable.']); return; }
    $mb = [
        'imap_host' => trim((string) ($_POST['imap_host'] ?? '')),
        'imap_port' => (int) ($_POST['imap_port'] ?? 993) ?: 993,
        'username'  => trim((string) ($_POST['username'] ?? '')),
        'password_enc' => '',
    ];
    $typed = (string) ($_POST['password'] ?? '');
    if ($typed === '' && (int) ($_POST['id'] ?? 0) > 0) {
        $stored = $db->get('crm_mailboxes', ['imap_host', 'imap_port', 'username', 'password_enc'], ['id' => (int) $_POST['id']]);
        if ($stored) { $mb = $stored; $typed = null; }
    }
    echo json_encode(crm_mailbox_test($db, $mb, $typed));
});

// POST delete a mailbox.
$router->post(admin . '/crm/email/settings/delete', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_email_admin', 'edit')) { http_response_code(403); die('Access Denied!'); }
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0) { try { $db->delete('crm_mailboxes', ['id' => $id]); $_SESSION['message'] = ['type' => 'success', 'text' => 'Mailbox removed.']; } catch (\Throwable $e) {} }
    header('Location: ' . root . admin . '/crm/email/settings'); exit;
});

// POST send an email reply from a case (Phase D). Uses the case's mailbox SMTP.
$router->post(admin . '/crm/email/reply', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Session expired.']); return; }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_email', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }

    $caseRef = preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) ($_POST['case_ref'] ?? '')));
    $to      = trim((string) ($_POST['to'] ?? ''));
    $subject = trim((string) ($_POST['subject'] ?? ''));
    $body    = trim((string) ($_POST['body'] ?? ''));
    $me      = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if ($caseRef === '' || $body === '' || !function_exists('crm_mailbox_send_reply')) {
        echo json_encode(['ok' => false, 'message' => 'Missing case or message.']); return;
    }
    // Resolve the mailbox from the case's last inbound email (which mailbox it came to).
    $mb = null;
    try {
        $last = $db->get('crm_email_messages', ['mailbox_id', 'from_email'], ['AND' => ['case_ref' => $caseRef, 'direction' => 'in'], 'ORDER' => ['id' => 'DESC']]);
        if ($last) {
            $mb = $db->get('crm_mailboxes', '*', ['id' => (int) $last['mailbox_id']]);
            if ($to === '') { $to = (string) $last['from_email']; }
        }
    } catch (\Throwable $e) { error_log('[crm] reply mailbox resolve: ' . $e->getMessage()); }
    if (!$mb) { echo json_encode(['ok' => false, 'message' => 'No mailbox linked to this case.']); return; }

    $res = crm_mailbox_send_reply($db, $mb, $caseRef, $to, $subject, $body, $me);
    // On a successful send, clear this staff's saved draft for the case.
    if (!empty($res['ok'])) {
        try { $db->delete('crm_email_messages', ['AND' => ['case_ref' => $caseRef, 'direction' => 'draft', 'staff_id' => $me]]); } catch (\Throwable $e) {}
    }
    echo json_encode($res);
});

// POST save a draft reply for a case (one draft per case+staff; upsert). Lets an
// agent save a half-written email and come back to it.
$router->post(admin . '/crm/email/draft', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Session expired.']); return; }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_email', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }
    if (function_exists('crm_mailbox_ensure_schema')) { crm_mailbox_ensure_schema($db); }
    $caseRef = preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) ($_POST['case_ref'] ?? '')));
    $body    = (string) ($_POST['body'] ?? '');
    $subject = trim((string) ($_POST['subject'] ?? ''));
    $me      = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if ($caseRef === '' || $me === '') { echo json_encode(['ok' => false, 'message' => 'Missing case.']); return; }
    try {
        // Resolve the mailbox from the case's inbound mail (for later send-from).
        $mbId = 0;
        $last = $db->get('crm_email_messages', ['mailbox_id'], ['AND' => ['case_ref' => $caseRef, 'direction' => 'in'], 'ORDER' => ['id' => 'DESC']]);
        if ($last) { $mbId = (int) $last['mailbox_id']; }
        // One draft per (case, staff): update if present else insert.
        $existing = $db->get('crm_email_messages', ['id'], ['AND' => ['case_ref' => $caseRef, 'direction' => 'draft', 'staff_id' => $me]]);
        if ($body === '') {
            // Empty body = discard the draft.
            if ($existing) { $db->delete('crm_email_messages', ['id' => (int) $existing['id']]); }
            echo json_encode(['ok' => true, 'message' => 'Draft cleared.']); return;
        }
        if ($existing) {
            $db->update('crm_email_messages', ['body_text' => $body, 'subject' => mb_substr($subject, 0, 512), 'created_at' => date('Y-m-d H:i:s')], ['id' => (int) $existing['id']]);
        } else {
            $db->insert('crm_email_messages', [
                'mailbox_id' => $mbId, 'case_ref' => $caseRef, 'direction' => 'draft',
                'subject' => mb_substr($subject, 0, 512), 'body_text' => $body,
                'staff_id' => $me, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        echo json_encode(['ok' => true, 'message' => 'Draft saved.']);
    } catch (\Throwable $e) { error_log('[crm] draft save: ' . $e->getMessage()); echo json_encode(['ok' => false, 'message' => 'Could not save draft.']); }
});

// ---- Macros: save/delete (admin-level, crm_settings.edit) + apply + bulk ----
$router->post(admin . '/crm/macros/save', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_settings', 'edit')) { http_response_code(403); die('Access Denied!'); }
    if (function_exists('crm_macros_ensure_schema')) { crm_macros_ensure_schema($db); }
    $id = (int) ($_POST['id'] ?? 0);
    $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 120);
    $actions = function_exists('crm_macro_actions_sanitise') ? crm_macro_actions_sanitise([
        'set_status' => $_POST['set_status'] ?? '', 'assign_me' => $_POST['assign_me'] ?? '',
        'add_tags' => $_POST['add_tags'] ?? '', 'note' => $_POST['note'] ?? '',
    ]) : [];
    if ($title !== '' && $actions) {
        $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
        try {
            if ($id > 0) { $db->update('crm_macros', ['title' => $title, 'actions' => json_encode($actions)], ['id' => $id]); }
            else { $db->insert('crm_macros', ['title' => $title, 'actions' => json_encode($actions), 'created_by' => $me, 'created_at' => date('Y-m-d H:i:s')]); }
            $_SESSION['message'] = ['type' => 'success', 'text' => 'Macro saved.'];
        } catch (\Throwable $e) { error_log('[crm] macro save: ' . $e->getMessage()); }
    } else { $_SESSION['message'] = ['type' => 'error', 'text' => 'Give the macro a title and at least one action.']; }
    header('Location: ' . root . admin . '/crm/settings'); exit;
});
$router->post(admin . '/crm/macros/delete', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::verifyRequest(); }
    if (!admin_can($db, 'crm_settings', 'edit')) { http_response_code(403); die('Access Denied!'); }
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0) { try { $db->delete('crm_macros', ['id' => $id]); } catch (\Throwable $e) {} }
    header('Location: ' . root . admin . '/crm/settings'); exit;
});
// Apply a macro to one case (JSON; crm_inbox.edit).
$router->post(admin . '/crm/case/macro', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Session expired.']); return; }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_inbox', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }
    $ref = preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) ($_POST['case_ref'] ?? '')));
    $mid = (int) ($_POST['macro_id'] ?? 0);
    $me  = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    $macro = $mid > 0 ? $db->get('crm_macros', ['actions'], ['id' => $mid]) : null;
    if ($ref === '' || !$macro || !function_exists('crm_macro_apply')) { echo json_encode(['ok' => false, 'message' => 'Missing case or macro.']); return; }
    $done = crm_macro_apply($db, $ref, (array) json_decode((string) $macro['actions'], true), $me);
    echo json_encode(['ok' => !empty($done), 'applied' => $done]);
});
// Bulk action over selected cases (JSON; crm_inbox.edit).
$router->post(admin . '/crm/inbox/bulk', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Session expired.']); return; }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_inbox', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }
    $action = (string) ($_POST['action'] ?? '');
    $arg    = (string) ($_POST['arg'] ?? '');
    $refs   = is_array($_POST['case_refs'] ?? null) ? $_POST['case_refs'] : explode(',', (string) ($_POST['case_refs'] ?? ''));
    $me     = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if (!in_array($action, ['resolve', 'assign_me', 'tag', 'close'], true) || !function_exists('crm_bulk_apply')) {
        echo json_encode(['ok' => false, 'message' => 'Bad action.']); return;
    }
    $res = crm_bulk_apply($db, $refs, $action, $me, $arg);
    echo json_encode(['ok' => $res['done'] > 0, 'done' => $res['done'], 'total' => $res['total']]);
});

// Case presence heartbeat (collision detection). GET poll (no state change beyond
// the heartbeat) — returns who else is viewing. crm_inbox.view.
$router->get(admin . '/crm/case/presence/([0-9]+)', function ($convId) use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (!admin_can($db, 'crm_inbox', 'view')) { echo json_encode(['others' => []]); return; }
    $conv = $db->get('gia_conversations', ['case_ref'], ['id' => (int) $convId]);
    $ref = (string) ($conv['case_ref'] ?? '');
    if ($ref === '' || !function_exists('crm_case_presence_touch')) { echo json_encode(['others' => []]); return; }
    $me = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    $name = '';
    try { $u = $db->get('users', ['first_name', 'last_name'], ['user_id' => $me]); if ($u) { $name = trim((string) ($u['first_name'] ?? '') . ' ' . (string) ($u['last_name'] ?? '')); } } catch (\Throwable $e) {}
    $others = crm_case_presence_touch($db, $ref, $me, $name, (string) ($_GET['mode'] ?? 'viewing'));
    echo json_encode(['others' => $others]);
});

// POST add/remove a tag on a case (gap: tags). CSRF + crm_cases.edit.
$router->post(admin . '/crm/case/tag', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Session expired.']); return; }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_cases', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }
    $ref = preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) ($_POST['case_ref'] ?? '')));
    $tag = (string) ($_POST['tag'] ?? '');
    $op  = ($_POST['op'] ?? 'add') === 'remove' ? 'remove' : 'add';
    $me  = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if ($ref === '') { echo json_encode(['ok' => false, 'message' => 'Missing case.']); return; }
    if ($op === 'remove') {
        $ok = function_exists('crm_case_tag_remove') && crm_case_tag_remove($db, $ref, $tag);
    } else {
        $clean = function_exists('crm_case_tag_add') ? crm_case_tag_add($db, $ref, $tag, $me) : '';
        $ok = $clean !== '';
    }
    echo json_encode(['ok' => (bool) $ok, 'tags' => function_exists('crm_case_tags') ? crm_case_tags($db, $ref) : []]);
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
    // On resolve, request a CSAT rating (idempotent per case; emails the customer if
    // we have their address). Fire-and-forget — never block/alter the resolve result.
    if ($ok && function_exists('crm_csat_request')) {
        try {
            $c = $db->get('crm_cases', ['contact_email', 'resolved_by'], ['case_ref' => $ref]);
            crm_csat_request($db, $ref, (string) ($c['contact_email'] ?? ''), (string) ($c['resolved_by'] ?? $me));
        } catch (\Throwable $e) { error_log('[crm] csat request: ' . $e->getMessage()); }
    }
    echo json_encode(['ok' => $ok, 'message' => $ok ? 'Case resolved.' : 'Could not resolve.']);
});

// ---- Case actions a support agent takes IN the case: note / assign / status /
// priority. All JSON POST, CSRF + crm_cases.edit, and all log to the participant
// trail so other staff see who did what and when. ----
$__crmCaseAction = function (callable $do) use ($db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (class_exists('CSRF') && method_exists('CSRF', 'validateToken')) {
        if (!CSRF::validateToken((string) ($_POST['csrf_token'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Session expired. Refresh and retry.']); return; }
    } else { echo json_encode(['ok' => false, 'message' => 'CSRF unavailable.']); return; }
    if (!admin_can($db, 'crm_cases', 'edit')) { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Not allowed.']); return; }
    $ref = preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) ($_POST['case_ref'] ?? '')));
    $me  = function_exists('admin_staff_id') ? admin_staff_id($db) : '';
    if ($ref === '') { echo json_encode(['ok' => false, 'message' => 'Missing case.']); return; }
    echo json_encode($do($ref, $me));
};

// Add an internal note (staff-only; shows in the trail for other staff).
$router->post(admin . '/crm/case/note', function () use ($SECURE, $db, $__crmCaseAction) {
    $__crmCaseAction(function ($ref, $me) use ($db) {
        $note = trim((string) ($_POST['note'] ?? ''));
        if ($note === '' || !function_exists('crm_case_note')) { return ['ok' => false, 'message' => 'Write a note first.']; }
        $ok = crm_case_note($db, $ref, $me, $note);
        if (!$ok) { return ['ok' => false, 'message' => 'Could not add note.']; }
        // Return the entry so the UI can render it in place (no full reload).
        $name = $me;
        try { $u = $db->get('users', ['first_name', 'last_name'], ['user_id' => $me]); if ($u) { $name = trim(((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? ''))) ?: $me; } } catch (\Throwable $e) {}
        return ['ok' => true, 'message' => 'Note added.', 'note' => ['staff_name' => $name, 'detail' => $note, 'created_at' => date('Y-m-d H:i:s')]];
    });
});

// Assign the case to a staff member (or '' to unassign).
$router->post(admin . '/crm/case/assign', function () use ($SECURE, $db, $__crmCaseAction) {
    $__crmCaseAction(function ($ref, $me) use ($db) {
        $to = trim((string) ($_POST['to'] ?? ''));
        if (!function_exists('crm_case_assign')) { return ['ok' => false, 'message' => 'Unavailable.']; }
        $ok = crm_case_assign($db, $ref, $to, $me);
        return ['ok' => $ok, 'message' => $ok ? ($to === '' ? 'Unassigned.' : 'Assigned.') : 'Could not assign.'];
    });
});

// Change status (open|pending|resolved|closed).
$router->post(admin . '/crm/case/status', function () use ($SECURE, $db, $__crmCaseAction) {
    $__crmCaseAction(function ($ref, $me) use ($db) {
        $status = strtolower(trim((string) ($_POST['status'] ?? '')));
        if (!function_exists('crm_case_set_status')) { return ['ok' => false, 'message' => 'Unavailable.']; }
        $ok = crm_case_set_status($db, $ref, $status, $me);
        return ['ok' => $ok, 'message' => $ok ? ('Status → ' . $status) : 'Invalid status.'];
    });
});

// Change priority (low|normal|high|urgent).
$router->post(admin . '/crm/case/priority', function () use ($SECURE, $db, $__crmCaseAction) {
    $__crmCaseAction(function ($ref, $me) use ($db) {
        $p = strtolower(trim((string) ($_POST['priority'] ?? '')));
        if (!function_exists('crm_case_set_priority')) { return ['ok' => false, 'message' => 'Unavailable.']; }
        $ok = crm_case_set_priority($db, $ref, $p, $me);
        return ['ok' => $ok, 'message' => $ok ? ('Priority → ' . $p) : 'Invalid priority.'];
    });
});
