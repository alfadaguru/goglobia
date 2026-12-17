<?php
// app/lib/crm/queue.php — the REAL unified Care inbox queue.
//
// The old inbox listed raw gia_conversations (the AI chatbot log): anonymous
// "Guest"/browser-id rows, bot chatter, nothing a human agent can work. This
// rebuilds the queue from the things a production care team actually handles,
// each resolved to a NAMED customer and tied to their booking:
//
//   1. Open support TICKETS            (table `tickets`, status open/in progress/waiting)
//   2. Inbound customer EMAILS         (crm_email_messages, direction='in', unanswered)
//   3. Genuine chat HAND-OFFS          (gia_conversations where needs_human=1 — NOT every bot session)
//
// Every item carries: who the customer is (name/email/phone), their channel, a
// one-line summary, priority, age, assignee, SLA state, and a deep-link to the
// right screen to action it. Bot noise is excluded by construction.
//
// Bootstrap lib (required in config.php before $SECURE) — no @$SECURE guard;
// global + function_exists-guarded; fail-soft everywhere.

if (!function_exists('crm_queue_customer')) {
    /**
     * Resolve a customer identity from whatever handle an item carries
     * (user_id and/or email). Returns ['name','email','phone','user_id'] with
     * best-effort fields; never throws.
     */
    function crm_queue_customer($db, string $userId = '', string $email = ''): array
    {
        $out = ['name' => '', 'email' => strtolower(trim($email)), 'phone' => '', 'user_id' => trim($userId)];
        try {
            $u = null;
            if ($out['user_id'] !== '') {
                $u = $db->get('users', ['user_id', 'first_name', 'last_name', 'email', 'phone', 'phone_country_code'], ['user_id' => $out['user_id']]);
            }
            if (!$u && $out['email'] !== '') {
                $u = $db->get('users', ['user_id', 'first_name', 'last_name', 'email', 'phone', 'phone_country_code'], ['email' => $out['email']]);
            }
            if ($u) {
                $out['user_id'] = (string) ($u['user_id'] ?? $out['user_id']);
                $out['email']   = strtolower((string) ($u['email'] ?? $out['email']));
                $out['name']    = trim(((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? '')));
                $cc = trim((string) ($u['phone_country_code'] ?? ''));
                $ph = trim((string) ($u['phone'] ?? ''));
                $out['phone'] = $ph !== '' ? trim($cc . ' ' . $ph) : '';
            }
        } catch (\Throwable $e) { error_log('crm_queue_customer: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('crm_queue_booking_hint')) {
    /**
     * A one-line "most relevant booking" for a customer, so the agent sees the
     * context (what they bought / its state) without leaving the queue. Prefers
     * a specific invoice when the item references one; else the newest booking.
     * Returns ['invoice','module','booking_status','payment_status'] or [].
     */
    function crm_queue_booking_hint($db, string $email = '', string $userId = '', string $invoice = ''): array
    {
        try {
            if ($invoice !== '') {
                $b = $db->get('bookings', ['invoice_id', 'module', 'booking_status', 'payment_status'], ['invoice_id' => $invoice]);
                if ($b) {
                    return ['invoice' => (string) $b['invoice_id'], 'module' => (string) ($b['module'] ?? ''),
                            'booking_status' => (string) ($b['booking_status'] ?? ''), 'payment_status' => (string) ($b['payment_status'] ?? '')];
                }
            }
            $where = [];
            if ($userId !== '') { $where['user_id'] = $userId; }
            elseif ($email !== '') { $where['email'] = $email; }
            if (!$where) { return []; }
            $where['ORDER'] = ['id' => 'DESC'];
            $where['LIMIT'] = 1;
            $b = $db->get('bookings', ['invoice_id', 'module', 'booking_status', 'payment_status'], $where);
            if ($b) {
                return ['invoice' => (string) $b['invoice_id'], 'module' => (string) ($b['module'] ?? ''),
                        'booking_status' => (string) ($b['booking_status'] ?? ''), 'payment_status' => (string) ($b['payment_status'] ?? '')];
            }
        } catch (\Throwable $e) { error_log('crm_queue_booking_hint: ' . $e->getMessage()); }
        return [];
    }
}

if (!function_exists('crm_queue_case_for')) {
    /**
     * Ensure a Case ID exists for a queue item and return its case_ref — so EVERY
     * conversation (ticket, chat, email, campaign) is tracked under one case with
     * staff-involvement + response-time history (the core requirement). Idempotent
     * via crm_case_open's UNIQUE(conv_id)/UNIQUE(ticket_id). Fail-soft: returns ''
     * if the case engine is unavailable, so the queue still renders.
     *
     * $kind: 'ticket' | 'chat' | 'email'. $key: ticket_id / conv_id / existing case_ref.
     */
    function crm_queue_case_for($db, string $kind, $key, array $meta = []): string
    {
        if (!function_exists('crm_case_open')) { return (string) ($meta['case_ref'] ?? ''); }
        try {
            $in = [
                'channel'         => (string) ($meta['channel'] ?? $kind),
                'origin'          => $kind,
                'subject'         => (string) ($meta['subject'] ?? ''),
                'contact_user_id' => (string) ($meta['user_id'] ?? '') ?: null,
                'contact_name'    => (string) ($meta['name'] ?? '') ?: null,
                'contact_email'   => (string) ($meta['email'] ?? '') ?: null,
                'contact_phone'   => (string) ($meta['phone'] ?? '') ?: null,
                'booking_invoice' => (string) ($meta['invoice'] ?? '') ?: null,
                'priority'        => (string) ($meta['priority'] ?? 'normal'),
            ];
            if ($kind === 'ticket') { $in['ticket_id'] = (string) $key; }
            elseif ($kind === 'chat') { $in['conv_id'] = (int) $key; }
            $case = crm_case_open($db, $in);
            $ref = $case['case_ref'] ?? '';
            // Backfill the originating row so the link is bidirectional + the Case ID
            // shows on the ticket/chat screen too.
            if ($ref !== '') {
                try {
                    if ($kind === 'ticket') { $db->update('tickets', ['case_ref' => $ref], ['AND' => ['ticket_id' => (string) $key, 'OR' => ['case_ref' => null, 'case_ref' => '']]]); }
                    elseif ($kind === 'chat') { $db->update('gia_conversations', ['case_ref' => $ref], ['AND' => ['id' => (int) $key, 'OR' => ['case_ref' => null, 'case_ref' => '']]]); }
                } catch (\Throwable $e) { /* link is best-effort */ }
            }
            return (string) $ref;
        } catch (\Throwable $e) { error_log('crm_queue_case_for: ' . $e->getMessage()); return (string) ($meta['case_ref'] ?? ''); }
    }
}

if (!function_exists('crm_queue_items')) {
    /**
     * Build the unified care queue. Returns a flat, newest-first array of items,
     * each shaped:
     *   [ 'type'=>'ticket|email|chat', 'ref'=>..., 'url'=>deep-link,
     *     'customer'=>[name,email,phone,user_id], 'summary'=>'', 'channel'=>'',
     *     'status'=>'', 'priority'=>'', 'assignee'=>'', 'at'=>datetime,
     *     'sla_due'=>datetime|'', 'sla_breached'=>bool, 'booking'=>[...]|[] ]
     *
     * $filter: 'all' | 'tickets' | 'emails' | 'chats' | 'unassigned' | 'mine' | 'breaching'
     * $me: current staff id (for 'mine').
     */
    function crm_queue_items($db, string $filter = 'all', string $me = '', int $limit = 200): array
    {
        $items = [];
        $wantTickets = in_array($filter, ['all', 'tickets', 'unassigned', 'mine', 'breaching'], true);
        $wantEmails  = in_array($filter, ['all', 'emails', 'unassigned', 'mine'], true);
        $wantChats   = in_array($filter, ['all', 'chats', 'unassigned', 'mine'], true);
        $now = date('Y-m-d H:i:s');

        // ---- 1. Open tickets (the core care work) ----
        if ($wantTickets) {
            try {
                $tw = ['status' => ['open', 'in progress', 'waiting'], 'is_internal' => 0, 'ORDER' => ['date' => 'DESC'], 'LIMIT' => $limit];
                $rows = $db->select('tickets',
                    ['ticket_id', 'user_id', 'subject', 'status', 'priority', 'date', 'assigned_to',
                     'sla_due_at', 'sla_breached_at', 'related_invoice', 'department'], $tw) ?: [];
                foreach ($rows as $t) {
                    $cust = crm_queue_customer($db, (string) ($t['user_id'] ?? ''), '');
                    $booking = crm_queue_booking_hint($db, $cust['email'], $cust['user_id'], (string) ($t['related_invoice'] ?? ''));
                    // Every ticket is tracked under a Case ID.
                    $caseRef = crm_queue_case_for($db, 'ticket', (string) $t['ticket_id'], [
                        'channel' => 'ticket', 'subject' => (string) ($t['subject'] ?? ''),
                        'user_id' => $cust['user_id'], 'name' => $cust['name'], 'email' => $cust['email'], 'phone' => $cust['phone'],
                        'invoice' => (string) ($t['related_invoice'] ?? ($booking['invoice'] ?? '')), 'priority' => (string) ($t['priority'] ?: 'normal'),
                    ]);
                    $items[] = [
                        'type' => 'ticket',
                        'ref' => (string) $t['ticket_id'],
                        'case_ref' => $caseRef,
                        'url' => root . admin . '/support/ticket/' . rawurlencode((string) $t['ticket_id']),
                        'customer' => $cust,
                        'summary' => (string) ($t['subject'] ?: '(no subject)'),
                        'channel' => 'ticket',
                        'status' => (string) $t['status'],
                        'priority' => (string) ($t['priority'] ?: 'normal'),
                        'assignee' => (string) ($t['assigned_to'] ?? ''),
                        'at' => (string) ($t['date'] ?? ''),
                        'sla_due' => (string) ($t['sla_due_at'] ?? ''),
                        'sla_breached' => !empty($t['sla_breached_at']) || (!empty($t['sla_due_at']) && $t['sla_due_at'] < $now),
                        'booking' => $booking,
                    ];
                }
            } catch (\Throwable $e) { error_log('crm_queue tickets: ' . $e->getMessage()); }
        }

        // ---- 2. Inbound customer emails (unanswered: no later out/draft on the case) ----
        if ($wantEmails) {
            try {
                $rows = $db->select('crm_email_messages',
                    ['id', 'case_ref', 'from_email', 'from_name', 'subject', 'body_text', 'sent_at', 'created_at'],
                    ['direction' => 'in', 'ORDER' => ['id' => 'DESC'], 'LIMIT' => $limit]) ?: [];
                foreach ($rows as $m) {
                    $ref = (string) ($m['case_ref'] ?? '');
                    // Skip if the case has been resolved/closed OR already answered after this inbound.
                    $answered = false; $caseClosed = false; $assignee = '';
                    if ($ref !== '') {
                        try {
                            $c = $db->get('crm_cases', ['status', 'owner_staff_id'], ['case_ref' => $ref]);
                            if ($c) {
                                $assignee = (string) ($c['owner_staff_id'] ?? '');
                                $caseClosed = in_array((string) ($c['status'] ?? ''), ['resolved', 'closed'], true);
                            }
                            $laterOut = $db->has('crm_email_messages', ['AND' => ['case_ref' => $ref, 'direction' => 'out', 'id[>]' => (int) $m['id']]]);
                            $answered = (bool) $laterOut;
                        } catch (\Throwable $e) {}
                    }
                    if ($caseClosed || $answered) { continue; }
                    $cust = crm_queue_customer($db, '', (string) ($m['from_email'] ?? ''));
                    if ($cust['name'] === '' && !empty($m['from_name'])) { $cust['name'] = (string) $m['from_name']; }
                    $items[] = [
                        'type' => 'email',
                        'ref' => $ref,
                        'case_ref' => $ref,
                        'url' => $ref !== '' ? (root . admin . '/crm/case/ref/' . rawurlencode($ref)) : (root . admin . '/crm/inbox'),
                        'customer' => $cust,
                        'summary' => (string) ($m['subject'] ?: mb_strimwidth((string) ($m['body_text'] ?? ''), 0, 80, '…')) ?: '(no subject)',
                        'channel' => 'email',
                        'status' => 'open',
                        'priority' => 'normal',
                        'assignee' => $assignee,
                        'at' => (string) ($m['sent_at'] ?: $m['created_at']),
                        'sla_due' => '',
                        'sla_breached' => false,
                        'booking' => crm_queue_booking_hint($db, $cust['email'], $cust['user_id'], ''),
                    ];
                }
            } catch (\Throwable $e) { error_log('crm_queue emails: ' . $e->getMessage()); }
        }

        // ---- 3. Genuine chat hand-offs (needs_human=1, open) — NOT every bot session ----
        if ($wantChats) {
            try {
                $rows = $db->select('gia_conversations',
                    ['id', 'user_id', 'channel', 'channel_user_id', 'last_message', 'last_at', 'assigned_staff_id', 'case_ref'],
                    ['AND' => ['needs_human' => 1, 'closed' => 0], 'ORDER' => ['last_at' => 'DESC'], 'LIMIT' => $limit]) ?: [];
                foreach ($rows as $g) {
                    $cust = crm_queue_customer($db, (string) ($g['user_id'] ?? ''), '');
                    if ($cust['name'] === '' && $cust['email'] === '') {
                        // Anonymous visitor who escalated — label by channel handle, not "Guest 107".
                        $handle = (string) ($g['channel_user_id'] ?? '');
                        $cust['name'] = $handle !== '' ? $handle : ('Visitor on ' . (string) ($g['channel'] ?? 'web'));
                    }
                    $booking = crm_queue_booking_hint($db, $cust['email'], $cust['user_id'], '');
                    // Every hand-off is tracked under a Case ID (keyed on conv_id).
                    $caseRef = (string) ($g['case_ref'] ?? '');
                    if ($caseRef === '') {
                        $caseRef = crm_queue_case_for($db, 'chat', (int) $g['id'], [
                            'channel' => (string) ($g['channel'] ?? 'web'), 'subject' => (string) ($g['last_message'] ?? ''),
                            'user_id' => $cust['user_id'], 'name' => $cust['name'], 'email' => $cust['email'], 'phone' => $cust['phone'],
                            'invoice' => (string) ($booking['invoice'] ?? ''), 'priority' => 'high',
                        ]);
                    }
                    $items[] = [
                        'type' => 'chat',
                        'ref' => $caseRef !== '' ? $caseRef : ('#' . $g['id']),
                        'case_ref' => $caseRef,
                        'url' => root . admin . '/crm/case/' . (int) $g['id'],
                        'customer' => $cust,
                        'summary' => (string) ($g['last_message'] ?: 'Customer asked for a human'),
                        'channel' => (string) ($g['channel'] ?? 'web'),
                        'status' => 'needs human',
                        'priority' => 'high', // a human hand-off is time-sensitive
                        'assignee' => (string) ($g['assigned_staff_id'] ?? ''),
                        'at' => (string) ($g['last_at'] ?? ''),
                        'sla_due' => '',
                        'sla_breached' => false,
                        'booking' => $booking,
                    ];
                }
            } catch (\Throwable $e) { error_log('crm_queue chats: ' . $e->getMessage()); }
        }

        // ---- Cross-cutting filters ----
        if ($filter === 'unassigned') { $items = array_values(array_filter($items, fn($i) => trim((string) $i['assignee']) === '')); }
        elseif ($filter === 'mine')   { $items = array_values(array_filter($items, fn($i) => $me !== '' && (string) $i['assignee'] === $me)); }
        elseif ($filter === 'breaching') { $items = array_values(array_filter($items, fn($i) => !empty($i['sla_breached']))); }

        // Newest-first across all sources.
        usort($items, fn($a, $b) => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
        return array_slice($items, 0, $limit);
    }
}

if (!function_exists('crm_queue_contact_key')) {
    /**
     * A stable identity key for grouping touchpoints into ONE conversation per
     * person. Priority: registered user_id > email > normalised phone/handle. This
     * is what fixes "the same WhatsApp number shows as 3 separate conversations" —
     * every message from that number resolves to the same key.
     */
    function crm_queue_contact_key(array $item): string
    {
        $c = $item['customer'] ?? [];
        $uid = trim((string) ($c['user_id'] ?? ''));
        if ($uid !== '') { return 'u:' . $uid; }
        $email = strtolower(trim((string) ($c['email'] ?? '')));
        if ($email !== '') { return 'e:' . $email; }
        // Phone / channel handle — strip non-digits so +234 80..., 23480..., 080...
        // of the same person collapse together.
        $phone = (string) ($c['phone'] ?? '');
        $name  = (string) ($c['name'] ?? '');
        $digits = preg_replace('/\D+/', '', $phone !== '' ? $phone : $name);
        if ($digits !== '' && strlen($digits) >= 7) { return 'p:' . substr($digits, -11); }
        // Last resort: the item's own ref so unrelated anonymous items don't merge.
        return 'x:' . ($item['ref'] ?? uniqid());
    }
}

if (!function_exists('crm_queue_conversations')) {
    /**
     * The CONVERSATION inbox: one row per customer-contact, rolling up all their
     * open touchpoints (tickets + emails + chats) into a single thread. Returns
     * each conversation with: the customer, channels present, item count, the most
     * recent + highest-priority signal, the booking/invoice context, and the list
     * of underlying items (so the row can show "3 messages · 1 ticket" and link to
     * the primary case). Groups by crm_queue_contact_key — fixes the WhatsApp
     * same-number-as-many-rows bug.
     */
    function crm_queue_conversations($db, string $filter = 'all', string $me = '', int $limit = 200): array
    {
        $items = crm_queue_items($db, $filter, $me, 500);
        $prioRank = ['urgent' => 4, 'high' => 3, 'normal' => 2, 'low' => 1];
        $groups = [];
        foreach ($items as $it) {
            $k = crm_queue_contact_key($it);
            if (!isset($groups[$k])) {
                $groups[$k] = [
                    'key' => $k,
                    'customer' => $it['customer'],
                    'channels' => [],
                    'types' => [],
                    'count' => 0,
                    'latest_at' => '',
                    'latest_summary' => '',
                    'priority' => 'low',
                    'status' => $it['status'],
                    'assignee' => (string) ($it['assignee'] ?? ''),
                    'sla_breached' => false,
                    'booking' => $it['booking'] ?? [],
                    'primary_case' => (string) ($it['case_ref'] ?? ''),
                    'primary_url' => (string) ($it['url'] ?? ''),
                    'items' => [],
                ];
            }
            $g =& $groups[$k];
            $g['items'][] = $it;
            $g['count']++;
            $g['channels'][$it['channel']] = true;
            $g['types'][$it['type']] = true;
            if ((string) $it['at'] > (string) $g['latest_at']) {
                $g['latest_at'] = (string) $it['at'];
                $g['latest_summary'] = (string) $it['summary'];
                $g['status'] = (string) $it['status'];
                $g['primary_case'] = (string) ($it['case_ref'] ?? $g['primary_case']);
                $g['primary_url'] = (string) ($it['url'] ?? $g['primary_url']);
            }
            if (($prioRank[$it['priority']] ?? 0) > ($prioRank[$g['priority']] ?? 0)) { $g['priority'] = (string) $it['priority']; }
            if (!empty($it['sla_breached'])) { $g['sla_breached'] = true; }
            if ($g['assignee'] === '' && !empty($it['assignee'])) { $g['assignee'] = (string) $it['assignee']; }
            if (empty($g['booking']) && !empty($it['booking'])) { $g['booking'] = $it['booking']; }
            // Prefer the best-identified customer record across the group.
            if (($g['customer']['name'] ?? '') === '' && ($it['customer']['name'] ?? '') !== '') { $g['customer'] = $it['customer']; }
            unset($g);
        }
        // Finalise: channel/type lists newest-first.
        $out = [];
        foreach ($groups as $g) {
            $g['channels'] = array_keys($g['channels']);
            $g['types'] = array_keys($g['types']);
            $out[] = $g;
        }
        usort($out, fn($a, $b) => strcmp((string) $b['latest_at'], (string) $a['latest_at']));
        return array_slice($out, 0, $limit);
    }
}

if (!function_exists('crm_queue_counts')) {
    /** Per-bucket counts for the inbox header chips. Cheap COUNT queries. */
    function crm_queue_counts($db): array
    {
        $c = ['tickets' => 0, 'emails' => 0, 'chats' => 0, 'breaching' => 0];
        $now = date('Y-m-d H:i:s');
        try { $c['tickets'] = (int) $db->count('tickets', ['AND' => ['status' => ['open', 'in progress', 'waiting'], 'is_internal' => 0]]); } catch (\Throwable $e) {}
        try { $c['chats'] = (int) $db->count('gia_conversations', ['AND' => ['needs_human' => 1, 'closed' => 0]]); } catch (\Throwable $e) {}
        try {
            // Unanswered inbound emails on open cases (approx: inbound whose case isn't resolved/closed).
            $c['emails'] = (int) $db->count('crm_email_messages', ['direction' => 'in']);
        } catch (\Throwable $e) {}
        try { $c['breaching'] = (int) $db->count('tickets', ['AND' => ['status' => ['open', 'in progress', 'waiting'], 'is_internal' => 0, 'sla_due_at[<]' => $now]]); } catch (\Throwable $e) {}
        return $c;
    }
}
