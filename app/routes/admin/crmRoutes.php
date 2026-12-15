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
