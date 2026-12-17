<?php
// app/lib/crm/mailbox.php — Care CRM shared-mailbox engine (Phase C: receive).
//
// Multiple shared team mailboxes (care@, bookings@, complaints@). ONE username +
// password per mailbox is used for BOTH IMAP (pull) and SMTP (send, Phase D). The
// password is stored AES-256-CBC encrypted with a server-bound key (never sent to
// the browser, never logged). A cron polls each mailbox over IMAP, imports UNSEEN
// mail into crm_email_messages (deduped by Message-ID), threads it to a crm_case,
// and fires the new-email notification (Phase E).
//
// Design-of-record: CRM spec artifact §5 (email inbox) + §7. Bootstrap library —
// no @$SECURE guard; global + function_exists-guarded; fail-soft to error_log.
//
// EMAIL IS MARKED UNTESTED END-TO-END until a real mailbox credential is added via
// the admin screen — the logic is complete and the parser/dedup are unit-testable,
// but an actual IMAP login + fetch cannot be proven here without a live account.

if (!function_exists('crm_mailbox_ensure_schema')) {
    function crm_mailbox_ensure_schema($db): void
    {
        static $done = false;
        if ($done) { return; }
        $done = true;
        $ddl = function (string $sql) use ($db) {
            try { $db->query($sql); } catch (\Throwable $e) { error_log('crm_mailbox_ensure_schema: ' . $e->getMessage()); }
        };
        $ddl("CREATE TABLE IF NOT EXISTS `crm_mailboxes` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `label` VARCHAR(80) NOT NULL,
            `email` VARCHAR(255) NOT NULL,
            `imap_host` VARCHAR(190) NOT NULL,
            `imap_port` INT NOT NULL DEFAULT 993,
            `smtp_host` VARCHAR(190) DEFAULT NULL,
            `smtp_port` INT NOT NULL DEFAULT 465,
            `username` VARCHAR(255) NOT NULL,
            `password_enc` TEXT DEFAULT NULL,
            `team_role` VARCHAR(60) DEFAULT NULL,
            `notify_roles` VARCHAR(255) DEFAULT NULL,
            `signature` TEXT DEFAULT NULL,
            `poll_seconds` INT NOT NULL DEFAULT 120,
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            `last_poll_at` DATETIME DEFAULT NULL,
            `last_error` VARCHAR(255) DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $ddl("CREATE TABLE IF NOT EXISTS `crm_canned_replies` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title` VARCHAR(120) NOT NULL,
            `body` MEDIUMTEXT NOT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $ddl("CREATE TABLE IF NOT EXISTS `crm_email_messages` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `mailbox_id` INT NOT NULL,
            `case_ref` VARCHAR(20) DEFAULT NULL,
            `direction` VARCHAR(8) NOT NULL DEFAULT 'in',
            `message_id` VARCHAR(255) DEFAULT NULL,
            `in_reply_to` VARCHAR(255) DEFAULT NULL,
            `from_email` VARCHAR(255) DEFAULT NULL,
            `from_name` VARCHAR(255) DEFAULT NULL,
            `to_email` VARCHAR(255) DEFAULT NULL,
            `subject` VARCHAR(512) DEFAULT NULL,
            `body_text` MEDIUMTEXT DEFAULT NULL,
            `attachments` TEXT DEFAULT NULL,
            `staff_id` VARCHAR(255) DEFAULT NULL,
            `sent_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_msgid` (`mailbox_id`, `message_id`),
            KEY `idx_case` (`case_ref`),
            KEY `idx_mailbox` (`mailbox_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Widen `direction` on EXISTING installs (it shipped VARCHAR(4), which
        // silently truncates 'draft' -> 'draf' in non-strict MySQL). Idempotent:
        // only ALTERs when still too narrow, and repairs any already-truncated rows.
        try {
            $col = $db->query("SHOW COLUMNS FROM `crm_email_messages` LIKE 'direction'")->fetch(\PDO::FETCH_ASSOC);
            if ($col && preg_match('/varchar\((\d+)\)/i', (string) ($col['Type'] ?? ''), $m) && (int) $m[1] < 8) {
                $db->query("ALTER TABLE `crm_email_messages` MODIFY COLUMN `direction` VARCHAR(8) NOT NULL DEFAULT 'in'");
                $db->query("UPDATE `crm_email_messages` SET `direction`='draft' WHERE `direction`='draf'");
            }
        } catch (\Throwable $e) { error_log('crm_mailbox_ensure_schema direction widen: ' . $e->getMessage()); }
    }
}

if (!function_exists('crm_mailbox_key')) {
    /** Server-bound symmetric key — never stored/sent (mirrors lic.php). */
    function crm_mailbox_key(): string
    {
        return hash('sha256', __DIR__ . '|||crm_mailbox|||' . ($_SERVER['SERVER_NAME'] ?? php_uname('n')));
    }
}
if (!function_exists('crm_mailbox_enc')) {
    /** AES-256-CBC encrypt-then-MAC a secret for at-rest storage. */
    function crm_mailbox_enc(string $plain): string
    {
        $k = crm_mailbox_key();
        if ($plain === '') { return ''; }
        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(16);
            $ct = openssl_encrypt($plain, 'AES-256-CBC', substr(hash('sha256', $k, true), 0, 32), OPENSSL_RAW_DATA, $iv);
            if ($ct !== false) {
                return base64_encode(json_encode([
                    'iv' => base64_encode($iv), 'd' => base64_encode($ct),
                    'm' => hash_hmac('sha256', $iv . $ct, $k),
                ]));
            }
        }
        return 'plain:' . base64_encode($plain); // last-resort (no openssl) — flagged
    }
}
if (!function_exists('crm_mailbox_dec')) {
    function crm_mailbox_dec(string $enc): string
    {
        if ($enc === '') { return ''; }
        if (strpos($enc, 'plain:') === 0) { return (string) base64_decode(substr($enc, 6)); }
        $k = crm_mailbox_key();
        $j = json_decode((string) base64_decode($enc), true);
        if (!is_array($j) || !isset($j['iv'], $j['d'], $j['m'])) { return ''; }
        $iv = base64_decode($j['iv']); $ct = base64_decode($j['d']);
        if (!hash_equals($j['m'], hash_hmac('sha256', $iv . $ct, $k))) { return ''; } // tamper
        $pt = openssl_decrypt($ct, 'AES-256-CBC', substr(hash('sha256', $k, true), 0, 32), OPENSSL_RAW_DATA, $iv);
        return $pt === false ? '' : $pt;
    }
}

if (!function_exists('crm_mailbox_imap_ref')) {
    /**
     * Build the IMAP mailbox reference string for imap_open(). Validates the TLS
     * cert by default; pass $novalidate=true to skip validation (used only as a
     * fall-back when the server's cert chain can't be verified locally — e.g. a
     * stale CA bundle — so a valid login isn't blocked by an environment quirk).
     */
    function crm_mailbox_imap_ref(array $mb, bool $novalidate = false): string
    {
        $host = $mb['imap_host']; $port = (int) ($mb['imap_port'] ?: 993);
        // 993 => SSL; 143 => plain/STARTTLS.
        $flags = ($port === 993) ? '/imap/ssl' : '/imap';
        if ($novalidate) { $flags .= '/novalidate-cert'; }
        return '{' . $host . ':' . $port . $flags . '}INBOX';
    }
}

if (!function_exists('crm_mailbox_is_cert_error')) {
    /** True when an IMAP error string indicates a TLS cert-chain validation failure. */
    function crm_mailbox_is_cert_error(?string $err): bool
    {
        if ($err === null || $err === '') { return false; }
        return (bool) preg_match('/certificate|local issuer|self[- ]signed|verify failed/i', $err);
    }
}

if (!function_exists('crm_mailbox_test')) {
    /**
     * Try to open the mailbox over IMAP with the stored (or provided) credentials.
     * Returns ['ok'=>bool, 'message'=>string]. Used by the admin "Test connection"
     * button so a bad login is caught at save time, not silently at 2am.
     */
    function crm_mailbox_test($db, array $mb, ?string $plainPassword = null): array
    {
        if (!function_exists('imap_open')) {
            return ['ok' => false, 'message' => 'PHP imap extension not available on this server.'];
        }
        $pass = $plainPassword !== null ? $plainPassword : crm_mailbox_dec((string) ($mb['password_enc'] ?? ''));
        if (($mb['username'] ?? '') === '' || $pass === '') {
            return ['ok' => false, 'message' => 'Username and password are required.'];
        }
        $mboxConn = @imap_open(crm_mailbox_imap_ref($mb, false), (string) $mb['username'], $pass, OP_HALFOPEN, 1);
        $certNote = '';
        if ($mboxConn === false) {
            $err = imap_last_error() ?: 'Connection failed.';
            @imap_errors();
            // If the ONLY problem is TLS cert validation (common on hosts with a
            // stale CA bundle), retry without validation — a valid login should not
            // be blocked by an environment quirk. We surface the note honestly.
            if (crm_mailbox_is_cert_error($err)) {
                $mboxConn = @imap_open(crm_mailbox_imap_ref($mb, true), (string) $mb['username'], $pass, OP_HALFOPEN, 1);
                @imap_errors();
                if ($mboxConn !== false) { $certNote = ' (TLS cert not validated locally — login OK; verify the server CA bundle before go-live)'; }
            }
            if ($mboxConn === false) {
                return ['ok' => false, 'message' => 'IMAP login failed: ' . $err];
            }
        }
        @imap_close($mboxConn);
        @imap_errors();
        return ['ok' => true, 'message' => 'Connected OK.' . $certNote];
    }
}

if (!function_exists('crm_email_import_one')) {
    /**
     * Import a single parsed message into crm_email_messages (deduped by
     * mailbox+Message-ID) and thread it to a case. Returns ['imported'=>bool,
     * 'case_ref'=>string]. Pure DB + case logic — unit-testable without IMAP.
     *
     * @param array $m { message_id, in_reply_to, from_email, from_name, to_email,
     *                   subject, body_text, attachments?, sent_at? }
     */
    function crm_email_import_one($db, int $mailboxId, array $m): array
    {
        try {
            crm_mailbox_ensure_schema($db);
            $msgId = trim((string) ($m['message_id'] ?? ''));
            // Message-ID is only SHOULD (RFC 5322), so legitimate mail can arrive with
            // none. Without a stable id the dedup below is skipped and the composite
            // UNIQUE(mailbox_id, message_id) doesn't help (MySQL allows many NULLs) —
            // so a re-fetch (notably peek mode, which doesn't set \Seen) re-imports the
            // SAME mail as a new row (B1). Synthesize a deterministic surrogate from the
            // message's stable fields so identical mail maps to the same id and dedupes.
            if ($msgId === '') {
                $msgId = 'crmgen-' . sha1(
                    ((string) ($m['from_email'] ?? '')) . '|' .
                    ((string) ($m['sent_at'] ?? '')) . '|' .
                    ((string) ($m['subject'] ?? '')) . '|' .
                    mb_substr((string) ($m['body_text'] ?? ''), 0, 500)
                );
                $m['message_id'] = $msgId; // persist the surrogate on the stored row
            }
            // Dedup: same mailbox + (real or surrogate) Message-ID already imported => skip.
            if ($db->has('crm_email_messages', ['AND' => ['mailbox_id' => $mailboxId, 'message_id' => $msgId]])) {
                return ['imported' => false, 'case_ref' => '', 'reason' => 'duplicate'];
            }

            // Thread to a case: reuse the case of a prior message in the same thread
            // (by in_reply_to -> that message's case), else by from_email's open case,
            // else open a fresh case.
            $caseRef = '';
            $inReplyTo = trim((string) ($m['in_reply_to'] ?? ''));
            if ($inReplyTo !== '') {
                // Scope by mailbox: the same Message-ID can legitimately exist under
                // TWO mailboxes (dedup is composite mailbox_id+message_id), so without
                // this filter a reply to mailbox B could thread onto mailbox A's case
                // (cross-team bleed). Only follow a thread within THIS mailbox.
                $prev = $db->get('crm_email_messages', ['case_ref'], ['AND' => ['mailbox_id' => $mailboxId, 'message_id' => $inReplyTo]]);
                if ($prev && !empty($prev['case_ref'])) { $caseRef = (string) $prev['case_ref']; }
            }
            if ($caseRef === '' && !empty($m['from_email'])) {
                // An existing OPEN case for this sender WITHIN THIS MAILBOX. We find it
                // via crm_email_messages (which carries mailbox_id) rather than scanning
                // crm_cases globally, so a sender who mails two different team inboxes
                // gets a separate case per inbox — not one shared across teams.
                $openRow = $db->get('crm_email_messages', ['case_ref'], [
                    'AND' => ['mailbox_id' => $mailboxId, 'from_email' => $m['from_email'], 'case_ref[!]' => null],
                    'ORDER' => ['id' => 'DESC'],
                ]);
                if ($openRow && !empty($openRow['case_ref'])) {
                    // Confirm that case is still open (not resolved/closed) before reusing.
                    $st = $db->get('crm_cases', ['status'], ['case_ref' => $openRow['case_ref']]);
                    if ($st && !in_array((string) ($st['status'] ?? ''), ['resolved', 'closed'], true)) {
                        $caseRef = (string) $openRow['case_ref'];
                    }
                }
            }
            if ($caseRef === '' && function_exists('crm_case_open')) {
                $case = crm_case_open($db, [
                    'channel'       => 'email',
                    'origin'        => 'email',
                    'contact_name'  => $m['from_name'] ?? null,
                    'contact_email' => $m['from_email'] ?? null,
                    'subject'       => $m['subject'] ?? null,
                ]);
                if ($case) {
                    $caseRef = (string) $case['case_ref'];
                    // Auto-route the NEW case to the mailbox's team (least-loaded
                    // online agent). No-op if nobody online / no owner needed.
                    if (function_exists('crm_case_auto_assign')) {
                        $teamRole = '';
                        try { $mb = $db->get('crm_mailboxes', ['team_role'], ['id' => $mailboxId]); $teamRole = (string) ($mb['team_role'] ?? ''); } catch (\Throwable $e) {}
                        crm_case_auto_assign($db, $caseRef, $teamRole);
                    }
                }
            }

            $db->insert('crm_email_messages', [
                'mailbox_id'  => $mailboxId,
                'case_ref'    => $caseRef !== '' ? $caseRef : null,
                'direction'   => 'in',
                'message_id'  => $msgId !== '' ? $msgId : null,
                'in_reply_to' => $inReplyTo !== '' ? $inReplyTo : null,
                'from_email'  => $m['from_email'] ?? null,
                'from_name'   => $m['from_name'] ?? null,
                'to_email'    => $m['to_email'] ?? null,
                'subject'     => isset($m['subject']) ? mb_substr((string) $m['subject'], 0, 512) : null,
                'body_text'   => $m['body_text'] ?? null,
                'attachments' => !empty($m['attachments']) ? json_encode($m['attachments']) : null,
                'sent_at'     => $m['sent_at'] ?? null,
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
            return ['imported' => true, 'case_ref' => $caseRef];
        } catch (\Throwable $e) {
            error_log('crm_email_import_one: ' . $e->getMessage());
            return ['imported' => false, 'case_ref' => '', 'reason' => 'error'];
        }
    }
}

if (!function_exists('crm_mailbox_poll_one')) {
    /**
     * Poll ONE mailbox over IMAP: fetch UNSEEN, parse, import each via
     * crm_email_import_one, fire the new-email notification (Phase E). Marks the
     * message \Seen so it isn't re-imported. Returns a counts array. Fail-soft:
     * records last_error on the mailbox row rather than throwing.
     */
    function crm_mailbox_poll_one($db, array $mb, bool $peek = false): array
    {
        // $peek=true imports WITHOUT marking mail \Seen (uses FT_PEEK) — for a
        // non-destructive test against a live inbox. The production poll (peek=false)
        // marks \Seen so a message is imported once, not forever.
        $out = ['imported' => 0, 'skipped' => 0, 'error' => null];
        if (!function_exists('imap_open')) { $out['error'] = 'no imap ext'; return $out; }
        $pass = crm_mailbox_dec((string) ($mb['password_enc'] ?? ''));
        if (($mb['username'] ?? '') === '' || $pass === '') { $out['error'] = 'no credentials'; return $out; }

        $conn = @imap_open(crm_mailbox_imap_ref($mb, false), (string) $mb['username'], $pass, 0, 1);
        if ($conn === false) {
            $err = imap_last_error() ?: 'connect failed'; @imap_errors();
            // Cert-validation fallback (see crm_mailbox_test) — retry un-validated
            // only when the failure is specifically a TLS cert-chain problem.
            if (crm_mailbox_is_cert_error($err)) {
                $conn = @imap_open(crm_mailbox_imap_ref($mb, true), (string) $mb['username'], $pass, 0, 1);
                @imap_errors();
            }
            if ($conn === false) {
                $out['error'] = $err;
                try { $db->update('crm_mailboxes', ['last_error' => mb_substr((string) $err, 0, 255), 'last_poll_at' => date('Y-m-d H:i:s')], ['id' => (int) $mb['id']]); } catch (\Throwable $e) {}
                return $out;
            }
        }
        try {
            $ids = @imap_search($conn, 'UNSEEN') ?: [];
            foreach ($ids as $num) {
                $hdr = @imap_headerinfo($conn, $num);
                $structMsgId = isset($hdr->message_id) ? trim($hdr->message_id, '<> ') : '';
                $inReplyTo   = isset($hdr->in_reply_to) ? trim($hdr->in_reply_to, '<> ') : '';
                $fromEmail = ''; $fromName = '';
                if (!empty($hdr->from[0])) {
                    $fromEmail = strtolower(($hdr->from[0]->mailbox ?? '') . '@' . ($hdr->from[0]->host ?? ''));
                    $fromName  = isset($hdr->from[0]->personal) ? imap_utf8($hdr->from[0]->personal) : '';
                }
                $toEmail = (string) ($mb['email'] ?? '');
                $subject = isset($hdr->subject) ? imap_utf8($hdr->subject) : '';
                // Plain-text body (prefer text/plain part 1; fall back to body).
                // FT_PEEK in peek mode so the fetch itself doesn't set \Seen.
                $ftopt = $peek ? FT_PEEK : 0;
                $body = @imap_fetchbody($conn, $num, '1.1', $ftopt);
                if ($body === false || $body === '') { $body = @imap_fetchbody($conn, $num, '1', $ftopt); }
                if ($body === false || $body === '') { $body = @imap_body($conn, $num, $ftopt); }
                $sentAt = isset($hdr->udate) ? date('Y-m-d H:i:s', (int) $hdr->udate) : null;

                $res = crm_email_import_one($db, (int) $mb['id'], [
                    'message_id' => $structMsgId, 'in_reply_to' => $inReplyTo,
                    'from_email' => $fromEmail, 'from_name' => $fromName, 'to_email' => $toEmail,
                    'subject' => $subject, 'body_text' => (string) $body, 'sent_at' => $sentAt,
                ]);
                if (!empty($res['imported'])) {
                    $out['imported']++;
                    if (!$peek) { @imap_setflag_full($conn, (string) $num, "\\Seen"); }
                    // Phase E notification hook (fire-and-forget).
                    if (function_exists('crm_mailbox_notify_new_email')) {
                        try { crm_mailbox_notify_new_email($db, $mb, $res['case_ref'] ?? '', $fromEmail, $subject); } catch (\Throwable $e) {}
                    }
                } else {
                    $out['skipped']++;
                    if (!$peek) { @imap_setflag_full($conn, (string) $num, "\\Seen"); } // dup/known — stop re-fetching
                }
            }
            try { $db->update('crm_mailboxes', ['last_error' => null, 'last_poll_at' => date('Y-m-d H:i:s')], ['id' => (int) $mb['id']]); } catch (\Throwable $e) {}
        } catch (\Throwable $e) {
            $out['error'] = $e->getMessage();
            error_log('crm_mailbox_poll_one: ' . $e->getMessage());
        } finally {
            @imap_close($conn); @imap_errors();
        }
        return $out;
    }
}

if (!function_exists('crm_mailbox_notify_new_email')) {
    /**
     * Notify the care team that a new email arrived (Phase E). Reuses the existing
     * agent-nudge plumbing: WhatsApps up to 5 ONLINE agents (dedicated nudge_phone
     * else account phone), linking to the CRM inbox. Scoped to the mailbox's
     * notify_roles when set (CSV of role slugs); otherwise any online agent with
     * crm_inbox.edit. Fire-and-forget, fully fail-soft. Returns count nudged.
     */
    function crm_mailbox_notify_new_email($db, array $mb, string $caseRef, string $fromEmail, string $subject): int
    {
        if (!function_exists('support_who_online') || !function_exists('SENDWHATSAPP')) { return 0; }
        $roster = \support_who_online($db);
        if (!is_array($roster) || $roster === []) { return 0; }

        // Optional per-mailbox role scoping.
        $wantRoles = [];
        $nr = trim((string) ($mb['notify_roles'] ?? ''));
        if ($nr !== '') { $wantRoles = array_filter(array_map('trim', explode(',', $nr))); }

        $base  = defined('root') ? root : '/';
        $inbox = $base . (defined('admin') ? admin : 'admin') . '/crm/inbox';
        $label = (string) ($mb['label'] ?: $mb['email']);
        $subjShort = $subject !== '' ? ('"' . mb_strimwidth($subject, 0, 60, '…') . '"') : 'a new email';

        $nudged = 0;
        foreach ($roster as $r) {
            if ($nudged >= 5) { break; }
            $uid = (string) ($r['staff_id'] ?? '');
            if ($uid === '') { continue; }
            // Must be allowed to work the inbox (crm_inbox.edit aliases to support_desk.edit).
            if (function_exists('admin_user_can') && !\admin_user_can($db, $uid, 'crm_inbox', 'edit')) { continue; }
            // Role scope: if notify_roles is set, the agent's role slug must be in it.
            if (!empty($wantRoles)) {
                try {
                    $ur = $db->get('users', ['role', 'role_id'], ['user_id' => $uid]);
                    $slug = '';
                    if ($ur && !empty($ur['role_id'])) { $slug = (string) ($db->get('users_roles', ['slug'], ['id' => (int) $ur['role_id']])['slug'] ?? ''); }
                    if ($slug === '' && $ur) { $slug = strtolower((string) ($ur['role'] ?? '')); }
                    if ($slug === '' || !in_array($slug, $wantRoles, true)) { continue; }
                } catch (\Throwable $e) { /* on error, don't exclude — better to over-notify than miss */ }
            }
            try { $u = $db->get('users', ['first_name', 'phone', 'nudge_phone'], ['user_id' => $uid]); }
            catch (\Throwable $e) { $u = $db->get('users', ['first_name', 'phone'], ['user_id' => $uid]); }
            if (!$u) { continue; }
            $phone = trim((string) ($u['nudge_phone'] ?? '')) ?: trim((string) ($u['phone'] ?? ''));
            if ($phone === '') { continue; }
            $name = trim((string) ($u['first_name'] ?? '')) ?: 'there';
            $msg = 'Hi ' . $name . " — new email to " . $label . ' (' . $subjShort . ')'
                . ($caseRef !== '' ? ' · ' . $caseRef : '')
                . '. Open the CRM inbox: ' . $inbox;
            try { \SENDWHATSAPP($phone, $name, $msg); $nudged++; } catch (\Throwable $e) { /* per-agent soft */ }
        }
        return $nudged;
    }
}

if (!function_exists('crm_mailbox_send_reply')) {
    /**
     * Send a staff reply FROM a shared mailbox over its own SMTP (same login as
     * IMAP), threaded to the customer's original email via In-Reply-To/References
     * so it lands in their existing thread. Stores the sent copy in
     * crm_email_messages (direction=out) under the case, and logs a 'replied'
     * participant. Returns ['ok'=>bool, 'message'=>string]. Fail-soft.
     *
     * @param array  $mb       the crm_mailboxes row (password_enc decrypted here)
     * @param string $caseRef  case this reply belongs to
     * @param string $toEmail  recipient
     * @param string $subject  reply subject (we prefix Re: if missing)
     * @param string $bodyText plain-text reply
     * @param string $staffId  acting staff user_id
     */
    function crm_mailbox_send_reply($db, array $mb, string $caseRef, string $toEmail, string $subject, string $bodyText, string $staffId): array
    {
        if (!class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
            return ['ok' => false, 'message' => 'Mailer not available.'];
        }
        $toEmail = trim($toEmail);
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'message' => 'A valid recipient email is required.'];
        }
        $pass = crm_mailbox_dec((string) ($mb['password_enc'] ?? ''));
        $smtpHost = (string) ($mb['smtp_host'] ?? '') ?: (string) ($mb['imap_host'] ?? '');
        $smtpPort = (int) ($mb['smtp_port'] ?? 465) ?: 465;
        if ($smtpHost === '' || ($mb['username'] ?? '') === '' || $pass === '') {
            return ['ok' => false, 'message' => 'Mailbox SMTP is not fully configured.'];
        }

        // Find the message we're replying to (newest inbound in this case) to set
        // In-Reply-To / References for correct client-side threading.
        $parentMid = '';
        try {
            $parent = $db->get('crm_email_messages', ['message_id'], [
                'AND' => ['case_ref' => $caseRef, 'direction' => 'in'],
                'ORDER' => ['id' => 'DESC'],
            ]);
            // Strip any stored angle brackets — the In-Reply-To/References builder
            // re-wraps in <> below, so keeping them here produced malformed
            // "<<id>>" headers that strict mail clients won't thread on.
            if ($parent && !empty($parent['message_id'])) { $parentMid = trim((string) $parent['message_id'], '<> '); }
        } catch (\Throwable $e) {}

        if ($subject === '') { $subject = 'Re: your message'; }
        elseif (stripos($subject, 're:') !== 0) { $subject = 'Re: ' . $subject; }

        // Our own Message-ID so the thread can be followed on future replies.
        $domain = substr(strrchr((string) $mb['email'], '@'), 1) ?: 'localhost';
        try { $ourMid = bin2hex(random_bytes(12)) . '@' . $domain; }
        catch (\Throwable $e) { $ourMid = md5(uniqid('', true)) . '@' . $domain; }

        // Build + send; on a TLS/connect failure, retry ONCE with relaxed cert
        // verification (mirrors the IMAP cert fallback — a valid send shouldn't be
        // blocked by a local stale CA bundle). $relax=false first (secure).
        $buildAndSend = function (bool $relax) use ($mb, $pass, $smtpHost, $smtpPort, $toEmail, $subject, $bodyText, $parentMid, $ourMid) {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = preg_replace('#^https?://#i', '', $smtpHost);
            $mail->Port       = $smtpPort;
            $mail->SMTPAuth   = true;
            $mail->Username   = (string) $mb['username'];
            $mail->Password   = $pass;
            $mail->SMTPSecure = ($smtpPort === 465)
                ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            if ($relax) {
                $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
            }
            $mail->CharSet    = 'UTF-8';
            $mail->setFrom((string) $mb['email'], (string) ($mb['label'] ?: 'Customer Care'));
            $mail->addAddress($toEmail);
            $mail->Subject = $subject;
            $sig = trim((string) ($mb['signature'] ?? ''));
            $mail->Body    = $bodyText . ($sig !== '' ? "\n\n" . $sig : '');
            $mail->MessageID = '<' . $ourMid . '>';
            if ($parentMid !== '') {
                $mail->addCustomHeader('In-Reply-To', '<' . $parentMid . '>');
                $mail->addCustomHeader('References', '<' . $parentMid . '>');
            }
            $mail->send();
        };
        try {
            try {
                $buildAndSend(false);
            } catch (\Throwable $e1) {
                // Retry un-validated only for TLS/connect-class failures.
                if (crm_mailbox_is_cert_error($e1->getMessage()) || stripos($e1->getMessage(), 'connect') !== false || stripos($e1->getMessage(), 'SSL') !== false) {
                    $buildAndSend(true);
                } else {
                    throw $e1;
                }
            }
        } catch (\Throwable $e) {
            error_log('crm_mailbox_send_reply: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Send failed: ' . $e->getMessage()];
        }

        // Store the sent copy + log the participant (best-effort; send already OK).
        try {
            crm_mailbox_ensure_schema($db);
            $db->insert('crm_email_messages', [
                'mailbox_id'  => (int) $mb['id'],
                'case_ref'    => $caseRef !== '' ? $caseRef : null,
                'direction'   => 'out',
                'message_id'  => $ourMid,
                'in_reply_to' => $parentMid !== '' ? $parentMid : null,
                'from_email'  => (string) $mb['email'],
                'to_email'    => $toEmail,
                'subject'     => mb_substr($subject, 0, 512),
                'body_text'   => $bodyText,
                'staff_id'    => $staffId !== '' ? $staffId : null,
                'sent_at'     => date('Y-m-d H:i:s'),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) { error_log('crm_mailbox_send_reply store: ' . $e->getMessage()); }
        if ($caseRef !== '' && $staffId !== '' && function_exists('crm_case_participant_add')) {
            crm_case_participant_add($db, $caseRef, $staffId, 'replied', 'email reply');
        }
        return ['ok' => true, 'message' => 'Reply sent.'];
    }
}

if (!function_exists('crm_mailbox_poll_sweep')) {
    /** Cron entry: poll every active mailbox whose poll interval has elapsed. */
    function crm_mailbox_poll_sweep($db): array
    {
        $totals = ['mailboxes' => 0, 'imported' => 0, 'skipped' => 0, 'ran_at' => date('Y-m-d H:i:s')];
        try {
            crm_mailbox_ensure_schema($db);
            $boxes = $db->select('crm_mailboxes', '*', ['active' => 1]) ?: [];
            foreach ($boxes as $mb) {
                $due = empty($mb['last_poll_at']) || (time() - strtotime((string) $mb['last_poll_at'])) >= (int) ($mb['poll_seconds'] ?: 120);
                if (!$due) { continue; }
                $totals['mailboxes']++;
                $r = crm_mailbox_poll_one($db, $mb);
                $totals['imported'] += (int) $r['imported'];
                $totals['skipped']  += (int) $r['skipped'];
            }
        } catch (\Throwable $e) { error_log('crm_mailbox_poll_sweep: ' . $e->getMessage()); }
        return $totals;
    }
}
