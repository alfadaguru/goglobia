<?php
// app/lib/crm/csat.php — Care CRM customer-satisfaction (CSAT) survey.
//
// On case resolution we create a per-case survey token and (optionally) email the
// customer a rating link. They rate 1–5 on a PUBLIC token-scoped page (no login);
// the score is stored and surfaced in reports. One survey per case, one score per
// survey (re-rating updates the same row). Bootstrap lib — no @$SECURE guard;
// global + function_exists-guarded; fail-soft.

if (!function_exists('crm_csat_ensure_schema')) {
    function crm_csat_ensure_schema($db): void
    {
        static $done = false;
        if ($done) { return; }
        $done = true;
        try {
            $db->query("CREATE TABLE IF NOT EXISTS `crm_csat` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `case_ref` VARCHAR(20) NOT NULL,
                `token` VARCHAR(64) NOT NULL,
                `contact_email` VARCHAR(255) DEFAULT NULL,
                `agent_id` VARCHAR(255) DEFAULT NULL,
                `score` TINYINT DEFAULT NULL,
                `comment` VARCHAR(1000) DEFAULT NULL,
                `sent_at` DATETIME DEFAULT NULL,
                `rated_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_case` (`case_ref`),
                UNIQUE KEY `uq_token` (`token`),
                KEY `idx_score` (`score`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) { error_log('crm_csat_ensure_schema: ' . $e->getMessage()); }
    }
}

if (!function_exists('crm_csat_request')) {
    /**
     * Create (or reuse) a CSAT survey for a resolved case and email the customer a
     * rating link. Idempotent per case (UNIQUE case_ref) — a re-resolve won't spam a
     * second survey. Returns the survey token or '' on failure / no email.
     */
    function crm_csat_request($db, string $caseRef, string $contactEmail = '', string $agentId = ''): string
    {
        if ($caseRef === '') { return ''; }
        try {
            crm_csat_ensure_schema($db);
            $row = $db->get('crm_csat', ['token', 'sent_at'], ['case_ref' => $caseRef]);
            if ($row) {
                $token = (string) $row['token'];
            } else {
                try { $token = bin2hex(random_bytes(16)); }
                catch (\Throwable $e) { $token = md5($caseRef . uniqid('', true)); }
                $db->insert('crm_csat', [
                    'case_ref'      => $caseRef,
                    'token'         => $token,
                    'contact_email' => $contactEmail !== '' ? $contactEmail : null,
                    'agent_id'      => $agentId !== '' ? $agentId : null,
                    'created_at'    => date('Y-m-d H:i:s'),
                ]);
            }

            // Email the link once (only if we have an address and haven't sent yet).
            if ($contactEmail !== '' && empty($row['sent_at']) && function_exists('SENDEMAIL')
                && filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
                $base = defined('root') ? root : '/';
                $link = $base . 'crm/rate/' . $token;
                $body = '<p>Thanks for contacting GoGlobia. Your request (' . htmlspecialchars($caseRef)
                      . ') has been resolved.</p><p>How did we do? <a href="' . htmlspecialchars($link)
                      . '">Rate your experience</a> — it takes 5 seconds.</p>';
                try {
                    \SENDEMAIL($contactEmail, 'Customer', 'How did we do? (' . $caseRef . ')', $body);
                    $db->update('crm_csat', ['sent_at' => date('Y-m-d H:i:s')], ['case_ref' => $caseRef]);
                } catch (\Throwable $e) { error_log('crm_csat_request send: ' . $e->getMessage()); }
            }
            return $token;
        } catch (\Throwable $e) { error_log('crm_csat_request: ' . $e->getMessage()); return ''; }
    }
}

if (!function_exists('crm_csat_get_by_token')) {
    /** Fetch a survey by its public token (for the rating page). Null if unknown. */
    function crm_csat_get_by_token($db, string $token): ?array
    {
        $token = preg_replace('/[^a-f0-9]/', '', strtolower($token));
        if ($token === '') { return null; }
        try { return $db->get('crm_csat', '*', ['token' => $token]) ?: null; }
        catch (\Throwable $e) { error_log('crm_csat_get_by_token: ' . $e->getMessage()); return null; }
    }
}

if (!function_exists('crm_csat_submit')) {
    /** Record a rating (1–5) + optional comment against a token. Idempotent-updates. */
    function crm_csat_submit($db, string $token, int $score, string $comment = ''): bool
    {
        $token = preg_replace('/[^a-f0-9]/', '', strtolower($token));
        if ($token === '' || $score < 1 || $score > 5) { return false; }
        try {
            crm_csat_ensure_schema($db);
            $row = $db->get('crm_csat', ['id'], ['token' => $token]);
            if (!$row) { return false; }
            $db->update('crm_csat', [
                'score'    => $score,
                'comment'  => $comment !== '' ? mb_substr($comment, 0, 1000) : null,
                'rated_at' => date('Y-m-d H:i:s'),
            ], ['token' => $token]);
            return true;
        } catch (\Throwable $e) { error_log('crm_csat_submit: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('crm_csat_summary')) {
    /**
     * CSAT stats for a window (by rated_at): count, avg score, % satisfied (4-5),
     * and the 1–5 distribution. Fail-soft empty shape.
     */
    function crm_csat_summary($db, string $fromSql, string $toSql): array
    {
        $out = ['responses' => 0, 'avg' => null, 'satisfied_pct' => null, 'dist' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0]];
        try {
            crm_csat_ensure_schema($db);
            $rows = $db->select('crm_csat', ['score'], [
                'AND' => ['rated_at[<>]' => [$fromSql, $toSql], 'score[!]' => null], 'LIMIT' => 50000,
            ]) ?: [];
            $sum = 0; $sat = 0;
            foreach ($rows as $r) {
                $s = (int) $r['score']; if ($s < 1 || $s > 5) { continue; }
                $out['dist'][$s]++; $sum += $s; if ($s >= 4) { $sat++; }
            }
            $out['responses'] = count($rows);
            if ($out['responses'] > 0) {
                $out['avg'] = round($sum / $out['responses'], 2);
                $out['satisfied_pct'] = round(100 * $sat / $out['responses'], 1);
            }
        } catch (\Throwable $e) { error_log('crm_csat_summary: ' . $e->getMessage()); }
        return $out;
    }
}
