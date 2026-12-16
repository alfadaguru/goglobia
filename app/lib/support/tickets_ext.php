<?php
// app/lib/support/tickets_ext.php
// Customer Support module — Phase 6: small, SAFE extensions to the EXISTING ticket
// system (the tickets table + supportticketRoutes.php are already live — we only
// ADD columns + helpers, never rewrite the flow). Design-of-record:
// docs/support/CUSTOMER_SUPPORT_MODULE_SPEC.md (§1 Tickets, §6 extensions).
//
// NOTE: LIBRARY (loaded from config.php during bootstrap, BEFORE $SECURE) — NO
// `@$SECURE or die` guard (that kills the app at boot; the P1/P2 regression).
//
// Adds (idempotent):
//   tickets.related_invoice VARCHAR(64)  — link a ticket to a specific booking
//   tickets.sla_due_at      DATETIME     — a soft SLA deadline for the ticket
//   tickets.is_internal     TINYINT      — a reply flagged internal (staff-only note)
// All are nullable/defaulted so the existing create/reply flow keeps working untouched.

if (!function_exists('ensureSupportTicketExtSchema')) {
    function ensureSupportTicketExtSchema($db): void
    {
        static $checked = false;
        if ($checked) { return; }
        $checked = true;
        try {
            $cols = [
                'related_invoice'   => "ALTER TABLE `tickets` ADD COLUMN `related_invoice` VARCHAR(64) DEFAULT NULL",
                'sla_due_at'        => "ALTER TABLE `tickets` ADD COLUMN `sla_due_at` DATETIME DEFAULT NULL",
                'is_internal'       => "ALTER TABLE `tickets` ADD COLUMN `is_internal` TINYINT(1) NOT NULL DEFAULT 0",
                // --- help-desk gaps (2026-12-15): agent assignment + resolution/
                //     status-change actor trail. All nullable so the existing flow
                //     keeps working untouched. ---
                'assigned_to'       => "ALTER TABLE `tickets` ADD COLUMN `assigned_to` VARCHAR(255) DEFAULT NULL",
                'assigned_at'       => "ALTER TABLE `tickets` ADD COLUMN `assigned_at` DATETIME DEFAULT NULL",
                'resolved_by'       => "ALTER TABLE `tickets` ADD COLUMN `resolved_by` VARCHAR(255) DEFAULT NULL",
                'resolved_at'       => "ALTER TABLE `tickets` ADD COLUMN `resolved_at` DATETIME DEFAULT NULL",
                'status_changed_by' => "ALTER TABLE `tickets` ADD COLUMN `status_changed_by` VARCHAR(255) DEFAULT NULL",
                'status_changed_at' => "ALTER TABLE `tickets` ADD COLUMN `status_changed_at` DATETIME DEFAULT NULL",
                'sla_breached_at'   => "ALTER TABLE `tickets` ADD COLUMN `sla_breached_at` DATETIME DEFAULT NULL",
            ];
            foreach ($cols as $name => $alter) {
                $have = $db->query("SHOW COLUMNS FROM `tickets` LIKE " . $db->quote($name))->fetchAll();
                if (!$have) { $db->query($alter); }
            }
            // Widen the status ENUM to include 'resolved' (between in-progress and
            // close) if it isn't already a member. Idempotent — only ALTERs when
            // 'resolved' is absent, and preserves the existing members.
            try {
                $col = $db->query("SHOW COLUMNS FROM `tickets` LIKE 'status'")->fetch(\PDO::FETCH_ASSOC);
                if ($col && stripos((string) ($col['Type'] ?? ''), "'resolved'") === false) {
                    $db->query("ALTER TABLE `tickets` MODIFY COLUMN `status` ENUM('open','in progress','waiting','resolved','close') NOT NULL");
                }
            } catch (\Throwable $e) { error_log('ensureSupportTicketExtSchema status enum: ' . $e->getMessage()); }
        } catch (\Throwable $e) {
            error_log('ensureSupportTicketExtSchema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('support_ticket_sla_default')) {
    /** Default SLA window (hours) by priority. Soft target only. */
    function support_ticket_sla_default(string $priority): int
    {
        $p = strtolower(trim($priority));
        if ($p === 'high' || $p === 'urgent') { return 4; }
        if ($p === 'low') { return 72; }
        return 24; // normal / unknown
    }
}

if (!function_exists('support_ticket_create_for_booking')) {
    /**
     * Raise a support ticket pre-linked to a booking (the "raise ticket from a
     * booking" action). Reuses the existing tickets table shape: a 'parent' row.
     * Returns the new ticket_id (string) or '' on failure. Fail-soft.
     *
     * @param array $booking a bookings row (needs invoice_id, user_id, email, module)
     */
    function support_ticket_create_for_booking($db, array $booking, string $subject, string $desc, string $priority = 'normal'): string
    {
        ensureSupportTicketExtSchema($db);
        $invoice = (string) ($booking['invoice_id'] ?? '');
        if ($invoice === '') { return ''; }
        try {
            $ticketId = 'T' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 9));
            $slaHours = support_ticket_sla_default($priority);
            $db->insert('tickets', [
                'ticket_id'       => $ticketId,
                'user_id'         => (string) ($booking['user_id'] ?? ''),
                'subject'         => $subject !== '' ? $subject : ('Booking ' . $invoice),
                'desc'            => $desc,
                'date'            => date('Y-m-d H:i:s'),
                'status'          => 'open',
                'priority'        => $priority,
                'type'            => 'parent',
                'related'         => $invoice,          // existing column
                'related_invoice' => $invoice,          // explicit P6 link
                'sla_due_at'      => date('Y-m-d H:i:s', time() + $slaHours * 3600),
            ]);
            return $ticketId;
        } catch (\Throwable $e) {
            error_log('support_ticket_create_for_booking: ' . $e->getMessage());
            return '';
        }
    }
}

if (!function_exists('support_ticket_sla_state')) {
    /** A UI-friendly SLA state for a ticket: 'none' | 'ok' | 'due-soon' | 'breached'. */
    function support_ticket_sla_state(?string $slaDueAt, string $status): string
    {
        if ($slaDueAt === null || $slaDueAt === '' || $slaDueAt === '0000-00-00 00:00:00') { return 'none'; }
        if (in_array(strtolower(trim($status)), ['close', 'closed', 'resolved'], true)) { return 'ok'; }
        $due = strtotime($slaDueAt);
        if ($due === false) { return 'none'; }
        $now = time();
        if ($now > $due) { return 'breached'; }
        if ($due - $now < 2 * 3600) { return 'due-soon'; }
        return 'ok';
    }
}

if (!function_exists('support_ticket_sla_sweep')) {
    /**
     * SLA ENFORCEMENT (help-desk gap fix, 2026-12-15). Before this, sla_due_at was
     * computed on create but NOTHING ever acted on it — the badge was cosmetic. This
     * cron finds OPEN parent tickets past their sla_due_at that haven't been flagged
     * breached yet, stamps sla_breached_at (so each ticket alerts ONCE), and nudges
     * the assignee (else online agents) by WhatsApp + logs. Idempotent, fail-soft,
     * bounded. Returns a counts array. Wired into cron_registry ('ticket_sla').
     *
     * SLA clock is BUSINESS-HOURS aware (closes the SLA 'partial'): a ticket that
     * passes its stored sla_due_at is only treated as breached once it has also
     * consumed enough WORKING time (so a 6pm ticket with a 4h SLA doesn't "breach"
     * at 10pm — the clock pauses outside the configured hours/days). On breach we
     * escalate: reassign to a supervisor/admin if still unowned/unactioned + notify.
     */
    function support_ticket_business_hours($db): array
    {
        // settings.crm_business_hours JSON: { tz, days:[1..7 (Mon=1)], start:'09:00',
        // end:'17:00' }. Default Mon–Fri 09:00–17:00. If 'always' is truthy, 24/7.
        static $cfg = null;
        if ($cfg !== null) { return $cfg; }
        $cfg = ['always' => false, 'days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '17:00'];
        try {
            $has = $db->query("SHOW COLUMNS FROM `settings` LIKE 'crm_business_hours'")->fetchAll();
            if (!$has) { $db->query("ALTER TABLE `settings` ADD COLUMN `crm_business_hours` TEXT DEFAULT NULL"); }
            $raw = $db->get('settings', ['crm_business_hours'], ['id' => 1]);
            if ($raw && !empty($raw['crm_business_hours'])) {
                $j = json_decode((string) $raw['crm_business_hours'], true);
                if (is_array($j)) { $cfg = array_merge($cfg, $j); }
            }
        } catch (\Throwable $e) { error_log('support_ticket_business_hours: ' . $e->getMessage()); }
        return $cfg;
    }

    /**
     * Business MINUTES elapsed between two timestamps, counting only configured
     * working days/hours. Coarse (minute-stepped, capped) — enough to decide "has
     * this ticket actually spent its SLA budget in working time". 24/7 if 'always'.
     */
    function support_ticket_business_minutes($db, int $fromTs, int $toTs): int
    {
        if ($toTs <= $fromTs) { return 0; }
        $cfg = support_ticket_business_hours($db);
        if (!empty($cfg['always'])) { return (int) (($toTs - $fromTs) / 60); }
        $days = array_map('intval', (array) ($cfg['days'] ?? [1, 2, 3, 4, 5]));
        [$sh, $sm] = array_map('intval', explode(':', (string) ($cfg['start'] ?? '09:00')) + [0, 0]);
        [$eh, $em] = array_map('intval', explode(':', (string) ($cfg['end'] ?? '17:00')) + [0, 0]);
        $startMin = $sh * 60 + $sm; $endMin = $eh * 60 + $em;
        if ($endMin <= $startMin) { return (int) (($toTs - $fromTs) / 60); } // misconfig → fall back to wall time
        $mins = 0; $cap = 60 * 24 * 60; // cap the loop (60 days of minutes) for safety
        for ($t = $fromTs; $t < $toTs && $mins < $cap; $t += 60) {
            $dow = (int) date('N', $t);          // 1=Mon..7=Sun
            if (!in_array($dow, $days, true)) { continue; }
            $md = (int) date('G', $t) * 60 + (int) date('i', $t);
            if ($md >= $startMin && $md < $endMin) { $mins++; }
        }
        return $mins;
    }

    /**
     * Pick a supervisor to escalate a breached, unowned ticket to: prefer an ONLINE
     * admin / Support-Lead (has users_roles.edit = a lead), else any such role
     * regardless of presence (so escalation isn't dropped off-hours). Returns a
     * users.user_id or '' if none found. Fail-soft.
     */
    function support_ticket_pick_supervisor($db): string
    {
        try {
            // Candidates = users whose role grants users_roles.edit (Lead/Admin) OR
            // role='admin'. Prefer online.
            $online = [];
            if (function_exists('support_who_online')) {
                foreach ((array) \support_who_online($db) as $r) {
                    $uid = (string) ($r['staff_id'] ?? ''); if ($uid === '') { continue; }
                    if (function_exists('admin_user_can') && (\admin_user_can($db, $uid, 'users_roles', 'edit') || \admin_user_can($db, $uid, 'support_tickets', 'edit'))) {
                        $online[] = $uid;
                    }
                }
            }
            if ($online) { return $online[0]; }
            // Off-hours fallback: a Support Lead, else an admin.
            $lead = $db->get('users_roles', ['id'], ['slug' => 'support_lead']);
            if ($lead) {
                $u = $db->get('users', ['user_id'], ['AND' => ['role_id' => (int) $lead['id'], 'status' => 'active']]);
                if ($u) { return (string) $u['user_id']; }
            }
            $admin = $db->get('users', ['user_id'], ['AND' => ['role' => 'admin', 'status' => 'active']]);
            return $admin ? (string) $admin['user_id'] : '';
        } catch (\Throwable $e) { error_log('support_ticket_pick_supervisor: ' . $e->getMessage()); return ''; }
    }

    function support_ticket_sla_sweep($db): array
    {
        $out = ['checked' => 0, 'breached' => 0, 'notified' => 0, 'escalated' => 0, 'ran_at' => date('Y-m-d H:i:s')];
        try {
            if (function_exists('ensureSupportTicketExtSchema')) { ensureSupportTicketExtSchema($db); }
            $now = date('Y-m-d H:i:s');
            // Open (not resolved/closed) parent tickets past SLA, not yet flagged.
            $rows = $db->select('tickets', ['id', 'ticket_id', 'subject', 'priority', 'assigned_to', 'sla_due_at', 'date'], [
                'AND' => [
                    'type'        => 'parent',
                    'status[!]'   => ['resolved', 'close'],
                    'sla_due_at[<]' => $now,
                    'sla_breached_at' => null,
                ],
                'LIMIT' => 200,
            ]) ?: [];
            foreach ($rows as $t) {
                $out['checked']++;

                // BUSINESS-HOURS gate: the wall-clock sla_due_at has passed, but only
                // treat it as breached once the ticket has actually consumed its SLA
                // budget in WORKING time. Budget = the per-priority hours
                // (support_ticket_sla_default). Off-hours/weekend time doesn't count.
                $openTs = strtotime((string) ($t['date'] ?? '')) ?: (strtotime((string) $t['sla_due_at']) - 3600);
                $budgetH = function_exists('support_ticket_sla_default') ? support_ticket_sla_default((string) ($t['priority'] ?? 'normal')) : 24;
                $bizMin = support_ticket_business_minutes($db, $openTs, time());
                if ($bizMin < $budgetH * 60) { continue; } // still within working-time budget — not breached yet

                // Flag once (so we don't re-alert every run).
                try { $db->update('tickets', ['sla_breached_at' => $now], ['id' => (int) $t['id']]); } catch (\Throwable $e) { continue; }
                $out['breached']++;

                // ESCALATION: if the breached ticket is unowned, assign it to an
                // available supervisor/admin so it doesn't sit orphaned, and notify
                // them. (Owned tickets keep their assignee — the nudge below hits them.)
                $assignee = trim((string) ($t['assigned_to'] ?? ''));
                if ($assignee === '') {
                    $sup = support_ticket_pick_supervisor($db);
                    if ($sup !== '') {
                        try { $db->update('tickets', ['assigned_to' => $sup, 'assigned_at' => $now], ['id' => (int) $t['id']]); $assignee = $sup; $out['escalated']++; } catch (\Throwable $e) {}
                    }
                }

                $msg = 'SLA breached on ticket #' . $t['ticket_id'] . ' (' . mb_strimwidth((string) ($t['subject'] ?? ''), 0, 50, '…') . ')'
                     . ' — priority ' . (string) ($t['priority'] ?? 'normal') . '. Please action it.';

                // Notify the (possibly just-escalated) assignee first; else online agents.
                $sent = false;
                if ($assignee !== '' && function_exists('SENDWHATSAPP')) {
                    try {
                        $u = $db->get('users', ['first_name', 'phone', 'nudge_phone'], ['user_id' => $assignee]);
                        $phone = $u ? (trim((string) ($u['nudge_phone'] ?? '')) ?: trim((string) ($u['phone'] ?? ''))) : '';
                        if ($phone !== '') { \SENDWHATSAPP($phone, (string) ($u['first_name'] ?? 'there'), $msg); $sent = true; }
                    } catch (\Throwable $e) {}
                }
                if (!$sent && function_exists('support_who_online') && function_exists('SENDWHATSAPP')) {
                    $roster = \support_who_online($db);
                    $n = 0;
                    foreach ((is_array($roster) ? $roster : []) as $r) {
                        if ($n >= 3) { break; }
                        $uid = (string) ($r['staff_id'] ?? ''); if ($uid === '') { continue; }
                        if (function_exists('admin_user_can') && !\admin_user_can($db, $uid, 'support_tickets', 'edit')) { continue; }
                        try {
                            $u = $db->get('users', ['first_name', 'phone', 'nudge_phone'], ['user_id' => $uid]);
                            $phone = $u ? (trim((string) ($u['nudge_phone'] ?? '')) ?: trim((string) ($u['phone'] ?? ''))) : '';
                            if ($phone !== '') { \SENDWHATSAPP($phone, (string) ($u['first_name'] ?? 'there'), $msg); $sent = true; $n++; }
                        } catch (\Throwable $e) {}
                    }
                }
                if ($sent) { $out['notified']++; }
            }
        } catch (\Throwable $e) { error_log('support_ticket_sla_sweep: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('support_is_staff_role')) {
    /**
     * True when a users.role is an INTERNAL staff role (not a customer). Staff get the
     * internal-toned ticket notification + a WhatsApp nudge; customers get the
     * customer-facing wording. 'agent'/'supplier' are partners but, in the SUPPORT
     * context, a ticket assigned TO them is an internal/action handoff — treat as staff.
     */
    function support_is_staff_role(?string $role): bool
    {
        $role = strtolower(trim((string) $role));
        return in_array($role, ['admin', 'superadmin', 'employee', 'agent', 'supplier'], true);
    }
}

if (!function_exists('support_ticket_notify')) {
    /**
     * ONE place that notifies a ticket recipient — correctly toned for WHO they are.
     * Replaces the duplicated inline email blocks in supportticketRoutes.php (create +
     * reply). When the recipient is internal STAFF: subject is prefixed [INTERNAL], the
     * email body uses staff/action wording (ticket_notification.php $isStaff branch),
     * and we ALSO send a WhatsApp nudge (nudge_phone ?: phone, auto-normalized by
     * SENDWHATSAPP). When the recipient is a CUSTOMER: unchanged customer-facing email,
     * no WhatsApp (tickets aren't a customer WhatsApp surface today). Best-effort; never
     * throws into the caller.
     *
     * @param object $db
     * @param string $recipientUserId  users.user_id of the person being notified
     * @param string $ticketId
     * @param string $ticketSubject
     * @param string $actionType       'new_ticket' | 'new_reply'
     * @param string $senderName       who created/replied
     * @param string $senderRole       'Admin' | 'Customer' (sender, for the body)
     * @param string $messagePreview   first ~200 chars of the ticket/reply
     */
    function support_ticket_notify($db, string $recipientUserId, string $ticketId, string $ticketSubject,
                                   string $actionType, string $senderName, string $senderRole, string $messagePreview): void
    {
        try {
            if ($recipientUserId === '') { return; }
            $rcpt = $db->get('users', ['first_name', 'last_name', 'email', 'phone', 'nudge_phone', 'role'],
                ['user_id' => $recipientUserId]);
            if (!$rcpt) { return; }

            $receiverName = trim((string) ($rcpt['first_name'] ?? '') . ' ' . (string) ($rcpt['last_name'] ?? ''));
            $isStaff      = function_exists('support_is_staff_role') && support_is_staff_role($rcpt['role'] ?? '');
            $isNewTicket  = ($actionType === 'new_ticket');
            $ticketUrl    = (defined('root') ? root : '/') . 'support/ticket/' . $ticketId;
            // Template reads these as locals (legacy contract):
            $invoiceId = $ticketId;

            // ---- EMAIL (audience-aware template + subject) ----
            if (!empty($rcpt['email']) && function_exists('SENDEMAIL')) {
                try {
                    $SECURE = true;
                    ob_start();
                    include views . 'notifications/emails/header.php';
                    include views . 'notifications/emails/support/ticket_notification.php';
                    include views . 'notifications/emails/footer.php';
                    $emailBody = ob_get_clean();

                    $base = $isNewTicket
                        ? ('New Support Ticket' . ($isStaff ? ' Assigned' : '') . ' - #' . $ticketId)
                        : ('New Reply on Ticket #' . $ticketId);
                    $subject = ($isStaff ? '[INTERNAL] ' : '') . $base;
                    SENDEMAIL($rcpt['email'], $receiverName, $subject, $emailBody);
                } catch (\Throwable $e) {
                    if (ob_get_level()) { @ob_end_clean(); }
                    error_log('support_ticket_notify email ' . $ticketId . ': ' . $e->getMessage());
                }
            }

            // ---- WHATSAPP nudge (STAFF ONLY) ----
            if ($isStaff && function_exists('SENDWHATSAPP')) {
                $rawPhone = trim((string) ($rcpt['nudge_phone'] ?? '')) ?: trim((string) ($rcpt['phone'] ?? ''));
                // Normalize to the SAME international form SENDWHATSAPP will actually send
                // to, so the number we LOG matches the number we DELIVER to (not the raw
                // local input). SENDWHATSAPP normalizes internally too (idempotent).
                $phone = ($rawPhone !== '' && function_exists('normalizePhoneForMessaging'))
                    ? normalizePhoneForMessaging($rawPhone, '', $db)
                    : $rawPhone;
                if ($phone !== '') {
                    $waMsg = ($isNewTicket
                        ? ('🎫 Ticket #' . $ticketId . ' assigned to you')
                        : ('💬 New reply on ticket #' . $ticketId))
                        . ' — ' . mb_strimwidth($ticketSubject, 0, 60, '…') . "\n"
                        . 'Open: ' . $ticketUrl;
                    try {
                        $ok = (bool) SENDWHATSAPP($phone, ($rcpt['first_name'] ?? 'there'), $waMsg);
                        if (function_exists('notify_log')) {
                            notify_log($ticketId, 'whatsapp', 'ticket_' . $actionType, $phone, $ok,
                                $ok ? null : 'staff ticket WhatsApp failed');
                        }
                    } catch (\Throwable $e) { error_log('support_ticket_notify wa ' . $ticketId . ': ' . $e->getMessage()); }
                }
            }
        } catch (\Throwable $e) {
            error_log('support_ticket_notify ' . $ticketId . ': ' . $e->getMessage());
        }
    }
}
