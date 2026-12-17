<?php
// app/lib/crm/views.php — Care CRM saved inbox views (per-agent segments).
//
// A saved view = a named inbox filter string an agent can one-click re-apply
// (e.g. "tag:refund", "channel:whatsapp", "needs_human"). Scoped per staff. Small
// bootstrap lib — no @$SECURE; global + guarded; fail-soft.

if (!function_exists('crm_views_ensure_schema')) {
    function crm_views_ensure_schema($db): void
    {
        static $done = false;
        if ($done) { return; }
        $done = true;
        try {
            $db->query("CREATE TABLE IF NOT EXISTS `crm_saved_views` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `staff_id` VARCHAR(255) NOT NULL,
                `name` VARCHAR(80) NOT NULL,
                `filter` VARCHAR(80) NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_staff` (`staff_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) { error_log('crm_views_ensure_schema: ' . $e->getMessage()); }
    }
}

if (!function_exists('crm_view_filter_sanitise')) {
    /** A saved filter must be one the inbox understands. Returns clean or ''. */
    function crm_view_filter_sanitise(string $filter): string
    {
        $f = preg_replace('/[^a-z0-9_:\-]/', '', strtolower(trim($filter)));
        if ($f === '') { return ''; }
        // The conversation-inbox filters (tickets/emails/chats/breaching) PLUS the
        // shared ones (all/unassigned/mine) + the legacy channel/tag/needs_human forms.
        if (in_array($f, ['all', 'unassigned', 'mine', 'needs_human', 'tickets', 'emails', 'chats', 'breaching'], true)) { return $f; }
        if (preg_match('/^channel:(web|whatsapp|telegram|messenger|email)$/', $f)) { return $f; }
        if (preg_match('/^tag:[a-z0-9 _\-]{1,40}$/', $f)) { return $f; }
        return '';
    }
}

if (!function_exists('crm_views_for')) {
    /** A staff member's saved views (newest first). */
    function crm_views_for($db, string $staffId): array
    {
        if ($staffId === '') { return []; }
        try { crm_views_ensure_schema($db); return $db->select('crm_saved_views', ['id', 'name', 'filter'], ['staff_id' => $staffId, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 50]) ?: []; }
        catch (\Throwable $e) { error_log('crm_views_for: ' . $e->getMessage()); return []; }
    }
}

if (!function_exists('crm_view_save')) {
    function crm_view_save($db, string $staffId, string $name, string $filter): bool
    {
        $name = mb_substr(trim($name), 0, 80);
        $filter = crm_view_filter_sanitise($filter);
        if ($staffId === '' || $name === '' || $filter === '') { return false; }
        try {
            crm_views_ensure_schema($db);
            // Avoid dupes of the same (staff, filter) — update the name instead.
            $ex = $db->get('crm_saved_views', ['id'], ['AND' => ['staff_id' => $staffId, 'filter' => $filter]]);
            if ($ex) { $db->update('crm_saved_views', ['name' => $name], ['id' => (int) $ex['id']]); }
            else { $db->insert('crm_saved_views', ['staff_id' => $staffId, 'name' => $name, 'filter' => $filter, 'created_at' => date('Y-m-d H:i:s')]); }
            return true;
        } catch (\Throwable $e) { error_log('crm_view_save: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('crm_view_delete')) {
    /** Delete a saved view — scoped to its owner (no cross-staff delete). */
    function crm_view_delete($db, int $id, string $staffId): bool
    {
        if ($id <= 0 || $staffId === '') { return false; }
        try { $db->delete('crm_saved_views', ['AND' => ['id' => $id, 'staff_id' => $staffId]]); return true; }
        catch (\Throwable $e) { error_log('crm_view_delete: ' . $e->getMessage()); return false; }
    }
}
