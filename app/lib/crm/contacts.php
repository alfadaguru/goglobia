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

if (!function_exists('crm_phone_norm')) {
    /**
     * Normalise a phone number to its last 10 significant digits for matching.
     * Handles +234 / 234 / 0 prefixes, spaces, dashes, brackets — so a WhatsApp
     * handle (+2348023456789), a stored country-code+number (234 / 08023456789)
     * and a plain 8023456789 all collapse to the same key (8023456789). Returns ''
     * if fewer than 7 digits remain (too short to match on).
     */
    function crm_phone_norm(string $raw): string
    {
        $d = preg_replace('/\D+/', '', $raw);
        if ($d === '' || strlen($d) < 7) { return ''; }
        return substr($d, -10); // last 10 — the local significant digits
    }
}

if (!function_exists('crm_user_resolve')) {
    /**
     * Resolve a conversation's contact to a REGISTERED user by email OR phone.
     * Email is the strong key; phone is normalised (crm_phone_norm) and matched on
     * the last-10-digits so country-code/leading-zero variations still match.
     * Returns the user row (user_id/name/email/phone) or [] if no match. Fail-soft.
     */
    function crm_user_resolve($db, string $email = '', string $phone = ''): array
    {
        // 1) Exact email match (strongest).
        $email = strtolower(trim($email));
        if ($email !== '') {
            try {
                $u = $db->get('users', ['user_id', 'first_name', 'last_name', 'email', 'phone', 'phone_country_code'], ['email' => $email]);
                if ($u) { return crm_user_shape($u, 'email'); }
            } catch (\Throwable $e) {}
        }
        // 2) Phone match (normalised last-10). Scan candidates ending in the same
        //    digits — bounded, and we confirm the normalised form in PHP.
        $pn = crm_phone_norm($phone);
        if ($pn !== '') {
            try {
                $cands = $db->select('users', ['user_id', 'first_name', 'last_name', 'email', 'phone', 'phone_country_code'],
                    ['AND' => ['phone[~]' => substr($pn, -7), 'phone[!]' => ''], 'LIMIT' => 50]) ?: [];
                foreach ($cands as $u) {
                    if (crm_phone_norm((string) ($u['phone'] ?? '')) === $pn) { return crm_user_shape($u, 'phone'); }
                    // also try country_code + phone concatenated
                    if (crm_phone_norm(((string) ($u['phone_country_code'] ?? '')) . ((string) ($u['phone'] ?? ''))) === $pn) { return crm_user_shape($u, 'phone'); }
                }
            } catch (\Throwable $e) { error_log('crm_user_resolve phone: ' . $e->getMessage()); }
        }
        return [];
    }
}

if (!function_exists('crm_user_shape')) {
    /** Normalise a users row into the compact shape the CRM uses. */
    function crm_user_shape(array $u, string $matchedBy = ''): array
    {
        $cc = trim((string) ($u['phone_country_code'] ?? ''));
        $ph = trim((string) ($u['phone'] ?? ''));
        return [
            'user_id'    => (string) ($u['user_id'] ?? ''),
            'name'       => trim(((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? ''))),
            'email'      => (string) ($u['email'] ?? ''),
            'phone'      => $ph !== '' ? trim(($cc !== '' ? '+' . ltrim($cc, '+') . ' ' : '') . $ph) : '',
            'matched_by' => $matchedBy,
        ];
    }
}

if (!function_exists('crm_user_bookings')) {
    /**
     * All bookings for a resolved user — matched by user_id, OR email, OR normalised
     * phone — so a WhatsApp-only contact still surfaces their past web/agent bookings.
     * Returns newest-first, each with invoice/module/status/amount, plus a summary
     * (count + lifetime value of PAID bookings). Fail-soft.
     */
    function crm_user_bookings($db, string $userId = '', string $email = '', string $phone = '', int $limit = 50): array
    {
        $out = ['items' => [], 'count' => 0, 'paid_count' => 0, 'lifetime_value' => 0.0, 'currency' => ''];
        $email = strtolower(trim($email));
        $pn = crm_phone_norm($phone);
        try {
            $or = [];
            if ($userId !== '') { $or['user_id'] = $userId; }
            if ($email !== '')  { $or['email'] = $email; }
            if (!$or) { return $out; }
            $rows = $db->select('bookings',
                ['invoice_id', 'module', 'module_type', 'booking_status', 'payment_status', 'price_markup', 'currency_markup', 'created_at', 'phone', 'phone_country_code', 'email', 'user_id'],
                ['OR' => $or, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => $limit]) ?: [];
            // If we matched by phone only (no user_id/email), scan a bounded set.
            if (!$rows && $pn !== '') {
                $rows = $db->select('bookings',
                    ['invoice_id', 'module', 'module_type', 'booking_status', 'payment_status', 'price_markup', 'currency_markup', 'created_at', 'phone', 'phone_country_code', 'email', 'user_id'],
                    ['AND' => ['phone[~]' => substr($pn, -7)], 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 200]) ?: [];
                $rows = array_values(array_filter($rows, fn($b) => crm_phone_norm((string) ($b['phone'] ?? '')) === $pn));
            }
            $seen = [];
            foreach ($rows as $b) {
                $inv = (string) ($b['invoice_id'] ?? '');
                if ($inv !== '' && isset($seen[$inv])) { continue; }
                $seen[$inv] = true;
                $paid = strtolower((string) ($b['payment_status'] ?? '')) === 'paid';
                if ($paid) { $out['paid_count']++; $out['lifetime_value'] += (float) ($b['price_markup'] ?? 0); if ($out['currency'] === '') { $out['currency'] = (string) ($b['currency_markup'] ?? ''); } }
                $out['items'][] = [
                    'invoice' => $inv, 'module' => (string) ($b['module'] ?? $b['module_type'] ?? ''),
                    'booking_status' => (string) ($b['booking_status'] ?? ''), 'payment_status' => (string) ($b['payment_status'] ?? ''),
                    'amount' => (float) ($b['price_markup'] ?? 0), 'currency' => (string) ($b['currency_markup'] ?? ''),
                    'created_at' => (string) ($b['created_at'] ?? ''),
                ];
            }
            $out['count'] = count($out['items']);
            $out['lifetime_value'] = round($out['lifetime_value'], 2);
        } catch (\Throwable $e) { error_log('crm_user_bookings: ' . $e->getMessage()); }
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
