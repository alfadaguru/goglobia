<?php
// FILE: app/lib/supplier_groups.php
// GROUP & BLOCK RESERVATIONS (Phase 1 inc S38; catalogue module 08). Stays depth.
//
// A GROUP is a profile (company/organiser, arrival/departure, status). A BLOCK holds
// N rooms of a type for a date range against the SAME pooled stays_inventory via
// stays_hold_create (so a block can't oversell vs marketplace/walk-in/direct). A
// ROOMING LIST names the guests in the block. A group MASTER FOLIO routes charges
// (room/F&B/extras) + payments, posting a balanced GL entry on close.
//
// Block holds are long-lived: we pass a far-future hold window keyed to the block's
// cutoff, and the hold ref = "GRP:{blockId}" so the availability sweep + release
// target it precisely. Releasing a block frees the rooms immediately.
//
// Scoping enforced by the caller routes (supplier_can('reservations', …, $stayId)).
// Amounts server-tallied. Non-fatal throughout.

if (!function_exists('group_create')) {
    /** Create a group profile (enquiry) for a property. Returns id (0 on failure). */
    function group_create($db, int $stayId, array $d, string &$err = ''): int
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($stayId <= 0) { $err = 'No property selected.'; return 0; }
        if ($name === '') { $err = 'Give the group a name.'; return 0; }
        $arr = (string) ($d['arrival'] ?? '');
        $dep = (string) ($d['departure'] ?? '');
        // Attempt the insert; on a SCHEMA GAP (a behind-schema install missing a group column
        // like customer_id — added by a version-gated ensure that only runs after the admin DB
        // tool) self-heal once via ensureSupplierStaysSchema, then retry. This stops the old
        // failure mode where a missing column threw and the caller wrongly blamed the NAME.
        $attempt = function () use ($db, $stayId, $d, $name, $arr, $dep) {
            $orgId = function_exists('supplier_property_org') ? supplier_property_org($db, $stayId) : 0;
            $ref = 'GRP-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
            $db->insert('stays_groups', [
                'org_id'       => $orgId > 0 ? $orgId : null,
                'stay_id'      => $stayId,
                'reference'    => $ref,
                'name'         => substr($name, 0, 191),
                'company'      => trim((string) ($d['company'] ?? '')) ?: null,
                'contact_name' => trim((string) ($d['contact_name'] ?? '')) ?: null,
                'contact_email'=> trim((string) ($d['contact_email'] ?? '')) ?: null,
                'customer_id'  => ((int) ($d['customer_id'] ?? 0)) > 0 ? (int) $d['customer_id'] : null,
                'arrival'      => preg_match('/^\d{4}-\d{2}-\d{2}$/', $arr) ? $arr : null,
                'departure'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', $dep) ? $dep : null,
                'currency'     => strtoupper(substr((string) ($d['currency'] ?? 'USD'), 0, 3)),
                'status'       => 'enquiry',
                'created_by'   => (string) ($_SESSION['user_id'] ?? ''),
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
            return (int) $db->id();
        };
        try {
            return $attempt();
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $isSchemaGap = (stripos($msg, '1054') !== false) || (stripos($msg, 'Unknown column') !== false)
                || (stripos($msg, '1146') !== false) || (stripos($msg, "doesn't exist") !== false);
            if ($isSchemaGap && function_exists('ensureSupplierStaysSchema')) {
                try { ensureSupplierStaysSchema($db); } catch (\Throwable $e2) { error_log('group_create self-heal: ' . $e2->getMessage()); }
                try { return $attempt(); } // retry once after healing
                catch (\Throwable $e3) { $msg = $e3->getMessage(); }
            }
            error_log('group_create: ' . $msg);
            $err = 'Could not save the group (' . $msg . ')';
            return 0;
        }
    }
}

if (!function_exists('group_block_add')) {
    /**
     * Add a room block to a group: HOLD $qty of (room,option) across [from,to) via
     * stays_hold_create (the shared no-oversell gate), with a long window. On a
     * successful hold, records a stays_group_blocks row carrying the hold ref. If the
     * hold fails (not enough rooms), returns the failure — nothing is recorded.
     * Returns ['ok','block_id','message'].
     */
    function group_block_add($db, int $groupId, int $stayId, int $roomId, int $optionId, string $from, string $to, int $qty, string $cutoff = '', ?float $rate = null): array
    {
        if ($groupId <= 0 || $stayId <= 0 || $roomId <= 0 || $optionId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        $qty = max(1, (int) $qty);
        $cutoff = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($cutoff)) ? trim($cutoff) : null;
        $g = $db->get('stays_groups', ['id', 'status'], ['id' => $groupId, 'stay_id' => $stayId]);
        if (!$g || in_array($g['status'], ['cancelled'], true)) { return ['ok' => false, 'message' => 'Group not open']; }
        if (!function_exists('stays_hold_create')) { return ['ok' => false, 'message' => 'Inventory engine unavailable']; }

        // Long hold window (keeps the rooms blocked until released/cutoff). ~1 year.
        $ref = 'GRP:' . $groupId . ':' . $roomId . ':' . $optionId . ':' . bin2hex(random_bytes(3));
        $hold = stays_hold_create($db, $stayId, $roomId, $optionId, $from, $to, $qty, $ref, 525600);
        if (empty($hold['ok'])) { return ['ok' => false, 'message' => $hold['message'] ?? 'Not enough rooms available for the block.']; }

        try {
            $db->insert('stays_group_blocks', [
                'group_id'   => $groupId, 'stay_id' => $stayId, 'room_id' => $roomId, 'option_id' => $optionId,
                'date_from'  => $from, 'date_to' => $to, 'qty' => $qty,
                'hold_id'    => (int) ($hold['hold_id'] ?? 0), 'hold_ref' => $ref,
                'cutoff_date'=> $cutoff,
                'rate'       => ($rate !== null && $rate > 0) ? round($rate, 2) : null,
                'state'      => 'held', 'created_at' => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => true, 'block_id' => (int) $db->id(), 'message' => 'Block held (' . $qty . ' room(s)).'];
        } catch (\Throwable $e) {
            // Roll back the hold if the row insert fails.
            if (function_exists('stays_hold_release')) { stays_hold_release($db, $ref); }
            error_log('group_block_add: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not record the block.'];
        }
    }
}

if (!function_exists('group_block_release')) {
    /** Release a block's hold (frees the rooms). State-guarded; idempotent. */
    function group_block_release($db, int $blockId, int $stayId): bool
    {
        try {
            $b = $db->get('stays_group_blocks', ['id', 'hold_ref', 'state'], ['id' => $blockId, 'stay_id' => $stayId]);
            if (!$b || $b['state'] !== 'held') { return false; }
            if (function_exists('stays_hold_release')) { stays_hold_release($db, (string) $b['hold_ref']); }
            $db->update('stays_group_blocks', ['state' => 'released', 'updated_at' => date('Y-m-d H:i:s')],
                ['id' => $blockId, 'state' => 'held']);
            return true;
        } catch (\Throwable $e) { error_log('group_block_release: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('group_member_add_r')) {
    /**
     * Add a guest to the rooming list of a block — returns a REASONED result so the caller
     * can tell the operator WHY it failed instead of a generic 'Could not add guest'
     * (report 11.13-followup #2a: the rooming list 'returns an error' with no cause; the
     * usual cause is no held block, or the guest name blank). Returns ['ok','message'].
     */
    function group_member_add_r($db, int $groupId, int $stayId, int $blockId, string $guestName, array $opts = []): array
    {
        $guestName = trim($guestName);
        if ($guestName === '') { return ['ok' => false, 'message' => 'Enter the guest name.']; }
        if ($groupId <= 0) { return ['ok' => false, 'message' => 'No group selected.']; }
        if ($blockId <= 0) { return ['ok' => false, 'message' => 'Hold a block of rooms first, then add guests to it.']; }
        $blk = $db->get('stays_group_blocks', ['id', 'state'], ['id' => $blockId, 'group_id' => $groupId, 'stay_id' => $stayId]);
        if (!$blk) { return ['ok' => false, 'message' => 'That block was not found for this group — hold a block first.']; }
        if (($blk['state'] ?? '') !== 'held') { return ['ok' => false, 'message' => 'That block has been released; hold a new one.']; }
        // Insert the member; on a SCHEMA GAP (behind-schema install missing phone/customer_id on
        // stays_group_members — added by the version-gated ensure) self-heal once then retry. This
        // is the fix for "showed added successfully but the guest is nowhere": the insert was
        // throwing on a missing column and the guest was never actually saved.
        $attempt = function () use ($db, $groupId, $blockId, $guestName, $opts) {
            $db->insert('stays_group_members', [
                'group_id'  => $groupId, 'block_id' => $blockId,
                'guest_name'=> substr($guestName, 0, 120),
                'email'     => trim((string) ($opts['email'] ?? '')) ?: null,
                'phone'     => trim((string) ($opts['phone'] ?? '')) ?: null,
                'customer_id' => (int) ($opts['customer_id'] ?? 0) ?: null,
                'created_at'=> date('Y-m-d H:i:s'),
            ]);
            return (int) $db->id();
        };
        try {
            $newId = $attempt();
            if ($newId <= 0) { return ['ok' => false, 'message' => 'Could not save the guest.']; }
            return ['ok' => true, 'message' => 'Guest added to the rooming list.'];
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $isSchemaGap = (stripos($msg, '1054') !== false) || (stripos($msg, 'Unknown column') !== false)
                || (stripos($msg, '1146') !== false) || (stripos($msg, "doesn't exist") !== false);
            if ($isSchemaGap && function_exists('ensureSupplierStaysSchema')) {
                try { ensureSupplierStaysSchema($db); } catch (\Throwable $e2) { error_log('group_member_add_r self-heal: ' . $e2->getMessage()); }
                try { $newId = $attempt(); return $newId > 0 ? ['ok' => true, 'message' => 'Guest added to the rooming list.'] : ['ok' => false, 'message' => 'Could not save the guest.']; }
                catch (\Throwable $e3) { $msg = $e3->getMessage(); }
            }
            error_log('group_member_add_r: ' . $msg);
            // Owner/staff back-office screen — surface the real reason so a schema/DB issue
            // is diagnosable instead of a mystery 'error'.
            return ['ok' => false, 'message' => 'Could not add guest: ' . $msg];
        }
    }
}

if (!function_exists('group_member_add')) {
    /** Back-compat bool wrapper over group_member_add_r(). */
    function group_member_add($db, int $groupId, int $stayId, int $blockId, string $guestName, array $opts = []): bool
    {
        return !empty(group_member_add_r($db, $groupId, $stayId, $blockId, $guestName, $opts)['ok']);
    }
}

if (!function_exists('group_member_assign_room')) {
    /**
     * Assign a real physical room NUMBER to a group member (same capability a walk-in has).
     * Validation REUSES the one canonical set the booking path uses — no parallel rules:
     *   - the member exists and belongs to a group owned by $stayId;
     *   - the room belongs to $stayId, is active, and in an assignable hk_status;
     *   - the room is NOT taken for the member's BLOCK dates by any live booking OR any
     *     other group member — via hk_rooms_blocking (which now unions in group members),
     *     excluding THIS member's own current assignment;
     *   - the room has no active OOO block over those dates.
     * Serialized by a FOR UPDATE lock on the stays_physical_rooms row (same shared lock
     * point hk_assign_room_to_booking uses) so two concurrent assigns of the same room
     * can't both win. Returns ['ok'=>bool,'message'=>string].
     */
    function group_member_assign_room($db, int $memberId, int $stayId, int $physicalRoomId): array
    {
        if ($memberId <= 0 || $stayId <= 0 || $physicalRoomId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        try {
            // Member + its group (ownership) + its block (dates).
            $m = $db->get('stays_group_members', ['id', 'group_id', 'block_id'], ['id' => $memberId]);
            if (!$m) { return ['ok' => false, 'message' => 'Member not found']; }
            $blk = $db->get('stays_group_blocks', ['id', 'stay_id', 'date_from', 'date_to', 'room_id', 'state'],
                ['id' => (int) $m['block_id'], 'group_id' => (int) $m['group_id'], 'stay_id' => $stayId]);
            if (!$blk) { return ['ok' => false, 'message' => 'This member is not part of a block for your property.']; }
            if (($blk['state'] ?? '') !== 'held') { return ['ok' => false, 'message' => 'That block is no longer held.']; }

            // Room must be this property's, active, assignable status.
            $room = $db->get('stays_physical_rooms', ['id', 'hk_status', 'active', 'room_id'],
                ['id' => $physicalRoomId, 'stay_id' => $stayId]);
            if (!$room || (int) $room['active'] !== 1) { return ['ok' => false, 'message' => 'That room is not available for this property.']; }
            $assignable = function_exists('hk_assignable_statuses') ? hk_assignable_statuses() : ['clean', 'inspected'];
            if (!in_array((string) ($room['hk_status'] ?? ''), $assignable, true)) {
                return ['ok' => false, 'message' => 'That room is occupied or not ready. Pick an available room.'];
            }

            $from = (string) ($blk['date_from'] ?? ''); $to = (string) ($blk['date_to'] ?? '');

            $result = ['ok' => false, 'message' => 'Could not assign the room.'];
            $db->action(function ($db) use ($memberId, $stayId, $physicalRoomId, $from, $to, &$result) {
                // Shared lock point: serialize concurrent assigns of THIS physical room.
                try { $db->query('SELECT id FROM stays_physical_rooms WHERE id = :id FOR UPDATE', [':id' => $physicalRoomId]); }
                catch (\Throwable $e) { error_log('group_member_assign_room lock: ' . $e->getMessage()); $result = ['ok' => false, 'message' => 'Lock error']; return false; }

                // Active OOO block over the member's dates?
                if (function_exists('hk_room_has_ooo_overlap') && hk_room_has_ooo_overlap($db, $physicalRoomId, $from, $to)) {
                    $result = ['ok' => false, 'message' => 'That room is out of order for those dates.']; return false;
                }
                // Taken by any live booking OR another group member over the member's dates?
                // (hk_rooms_blocking now unions in group members.) Exclude THIS member's own
                // current assignment so re-saving the same room is a no-op, not a self-conflict.
                $blocking = function_exists('hk_rooms_blocking') ? hk_rooms_blocking($db, $stayId, $from, $to, '') : [];
                if (isset($blocking[$physicalRoomId]) && $blocking[$physicalRoomId] !== ('GRP:member:' . $memberId)) {
                    $result = ['ok' => false, 'message' => 'That room is already taken for those dates. Pick another.']; return false;
                }

                $db->update('stays_group_members',
                    ['physical_room_id' => $physicalRoomId],
                    ['id' => $memberId]);
                $result = ['ok' => true, 'message' => 'Room assigned.'];
                return true;
            });
            return $result;
        } catch (\Throwable $e) {
            error_log('group_member_assign_room: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Assign error'];
        }
    }
}

if (!function_exists('group_member_unassign_room')) {
    /** Clear a group member's physical-room assignment (frees the room). Owner-scoped via
     *  the member's group/block belonging to $stayId. Returns bool. */
    function group_member_unassign_room($db, int $memberId, int $stayId): bool
    {
        if ($memberId <= 0 || $stayId <= 0) { return false; }
        try {
            $m = $db->get('stays_group_members', ['id', 'group_id', 'block_id'], ['id' => $memberId]);
            if (!$m) { return false; }
            $blk = $db->get('stays_group_blocks', ['id'],
                ['id' => (int) $m['block_id'], 'group_id' => (int) $m['group_id'], 'stay_id' => $stayId]);
            if (!$blk) { return false; } // not this property's member
            $db->update('stays_group_members', ['physical_room_id' => null], ['id' => $memberId]);
            return true;
        } catch (\Throwable $e) { error_log('group_member_unassign_room: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('group_member_mark_paid')) {
    /**
     * Mark a BOOKED group member's reservation as PAID (report 11.13-followup #2b: "no way
     * to mark a group booking as paid"). Only acts on a member that was materialised into a
     * reservation (invoice_id set) whose booking belongs to $stayId and is not cancelled.
     * Idempotent. Returns ['ok'=>bool,'message'=>string].
     */
    function group_member_mark_paid($db, int $memberId, int $stayId): array
    {
        if ($memberId <= 0 || $stayId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        try {
            $m = $db->get('stays_group_members', ['id', 'group_id', 'block_id', 'invoice_id'], ['id' => $memberId]);
            if (!$m) { return ['ok' => false, 'message' => 'Member not found']; }
            // Ownership: the member's block must belong to a group for this property.
            $blk = $db->get('stays_group_blocks', ['id'],
                ['id' => (int) $m['block_id'], 'group_id' => (int) $m['group_id'], 'stay_id' => $stayId]);
            if (!$blk) { return ['ok' => false, 'message' => 'Not your property.']; }
            $inv = trim((string) ($m['invoice_id'] ?? ''));
            if ($inv === '') { return ['ok' => false, 'message' => 'Book this guest first, then mark it paid.']; }
            $b = $db->get('bookings', ['invoice_id', 'booking_status', 'payment_status', 'booking_data'], ['invoice_id' => $inv]);
            if (!$b || strtolower((string) ($b['booking_status'] ?? '')) === 'cancelled') { return ['ok' => false, 'message' => 'That reservation is not active.']; }
            $bd = json_decode((string) ($b['booking_data'] ?? ''), true);
            if (!is_array($bd) || (int) ($bd['hotel_id'] ?? 0) !== $stayId) { return ['ok' => false, 'message' => 'Not your property.']; }
            if (strtolower((string) ($b['payment_status'] ?? '')) === 'paid') {
                return ['ok' => true, 'already' => true, 'message' => 'Already paid.'];
            }
            $db->update('bookings',
                ['payment_status' => 'paid', 'paid_at' => date('Y-m-d H:i:s'),
                 'payment_gateway' => 'Front desk', 'updated_at' => date('Y-m-d H:i:s')],
                ['invoice_id' => $inv]);
            return ['ok' => true, 'message' => 'Marked paid.'];
        } catch (\Throwable $e) {
            error_log('group_member_mark_paid (' . $memberId . '): ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not mark paid.'];
        }
    }
}

if (!function_exists('group_member_checkin')) {
    /**
     * CHECK IN a single BOOKED group member's reservation, from the group detail page — so the
     * whole lifecycle lives on one screen instead of routing to each member's reservation page.
     * Mirrors group_member_mark_paid's ownership guards (member → block → this property, booking
     * live + this property's), then delegates to the SAME canonical folio_checkin the reservation
     * page uses (sets booking_data.pms_stay_state='checked_in'; no financial effect — checkout is
     * the money trigger). A guest can't be checked in without a room (same rule as the single
     * desk), so we require physical_room_id. Idempotent: an already-checked-in member is a no-op
     * success. Returns ['ok'=>bool,'already'=>?,'message'=>string].
     */
    function group_member_checkin($db, int $memberId, int $stayId): array
    {
        if ($memberId <= 0 || $stayId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        try {
            $m = $db->get('stays_group_members', ['id', 'group_id', 'block_id', 'physical_room_id', 'invoice_id'], ['id' => $memberId]);
            if (!$m) { return ['ok' => false, 'message' => 'Member not found']; }
            // Ownership: the member's block must belong to a group for this property.
            $blk = $db->get('stays_group_blocks', ['id'],
                ['id' => (int) $m['block_id'], 'group_id' => (int) $m['group_id'], 'stay_id' => $stayId]);
            if (!$blk) { return ['ok' => false, 'message' => 'Not your property.']; }
            $inv = trim((string) ($m['invoice_id'] ?? ''));
            if ($inv === '') { return ['ok' => false, 'message' => 'Book this guest first, then check in.']; }
            if ((int) ($m['physical_room_id'] ?? 0) <= 0) { return ['ok' => false, 'message' => 'Assign a room first, then check in.']; }
            $b = $db->get('bookings', ['invoice_id', 'booking_status', 'booking_data'], ['invoice_id' => $inv]);
            if (!$b || strtolower((string) ($b['booking_status'] ?? '')) === 'cancelled') { return ['ok' => false, 'message' => 'That reservation is not active.']; }
            $bd = json_decode((string) ($b['booking_data'] ?? ''), true);
            if (!is_array($bd) || (int) ($bd['hotel_id'] ?? 0) !== $stayId) { return ['ok' => false, 'message' => 'Not your property.']; }
            // Idempotent: already checked in → no-op success.
            if (function_exists('folio_stay_state') && folio_stay_state($b['booking_data'] ?? null) === 'checked_in') {
                return ['ok' => true, 'already' => true, 'message' => 'Already checked in.'];
            }
            if (!function_exists('folio_checkin')) { return ['ok' => false, 'message' => 'Check-in engine unavailable.']; }
            // ONE-ROOM-PER-GUEST (2026-12-12): refuse if this member (guest) is already
            // checked into another room, with the room so the desk can act. Payer unaffected.
            if (function_exists('guest_active_checkin_conflict')) {
                $conflict = guest_active_checkin_conflict($db, $inv);
                if ($conflict !== null) {
                    $where = !empty($conflict['room_number']) ? ' (room ' . $conflict['room_number'] . ')' : '';
                    return ['ok' => false, 'message' => 'This guest is already checked into another room' . $where
                        . '. Check them out there first.'];
                }
            }
            $ok = folio_checkin($db, $inv);
            // Open a folio for the stay (same as the reservation-page check-in path), best-effort.
            if ($ok && function_exists('folio_get_or_create')) { folio_get_or_create($db, $inv); }
            return $ok ? ['ok' => true, 'message' => 'Checked in.'] : ['ok' => false, 'message' => 'Could not check in.'];
        } catch (\Throwable $e) {
            error_log('group_member_checkin (' . $memberId . '): ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not check in.'];
        }
    }
}

if (!function_exists('group_member_checkout')) {
    /**
     * CHECK OUT a single group member's reservation, from the group detail page — so the whole
     * lifecycle lives on one screen. Mirrors group_member_checkin's ownership guards (member →
     * block → this property; booking live + this property's), then delegates to the SAME canonical
     * folio_checkout the reservation page uses. folio_checkout is the FINANCIAL trigger: it
     * finalizes the folio, posts the guest bill to the GL, and releases the supplier earning — and
     * it REQUIRES the guest to be checked in first (refuses otherwise), which is the correct guard,
     * so we rely on it rather than duplicating the rule. Idempotent: an already-checked-out member
     * (folio closed) returns already=true. Returns ['ok'=>bool,'already'=>?,'message'=>string].
     */
    function group_member_checkout($db, int $memberId, int $stayId): array
    {
        if ($memberId <= 0 || $stayId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        try {
            $m = $db->get('stays_group_members', ['id', 'group_id', 'block_id', 'invoice_id'], ['id' => $memberId]);
            if (!$m) { return ['ok' => false, 'message' => 'Member not found']; }
            // Ownership: the member's block must belong to a group for this property.
            $blk = $db->get('stays_group_blocks', ['id'],
                ['id' => (int) $m['block_id'], 'group_id' => (int) $m['group_id'], 'stay_id' => $stayId]);
            if (!$blk) { return ['ok' => false, 'message' => 'Not your property.']; }
            $inv = trim((string) ($m['invoice_id'] ?? ''));
            if ($inv === '') { return ['ok' => false, 'message' => 'Book + check this guest in first.']; }
            $b = $db->get('bookings', ['invoice_id', 'booking_status', 'booking_data'], ['invoice_id' => $inv]);
            if (!$b || strtolower((string) ($b['booking_status'] ?? '')) === 'cancelled') { return ['ok' => false, 'message' => 'That reservation is not active.']; }
            $bd = json_decode((string) ($b['booking_data'] ?? ''), true);
            if (!is_array($bd) || (int) ($bd['hotel_id'] ?? 0) !== $stayId) { return ['ok' => false, 'message' => 'Not your property.']; }
            if (!function_exists('folio_checkout')) { return ['ok' => false, 'message' => 'Check-out engine unavailable.']; }
            // folio_checkout enforces checked-in, finalizes the folio, and posts the GL. It returns
            // its own ['ok','message','already'] which we pass straight through.
            return folio_checkout($db, $inv);
        } catch (\Throwable $e) {
            error_log('group_member_checkout (' . $memberId . '): ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not check out.'];
        }
    }
}

if (!function_exists('group_member_book')) {
    /**
     * MATERIALISE a group member into a REAL confirmed reservation (report 11.13 #3c:
     * "group booking doesn't save as a reservation — not in room status / reservations").
     *
     * A group block HOLDS N rooms as a single stays_holds row (state='held', qty=N). This
     * converts ONE of those held rooms into an individual booking so the guest shows on the
     * front-desk room board + the reservations page — WITHOUT re-holding (no oversell window).
     * Inventory invariant (agent-verified option B): in ONE $db->action(), decrement the
     * block's held qty by 1, decrement stays_group_blocks.qty by 1, insert a 'consumed'
     * stays_holds row (qty=1, ref=invoice) for the new booking, and insert the bookings row
     * (confirmed), mirroring resv_create_walkin's insert. Committed total stays constant at
     * every instant, so no night ever looks free mid-operation.
     *
     * The member must already have a guest_name; a physical room is assigned onto the
     * booking's booking_data so it lands on the board. Idempotent: a member already booked
     * (invoice_id set + live) is a no-op success. Returns ['ok','invoice_id','message'].
     */
    function group_member_book($db, int $memberId, int $stayId): array
    {
        if ($memberId <= 0 || $stayId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        try {
            $m = $db->get('stays_group_members',
                ['id', 'group_id', 'block_id', 'guest_name', 'email', 'phone', 'customer_id', 'physical_room_id', 'invoice_id'],
                ['id' => $memberId]);
            if (!$m) { return ['ok' => false, 'message' => 'Member not found']; }

            // Idempotency: already materialised into a LIVE booking → no-op.
            $existingInv = trim((string) ($m['invoice_id'] ?? ''));
            if ($existingInv !== '') {
                $b = $db->get('bookings', ['invoice_id', 'booking_status'], ['invoice_id' => $existingInv]);
                if ($b && strtolower((string) ($b['booking_status'] ?? '')) !== 'cancelled') {
                    return ['ok' => true, 'invoice_id' => $existingInv, 'already' => true, 'message' => 'Already booked.'];
                }
            }

            $guestName = trim((string) ($m['guest_name'] ?? ''));
            if ($guestName === '') { return ['ok' => false, 'message' => 'Add the guest name first.']; }

            $blk = $db->get('stays_group_blocks',
                ['id', 'stay_id', 'group_id', 'room_id', 'option_id', 'date_from', 'date_to', 'qty', 'hold_id', 'rate', 'state'],
                ['id' => (int) $m['block_id'], 'group_id' => (int) $m['group_id'], 'stay_id' => $stayId]);
            if (!$blk) { return ['ok' => false, 'message' => 'This member is not part of a block for your property.']; }
            if (($blk['state'] ?? '') !== 'held') { return ['ok' => false, 'message' => 'That block is no longer held.']; }

            $roomId   = (int) $blk['room_id'];
            $optionId = (int) $blk['option_id'];
            $checkin  = (string) $blk['date_from'];
            $checkout = (string) $blk['date_to'];
            $holdId   = (int) ($blk['hold_id'] ?? 0);

            // Price the single room (server-authoritative; same helper the walk-in uses).
            $stay = $db->get('stays', ['currency'], ['id' => $stayId]);
            $currency = strtoupper(trim((string) ($stay['currency'] ?? 'USD'))) ?: 'USD';
            $net = null;
            if (function_exists('stays_recompute_net')) {
                $r = stays_recompute_net($db, $stayId,
                    [['room_id' => $roomId, 'quantity' => 1, 'option' => ['option_id' => $optionId]]],
                    $checkin, $checkout, $currency);
                if (!empty($r['ok'])) { $net = (float) $r['net']; }
            }
            // A negotiated group rate (per night) overrides the computed net when set.
            $nights = max(1, (int) round((strtotime($checkout) - strtotime($checkin)) / 86400));
            if ($blk['rate'] !== null && (float) $blk['rate'] > 0) { $net = round((float) $blk['rate'] * $nights, 2); }
            if ($net === null) { return ['ok' => false, 'message' => 'Could not price the room for those dates.']; }

            // OWN-INVENTORY group block: per-property own-inventory markup rule
            // (NULL = platform default, 0 = waived, N = custom) — Report 12.1 #1.
            $markup = $net;
            $moduleRow = $db->get('modules', '*', ['name' => 'hotels', 'type' => 'stays', 'status' => '1'])
                ?: $db->get('modules', '*', ['type' => 'stays', 'status' => '1']);
            if (function_exists('stays_own_markup_apply')) {
                $markup = stays_own_markup_apply($db, (int) $stayId, (float) $net, $moduleRow ?: null, (string) $currency);
            } elseif (function_exists('MARKUP')) {
                $mk = MARKUP($net, $moduleRow ?: null, $db, $currency, $currency);
                if (!empty($mk['price']) && (float) $mk['price'] > 0) { $markup = round((float) $mk['price'], 2); }
            }
            $invoiceId = function_exists('resv_generate_invoice_id') ? resv_generate_invoice_id() : ('GRPB-' . bin2hex(random_bytes(6)));
            $now = date('Y-m-d H:i:s');
            [$firstName, $lastName] = array_pad(explode(' ', $guestName, 2), 2, '');

            // Resolve the payer (customer) + stayer (guest) from the MEMBER's own details —
            // NOT auto-attached (report 11.13 #3a). customer_id on the member wins if set.
            // MUST resolve the payer BEFORE computing tax, so a tax-EXEMPT customer in a group
            // is exempted exactly like a single walk-in (Report 12.9 #2 — group had no
            // exemption at all).
            $orgId = function_exists('supplier_property_org') ? (int) supplier_property_org($db, $stayId) : 0;
            $custId = (int) ($m['customer_id'] ?? 0);
            $guestId = 0;
            if ($orgId > 0 && function_exists('contacts_resolve_for_booking')) {
                $custId = (int) contacts_resolve_for_booking($db, $orgId, [
                    'customer_id' => $custId, 'first_name' => $firstName, 'last_name' => $lastName,
                    'email' => (string) ($m['email'] ?? ''), 'phone' => (string) ($m['phone'] ?? ''),
                ]);
            }

            // SELF-MANAGED TAX (own-inventory group block): supplier's profile drives the
            // rate + inclusive|exclusive (per-property → org default → none=0%).
            //
            // EXEMPTION FOLLOWS THE GROUP PAYER (Report 12.10 follow-up): a group is billed
            // to ONE account — the payer/organiser picked for the whole group (its master
            // folio). So if THAT customer is tax-exempt, every room in the group is exempt,
            // regardless of each individual guest. We resolve the group's payer customer_id
            // and use it for the exemption check; it falls back to the member's own customer
            // only when the group has no payer on file (older/partial groups).
            $payerCustId = $custId;
            $grpRow = $db->get('stays_groups', ['customer_id'], ['id' => (int) $m['group_id']]);
            if ($grpRow && (int) ($grpRow['customer_id'] ?? 0) > 0) {
                $payerCustId = (int) $grpRow['customer_id'];
            }
            $taxAmount = 0.0; $finalTotal = round($markup, 2);
            $__grpOrg = $orgId > 0 ? $orgId : (function_exists('supplier_property_org') ? (int) supplier_property_org($db, $stayId) : 0);
            if (function_exists('supplier_tax_resolve') && $__grpOrg > 0) {
                $tr = supplier_tax_resolve($db, $__grpOrg, (int) $stayId, $markup, $payerCustId, '');
                $taxAmount = round((float) $tr['tax'], 2);
                if (!empty($tr['exempt'])) {
                    // Exempt: the resolver already computed the price the customer actually
                    // pays (net for inclusive, bare markup for exclusive).
                    $finalTotal = round((float) $tr['net'], 2);
                } else {
                    $finalTotal = ((string) $tr['mode'] === 'inclusive') ? round($markup, 2) : round($markup + $taxAmount, 2);
                }
            } elseif (function_exists('calculateTax')) {
                $taxAmount = round((float) (calculateTax($markup, 'hotels', $db)['tax_amount'] ?? 0), 2);
                $finalTotal = round($markup + $taxAmount, 2);
            }
            if ($orgId > 0 && function_exists('guests_resolve_for_booking')) {
                $guestId = (int) guests_resolve_for_booking($db, $orgId, [
                    'first_name' => $firstName, 'last_name' => $lastName,
                    'email' => (string) ($m['email'] ?? ''), 'phone' => (string) ($m['phone'] ?? ''),
                    'customer_id' => $custId,
                ]);
            }

            $bookingData = [
                'hotel_id'        => $stayId,
                'supplier'        => 'hotels',
                'checkin'         => $checkin,
                'checkout'        => $checkout,
                'currency'        => $currency,
                'booking_source'  => 'group',
                'created_by_desk' => (string) ($_SESSION['user_id'] ?? ''),
                'group_id'        => (int) $m['group_id'],
                'group_member_id' => $memberId,
                'rooms_data'      => [['adults' => 1, 'children' => 0]],
                'selected_rooms'  => [['room_id' => $roomId, 'quantity' => 1, 'option' => ['option_id' => $optionId]]],
            ];
            if ((int) ($m['physical_room_id'] ?? 0) > 0) {
                $bookingData['pms_physical_room_id'] = (int) $m['physical_room_id']; // so it shows on the board
            }

            $result = ['ok' => false, 'message' => 'Could not create the reservation.'];
            $db->action(function ($db) use (
                $blk, $holdId, $memberId, $stayId, $roomId, $optionId, $checkin, $checkout,
                $invoiceId, $net, $finalTotal, $taxAmount, $currency, $firstName, $lastName,
                $m, $bookingData, $custId, $guestId, $now, &$result
            ) {
                // 1) Lock the block's held hold row, verify it still has a room to give.
                $hold = null;
                if ($holdId > 0) {
                    $st = $db->query('SELECT id, qty, state FROM stays_holds WHERE id = :id FOR UPDATE', [':id' => $holdId]);
                    $hold = $st ? $st->fetch(\PDO::FETCH_ASSOC) : null;
                }
                if (!$hold || (string) $hold['state'] !== 'held' || (int) $hold['qty'] < 1) {
                    $result = ['ok' => false, 'message' => 'The block hold has no room left to book.']; return false;
                }
                // 2) Move 1 unit from the block's HELD row to a new CONSUMED row keyed to this
                //    invoice. Committed total (held+consumed) is unchanged → no oversell window.
                $db->query('UPDATE stays_holds SET qty = qty - 1 WHERE id = :id AND qty >= 1', [':id' => (int) $hold['id']]);
                $db->insert('stays_holds', [
                    'stay_id' => $stayId, 'room_id' => $roomId, 'option_id' => $optionId,
                    'date_from' => $checkin, 'date_to' => $checkout, 'qty' => 1,
                    'state' => 'consumed', 'ref' => $invoiceId, 'created_at' => $now,
                ]);
                // 3) Decrement the block's advertised qty (0 = fully picked up).
                $db->update('stays_group_blocks', ['qty' => max(0, (int) $blk['qty'] - 1), 'updated_at' => $now], ['id' => (int) $blk['id']]);
                // 4) Insert the real reservation (confirmed), mirroring resv_create_walkin.
                $db->insert('bookings', [
                    'invoice_id' => $invoiceId, 'module_type' => 'stays', 'module' => 'hotels',
                    'booking_date' => $now, 'booking_status' => 'confirmed', 'payment_status' => 'unpaid',
                    'paid_at' => null, 'price_original' => round($net, 2), 'price_markup' => $finalTotal,
                    'currency_markup' => $currency, 'tax' => $taxAmount,
                    'first_name' => $firstName, 'last_name' => $lastName,
                    'email' => trim((string) ($m['email'] ?? '')), 'phone' => trim((string) ($m['phone'] ?? '')),
                    'phone_country_code' => '', 'country' => '', 'address' => '', 'child_ages' => '', 'travellers' => '',
                    'adults' => 1, 'childs' => 0, 'booking_data' => json_encode($bookingData),
                    'customer_id' => $custId > 0 ? $custId : null, 'guest_id' => $guestId > 0 ? $guestId : null,
                    'payment_gateway' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ((int) $db->id() <= 0) { $result = ['ok' => false, 'message' => 'Could not save the reservation.']; return false; }
                // 5) Link the member → its booking.
                $db->update('stays_group_members', ['invoice_id' => $invoiceId, 'customer_id' => $custId > 0 ? $custId : null], ['id' => $memberId]);
                $result = ['ok' => true, 'invoice_id' => $invoiceId, 'message' => 'Reservation ' . $invoiceId . ' created from the group block.'];
                return true;
            });
            return $result;
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            error_log('group_member_book (' . $memberId . '): ' . $msg);
            // SELF-HEAL a schema gap (missing bookings column on a behind-schema install),
            // retry once (guarded by a per-member static so it can never loop), then surface
            // the REAL error instead of a generic lie (same pattern as resv_create_walkin).
            $isSchemaGap = (stripos($msg, '1054') !== false) || (stripos($msg, 'Unknown column') !== false)
                || (stripos($msg, '1146') !== false) || (stripos($msg, "doesn't exist") !== false);
            static $healedMembers = [];
            if ($isSchemaGap && empty($healedMembers[$memberId]) && function_exists('resv_ensure_booking_columns')) {
                $healedMembers[$memberId] = true;
                try { resv_ensure_booking_columns($db); } catch (\Throwable $e2) { error_log('group_member_book self-heal: ' . $e2->getMessage()); }
                return group_member_book($db, $memberId, $stayId); // retry once
            }
            return ['ok' => false, 'message' => 'Could not book the guest: ' . $msg];
        }
    }
}

if (!function_exists('group_rooming_import')) {
    /**
     * BULK ROOMING LIST IMPORT (PMS completion #08). Add many guests to a block at once
     * from a newline/comma-separated list. Each line is "Name" or "Name, email". Skips
     * blanks; caps at 500 per import. Returns ['ok','added','skipped','message'].
     */
    function group_rooming_import($db, int $groupId, int $stayId, int $blockId, string $raw): array
    {
        if ($groupId <= 0 || $blockId <= 0) { return ['ok' => false, 'message' => 'Bad input']; }
        $blk = $db->get('stays_group_blocks', ['id'], ['id' => $blockId, 'group_id' => $groupId, 'stay_id' => $stayId]);
        if (!$blk) { return ['ok' => false, 'message' => 'Block not found for this group.']; }

        $lines = preg_split('/\r\n|\r|\n/', (string) $raw) ?: [];
        $added = 0; $skipped = 0; $count = 0;
        try {
            foreach ($lines as $line) {
                if ($count >= 500) { break; }
                $line = trim($line);
                if ($line === '') { continue; }
                $count++;
                // "Name, email" or "Name <email>" or just "Name".
                $email = '';
                if (strpos($line, ',') !== false) {
                    $parts = array_map('trim', explode(',', $line, 2));
                    $name = $parts[0]; $email = $parts[1] ?? '';
                } elseif (preg_match('/^(.*)<([^>]+)>\s*$/', $line, $m)) {
                    $name = trim($m[1]); $email = trim($m[2]);
                } else {
                    $name = $line;
                }
                if ($name === '') { $skipped++; continue; }
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $email = ''; }
                $ok = group_member_add($db, $groupId, $stayId, $blockId, $name, ['email' => $email]);
                if ($ok) { $added++; } else { $skipped++; }
            }
        } catch (\Throwable $e) {
            error_log('group_rooming_import: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Import failed.'];
        }
        return ['ok' => true, 'added' => $added, 'skipped' => $skipped,
                'message' => $added . ' guest(s) added' . ($skipped ? ', ' . $skipped . ' skipped' : '') . '.'];
    }
}

if (!function_exists('group_pickup_summary')) {
    /**
     * PICKUP REPORT (PMS completion #08). For each block: rooms held (qty) vs rooming
     * list filled (members), and the pickup gap. Plus group totals. Read-only.
     * Returns ['blocks'=>[['block_id','room_id','option_id','qty','members','gap']...],
     *          'held_total','members_total','pickup_pct'].
     */
    function group_pickup_summary($db, int $groupId, int $stayId): array
    {
        $out = ['blocks' => [], 'held_total' => 0, 'members_total' => 0, 'pickup_pct' => 0.0];
        try {
            $blocks = $db->select('stays_group_blocks',
                ['id', 'room_id', 'option_id', 'qty', 'state'],
                ['group_id' => $groupId, 'stay_id' => $stayId]) ?: [];
            foreach ($blocks as $b) {
                $bid = (int) $b['id'];
                $members = (int) $db->count('stays_group_members', ['group_id' => $groupId, 'block_id' => $bid]);
                $qty = (int) $b['qty'];
                $active = in_array((string) ($b['state'] ?? ''), ['held', 'released'], true);
                if ((string) ($b['state'] ?? '') !== 'released') { $out['held_total'] += $qty; }
                $out['members_total'] += $members;
                $out['blocks'][] = [
                    'block_id' => $bid, 'room_id' => (int) $b['room_id'], 'option_id' => (int) $b['option_id'],
                    'qty' => $qty, 'state' => (string) ($b['state'] ?? ''), 'members' => $members,
                    'gap' => max(0, $qty - $members),
                ];
            }
            $out['pickup_pct'] = $out['held_total'] > 0
                ? round($out['members_total'] / $out['held_total'] * 100, 1) : 0.0;
        } catch (\Throwable $e) { error_log('group_pickup_summary: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('group_folio_add')) {
    /** Add a master-folio line to an open group (room/charge/extra/payment/refund). */
    function group_folio_add($db, int $groupId, int $stayId, string $type, float $amount, string $desc = ''): bool
    {
        // credit_note = a DISCOUNT on the group bill (reduces charges, mirrors the
        // single-booking folio). group_totals subtracts it from charges.
        $type = in_array($type, ['room', 'charge', 'extra', 'payment', 'refund', 'credit_note'], true) ? $type : '';
        $amount = round($amount, 2);
        if ($groupId <= 0 || $type === '' || $amount <= 0) { return false; }
        try {
            $g = $db->get('stays_groups', ['id', 'status'], ['id' => $groupId, 'stay_id' => $stayId]);
            if (!$g || in_array($g['status'], ['completed', 'cancelled'], true)) { return false; }
            $db->insert('stays_group_items', [
                'group_id'   => $groupId, 'type' => $type,
                'description'=> substr(trim($desc), 0, 191) ?: ucfirst($type),
                'amount'     => $amount, 'created_at' => date('Y-m-d H:i:s'),
            ]);
            return true;
        } catch (\Throwable $e) { error_log('group_folio_add: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('group_totals')) {
    /** ['charges','payments','balance'] for a group master folio. */
    function group_totals($db, int $groupId): array
    {
        $out = ['charges' => 0.0, 'payments' => 0.0, 'balance' => 0.0];
        try {
            foreach ($db->select('stays_group_items', ['type', 'amount'], ['group_id' => $groupId]) ?: [] as $it) {
                $amt = round((float) $it['amount'], 2);
                $t = (string) $it['type'];
                if ($t === 'payment') { $out['payments'] += $amt; }
                elseif ($t === 'refund') { $out['payments'] -= $amt; }
                // credit_note is a DISCOUNT — it reduces the charges (not a payment), so the
                // balance a guest owes drops. Mirrors supplier_folio.php's credit_note.
                elseif ($t === 'credit_note') { $out['charges'] -= $amt; }
                else { $out['charges'] += $amt; }
            }
            $out['charges'] = round($out['charges'], 2);
            $out['payments'] = round($out['payments'], 2);
            $out['balance'] = round($out['charges'] - $out['payments'], 2);
        } catch (\Throwable $e) { error_log('group_totals: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('group_set_status')) {
    /**
     * Transition a group: enquiry→confirmed→completed | cancelled. On COMPLETE, post
     * the master-folio charges to the GL (DR 1200 City-AR / CR 4000 revenue), once,
     * atomically. On CANCEL, release all its held blocks. Returns bool.
     */
    function group_set_status($db, int $groupId, int $stayId, string $to): bool
    {
        $allowed = ['enquiry' => ['confirmed', 'cancelled'], 'confirmed' => ['completed', 'cancelled'], 'completed' => [], 'cancelled' => []];
        try {
            $g = $db->get('stays_groups', '*', ['id' => $groupId, 'stay_id' => $stayId]);
            if (!$g) { return false; }
            $from = (string) $g['status'];
            if (!in_array($to, $allowed[$from] ?? [], true)) { return false; }

            if ($to === 'cancelled') {
                // Free every held block.
                foreach ($db->select('stays_group_blocks', ['id'], ['group_id' => $groupId, 'state' => 'held']) ?: [] as $b) {
                    group_block_release($db, (int) $b['id'], $stayId);
                }
                $db->update('stays_groups', ['status' => 'cancelled', 'updated_at' => date('Y-m-d H:i:s')], ['id' => $groupId, 'status' => $from]);
                return true;
            }

            if ($to === 'completed') {
                $totals = group_totals($db, $groupId);
                // Ensure a real org so completion POSTS to the books rather than silently
                // skipping the GL when stays.org_id was never backfilled (MEDIUM audit).
                $orgId = ($g['org_id'] !== null && (int) $g['org_id'] > 0) ? (int) $g['org_id'] : 0;
                if ($orgId <= 0 && function_exists('supplier_property_org_ensure')) {
                    $orgId = supplier_property_org_ensure($db, $stayId);
                }
                $ok = false;
                $db->action(function ($db) use ($groupId, $stayId, $g, $orgId, $totals, &$ok) {
                    $lock = $db->query('SELECT status FROM stays_groups WHERE id=:x FOR UPDATE', [':x' => $groupId]);
                    $cur = $lock ? $lock->fetch(\PDO::FETCH_ASSOC) : null;
                    if (!$cur || $cur['status'] !== 'confirmed') { $ok = false; return false; }
                    if ($orgId > 0 && $totals['charges'] > 0 && function_exists('gl_post')) {
                        // Charges: DR City-AR / CR Revenue.
                        $res = gl_post($db, $orgId, [
                            ['code' => '1200', 'debit' => $totals['charges']],
                            ['code' => '4000', 'credit' => $totals['charges']],
                        ], ['source' => 'group', 'reference' => (string) $g['reference'], 'currency' => (string) $g['currency'],
                            'property_id' => $stayId, 'memo' => 'Group ' . $g['reference']]);
                        // FAIL-HARD: a failed GL post must ROLL BACK the whole completion
                        // (mirrors the folio-checkout fix). Previously the error was only
                        // logged and the group was still marked 'completed' below, leaving
                        // a completed group with no/partial books. gl_post is idempotent on
                        // (org,source,reference), so a retry re-posts cleanly.
                        if (empty($res['ok'])) { error_log('group complete GL: ' . ($res['message'] ?? '?')); $ok = false; return false; }
                        // AR RELIEF: payments collected against the master folio must
                        // relieve City-AR (DR Cash / CR City-AR), else AR stays overstated
                        // forever. Net of refunds; only when positive. Separate source so
                        // the idempotency key doesn't collide with the charges entry.
                        $netPaid = round((float) ($totals['payments'] ?? 0), 2);
                        if ($netPaid > 0) {
                            $pres = gl_post($db, $orgId, [
                                ['code' => '1000', 'debit' => $netPaid],
                                ['code' => '1200', 'credit' => $netPaid],
                            ], ['source' => 'group_payment', 'reference' => (string) $g['reference'], 'currency' => (string) $g['currency'],
                                'property_id' => $stayId, 'memo' => 'Group payment ' . $g['reference']]);
                            if (empty($pres['ok'])) { error_log('group payment GL: ' . ($pres['message'] ?? '?')); $ok = false; return false; }
                        }
                    }
                    $db->update('stays_groups', ['status' => 'completed', 'completed_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')],
                        ['id' => $groupId, 'status' => 'confirmed']);
                    $ok = true; return true;
                });
                return !empty($ok);
            }

            $db->update('stays_groups', ['status' => $to, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $groupId, 'status' => $from]);
            return true;
        } catch (\Throwable $e) { error_log('group_set_status: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('groups_for_property')) {
    /** Groups for a property (read-only). */
    function groups_for_property($db, int $stayId, int $limit = 100): array
    {
        if ($stayId <= 0) { return []; }
        try {
            return $db->select('stays_groups',
                ['id', 'reference', 'name', 'company', 'arrival', 'departure', 'currency', 'status'],
                ['stay_id' => $stayId, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => max(1, $limit)]) ?: [];
        } catch (\Throwable $e) { error_log('groups_for_property: ' . $e->getMessage()); return []; }
    }
}

// ===========================================================================
// MODULE 08 DEEPEN: cutoff auto-release, group check-in, master invoice.
// ===========================================================================

if (!function_exists('group_cutoff_sweep')) {
    /**
     * CUTOFF / RELEASE: auto-release any held block whose cutoff_date has passed (rooms
     * not picked up by the cutoff return to general sale). Idempotent — releases via the
     * state-guarded group_block_release. Scope to one property or (stayId=0) all.
     * Returns the number of blocks released. Call from a cron or the groups page load.
     */
    function group_cutoff_sweep($db, int $stayId = 0): int
    {
        $today = date('Y-m-d');
        $released = 0;
        try {
            $where = ['state' => 'held', 'cutoff_date[<]' => $today, 'cutoff_date[!]' => null];
            if ($stayId > 0) { $where['stay_id'] = $stayId; }
            $blocks = $db->select('stays_group_blocks', ['id', 'stay_id'], $where) ?: [];
            foreach ($blocks as $b) {
                if (group_block_release($db, (int) $b['id'], (int) $b['stay_id'])) { $released++; }
            }
        } catch (\Throwable $e) { error_log('group_cutoff_sweep: ' . $e->getMessage()); }
        return $released;
    }
}

if (!function_exists('group_checkin_all')) {
    /**
     * GROUP CHECK-IN: bulk check-in every rooming-list member of a group that has a linked
     * booking (members may carry an invoice_id once individual bookings are created).
     * Delegates to the canonical folio_checkin per booking. Members without a booking are
     * skipped (a group block holds inventory but a member needs a booking to check in).
     * Returns ['checked_in'=>int,'skipped'=>int].
     */
    function group_checkin_all($db, int $groupId, int $stayId): array
    {
        $out = ['checked_in' => 0, 'skipped' => 0];
        try {
            // SCOPE THE GROUP to $stayId (audit #15): every sibling group function keys
            // stays_groups by id AND stay_id, but this one didn't — so a caller could bulk
            // check-in members of a group belonging to another property/org. Verify first.
            if (!$db->has('stays_groups', ['id' => $groupId, 'stay_id' => $stayId])) {
                return $out; // not this property's group → do nothing
            }
            $members = $db->select('stays_group_members', ['id', 'email', 'guest_name', 'invoice_id'],
                ['group_id' => $groupId]) ?: [];
            foreach ($members as $m) {
                $inv = null;
                // PREFERRED: the member was materialised into a real reservation (the 'Book'
                // action stamps member.invoice_id). Use that direct link — it is reliable and
                // works for guests with no email. Verify the booking is this property's + live.
                $linked = trim((string) ($m['invoice_id'] ?? ''));
                if ($linked !== '') {
                    $lb = $db->get('bookings', ['invoice_id', 'booking_status', 'booking_data'], ['invoice_id' => $linked]);
                    if ($lb && strtolower((string) ($lb['booking_status'] ?? '')) !== 'cancelled') {
                        $bd = json_decode((string) ($lb['booking_data'] ?? ''), true);
                        if (is_array($bd) && (int) ($bd['hotel_id'] ?? 0) === $stayId) { $inv = $linked; }
                    }
                }
                // FALLBACK: older members (no direct link) — match by email, scoped to this
                // property (audit #15: an unscoped email match could check in a foreign booking).
                $email = trim((string) ($m['email'] ?? ''));
                if ($inv === null && $email !== '') {
                    $cands = $db->select('bookings', ['invoice_id', 'booking_data'],
                        ['email' => $email, 'module_type' => ['stays', 'hotels'],
                         'booking_data[~]' => '%"hotel_id":' . (int) $stayId . '%', // % wrapped (underscore defeats Medoo auto-wrap)
                         'ORDER' => ['id' => 'DESC'], 'LIMIT' => 20]) ?: [];
                    foreach ($cands as $cb) {
                        $bd = json_decode((string) ($cb['booking_data'] ?? ''), true);
                        if (is_array($bd) && (int) ($bd['hotel_id'] ?? 0) === $stayId) { // verify, not just LIKE
                            $inv = (string) $cb['invoice_id'];
                            break;
                        }
                    }
                }
                if ($inv !== null && function_exists('folio_checkin') && folio_checkin($db, $inv)) {
                    if (function_exists('folio_get_or_create')) { folio_get_or_create($db, $inv); }
                    $out['checked_in']++;
                } else {
                    $out['skipped']++;
                }
            }
        } catch (\Throwable $e) { error_log('group_checkin_all: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('group_invoice_data')) {
    /**
     * GROUP INVOICE: assemble a printable master-folio invoice for a group — the group
     * header, its blocks (rooms/nights/rate), the master-folio line items and the totals.
     * Read-only. Returns ['group','blocks','items','totals'] or null.
     */
    function group_invoice_data($db, int $groupId, int $stayId): ?array
    {
        try {
            $g = $db->get('stays_groups', '*', ['id' => $groupId, 'stay_id' => $stayId]);
            if (!$g) { return null; }
            $blocks = $db->select('stays_group_blocks', '*', ['group_id' => $groupId]) ?: [];

            // Enrich each block with BOOKED + TOTAL room counts. blocks.qty is the REMAINING
            // unbooked rooms (group_member_book decrements it on each pickup), so after the
            // block is fully booked it reads 0 — which showed as "0 rooms" on the invoice
            // (Report 12.9 follow-up). The meaningful figures are: booked = members of this
            // block that have a live booking; total = booked + remaining. Rooms is displayed
            // as "total (booked picked up)".
            foreach ($blocks as &$__b) {
                $bid = (int) ($__b['id'] ?? 0);
                $remaining = (int) ($__b['qty'] ?? 0);
                $booked = 0;
                foreach ($db->select('stays_group_members', ['invoice_id'], ['block_id' => $bid]) ?: [] as $__mm) {
                    $iv = trim((string) ($__mm['invoice_id'] ?? ''));
                    if ($iv === '') { continue; }
                    $st = $db->get('bookings', ['booking_status'], ['invoice_id' => $iv]);
                    if ($st && strtolower((string) ($st['booking_status'] ?? '')) !== 'cancelled') { $booked++; }
                }
                $__b['booked'] = $booked;
                $__b['total']  = $booked + $remaining;
            }
            unset($__b);

            // PER-MEMBER LINES (Report 12.9 #3): the group invoice used to read ONLY the
            // stays_group_items folio, but group_member_book() creates real `bookings` rows
            // and never writes a folio 'room' line — so a group with booked (even paid)
            // members showed "No folio items" and a 0.00 balance. Build the invoice from the
            // actual member bookings: one line per booked member (guest — what they pay),
            // plus whatever payments have been taken, so the invoice reflects reality.
            $items = [];
            $charges = 0.0; $payments = 0.0;
            $members = $db->select('stays_group_members',
                ['id', 'guest_name', 'invoice_id'],
                ['group_id' => $groupId, 'ORDER' => ['id' => 'ASC']]) ?: [];
            $invIds = [];
            foreach ($members as $mm) { $iv = trim((string) ($mm['invoice_id'] ?? '')); if ($iv !== '') { $invIds[] = $iv; } }
            $bookingByInv = [];
            if ($invIds) {
                foreach ($db->select('bookings',
                    ['invoice_id', 'price_markup', 'tax', 'payment_status', 'booking_status'],
                    ['invoice_id' => $invIds]) ?: [] as $br) {
                    $bookingByInv[(string) $br['invoice_id']] = $br;
                }
            }
            foreach ($members as $mm) {
                $iv = trim((string) ($mm['invoice_id'] ?? ''));
                if ($iv === '' || !isset($bookingByInv[$iv])) { continue; } // only BOOKED members bill
                $b = $bookingByInv[$iv];
                if (strtolower((string) ($b['booking_status'] ?? '')) === 'cancelled') { continue; }
                $amt = round((float) ($b['price_markup'] ?? 0), 2);
                $paid = strtolower((string) ($b['payment_status'] ?? '')) === 'paid';
                $items[] = [
                    'description' => trim((string) ($mm['guest_name'] ?? 'Guest')) . ' — ' . $iv,
                    'type'        => 'room',
                    'amount'      => $amt,
                    'paid'        => $paid,
                ];
                $charges += $amt;
                if ($paid) { $payments += $amt; }
            }

            // Also fold in any MANUAL master-folio lines (extras, discounts, manual payments)
            // the desk added directly on the group — these are real and must still show.
            foreach ($db->select('stays_group_items', '*', ['group_id' => $groupId, 'ORDER' => ['id' => 'ASC']]) ?: [] as $it) {
                $amt = round((float) ($it['amount'] ?? 0), 2);
                $type = (string) $it['type'];
                $items[] = ['description' => (string) ($it['description'] ?? ucfirst($type)), 'type' => $type, 'amount' => $amt];
                if ($type === 'payment') { $payments += $amt; }
                elseif ($type === 'refund') { $payments -= $amt; }
                elseif ($type === 'credit_note') { $charges -= $amt; }
                else { $charges += $amt; }
            }

            $charges = round($charges, 2); $payments = round($payments, 2);
            $totals = ['charges' => $charges, 'payments' => $payments, 'balance' => round($charges - $payments, 2)];
            return ['group' => $g, 'blocks' => $blocks, 'items' => $items, 'totals' => $totals];
        } catch (\Throwable $e) { error_log('group_invoice_data: ' . $e->getMessage()); return null; }
    }
}

// ============================================================================
// BULK group operations (front-desk audit 2026-11-15) — collapse the per-guest
// click-fest. EACH of these is a thin loop over the EXISTING, individually-guarded
// per-member function (group_member_assign_room / group_member_book /
// group_member_mark_paid). They add NO new assign/book/pay logic, so every oversell,
// double-book, double-pay and ownership guard proven on the single-member path applies
// unchanged — a bulk run can never do something a sequence of single clicks couldn't.
// Ownership is enforced inside the per-member fns via $stayId. Each returns a tally
// ['ok'=>int, 'skipped'=>int, 'failed'=>int, 'message'=>string] for a single flash line.
// ============================================================================

if (!function_exists('group_bulk_assign')) {
    /**
     * Auto-assign a physical room to every UNASSIGNED, UNBOOKED member of a group whose
     * block is still 'held'. For each such member it picks the next free room of the block's
     * type (reusing the SAME canonical guards hk_rooms_blocking + hk_assignable_statuses the
     * per-member assign and the detail picker use) and calls group_member_assign_room, which
     * does the authoritative FOR UPDATE re-check. A room chosen here but grabbed concurrently
     * simply fails that member (counted) — never an oversell.
     */
    function group_bulk_assign($db, int $groupId, int $stayId): array
    {
        $ok = 0; $skipped = 0; $failed = 0;
        try {
            $g = $db->get('stays_groups', ['id'], ['id' => $groupId, 'stay_id' => $stayId]);
            if (!$g) { return ['ok' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Not your group.']; }
            $assignable = function_exists('hk_assignable_statuses') ? hk_assignable_statuses() : ['clean', 'inspected'];
            $blocks = $db->select('stays_group_blocks', ['id', 'room_id', 'date_from', 'date_to', 'state'],
                ['group_id' => $groupId, 'stay_id' => $stayId, 'state' => 'held', 'ORDER' => ['id' => 'ASC']]) ?: [];
            foreach ($blocks as $blk) {
                $bid = (int) $blk['id'];
                $members = $db->select('stays_group_members', ['id', 'physical_room_id', 'invoice_id'],
                    ['block_id' => $bid, 'ORDER' => ['id' => 'ASC']]) ?: [];
                $roomTypeId = (int) ($blk['room_id'] ?? 0);
                $from = (string) ($blk['date_from'] ?? ''); $to = (string) ($blk['date_to'] ?? '');
                $blocking = function_exists('hk_rooms_blocking') ? hk_rooms_blocking($db, $stayId, $from, $to, '') : [];
                $pool = [];
                foreach (($db->select('stays_physical_rooms', ['id', 'hk_status'],
                        ['stay_id' => $stayId, 'active' => 1, 'room_id' => $roomTypeId, 'ORDER' => ['room_number' => 'ASC']]) ?: []) as $pr) {
                    $prid = (int) $pr['id'];
                    if (!in_array((string) ($pr['hk_status'] ?? ''), $assignable, true)) { continue; }
                    if (isset($blocking[$prid])) { continue; }
                    $pool[] = $prid;
                }
                $pi = 0;
                foreach ($members as $m) {
                    if ((int) ($m['physical_room_id'] ?? 0) > 0 || trim((string) ($m['invoice_id'] ?? '')) !== '') { $skipped++; continue; }
                    if ($pi >= count($pool)) { $failed++; continue; }
                    $prid = $pool[$pi++];
                    $r = group_member_assign_room($db, (int) $m['id'], $stayId, $prid);
                    if (!empty($r['ok'])) { $ok++; }
                    else { $failed++; $pi--; /* that room didn't take; let the next member retry it */ }
                }
            }
        } catch (\Throwable $e) {
            error_log('group_bulk_assign(' . $groupId . '): ' . $e->getMessage());
        }
        $msg = $ok . ' assigned'
            . ($skipped > 0 ? ', ' . $skipped . ' already assigned/booked' : '')
            . ($failed > 0 ? ', ' . $failed . ' had no free room' : '') . '.';
        return ['ok' => $ok, 'skipped' => $skipped, 'failed' => $failed, 'message' => $msg];
    }
}

if (!function_exists('group_bulk_book')) {
    /**
     * Book every bookable member of a group. Delegates each to group_member_book (holds the
     * block hold FOR UPDATE, decrements atomically, idempotent for already-booked, refuses
     * when the hold is exhausted) — the held-qty ceiling and no-double-book guarantee are
     * inherited exactly. An already-booked member counts as 'skipped'.
     */
    function group_bulk_book($db, int $groupId, int $stayId): array
    {
        $ok = 0; $skipped = 0; $failed = 0;
        try {
            $g = $db->get('stays_groups', ['id'], ['id' => $groupId, 'stay_id' => $stayId]);
            if (!$g) { return ['ok' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Not your group.']; }
            $members = $db->select('stays_group_members', ['id'], ['group_id' => $groupId, 'ORDER' => ['id' => 'ASC']]) ?: [];
            foreach ($members as $m) {
                $r = group_member_book($db, (int) $m['id'], $stayId);
                if (!empty($r['already'])) { $skipped++; }
                elseif (!empty($r['ok'])) { $ok++; }
                else { $failed++; }
            }
        } catch (\Throwable $e) {
            error_log('group_bulk_book(' . $groupId . '): ' . $e->getMessage());
        }
        $msg = $ok . ' booked'
            . ($skipped > 0 ? ', ' . $skipped . ' already booked' : '')
            . ($failed > 0 ? ', ' . $failed . ' could not book (assign a room / block full?)' : '') . '.';
        return ['ok' => $ok, 'skipped' => $skipped, 'failed' => $failed, 'message' => $msg];
    }
}

if (!function_exists('group_bulk_mark_paid')) {
    /**
     * Mark every BOOKED member of a group paid. Delegates each to group_member_mark_paid
     * (server-derived, idempotent, ownership-checked — takes no client amount). A member not
     * yet booked, or already paid, counts as 'skipped'.
     */
    function group_bulk_mark_paid($db, int $groupId, int $stayId): array
    {
        $ok = 0; $skipped = 0; $failed = 0;
        try {
            $g = $db->get('stays_groups', ['id'], ['id' => $groupId, 'stay_id' => $stayId]);
            if (!$g) { return ['ok' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Not your group.']; }
            $members = $db->select('stays_group_members', ['id', 'invoice_id'], ['group_id' => $groupId, 'ORDER' => ['id' => 'ASC']]) ?: [];
            foreach ($members as $m) {
                if (trim((string) ($m['invoice_id'] ?? '')) === '') { $skipped++; continue; }
                $r = group_member_mark_paid($db, (int) $m['id'], $stayId);
                if (!empty($r['already'])) { $skipped++; }
                elseif (!empty($r['ok'])) { $ok++; }
                else { $failed++; }
            }
        } catch (\Throwable $e) {
            error_log('group_bulk_mark_paid(' . $groupId . '): ' . $e->getMessage());
        }
        $msg = $ok . ' marked paid'
            . ($skipped > 0 ? ', ' . $skipped . ' not booked / already paid' : '')
            . ($failed > 0 ? ', ' . $failed . ' failed' : '') . '.';
        return ['ok' => $ok, 'skipped' => $skipped, 'failed' => $failed, 'message' => $msg];
    }
}
