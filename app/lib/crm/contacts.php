<?php
// app/lib/crm/contacts.php — Care CRM contact 360 depth + merge.
//
// Contacts in this CRM are email-keyed (derived from cases/emails/bookings, not a
// standalone table). "Merge" folds a duplicate email's history into a survivor
// email by re-pointing crm_cases + crm_email_messages, and logs the merge in
// crm_contact_merges (audit + so the loser email resolves forward). "360 depth"
// adds lifetime value (paid bookings) + case/CSAT rollups. Bootstrap lib — no
// @$SECURE; global + guarded; fail-soft.

if (!function_exists('crm_contacts_ensure_schema')) {
    function crm_contacts_ensure_schema($db): void
    {
        static $done = false;
        if ($done) { return; }
        $done = true;
        try {
            $db->query("CREATE TABLE IF NOT EXISTS `crm_contact_merges` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `loser_email` VARCHAR(255) NOT NULL,
                `survivor_email` VARCHAR(255) NOT NULL,
                `merged_by` VARCHAR(255) DEFAULT NULL,
                `cases_moved` INT NOT NULL DEFAULT 0,
                `emails_moved` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_loser` (`loser_email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) { error_log('crm_contacts_ensure_schema: ' . $e->getMessage()); }
    }
}

if (!function_exists('crm_contact_resolve_email')) {
    /** Follow any merge chain so a loser email resolves to its survivor (bounded). */
    function crm_contact_resolve_email($db, string $email): string
    {
        $email = strtolower(trim($email));
        if ($email === '') { return ''; }
        try {
            crm_contacts_ensure_schema($db);
            for ($i = 0; $i < 10; $i++) {
                $m = $db->get('crm_contact_merges', ['survivor_email'], ['loser_email' => $email, 'ORDER' => ['id' => 'DESC']]);
                if (!$m || strtolower((string) $m['survivor_email']) === $email) { break; }
                $email = strtolower((string) $m['survivor_email']);
            }
        } catch (\Throwable $e) { error_log('crm_contact_resolve_email: ' . $e->getMessage()); }
        return $email;
    }
}

if (!function_exists('crm_contact_merge')) {
    /**
     * Merge $loserEmail INTO $survivorEmail: re-point that contact's cases +
     * email messages to the survivor's email, and record the merge so the loser
     * resolves forward. Returns ['ok'=>bool, 'cases'=>n, 'emails'=>m]. Fail-soft.
     */
    function crm_contact_merge($db, string $loserEmail, string $survivorEmail, string $staffId = ''): array
    {
        $loser = strtolower(trim($loserEmail)); $survivor = strtolower(trim($survivorEmail));
        $out = ['ok' => false, 'cases' => 0, 'emails' => 0];
        if ($loser === '' || $survivor === '' || $loser === $survivor) { return $out; }
        if (!filter_var($loser, FILTER_VALIDATE_EMAIL) || !filter_var($survivor, FILTER_VALIDATE_EMAIL)) { return $out; }
        try {
            crm_contacts_ensure_schema($db);
            // Re-point cases.
            try { $out['cases'] = (int) $db->update('crm_cases', ['contact_email' => $survivor], ['contact_email' => $loser])->rowCount(); }
            catch (\Throwable $e) { error_log('crm_contact_merge cases: ' . $e->getMessage()); }
            // Re-point email messages (from + to that address).
            try { $out['emails'] += (int) $db->update('crm_email_messages', ['from_email' => $survivor], ['from_email' => $loser])->rowCount(); } catch (\Throwable $e) {}
            try { $out['emails'] += (int) $db->update('crm_email_messages', ['to_email' => $survivor], ['to_email' => $loser])->rowCount(); } catch (\Throwable $e) {}
            // Record the merge (so the loser email resolves forward + for audit).
            $db->insert('crm_contact_merges', [
                'loser_email' => $loser, 'survivor_email' => $survivor,
                'merged_by' => $staffId !== '' ? $staffId : null,
                'cases_moved' => $out['cases'], 'emails_moved' => $out['emails'],
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $out['ok'] = true;
        } catch (\Throwable $e) { error_log('crm_contact_merge: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('crm_contact_360')) {
    /**
     * Deep 360 for a contact email: identity, lifetime value (sum of PAID bookings),
     * booking count, case counts (total/open/resolved), avg CSAT. Fail-soft shape.
     * Resolves the email forward through any merge first.
     */
    function crm_contact_360($db, string $email): array
    {
        $out = ['email' => '', 'name' => '', 'phone' => '', 'user_id' => '',
                'lifetime_value' => 0.0, 'currency' => '', 'bookings' => 0,
                'cases_total' => 0, 'cases_open' => 0, 'cases_resolved' => 0, 'csat_avg' => null];
        $email = function_exists('crm_contact_resolve_email') ? crm_contact_resolve_email($db, $email) : strtolower(trim($email));
        if ($email === '') { return $out; }
        $out['email'] = $email;
        try {
            $u = $db->get('users', ['user_id', 'first_name', 'last_name', 'phone'], ['email' => $email]);
            if ($u) {
                $out['user_id'] = (string) $u['user_id'];
                $out['name'] = trim(((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? '')));
                $out['phone'] = (string) ($u['phone'] ?? '');
            }
        } catch (\Throwable $e) {}
        // Lifetime value: sum of PAID bookings for this email.
        try {
            $bk = $db->select('bookings', ['price_markup', 'currency_markup', 'payment_status'], ['email' => $email, 'LIMIT' => 5000]) ?: [];
            $sum = 0.0; $cur = '';
            foreach ($bk as $b) {
                $out['bookings']++;
                if (strtolower((string) ($b['payment_status'] ?? '')) === 'paid') {
                    $sum += (float) ($b['price_markup'] ?? 0);
                    if ($cur === '') { $cur = (string) ($b['currency_markup'] ?? ''); }
                }
            }
            $out['lifetime_value'] = round($sum, 2); $out['currency'] = $cur;
        } catch (\Throwable $e) { error_log('crm_contact_360 bookings: ' . $e->getMessage()); }
        // Case rollups.
        try {
            $out['cases_total']    = (int) $db->count('crm_cases', ['contact_email' => $email]);
            $out['cases_open']     = (int) $db->count('crm_cases', ['AND' => ['contact_email' => $email, 'status[!]' => ['resolved', 'close']]]);
            $out['cases_resolved'] = (int) $db->count('crm_cases', ['AND' => ['contact_email' => $email, 'status' => 'resolved']]);
        } catch (\Throwable $e) {}
        // CSAT avg across this contact's cases.
        try {
            $refs = array_map(fn($r) => (string) $r['case_ref'], $db->select('crm_cases', ['case_ref'], ['contact_email' => $email, 'LIMIT' => 5000]) ?: []);
            if ($refs) {
                $scores = $db->select('crm_csat', ['score'], ['AND' => ['case_ref' => $refs, 'score[!]' => null]]) ?: [];
                if ($scores) { $out['csat_avg'] = round(array_sum(array_map(fn($r) => (int) $r['score'], $scores)) / count($scores), 2); }
            }
        } catch (\Throwable $e) {}
        return $out;
    }
}
