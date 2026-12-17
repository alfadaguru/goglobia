<?php
// app/lib/crm/cases.php — CRM Case engine (Phase B).
//
// A "Case" is the organising spine of the Care CRM: one human-readable Case ID
// (CASE-XXXXXX) that ties a contact to every interaction (GIA conversation, ticket,
// email, walk-in) across any channel, PLUS a full staff-involvement trail — who
// opened/viewed/replied/joined/took-over/attended/escalated/resolved, each stamped
// with the acting staff and a timestamp. Resolution records resolved_by +
// resolved_at as first-class fields (the "who solved it and when" requirement).
//
// Design-of-record: the CRM spec artifact §3 (data model) + §6 (case tracking).
// Follows the repo ensure-* convention: SHOW COLUMNS / CREATE TABLE guarded per
// statement, request-static so it runs once, fail-soft to error_log. Loaded in
// config.php. All functions are global + function_exists-guarded.
//
// NOTE: no @$SECURE guard — this is a bootstrap library (like admin_rbac.php /
// livedesk.php); guarding it would kill the app at include time.

if (!function_exists('crm_case_ensure_schema')) {
    /**
     * Idempotently create crm_cases + crm_case_participants and add case_ref to the
     * two interaction tables that can originate a case (gia_conversations, tickets).
     * Runs once per request.
     */
    function crm_case_ensure_schema($db): void
    {
        static $done = false;
        if ($done) { return; }
        $done = true;

        // Each statement in its OWN try so one failure can't abort the rest (the
        // ensureAdminRbacSchema lesson). Fire-and-forget DDL.
        $ddl = function (string $sql) use ($db) {
            try { $db->query($sql); }
            catch (\Throwable $e) { error_log('crm_case_ensure_schema: ' . $e->getMessage()); }
        };

        $ddl("CREATE TABLE IF NOT EXISTS `crm_cases` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `case_ref` VARCHAR(20) NOT NULL,
            `subject` VARCHAR(255) DEFAULT NULL,
            `contact_user_id` VARCHAR(255) DEFAULT NULL,
            `contact_name` VARCHAR(255) DEFAULT NULL,
            `contact_email` VARCHAR(255) DEFAULT NULL,
            `contact_phone` VARCHAR(64) DEFAULT NULL,
            `channel` VARCHAR(16) DEFAULT NULL,
            `origin` VARCHAR(24) DEFAULT NULL,
            `conv_id` INT DEFAULT NULL,
            `ticket_id` VARCHAR(255) DEFAULT NULL,
            `booking_invoice` VARCHAR(64) DEFAULT NULL,
            `priority` VARCHAR(12) NOT NULL DEFAULT 'normal',
            `status` VARCHAR(16) NOT NULL DEFAULT 'open',
            `owner_staff_id` VARCHAR(255) DEFAULT NULL,
            `sla_due_at` DATETIME DEFAULT NULL,
            `resolved_by` VARCHAR(255) DEFAULT NULL,
            `resolved_at` DATETIME DEFAULT NULL,
            `closed_by` VARCHAR(255) DEFAULT NULL,
            `closed_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_case_ref` (`case_ref`),
            UNIQUE KEY `uq_conv` (`conv_id`),
            UNIQUE KEY `uq_ticket` (`ticket_id`),
            KEY `idx_contact` (`contact_user_id`),
            KEY `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // One case per interaction: make conv_id / ticket_id UNIQUE so a race can't
        // mint two cases for the same conversation/ticket (D1). NULLs are allowed to
        // repeat in a MySQL UNIQUE index, so walk-in cases (no conv/ticket) are
        // unaffected. Idempotent: convert the old non-unique KEY on EXISTING installs
        // only when a unique one isn't already present. De-dupe any pre-existing
        // duplicates first, else the ALTER would fail.
        foreach ([['conv_id', 'idx_conv', 'uq_conv'], ['ticket_id', 'idx_ticket', 'uq_ticket']] as [$col, $oldKey, $newKey]) {
            try {
                $hasUnique = $db->query("SHOW INDEX FROM `crm_cases` WHERE Key_name = " . $db->quote($newKey))->fetchAll();
                if ($hasUnique) { continue; }
                // Collapse duplicates (keep the lowest id) so the UNIQUE can be added.
                $db->query("DELETE c1 FROM `crm_cases` c1 JOIN `crm_cases` c2
                    ON c1.`$col` = c2.`$col` AND c1.`$col` IS NOT NULL AND c1.id > c2.id");
                // Drop the old non-unique KEY if present (ignore if absent).
                try { $db->query("ALTER TABLE `crm_cases` DROP INDEX `$oldKey`"); } catch (\Throwable $e) {}
                $db->query("ALTER TABLE `crm_cases` ADD UNIQUE KEY `$newKey` (`$col`)");
            } catch (\Throwable $e) { error_log('crm_case_ensure_schema unique ' . $col . ': ' . $e->getMessage()); }
        }

        $ddl("CREATE TABLE IF NOT EXISTS `crm_case_participants` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `case_ref` VARCHAR(20) NOT NULL,
            `staff_id` VARCHAR(255) NOT NULL,
            `staff_name` VARCHAR(255) DEFAULT NULL,
            `action` VARCHAR(24) NOT NULL,
            `detail` VARCHAR(255) DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_case` (`case_ref`),
            KEY `idx_staff` (`staff_id`),
            KEY `idx_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Case tags (gap fix): free-form labels for triage / reporting / automation.
        // One row per (case, tag); UNIQUE so re-tagging is a no-op not a duplicate.
        $ddl("CREATE TABLE IF NOT EXISTS `crm_case_tags` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `case_ref` VARCHAR(20) NOT NULL,
            `tag` VARCHAR(40) NOT NULL,
            `created_by` VARCHAR(255) DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_case_tag` (`case_ref`, `tag`),
            KEY `idx_tag` (`tag`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Case presence (gap: collision detection) — one row per (case, staff),
        // refreshed on view; "who's looking at this case right now".
        $ddl("CREATE TABLE IF NOT EXISTS `crm_case_presence` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `case_ref` VARCHAR(20) NOT NULL,
            `staff_id` VARCHAR(255) NOT NULL,
            `staff_name` VARCHAR(255) DEFAULT NULL,
            `mode` VARCHAR(10) NOT NULL DEFAULT 'viewing',
            `last_beat` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_case_staff` (`case_ref`, `staff_id`),
            KEY `idx_beat` (`last_beat`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Customer portal token (gap: customer case portal) — lets a customer check
        // their case status at a public token-scoped URL with no login. Added here
        // + backfilled for existing cases.
        try {
            $has = $db->query("SHOW COLUMNS FROM `crm_cases` LIKE 'portal_token'")->fetchAll();
            if (!$has) {
                $ddl("ALTER TABLE `crm_cases` ADD COLUMN `portal_token` VARCHAR(64) DEFAULT NULL");
                $ddl("ALTER TABLE `crm_cases` ADD UNIQUE KEY `uq_portal_token` (`portal_token`)");
                // Backfill tokens for existing cases (bounded).
                foreach ($db->select('crm_cases', ['id'], ['portal_token' => null, 'LIMIT' => 10000]) ?: [] as $r) {
                    try { $db->update('crm_cases', ['portal_token' => bin2hex(random_bytes(16))], ['id' => (int) $r['id']]); } catch (\Throwable $e) {}
                }
            }
        } catch (\Throwable $e) { error_log('crm_case_ensure_schema portal_token: ' . $e->getMessage()); }

        // Link columns on the interaction tables (idempotent — skip if present).
        foreach (['gia_conversations', 'tickets'] as $tbl) {
            try {
                $has = $db->query("SHOW COLUMNS FROM `$tbl` LIKE 'case_ref'")->fetchAll();
                if (!$has) { $ddl("ALTER TABLE `$tbl` ADD COLUMN `case_ref` VARCHAR(20) DEFAULT NULL"); }
            } catch (\Throwable $e) { error_log('crm_case_ensure_schema link ' . $tbl . ': ' . $e->getMessage()); }
        }
    }
}

if (!function_exists('crm_case_ref_new')) {
    /** Generate a fresh unguessable case reference: CASE- + 6 uppercase hex. */
    function crm_case_ref_new(): string
    {
        try { $h = strtoupper(bin2hex(random_bytes(3))); }
        catch (\Throwable $e) { $h = strtoupper(substr(md5(uniqid('', true)), 0, 6)); }
        return 'CASE-' . $h;
    }
}

if (!function_exists('crm_case_open')) {
    /**
     * Open a case (or return the existing one) for a source interaction. Idempotent
     * per (conv_id) or (ticket_id): if that interaction already carries a case_ref,
     * that case is returned rather than a second one created. Returns the case row
     * (array) or null on failure (fail-soft — never throws into a request).
     *
     * @param array $in  { channel, origin, conv_id?, ticket_id?, contact_user_id?,
     *                      contact_name?, contact_email?, contact_phone?,
     *                      booking_invoice?, subject?, priority? }
     */
    function crm_case_open($db, array $in): ?array
    {
        try {
            crm_case_ensure_schema($db);

            // Reuse an existing case for this interaction if one is already linked.
            $convId   = isset($in['conv_id']) ? (int) $in['conv_id'] : 0;
            $ticketId = isset($in['ticket_id']) ? trim((string) $in['ticket_id']) : '';
            if ($convId > 0) {
                $existing = $db->get('crm_cases', '*', ['conv_id' => $convId]);
                if ($existing) { return $existing; }
            }
            if ($ticketId !== '') {
                $existing = $db->get('crm_cases', '*', ['ticket_id' => $ticketId]);
                if ($existing) { return $existing; }
            }

            // Mint a unique ref (retry on the rare collision).
            $ref = '';
            for ($i = 0; $i < 5; $i++) {
                $cand = crm_case_ref_new();
                if (!$db->has('crm_cases', ['case_ref' => $cand])) { $ref = $cand; break; }
            }
            if ($ref === '') { return null; }

            $now = date('Y-m-d H:i:s');
            try {
                $db->insert('crm_cases', [
                    'case_ref'        => $ref,
                    'subject'         => isset($in['subject']) ? mb_substr((string) $in['subject'], 0, 255) : null,
                    'contact_user_id' => $in['contact_user_id'] ?? null,
                    'contact_name'    => $in['contact_name'] ?? null,
                    'contact_email'   => $in['contact_email'] ?? null,
                    'contact_phone'   => $in['contact_phone'] ?? null,
                    'channel'         => $in['channel'] ?? null,
                    'origin'          => $in['origin'] ?? null,
                    'conv_id'         => $convId > 0 ? $convId : null,
                    'ticket_id'       => $ticketId !== '' ? $ticketId : null,
                    'booking_invoice' => $in['booking_invoice'] ?? null,
                    'priority'        => in_array(($in['priority'] ?? 'normal'), ['low', 'normal', 'high', 'urgent'], true) ? ($in['priority'] ?? 'normal') : 'normal',
                    'status'          => 'open',
                    'portal_token'    => (function () { try { return bin2hex(random_bytes(16)); } catch (\Throwable $e) { return md5(uniqid('', true)); } })(),
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]);
            } catch (\Throwable $insErr) {
                // RACE LOSER (D1): a concurrent call already created the case for this
                // conv_id/ticket_id and the UNIQUE (uq_conv/uq_ticket) rejected ours.
                // Return the WINNER's row rather than failing — so both callers get the
                // same single case instead of a duplicate/null.
                if ($convId > 0) {
                    $won = $db->get('crm_cases', '*', ['conv_id' => $convId]);
                    if ($won) { return $won; }
                }
                if ($ticketId !== '') {
                    $won = $db->get('crm_cases', '*', ['ticket_id' => $ticketId]);
                    if ($won) { return $won; }
                }
                throw $insErr; // not a uniqueness race on conv/ticket — real error
            }

            // Stamp the link back onto the interaction so it's a two-way join.
            if ($convId > 0) {
                try { $db->update('gia_conversations', ['case_ref' => $ref], ['id' => $convId]); } catch (\Throwable $e) {}
            }
            if ($ticketId !== '') {
                try { $db->update('tickets', ['case_ref' => $ref], ['ticket_id' => $ticketId]); } catch (\Throwable $e) {}
            }

            return $db->get('crm_cases', '*', ['case_ref' => $ref]);
        } catch (\Throwable $e) {
            error_log('crm_case_open: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('crm_case_participant_add')) {
    /**
     * Record a staff involvement on a case. action ∈ opened|viewed|replied|assigned|
     * joined|took_over|attended|escalated|note|resolved|reopened|closed. De-duped so
     * the same staff repeating the same passive action (e.g. viewed) within the same
     * minute isn't logged twice. Fail-soft.
     */
    function crm_case_participant_add($db, string $caseRef, string $staffId, string $action, string $detail = '', string $staffName = ''): void
    {
        if ($caseRef === '' || $staffId === '' || $action === '') { return; }
        try {
            crm_case_ensure_schema($db);
            // Light de-dup for passive actions: skip an identical (case,staff,action)
            // logged in the last 60s so a page refresh doesn't spam the trail.
            if (in_array($action, ['viewed', 'opened'], true)) {
                $recent = $db->get('crm_case_participants', ['created_at'], [
                    'AND' => ['case_ref' => $caseRef, 'staff_id' => $staffId, 'action' => $action],
                    'ORDER' => ['id' => 'DESC'],
                ]);
                if ($recent && (time() - strtotime((string) $recent['created_at'])) < 60) { return; }
            }
            if ($staffName === '') {
                try {
                    $u = $db->get('users', ['first_name', 'last_name', 'title'], ['user_id' => $staffId]);
                    if ($u) { $staffName = trim(((string) ($u['title'] ?? '')) ?: (((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? '')))); }
                } catch (\Throwable $e) {}
            }
            $db->insert('crm_case_participants', [
                'case_ref'   => $caseRef,
                'staff_id'   => $staffId,
                'staff_name' => $staffName !== '' ? mb_substr($staffName, 0, 255) : null,
                'action'     => mb_substr($action, 0, 24),
                'detail'     => $detail !== '' ? mb_substr($detail, 0, 255) : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            // First toucher with no owner becomes the owner (soft).
            if (in_array($action, ['assigned', 'took_over', 'attended', 'replied'], true)) {
                try {
                    $c = $db->get('crm_cases', ['owner_staff_id'], ['case_ref' => $caseRef]);
                    if ($c && empty($c['owner_staff_id'])) {
                        $db->update('crm_cases', ['owner_staff_id' => $staffId, 'updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $caseRef]);
                    }
                } catch (\Throwable $e) {}
            }
        } catch (\Throwable $e) {
            error_log('crm_case_participant_add: ' . $e->getMessage());
        }
    }
}

if (!function_exists('crm_case_resolve')) {
    /**
     * Mark a case resolved: stamp resolved_by + resolved_at (the "who solved it and
     * when"), set status, and log a 'resolved' participant row. Idempotent — a
     * second resolve won't overwrite the original resolver/time. Returns bool.
     */
    function crm_case_resolve($db, string $caseRef, string $staffId, string $note = ''): bool
    {
        if ($caseRef === '' || $staffId === '') { return false; }
        try {
            crm_case_ensure_schema($db);
            $c = $db->get('crm_cases', ['id', 'status', 'resolved_at'], ['case_ref' => $caseRef]);
            if (!$c) { return false; }
            if (!empty($c['resolved_at']) && $c['status'] === 'resolved') {
                return true; // already resolved — don't re-stamp
            }
            $now = date('Y-m-d H:i:s');
            $db->update('crm_cases', [
                'status'      => 'resolved',
                'resolved_by' => $staffId,
                'resolved_at' => $now,
                'updated_at'  => $now,
            ], ['case_ref' => $caseRef]);
            crm_case_participant_add($db, $caseRef, $staffId, 'resolved', $note);
            return true;
        } catch (\Throwable $e) {
            error_log('crm_case_resolve: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('crm_case_note')) {
    /**
     * Add an INTERNAL note to a case — visible to all staff on the case (in the
     * participant trail), never sent to the customer. The core "add notes for other
     * staff to see" action. Returns bool.
     */
    function crm_case_note($db, string $caseRef, string $staffId, string $note): bool
    {
        $note = trim($note);
        if ($caseRef === '' || $staffId === '' || $note === '') { return false; }
        try {
            crm_case_ensure_schema($db);
            if (!$db->has('crm_cases', ['case_ref' => $caseRef])) { return false; }
            crm_case_participant_add($db, $caseRef, $staffId, 'note', $note);
            $db->update('crm_cases', ['updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $caseRef]);
            return true;
        } catch (\Throwable $e) { error_log('crm_case_note: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('crm_case_assign')) {
    /**
     * Assign (or re-assign) a case to a staff member — sets owner_staff_id and logs
     * an 'assigned' trail entry naming who did it + to whom. Pass $toStaffId='' to
     * unassign. Returns bool.
     */
    function crm_case_assign($db, string $caseRef, string $toStaffId, string $byStaffId): bool
    {
        if ($caseRef === '') { return false; }
        try {
            crm_case_ensure_schema($db);
            if (!$db->has('crm_cases', ['case_ref' => $caseRef])) { return false; }
            $db->update('crm_cases', ['owner_staff_id' => $toStaffId !== '' ? $toStaffId : null, 'updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $caseRef]);
            $toName = '';
            if ($toStaffId !== '') {
                try { $u = $db->get('users', ['first_name', 'last_name'], ['user_id' => $toStaffId]); if ($u) { $toName = trim(((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? ''))); } } catch (\Throwable $e) {}
            }
            $detail = $toStaffId === '' ? 'unassigned' : ('assigned to ' . ($toName !== '' ? $toName : $toStaffId));
            crm_case_participant_add($db, $caseRef, $byStaffId !== '' ? $byStaffId : ($toStaffId ?: 'system'), 'assigned', $detail);
            return true;
        } catch (\Throwable $e) { error_log('crm_case_assign: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('crm_case_set_status')) {
    /**
     * Change a case's status (open|pending|resolved|closed) + log it. Resolving goes
     * through crm_case_resolve (stamps resolved_by/at); reopening clears the stamp.
     * Returns bool.
     */
    function crm_case_set_status($db, string $caseRef, string $status, string $staffId): bool
    {
        $status = strtolower(trim($status));
        if ($caseRef === '' || !in_array($status, ['open', 'pending', 'resolved', 'closed'], true)) { return false; }
        try {
            crm_case_ensure_schema($db);
            $c = $db->get('crm_cases', ['status'], ['case_ref' => $caseRef]);
            if (!$c) { return false; }
            if ($status === 'resolved') { return crm_case_resolve($db, $caseRef, $staffId !== '' ? $staffId : 'system'); }
            $now = date('Y-m-d H:i:s');
            $patch = ['status' => $status, 'updated_at' => $now];
            $action = 'status';
            if ($status === 'closed') { $patch['closed_by'] = $staffId ?: null; $patch['closed_at'] = $now; $action = 'closed'; }
            if ($status === 'open' && in_array((string) $c['status'], ['resolved', 'closed'], true)) {
                // Reopen: clear the resolution stamp so timing/metrics stay honest.
                $patch['resolved_by'] = null; $patch['resolved_at'] = null; $patch['closed_by'] = null; $patch['closed_at'] = null;
                $action = 'reopened';
            }
            $db->update('crm_cases', $patch, ['case_ref' => $caseRef]);
            crm_case_participant_add($db, $caseRef, $staffId !== '' ? $staffId : 'system', $action, 'status → ' . $status);
            return true;
        } catch (\Throwable $e) { error_log('crm_case_set_status: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('crm_case_set_priority')) {
    /** Change a case priority (low|normal|high|urgent) + log it. Returns bool. */
    function crm_case_set_priority($db, string $caseRef, string $priority, string $staffId): bool
    {
        $priority = strtolower(trim($priority));
        if ($caseRef === '' || !in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) { return false; }
        try {
            crm_case_ensure_schema($db);
            if (!$db->has('crm_cases', ['case_ref' => $caseRef])) { return false; }
            $db->update('crm_cases', ['priority' => $priority, 'updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $caseRef]);
            crm_case_participant_add($db, $caseRef, $staffId !== '' ? $staffId : 'system', 'priority', 'priority → ' . $priority);
            return true;
        } catch (\Throwable $e) { error_log('crm_case_set_priority: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('crm_staff_list')) {
    /** Active staff/admins eligible to own a case (for the assign dropdown). */
    function crm_staff_list($db): array
    {
        try {
            $rows = $db->select('users', ['user_id', 'first_name', 'last_name', 'email'],
                ['AND' => ['role' => ['admin', 'employee'], 'status' => 'active'], 'ORDER' => ['first_name' => 'ASC'], 'LIMIT' => 200]) ?: [];
            return array_map(fn($u) => [
                'id' => (string) $u['user_id'],
                'name' => trim(((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? ''))) ?: (string) $u['email'],
            ], $rows);
        } catch (\Throwable $e) { return []; }
    }
}

if (!function_exists('crm_case_get')) {
    /** Fetch a case row + its participants (chronological). Null if not found. */
    function crm_case_get($db, string $caseRef): ?array
    {
        try {
            crm_case_ensure_schema($db);
            $case = $db->get('crm_cases', '*', ['case_ref' => $caseRef]);
            if (!$case) { return null; }
            $case['participants'] = $db->select('crm_case_participants', '*', [
                'case_ref' => $caseRef, 'ORDER' => ['id' => 'ASC'],
            ]) ?: [];
            $case['tags'] = crm_case_tags($db, $caseRef);
            return $case;
        } catch (\Throwable $e) {
            error_log('crm_case_get: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('crm_case_first_response')) {
    /**
     * First STAFF response on a case (the first participant action that is a real
     * reply/takeover, not a passive 'viewed'/'opened'). Returns the datetime or ''.
     * Powers "staff response time" tracking.
     */
    function crm_case_first_response($db, string $caseRef): string
    {
        try {
            $row = $db->get('crm_case_participants', ['created_at'], [
                'AND' => ['case_ref' => $caseRef, 'action' => ['replied', 'resolved', 'takeover', 'assigned', 'note']],
                'ORDER' => ['id' => 'ASC'],
            ]);
            return $row ? (string) $row['created_at'] : '';
        } catch (\Throwable $e) { return ''; }
    }
}

if (!function_exists('crm_cases_list')) {
    /**
     * The unified CASE LIST — every tracked conversation (any channel), newest-first,
     * with the customer, origin channel, owner, and computed timing (first response +
     * resolution). This is the tracking screen: "who handled what, who solved it and
     * when". $filter: all|open|pending|resolved|closed|unassigned|mine. Fail-soft.
     */
    function crm_cases_list($db, string $filter = 'all', string $me = '', string $q = '', int $limit = 200): array
    {
        $out = [];
        try {
            crm_case_ensure_schema($db);
            $where = [];
            if (in_array($filter, ['open', 'pending', 'resolved', 'closed'], true)) { $where['status'] = $filter; }
            elseif ($filter === 'unassigned') { $where['OR'] = ['owner_staff_id' => null, 'owner_staff_id' => '']; }
            elseif ($filter === 'mine' && $me !== '') { $where['owner_staff_id'] = $me; }
            if ($q !== '') {
                $where['OR #search'] = [
                    'case_ref[~]' => $q, 'contact_name[~]' => $q, 'contact_email[~]' => $q,
                    'contact_phone[~]' => $q, 'subject[~]' => $q, 'booking_invoice[~]' => $q,
                ];
            }
            $where['ORDER'] = ['updated_at' => 'DESC'];
            $where['LIMIT'] = $limit;
            $rows = $db->select('crm_cases',
                ['case_ref', 'subject', 'contact_name', 'contact_email', 'contact_phone', 'contact_user_id',
                 'channel', 'origin', 'conv_id', 'ticket_id', 'booking_invoice', 'priority', 'status',
                 'owner_staff_id', 'resolved_by', 'resolved_at', 'created_at', 'updated_at'], $where) ?: [];
            foreach ($rows as $r) {
                $ref = (string) $r['case_ref'];
                $first = crm_case_first_response($db, $ref);
                $created = (string) ($r['created_at'] ?? '');
                $respMins = ($first !== '' && $created !== '') ? max(0, (int) round((strtotime($first) - strtotime($created)) / 60)) : null;
                $resMins  = (!empty($r['resolved_at']) && $created !== '') ? max(0, (int) round((strtotime((string) $r['resolved_at']) - strtotime($created)) / 60)) : null;
                // The screen to open this case (chat→conv route, else case-ref route).
                $url = !empty($r['conv_id'])
                    ? (root . admin . '/crm/case/' . (int) $r['conv_id'])
                    : (root . admin . '/crm/case/ref/' . rawurlencode($ref));
                $out[] = array_merge($r, [
                    'first_response_at' => $first,
                    'response_mins' => $respMins,
                    'resolution_mins' => $resMins,
                    'url' => $url,
                    'tags' => function_exists('crm_case_tags') ? crm_case_tags($db, $ref) : [],
                ]);
            }
        } catch (\Throwable $e) { error_log('crm_cases_list: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('crm_cases_counts')) {
    /** Status counts for the cases-list filter chips. */
    function crm_cases_counts($db): array
    {
        $c = ['all' => 0, 'open' => 0, 'pending' => 0, 'resolved' => 0, 'closed' => 0, 'unassigned' => 0];
        try {
            $c['all'] = (int) $db->count('crm_cases', ['case_ref[!]' => null]);
            foreach (['open', 'pending', 'resolved', 'closed'] as $s) { $c[$s] = (int) $db->count('crm_cases', ['status' => $s]); }
            $c['unassigned'] = (int) $db->count('crm_cases', ['AND' => ['status' => ['open', 'pending'], 'OR' => ['owner_staff_id' => null, 'owner_staff_id' => '']]]);
        } catch (\Throwable $e) {}
        return $c;
    }
}

if (!function_exists('crm_cases_merge')) {
    /**
     * MERGE multiple cases into ONE conversation. Folds each loser case's touchpoints
     * — its ticket link, chat conv, email messages, tags and participant trail — into
     * the survivor, then closes the loser (status 'closed', pointer note). This is how
     * a WhatsApp number split across 3 cases, or an email + ticket + chat for the same
     * issue, become one tracked thread. Returns ['ok','merged'=>n,'survivor'=>ref].
     *
     * $survivorRef: the case to keep. $loserRefs: array of case_refs to fold in.
     */
    function crm_cases_merge($db, string $survivorRef, array $loserRefs, string $staffId = ''): array
    {
        $survivorRef = trim($survivorRef);
        $out = ['ok' => false, 'merged' => 0, 'survivor' => $survivorRef, 'reason' => ''];
        if ($survivorRef === '') { $out['reason'] = 'no survivor'; return $out; }
        try {
            crm_case_ensure_schema($db);
            $survivor = $db->get('crm_cases', '*', ['case_ref' => $survivorRef]);
            if (!$survivor) { $out['reason'] = 'survivor not found'; return $out; }
            foreach ($loserRefs as $loserRef) {
                $loserRef = trim((string) $loserRef);
                if ($loserRef === '' || $loserRef === $survivorRef) { continue; }
                $loser = $db->get('crm_cases', '*', ['case_ref' => $loserRef]);
                if (!$loser) { continue; }
                // Re-point touchpoints that key off case_ref to the survivor.
                try { $db->update('crm_email_messages', ['case_ref' => $survivorRef], ['case_ref' => $loserRef]); } catch (\Throwable $e) {}
                try { $db->update('tickets', ['case_ref' => $survivorRef], ['case_ref' => $loserRef]); } catch (\Throwable $e) {}
                try { $db->update('gia_conversations', ['case_ref' => $survivorRef], ['case_ref' => $loserRef]); } catch (\Throwable $e) {}
                // Move tags (ignore dupes) + the participant history.
                try {
                    $tags = $db->select('crm_case_tags', ['tag'], ['case_ref' => $loserRef]) ?: [];
                    foreach ($tags as $t) {
                        $tag = (string) $t['tag'];
                        if (!$db->has('crm_case_tags', ['AND' => ['case_ref' => $survivorRef, 'tag' => $tag]])) {
                            $db->update('crm_case_tags', ['case_ref' => $survivorRef], ['AND' => ['case_ref' => $loserRef, 'tag' => $tag]]);
                        } else {
                            $db->delete('crm_case_tags', ['AND' => ['case_ref' => $loserRef, 'tag' => $tag]]);
                        }
                    }
                } catch (\Throwable $e) {}
                try { $db->update('crm_case_participants', ['case_ref' => $survivorRef], ['case_ref' => $loserRef]); } catch (\Throwable $e) {}
                // If the survivor lacks a booking/contact the loser has, inherit it.
                $patch = [];
                foreach (['booking_invoice', 'contact_email', 'contact_phone', 'contact_user_id', 'contact_name'] as $f) {
                    if (empty($survivor[$f]) && !empty($loser[$f])) { $patch[$f] = $loser[$f]; $survivor[$f] = $loser[$f]; }
                }
                if ($patch) { try { $db->update('crm_cases', $patch, ['case_ref' => $survivorRef]); } catch (\Throwable $e) {} }
                // Close the loser with a pointer.
                try {
                    $db->update('crm_cases', [
                        'status' => 'closed', 'closed_by' => $staffId !== '' ? $staffId : null,
                        'closed_at' => date('Y-m-d H:i:s'), 'subject' => '↳ merged into ' . $survivorRef,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ], ['case_ref' => $loserRef]);
                } catch (\Throwable $e) {}
                // Audit on the survivor's trail.
                if (function_exists('crm_case_participant_add') && $staffId !== '') {
                    crm_case_participant_add($db, $survivorRef, $staffId, 'merged', 'Merged ' . $loserRef . ' into this case');
                }
                $out['merged']++;
            }
            try { $db->update('crm_cases', ['updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $survivorRef]); } catch (\Throwable $e) {}
            $out['ok'] = $out['merged'] > 0;
            if (!$out['ok'] && $out['reason'] === '') { $out['reason'] = 'nothing to merge'; }
        } catch (\Throwable $e) { error_log('crm_cases_merge: ' . $e->getMessage()); $out['reason'] = 'error'; }
        return $out;
    }
}

if (!function_exists('crm_case_auto_assign')) {
    /**
     * Auto-assign a case to the least-loaded ONLINE agent eligible to work the inbox
     * (gap: routing). "Least-loaded" = fewest currently-open owned cases → naturally
     * balances without a cursor. Respects an optional team-role scope (the mailbox's
     * team_role). Only assigns when the case has NO owner yet, and only to an online,
     * capable agent — never blind-assigns to someone offline. Returns the staff_id
     * assigned, or '' (left unassigned). Fail-soft; logs a 'assigned' participant.
     */
    function crm_case_auto_assign($db, string $caseRef, string $teamRole = ''): string
    {
        if ($caseRef === '') { return ''; }
        try {
            $case = $db->get('crm_cases', ['owner_staff_id'], ['case_ref' => $caseRef]);
            if (!$case || !empty($case['owner_staff_id'])) { return ''; } // already owned

            if (!function_exists('support_who_online')) { return ''; }
            $roster = \support_who_online($db);
            if (!is_array($roster) || $roster === []) { return ''; } // nobody online

            $candidates = [];
            foreach ($roster as $r) {
                $uid = (string) ($r['staff_id'] ?? ''); if ($uid === '') { continue; }
                // Must be able to work the inbox.
                if (function_exists('admin_user_can') && !\admin_user_can($db, $uid, 'crm_inbox', 'edit')) { continue; }
                // Optional team-role scope (the mailbox's routing target).
                if ($teamRole !== '') {
                    $u = $db->get('users', ['role', 'role_id'], ['user_id' => $uid]);
                    $slug = '';
                    if ($u && !empty($u['role_id'])) { $slug = (string) ($db->get('users_roles', ['slug'], ['id' => (int) $u['role_id']])['slug'] ?? ''); }
                    if ($slug === '' && $u) { $slug = strtolower((string) ($u['role'] ?? '')); }
                    if ($slug !== $teamRole) { continue; }
                }
                // Current open load for this agent.
                $load = (int) $db->count('crm_cases', ['AND' => ['owner_staff_id' => $uid, 'status[!]' => ['resolved', 'closed']]]);
                $candidates[$uid] = $load;
            }
            if (!$candidates) { return ''; }
            asort($candidates); // least-loaded first
            $pick = (string) array_key_first($candidates);

            $db->update('crm_cases', ['owner_staff_id' => $pick, 'updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $caseRef]);
            if (function_exists('crm_case_participant_add')) {
                crm_case_participant_add($db, $caseRef, $pick, 'assigned', 'auto-routed (least-loaded)');
            }
            return $pick;
        } catch (\Throwable $e) { error_log('crm_case_auto_assign: ' . $e->getMessage()); return ''; }
    }
}

if (!function_exists('crm_tag_normalise')) {
    /** Normalise a tag: lowercase, trim, collapse spaces, strip unsafe chars, ≤40. */
    function crm_tag_normalise(string $tag): string
    {
        $t = strtolower(trim($tag));
        $t = preg_replace('/\s+/', ' ', $t);
        $t = preg_replace('/[^a-z0-9 _\-]/', '', $t);
        return mb_substr(trim($t), 0, 40);
    }
}

if (!function_exists('crm_case_tags')) {
    /** The tags on a case (array of strings, alpha order). */
    function crm_case_tags($db, string $caseRef): array
    {
        try {
            $rows = $db->select('crm_case_tags', ['tag'], ['case_ref' => $caseRef, 'ORDER' => ['tag' => 'ASC']]) ?: [];
            return array_map(fn($r) => (string) $r['tag'], $rows);
        } catch (\Throwable $e) { error_log('crm_case_tags: ' . $e->getMessage()); return []; }
    }
}

if (!function_exists('crm_case_tag_add')) {
    /** Add a tag to a case (idempotent via the UNIQUE key). Returns the clean tag or ''. */
    function crm_case_tag_add($db, string $caseRef, string $tag, string $staffId = ''): string
    {
        $t = crm_tag_normalise($tag);
        if ($caseRef === '' || $t === '') { return ''; }
        try {
            crm_case_ensure_schema($db);
            if (!$db->has('crm_case_tags', ['AND' => ['case_ref' => $caseRef, 'tag' => $t]])) {
                $db->insert('crm_case_tags', [
                    'case_ref' => $caseRef, 'tag' => $t,
                    'created_by' => $staffId !== '' ? $staffId : null,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            }
            return $t;
        } catch (\Throwable $e) { error_log('crm_case_tag_add: ' . $e->getMessage()); return ''; }
    }
}

if (!function_exists('crm_case_tag_remove')) {
    function crm_case_tag_remove($db, string $caseRef, string $tag): bool
    {
        $t = crm_tag_normalise($tag);
        if ($caseRef === '' || $t === '') { return false; }
        try { $db->delete('crm_case_tags', ['AND' => ['case_ref' => $caseRef, 'tag' => $t]]); return true; }
        catch (\Throwable $e) { error_log('crm_case_tag_remove: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('crm_tags_all')) {
    /** All distinct tags in use (for filter dropdowns), with case counts. */
    function crm_tags_all($db, int $limit = 100): array
    {
        try {
            $rows = $db->query("SELECT tag, COUNT(*) n FROM crm_case_tags GROUP BY tag ORDER BY n DESC, tag ASC LIMIT " . (int) $limit)->fetchAll(\PDO::FETCH_ASSOC);
            return $rows ?: [];
        } catch (\Throwable $e) { error_log('crm_tags_all: ' . $e->getMessage()); return []; }
    }
}

if (!function_exists('crm_case_presence_touch')) {
    /**
     * Record/refresh that $staffId is viewing (or 'replying' to) $caseRef right now.
     * Heartbeat: upsert last_beat. Call on case open + periodically from the page.
     * Returns the list of OTHER staff currently present (fresh within the window),
     * so the caller can show a collision warning. Fail-soft.
     */
    function crm_case_presence_touch($db, string $caseRef, string $staffId, string $staffName = '', string $mode = 'viewing'): array
    {
        if ($caseRef === '' || $staffId === '') { return []; }
        try {
            crm_case_ensure_schema($db);
            $now = date('Y-m-d H:i:s');
            $mode = in_array($mode, ['viewing', 'replying'], true) ? $mode : 'viewing';
            if ($db->has('crm_case_presence', ['AND' => ['case_ref' => $caseRef, 'staff_id' => $staffId]])) {
                $db->update('crm_case_presence', ['last_beat' => $now, 'mode' => $mode, 'staff_name' => $staffName !== '' ? $staffName : null], ['AND' => ['case_ref' => $caseRef, 'staff_id' => $staffId]]);
            } else {
                $db->insert('crm_case_presence', ['case_ref' => $caseRef, 'staff_id' => $staffId, 'staff_name' => $staffName !== '' ? $staffName : null, 'mode' => $mode, 'last_beat' => $now]);
            }
            return crm_case_presence_others($db, $caseRef, $staffId);
        } catch (\Throwable $e) { error_log('crm_case_presence_touch: ' . $e->getMessage()); return []; }
    }
}

if (!function_exists('crm_case_presence_others')) {
    /** Other staff present on a case within the freshness window (default 35s). */
    function crm_case_presence_others($db, string $caseRef, string $exceptStaffId, int $windowSec = 35): array
    {
        try {
            $cut = date('Y-m-d H:i:s', time() - $windowSec);
            $rows = $db->select('crm_case_presence', ['staff_id', 'staff_name', 'mode'], [
                'AND' => ['case_ref' => $caseRef, 'staff_id[!]' => $exceptStaffId, 'last_beat[>=]' => $cut],
            ]) ?: [];
            return array_map(fn($r) => [
                'staff_id' => (string) $r['staff_id'],
                'name'     => (string) ($r['staff_name'] ?: $r['staff_id']),
                'mode'     => (string) $r['mode'],
            ], $rows);
        } catch (\Throwable $e) { error_log('crm_case_presence_others: ' . $e->getMessage()); return []; }
    }
}

if (!function_exists('crm_case_presence_leave')) {
    /** Remove a staffer's presence (on explicit leave). Also GC's stale rows. */
    function crm_case_presence_leave($db, string $caseRef, string $staffId): void
    {
        try {
            if ($caseRef !== '' && $staffId !== '') { $db->delete('crm_case_presence', ['AND' => ['case_ref' => $caseRef, 'staff_id' => $staffId]]); }
            // Opportunistic GC of rows older than 10 min.
            $db->delete('crm_case_presence', ['last_beat[<]' => date('Y-m-d H:i:s', time() - 600)]);
        } catch (\Throwable $e) { error_log('crm_case_presence_leave: ' . $e->getMessage()); }
    }
}

if (!function_exists('crm_case_by_portal_token')) {
    /**
     * Customer-safe case view by public portal token: the case status + resolution,
     * a SANITISED timeline (status milestones only — never internal notes/staff ids)
     * and the email thread (in/out, no drafts). For the public status page. Null if
     * the token is unknown. Fail-soft.
     */
    function crm_case_by_portal_token($db, string $token): ?array
    {
        $token = preg_replace('/[^a-f0-9]/', '', strtolower($token));
        if ($token === '') { return null; }
        try {
            crm_case_ensure_schema($db);
            $case = $db->get('crm_cases', ['case_ref', 'subject', 'status', 'priority', 'channel', 'contact_name', 'created_at', 'resolved_at'], ['portal_token' => $token]);
            if (!$case) { return null; }
            // Customer-safe milestones: opened + resolved + any 'escalated'. We do NOT
            // expose internal notes, staff names/ids, or the full participant trail.
            $milestones = [['label' => 'Received', 'at' => (string) $case['created_at']]];
            if (!empty($case['resolved_at'])) { $milestones[] = ['label' => 'Resolved', 'at' => (string) $case['resolved_at']]; }
            // Email thread (in/out only), if any — body shown to the customer who owns it.
            $emails = [];
            try {
                $emails = $db->select('crm_email_messages', ['direction', 'subject', 'body_text', 'sent_at', 'created_at'],
                    ['AND' => ['case_ref' => $case['case_ref'], 'direction' => ['in', 'out']], 'ORDER' => ['id' => 'ASC'], 'LIMIT' => 50]) ?: [];
            } catch (\Throwable $e) {}
            return ['case' => $case, 'milestones' => $milestones, 'emails' => $emails];
        } catch (\Throwable $e) { error_log('crm_case_by_portal_token: ' . $e->getMessage()); return null; }
    }
}
