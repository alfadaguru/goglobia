<?php
// app/lib/crm/macros.php — Care CRM macros + bulk actions.
//
// A MACRO is a saved set of actions applied to a case in one click: set status,
// assign to me, add tags, add an internal note. BULK actions apply a subset of the
// same primitives to many selected cases at once. Both reuse the existing case
// engine (crm_case_resolve, crm_case_tag_add, participant log) — no new case logic,
// just orchestration. Bootstrap lib — no @$SECURE; global + guarded; fail-soft.

if (!function_exists('crm_macros_ensure_schema')) {
    function crm_macros_ensure_schema($db): void
    {
        static $done = false;
        if ($done) { return; }
        $done = true;
        try {
            $db->query("CREATE TABLE IF NOT EXISTS `crm_macros` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `title` VARCHAR(120) NOT NULL,
                `actions` TEXT NOT NULL,
                `created_by` VARCHAR(255) DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) { error_log('crm_macros_ensure_schema: ' . $e->getMessage()); }
    }
}

if (!function_exists('crm_macro_actions_sanitise')) {
    /**
     * Whitelist + normalise a macro's action set. Accepted keys:
     *   set_status (open|pending|resolved|close), assign_me (bool), add_tags (csv),
     *   note (string). Unknown keys dropped. Returns a clean assoc array.
     */
    function crm_macro_actions_sanitise(array $in): array
    {
        $out = [];
        $st = strtolower(trim((string) ($in['set_status'] ?? '')));
        if (in_array($st, ['open', 'pending', 'resolved', 'close'], true)) { $out['set_status'] = $st; }
        if (!empty($in['assign_me'])) { $out['assign_me'] = true; }
        $tags = [];
        foreach (explode(',', (string) ($in['add_tags'] ?? '')) as $t) {
            $t = function_exists('crm_tag_normalise') ? crm_tag_normalise($t) : strtolower(trim($t));
            if ($t !== '') { $tags[] = $t; }
        }
        if ($tags) { $out['add_tags'] = array_values(array_unique($tags)); }
        $note = trim((string) ($in['note'] ?? ''));
        if ($note !== '') { $out['note'] = mb_substr($note, 0, 500); }
        return $out;
    }
}

if (!function_exists('crm_macro_apply')) {
    /**
     * Apply a sanitised action set to ONE case as $staffId. Reuses the case engine
     * for each primitive; status 'resolved' goes through crm_case_resolve (so
     * resolved_by/at are stamped). Returns a list of applied action labels.
     */
    function crm_macro_apply($db, string $caseRef, array $actions, string $staffId): array
    {
        $done = [];
        if ($caseRef === '') { return $done; }
        try {
            // $actions arrives already-sanitised from storage (add_tags is an ARRAY).
            // Re-sanitising here would stringify that array ("Array") — so normalise
            // only the shapes we rely on, without re-running the CSV parser.
            if (isset($actions['set_status'])) { $actions['set_status'] = strtolower(trim((string) $actions['set_status'])); }
            if (isset($actions['add_tags']) && !is_array($actions['add_tags'])) {
                // tolerate a legacy CSV string too
                $actions['add_tags'] = array_filter(array_map('trim', explode(',', (string) $actions['add_tags'])));
            }

            if (!empty($actions['assign_me']) && $staffId !== '') {
                $db->update('crm_cases', ['owner_staff_id' => $staffId, 'updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $caseRef]);
                if (function_exists('crm_case_participant_add')) { crm_case_participant_add($db, $caseRef, $staffId, 'assigned', 'macro'); }
                $done[] = 'assigned to me';
            }
            foreach (($actions['add_tags'] ?? []) as $t) {
                if (function_exists('crm_case_tag_add')) { crm_case_tag_add($db, $caseRef, $t, $staffId); $done[] = 'tag:' . $t; }
            }
            if (!empty($actions['note']) && function_exists('crm_case_participant_add')) {
                crm_case_participant_add($db, $caseRef, $staffId, 'note', $actions['note']);
                $done[] = 'note';
            }
            if (!empty($actions['set_status'])) {
                // Normalise the legacy 'close' token to the canonical 'closed' used by
                // crm_case_set_status + the cases list filters/counts (consistency).
                $s = $actions['set_status'] === 'close' ? 'closed' : $actions['set_status'];
                if ($s === 'resolved' && function_exists('crm_case_resolve')) {
                    crm_case_resolve($db, $caseRef, $staffId, 'macro');
                } else {
                    $fields = ['status' => $s, 'updated_at' => date('Y-m-d H:i:s')];
                    if ($s === 'closed') { $fields['closed_by'] = $staffId; $fields['closed_at'] = date('Y-m-d H:i:s'); }
                    $db->update('crm_cases', $fields, ['case_ref' => $caseRef]);
                    if (function_exists('crm_case_participant_add')) { crm_case_participant_add($db, $caseRef, $staffId, $s === 'closed' ? 'closed' : 'note', 'status→' . $s . ' (macro)'); }
                }
                $done[] = 'status→' . $s;
            }
        } catch (\Throwable $e) { error_log('crm_macro_apply: ' . $e->getMessage()); }
        return $done;
    }
}

if (!function_exists('crm_bulk_apply')) {
    /**
     * Apply a single action to many cases (by case_ref list). $action ∈ resolve |
     * assign_me | tag | close. Returns ['done'=>n, 'total'=>m]. Reuses the engine.
     */
    function crm_bulk_apply($db, array $caseRefs, string $action, string $staffId, string $arg = ''): array
    {
        $out = ['done' => 0, 'total' => 0];
        $refs = array_values(array_filter(array_unique(array_map(fn($r) => preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) $r)), $caseRefs))));
        $refs = array_slice($refs, 0, 500); // bound a bulk op
        $out['total'] = count($refs);
        foreach ($refs as $ref) {
            try {
                if ($action === 'resolve' && function_exists('crm_case_resolve')) {
                    if (crm_case_resolve($db, $ref, $staffId, 'bulk')) { $out['done']++; }
                } elseif ($action === 'assign_me' && $staffId !== '') {
                    $db->update('crm_cases', ['owner_staff_id' => $staffId, 'updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $ref]);
                    if (function_exists('crm_case_participant_add')) { crm_case_participant_add($db, $ref, $staffId, 'assigned', 'bulk'); }
                    $out['done']++;
                } elseif ($action === 'tag' && $arg !== '' && function_exists('crm_case_tag_add')) {
                    if (crm_case_tag_add($db, $ref, $arg, $staffId) !== '') { $out['done']++; }
                } elseif ($action === 'close') {
                    // 'closed' (not 'close') — must match crm_case_set_status / the cases
                    // list filters + counts, or a bulk-closed case lands in a different
                    // bucket than one closed from the case screen.
                    $db->update('crm_cases', ['status' => 'closed', 'closed_by' => $staffId, 'closed_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')], ['case_ref' => $ref]);
                    if (function_exists('crm_case_participant_add')) { crm_case_participant_add($db, $ref, $staffId, 'closed', 'bulk'); }
                    $out['done']++;
                }
            } catch (\Throwable $e) { error_log('crm_bulk_apply(' . $ref . '): ' . $e->getMessage()); }
        }
        return $out;
    }
}

if (!function_exists('crm_macros_list')) {
    function crm_macros_list($db): array
    {
        try { crm_macros_ensure_schema($db); return $db->select('crm_macros', '*', ['ORDER' => ['title' => 'ASC'], 'LIMIT' => 200]) ?: []; }
        catch (\Throwable $e) { error_log('crm_macros_list: ' . $e->getMessage()); return []; }
    }
}
