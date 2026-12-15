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
     */
    function support_ticket_sla_sweep($db): array
    {
        $out = ['checked' => 0, 'breached' => 0, 'notified' => 0, 'ran_at' => date('Y-m-d H:i:s')];
        try {
            if (function_exists('ensureSupportTicketExtSchema')) { ensureSupportTicketExtSchema($db); }
            $now = date('Y-m-d H:i:s');
            // Open (not resolved/closed) parent tickets past SLA, not yet flagged.
            $rows = $db->select('tickets', ['id', 'ticket_id', 'subject', 'priority', 'assigned_to', 'sla_due_at'], [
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
                // Flag once (so we don't re-alert every run).
                try { $db->update('tickets', ['sla_breached_at' => $now], ['id' => (int) $t['id']]); } catch (\Throwable $e) { continue; }
                $out['breached']++;

                $msg = 'SLA breached on ticket #' . $t['ticket_id'] . ' (' . mb_strimwidth((string) ($t['subject'] ?? ''), 0, 50, '…') . ')'
                     . ' — priority ' . (string) ($t['priority'] ?? 'normal') . '. Please action it.';

                // Notify the assignee first; else fall back to online agents.
                $sent = false;
                $assignee = trim((string) ($t['assigned_to'] ?? ''));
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
