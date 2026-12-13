<?php
// FILE: app/lib/supplier_referees.php
// REFEREE COMMISSIONS (owner feature, 2026-12-12).
//
// A supplier registers their own REFEREES (booking agents / introducers) and attaches
// one to a booking. When that booking's stay COMPLETES (checkout), the referee earns a
// commission — a FIXED flat amount OR a PERCENTAGE of the room gross (price_markup) —
// which the SUPPLIER settles to the referee via a statement (owner-money ledger, NOT the
// customer wallet or the platform spine).
//
// Owner decisions (locked):
//   • percentage is of the ROOM GROSS (bookings.price_markup — the guest total)
//   • the SUPPLIER pays the referee (out of their own earnings), via a referee statement
//   • commission QUALIFIES on CHECKOUT (stay happened → no clawback on no-show/cancel)
//   • a referee is a NAME-ON-FILE the supplier manages — no login / no portal
//
// This mirrors the property-owner management-agreement engine (supplier_owners.php):
// same fixed+pct math, same generate→mark-paid statement lifecycle. The commission is
// ALWAYS computed server-side from the stored booking — never a client figure.

if (!function_exists('referee_ensure_schema')) {
    /** Idempotently create the two referee tables. Mirrors the stays_owners pattern. */
    function referee_ensure_schema($db): void
    {
        try {
            $db->query("CREATE TABLE IF NOT EXISTS `supplier_referees` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `org_id` INT(11) NOT NULL,
                `name` VARCHAR(191) NOT NULL,
                `phone` VARCHAR(40) DEFAULT NULL,
                `email` VARCHAR(191) DEFAULT NULL,
                `default_rate_type` ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
                `default_rate_value` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                `currency` VARCHAR(3) DEFAULT NULL,
                `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
                `notes` VARCHAR(255) DEFAULT NULL,
                `created_by` VARCHAR(255) DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_org_status` (`org_id`,`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $db->query("CREATE TABLE IF NOT EXISTS `supplier_referee_bookings` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `org_id` INT(11) NOT NULL,
                `referee_id` INT(11) NOT NULL,
                `invoice_id` VARCHAR(191) NOT NULL,
                `stay_id` INT(11) NOT NULL,
                `rate_type` ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
                `rate_value` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                `commission_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                `currency` VARCHAR(3) DEFAULT NULL,
                `state` ENUM('pending','earned','paid','void') NOT NULL DEFAULT 'pending',
                `statement_id` INT(11) DEFAULT NULL,
                `qualified_at` DATETIME DEFAULT NULL,
                `paid_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_invoice` (`invoice_id`),
                KEY `idx_referee_state` (`referee_id`,`state`),
                KEY `idx_org` (`org_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $db->query("CREATE TABLE IF NOT EXISTS `supplier_referee_statements` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `org_id` INT(11) NOT NULL,
                `referee_id` INT(11) NOT NULL,
                `period_from` DATE DEFAULT NULL,
                `period_to` DATE DEFAULT NULL,
                `currency` VARCHAR(3) DEFAULT NULL,
                `total_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                `booking_count` INT(11) NOT NULL DEFAULT 0,
                `status` ENUM('generated','paid') NOT NULL DEFAULT 'generated',
                `payment_reference` VARCHAR(191) DEFAULT NULL,
                `paid_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_org_referee` (`org_id`,`referee_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (\Throwable $e) {
            error_log('referee_ensure_schema: ' . $e->getMessage());
        }
    }
}

// ---------------------------------------------------------------------------
// REFEREE REGISTRY (CRUD) — per supplier org.
// ---------------------------------------------------------------------------
if (!function_exists('referee_create')) {
    /** Register a referee. Returns the new id, or 0. rate_type: percent|fixed. */
    function referee_create($db, int $orgId, array $d): int
    {
        if ($orgId <= 0) { return 0; }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { return 0; }
        $rateType = ((string) ($d['default_rate_type'] ?? 'percent')) === 'fixed' ? 'fixed' : 'percent';
        $rateVal  = max(0.0, (float) ($d['default_rate_value'] ?? 0));
        if ($rateType === 'percent') { $rateVal = min(100.0, $rateVal); } // a % can't exceed 100
        try {
            $db->insert('supplier_referees', [
                'org_id'            => $orgId,
                'name'              => substr($name, 0, 191),
                'phone'             => trim((string) ($d['phone'] ?? '')) ?: null,
                'email'             => trim((string) ($d['email'] ?? '')) ?: null,
                'default_rate_type' => $rateType,
                'default_rate_value'=> $rateVal,
                'currency'          => (trim((string) ($d['currency'] ?? '')) ?: null),
                'status'            => 'active',
                'notes'             => substr(trim((string) ($d['notes'] ?? '')), 0, 255) ?: null,
                'created_by'        => (string) ($_SESSION['user_id'] ?? '') ?: null,
                'created_at'        => date('Y-m-d H:i:s'),
            ]);
            return (int) $db->id();
        } catch (\Throwable $e) { error_log('referee_create: ' . $e->getMessage()); return 0; }
    }
}

if (!function_exists('referee_update')) {
    /** Edit a referee (name / contact / default rate / status). Ownership-safe. */
    function referee_update($db, int $orgId, int $refereeId, array $d): bool
    {
        if ($orgId <= 0 || $refereeId <= 0) { return false; }
        $fields = [];
        if (array_key_exists('name', $d))  { $n = trim((string) $d['name']); if ($n !== '') { $fields['name'] = substr($n, 0, 191); } }
        if (array_key_exists('phone', $d)) { $fields['phone'] = trim((string) $d['phone']) ?: null; }
        if (array_key_exists('email', $d)) { $fields['email'] = trim((string) $d['email']) ?: null; }
        if (array_key_exists('default_rate_type', $d)) { $fields['default_rate_type'] = ((string) $d['default_rate_type']) === 'fixed' ? 'fixed' : 'percent'; }
        if (array_key_exists('default_rate_value', $d)) {
            $v = max(0.0, (float) $d['default_rate_value']);
            if (($fields['default_rate_type'] ?? '') === 'percent' || (($d['default_rate_type'] ?? '') === 'percent')) { $v = min(100.0, $v); }
            $fields['default_rate_value'] = $v;
        }
        if (array_key_exists('status', $d)) { $fields['status'] = ((string) $d['status']) === 'inactive' ? 'inactive' : 'active'; }
        if (array_key_exists('notes', $d)) { $fields['notes'] = substr(trim((string) $d['notes']), 0, 255) ?: null; }
        if (empty($fields)) { return false; }
        $fields['updated_at'] = date('Y-m-d H:i:s');
        try {
            $db->update('supplier_referees', $fields, ['id' => $refereeId, 'org_id' => $orgId]);
            return true;
        } catch (\Throwable $e) { error_log('referee_update: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('referee_list')) {
    /** Active-first list of an org's referees (read-only). */
    function referee_list($db, int $orgId): array
    {
        if ($orgId <= 0) { return []; }
        // Self-heal: on a brand-new/not-yet-migrated install the referee tables may
        // not exist yet (feature shipped 2026-12-12). Create them, then retry once —
        // same pattern as group_create/group_member_add. Prevents a noisy
        // "Table doesn't exist" and the feature silently showing empty.
        $select = fn() => $db->select('supplier_referees',
            ['id', 'name', 'phone', 'email', 'default_rate_type', 'default_rate_value', 'currency', 'status', 'notes'],
            ['org_id' => $orgId, 'ORDER' => ['status' => 'ASC', 'name' => 'ASC']]) ?: [];
        try {
            return $select();
        } catch (\Throwable $e) {
            if (function_exists('referee_ensure_schema')) {
                try { referee_ensure_schema($db); return $select(); }
                catch (\Throwable $e2) { error_log('referee_list (after ensure): ' . $e2->getMessage()); return []; }
            }
            error_log('referee_list: ' . $e->getMessage());
            return [];
        }
    }
}

// ---------------------------------------------------------------------------
// ATTACH a referee to a booking (at desk time). Snapshots the rate used (default
// OR a per-booking override) so a later change to the referee's default never
// rewrites history. One referee per booking (UNIQUE invoice_id).
// ---------------------------------------------------------------------------
if (!function_exists('referee_attach_to_booking')) {
    /**
     * Link a referee to a booking. $override (optional) = ['rate_type','rate_value']
     * to override the referee's default FOR THIS BOOKING. Re-attaching replaces the
     * existing link (as long as it hasn't been paid). Commission is NOT computed here —
     * it's computed at checkout from the real booking gross. Returns ['ok','message'].
     */
    function referee_attach_to_booking($db, int $orgId, int $refereeId, string $invoiceId, int $stayId, array $override = []): array
    {
        $invoiceId = trim($invoiceId);
        if ($orgId <= 0 || $refereeId <= 0 || $invoiceId === '' || $stayId <= 0) {
            return ['ok' => false, 'message' => 'Missing referee or booking.'];
        }
        $ref = $db->get('supplier_referees', ['id', 'default_rate_type', 'default_rate_value', 'status'],
            ['id' => $refereeId, 'org_id' => $orgId]);
        if (!$ref) { return ['ok' => false, 'message' => 'That referee is not on your list.']; }
        if (($ref['status'] ?? '') !== 'active') { return ['ok' => false, 'message' => 'That referee is inactive.']; }

        // Resolve the rate for THIS booking: an explicit override wins, else the default.
        $rateType = $ref['default_rate_type'];
        $rateVal  = (float) $ref['default_rate_value'];
        if (!empty($override['rate_type'])) {
            $rateType = ((string) $override['rate_type']) === 'fixed' ? 'fixed' : 'percent';
            $rateVal  = max(0.0, (float) ($override['rate_value'] ?? 0));
            if ($rateType === 'percent') { $rateVal = min(100.0, $rateVal); }
        }

        try {
            $existing = $db->get('supplier_referee_bookings', ['id', 'state'], ['invoice_id' => $invoiceId]);
            if ($existing) {
                if (in_array((string) $existing['state'], ['paid'], true)) {
                    return ['ok' => false, 'message' => 'A paid referee commission already exists on this booking.'];
                }
                $db->update('supplier_referee_bookings', [
                    'referee_id' => $refereeId, 'rate_type' => $rateType, 'rate_value' => $rateVal,
                    'org_id' => $orgId, 'stay_id' => $stayId,
                ], ['id' => (int) $existing['id']]);
                return ['ok' => true, 'message' => 'Referee updated on this booking.'];
            }
            $db->insert('supplier_referee_bookings', [
                'org_id'     => $orgId, 'referee_id' => $refereeId, 'invoice_id' => $invoiceId,
                'stay_id'    => $stayId, 'rate_type' => $rateType, 'rate_value' => $rateVal,
                'commission_amount' => 0, 'state' => 'pending', 'created_at' => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => true, 'message' => 'Referee attached to this booking.'];
        } catch (\Throwable $e) {
            error_log('referee_attach_to_booking: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not attach the referee.'];
        }
    }
}

if (!function_exists('referee_detach_from_booking')) {
    /** Remove a (not-yet-paid) referee link from a booking. */
    function referee_detach_from_booking($db, int $orgId, string $invoiceId): bool
    {
        $invoiceId = trim($invoiceId);
        if ($orgId <= 0 || $invoiceId === '') { return false; }
        try {
            $db->delete('supplier_referee_bookings', ['invoice_id' => $invoiceId, 'org_id' => $orgId, 'state[!]' => 'paid']);
            return true;
        } catch (\Throwable $e) { error_log('referee_detach_from_booking: ' . $e->getMessage()); return false; }
    }
}

// ---------------------------------------------------------------------------
// ACCRUE on checkout — the money trigger. Computes the commission from the real
// booking gross and flips pending→earned. Idempotent (already-earned/paid = no-op).
// ---------------------------------------------------------------------------
if (!function_exists('referee_accrue_on_checkout')) {
    /**
     * Fired from folio_checkout() when a stay completes. If the booking has a referee
     * link in 'pending', compute commission from the booking's price_markup (gross) and
     * mark it 'earned'. Server-computed only. Idempotent + fail-safe (never blocks checkout).
     * Returns ['ok','already'?,'amount'?].
     */
    function referee_accrue_on_checkout($db, string $invoiceId): array
    {
        $invoiceId = trim($invoiceId);
        if ($invoiceId === '') { return ['ok' => false]; }
        try {
            $link = $db->get('supplier_referee_bookings',
                ['id', 'referee_id', 'rate_type', 'rate_value', 'state'],
                ['invoice_id' => $invoiceId]);
            if (!$link) { return ['ok' => true, 'already' => false, 'amount' => 0.0]; } // no referee on this booking
            if (in_array((string) $link['state'], ['earned', 'paid'], true)) {
                return ['ok' => true, 'already' => true]; // already accrued — idempotent
            }
            if ((string) $link['state'] === 'void') { return ['ok' => true, 'already' => true]; }

            $b = $db->get('bookings', ['price_markup', 'currency_markup', 'booking_status'], ['invoice_id' => $invoiceId]);
            if (!$b) { return ['ok' => false]; }
            if (strtolower((string) ($b['booking_status'] ?? '')) === 'cancelled') {
                $db->update('supplier_referee_bookings', ['state' => 'void'], ['id' => (int) $link['id']]);
                return ['ok' => true, 'already' => true, 'amount' => 0.0];
            }
            $gross = round((float) ($b['price_markup'] ?? 0), 2);
            $currency = strtoupper(trim((string) ($b['currency_markup'] ?? ''))) ?: 'USD';

            $rateType = (string) $link['rate_type'];
            $rateVal  = (float) $link['rate_value'];
            $amount = $rateType === 'percent'
                ? round($gross * $rateVal / 100.0, 2)
                : round($rateVal, 2);
            // A fixed fee can't exceed the booking gross (no negative-margin payout).
            if ($rateType === 'fixed' && $amount > $gross) { $amount = $gross; }
            if ($amount < 0) { $amount = 0.0; }

            $db->update('supplier_referee_bookings', [
                'commission_amount' => $amount,
                'currency'          => $currency,
                'state'             => 'earned',
                'qualified_at'      => date('Y-m-d H:i:s'),
            ], ['id' => (int) $link['id'], 'state' => 'pending']); // state guard = no double-accrue
            return ['ok' => true, 'already' => false, 'amount' => $amount];
        } catch (\Throwable $e) {
            error_log('referee_accrue_on_checkout (' . $invoiceId . '): ' . $e->getMessage());
            return ['ok' => false];
        }
    }
}

// ---------------------------------------------------------------------------
// STATEMENT — what the supplier owes one referee. Generate aggregates the EARNED
// (unpaid, unstatemented) rows; mark-paid settles them. Mirrors owner_statement_*.
// ---------------------------------------------------------------------------
if (!function_exists('referee_statement_generate')) {
    /** Generate a statement for a referee's EARNED-but-unpaid commissions. Returns
     *  ['ok','statement_id'?,'total'?,'count'?,'message'?]. */
    function referee_statement_generate($db, int $orgId, int $refereeId): array
    {
        if ($orgId <= 0 || $refereeId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        try {
            $rows = $db->select('supplier_referee_bookings', ['id', 'commission_amount', 'currency', 'qualified_at'],
                ['org_id' => $orgId, 'referee_id' => $refereeId, 'state' => 'earned', 'statement_id' => null]) ?: [];
            if (!$rows) { return ['ok' => false, 'message' => 'No earned commissions to statement.']; }
            $total = 0.0; $currency = null; $ids = []; $minD = null; $maxD = null;
            foreach ($rows as $r) {
                $total += (float) $r['commission_amount'];
                $currency = $currency ?: ($r['currency'] ?: null);
                $ids[] = (int) $r['id'];
                $d = $r['qualified_at'] ?: null;
                if ($d) { $minD = $minD === null ? $d : min($minD, $d); $maxD = $maxD === null ? $d : max($maxD, $d); }
            }
            $total = round($total, 2);
            $result = ['ok' => false, 'message' => 'Could not generate.'];
            $db->action(function ($db) use ($orgId, $refereeId, $total, $currency, $ids, $minD, $maxD, &$result) {
                $db->insert('supplier_referee_statements', [
                    'org_id' => $orgId, 'referee_id' => $refereeId,
                    'period_from' => $minD ? substr($minD, 0, 10) : null,
                    'period_to'   => $maxD ? substr($maxD, 0, 10) : null,
                    'currency' => $currency, 'total_amount' => $total, 'booking_count' => count($ids),
                    'status' => 'generated', 'created_at' => date('Y-m-d H:i:s'),
                ]);
                $sid = (int) $db->id();
                if ($sid <= 0) { $result = ['ok' => false, 'message' => 'Insert failed']; return false; }
                $db->update('supplier_referee_bookings', ['statement_id' => $sid], ['id' => $ids]);
                $result = ['ok' => true, 'statement_id' => $sid, 'total' => $total, 'count' => count($ids)];
                return true;
            });
            return $result;
        } catch (\Throwable $e) {
            error_log('referee_statement_generate: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Statement error'];
        }
    }
}

if (!function_exists('referee_statement_mark_paid')) {
    /** Mark a referee statement PAID (records the supplier settled it; outside the
     *  platform spine). Flips the statement + its booking rows to paid. Idempotent. */
    function referee_statement_mark_paid($db, int $orgId, int $statementId, string $reference = ''): array
    {
        if ($orgId <= 0 || $statementId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        try {
            $st = $db->get('supplier_referee_statements', ['id', 'status', 'referee_id'],
                ['id' => $statementId, 'org_id' => $orgId]);
            if (!$st) { return ['ok' => false, 'message' => 'Statement not found']; }
            if (($st['status'] ?? '') === 'paid') { return ['ok' => true, 'already' => true, 'message' => 'Already paid.']; }
            $now = date('Y-m-d H:i:s');
            $db->action(function ($db) use ($orgId, $statementId, $reference, $now) {
                $db->update('supplier_referee_statements',
                    ['status' => 'paid', 'paid_at' => $now, 'payment_reference' => substr(trim($reference), 0, 191) ?: null],
                    ['id' => $statementId, 'org_id' => $orgId, 'status' => 'generated']);
                $db->update('supplier_referee_bookings',
                    ['state' => 'paid', 'paid_at' => $now],
                    ['statement_id' => $statementId, 'org_id' => $orgId, 'state' => 'earned']);
                return true;
            });
            return ['ok' => true, 'message' => 'Statement marked paid.'];
        } catch (\Throwable $e) {
            error_log('referee_statement_mark_paid: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not mark paid.'];
        }
    }
}

if (!function_exists('referee_summary')) {
    /** Read-only totals per referee for the registry screen:
     *  [referee_id => ['earned'=>float,'paid'=>float,'pending'=>int,'currency'=>str]]. */
    function referee_summary($db, int $orgId): array
    {
        $out = [];
        if ($orgId <= 0) { return $out; }
        try {
            foreach ($db->select('supplier_referee_bookings',
                ['referee_id', 'commission_amount', 'state', 'currency'],
                ['org_id' => $orgId]) ?: [] as $r) {
                $rid = (int) $r['referee_id'];
                if (!isset($out[$rid])) { $out[$rid] = ['earned' => 0.0, 'paid' => 0.0, 'pending' => 0, 'currency' => (string) ($r['currency'] ?? '')]; }
                $st = (string) $r['state'];
                if ($st === 'earned') { $out[$rid]['earned'] += (float) $r['commission_amount']; }
                elseif ($st === 'paid') { $out[$rid]['paid'] += (float) $r['commission_amount']; }
                elseif ($st === 'pending') { $out[$rid]['pending']++; }
                if (!empty($r['currency'])) { $out[$rid]['currency'] = (string) $r['currency']; }
            }
            foreach ($out as &$o) { $o['earned'] = round($o['earned'], 2); $o['paid'] = round($o['paid'], 2); }
            unset($o);
        } catch (\Throwable $e) { error_log('referee_summary: ' . $e->getMessage()); }
        return $out;
    }
}
