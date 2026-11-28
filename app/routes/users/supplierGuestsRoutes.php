<?php
// FILE: app/routes/users/supplierGuestsRoutes.php
// Guest CRM routes (Phase 1 inc S29). supplier_can_orgwide('guests', …)-scoped (guest-create
// also accepts reservations:edit — see the quick-create note below).
// Profiles are read-only aggregates from bookings; only the note/VIP is writable.
// Reuses the stays owner/deny helpers (loaded earlier in _routes.php).

@$SECURE or die('Access Denied!');

if (!function_exists('_guests_ctx')) {
    /** ['owner'=>string,'org'=>int] for the acting supplier (owner or staff → parent),
     *  or null. */
    function _guests_ctx($db): ?array
    {
        $ctx = supplier_acting_context($db);
        if ($ctx === null || !empty($ctx['is_admin'])) { return null; }
        $owner = (string) $ctx['owner'];
        $org = function_exists('supplier_org_for_owner') ? supplier_org_for_owner($db, $owner) : 0;
        return ['owner' => $owner, 'org' => $org];
    }
}

// GET /supplier/guests — guest list (searchable)
$router->get('/supplier/guests', function () use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $c = _guests_ctx($db);
    if ($c === null) { header('Location: ' . root . 'login'); exit; }
    if (!supplier_can_orgwide($db, 'guests', 'view')) { _supplier_stays_deny('Not authorised.'); }

    $stayIds = supplier_owned_stay_ids($db, $c['owner']);
    $search = trim((string) ($_GET['q'] ?? ''));
    // One-time idempotent backfill so the STORED book reflects existing bookings —
    // including the no-email walk-ins the old derived (email-keyed) list dropped.
    if ($c['org'] > 0 && function_exists('guests_backfill_from_bookings')) {
        try { guests_backfill_from_bookings($db, (int) $c['org'], $stayIds); }
        catch (\Throwable $e) { error_log('guests backfill (list): ' . $e->getMessage()); }
    }
    // Source of truth = the STORED guest records (stays_guests). Normalise to the fields
    // the list view reads; the detail link uses the email token when present (keeps the
    // existing email-keyed guest page), else a guest-by-id route for no-email guests.
    $vip = [];
    if (function_exists('guests_stored_list')) {
        $guests = guests_stored_list($db, (int) $c['org'], ['q' => $search]);
        foreach ($guests as &$g) {
            $em = (string) ($g['email'] ?? '');
            $g['name']  = (string) ($g['display_name'] ?? '');
            $g['email'] = $em;
            $g['phone'] = (string) ($g['phone'] ?? '');
            $g['link']  = $em !== '' ? (root . 'supplier/guests/' . rawurlencode(guest_token($em)))
                                     : (root . 'supplier/guests/g/' . (int) ($g['id'] ?? 0));
            if ($c['org'] > 0 && $em !== '') { $m = guest_profile_meta($db, $c['org'], $em); if (!empty($m['vip'])) { $vip[$em] = true; } }
        }
        unset($g);
    } else {
        $guests = function_exists('guest_list') ? guest_list($db, $stayIds, $search) : [];
        foreach ($guests as &$g) { $g['link'] = root . 'supplier/guests/' . rawurlencode($g['token'] ?? ''); }
        unset($g);
        if ($c['org'] > 0) { foreach ($guests as $g) { $m = guest_profile_meta($db, $c['org'], $g['email']); if (!empty($m['vip'])) { $vip[$g['email']] = true; } } }
    }
    $propMap = [];
    if (!empty($stayIds)) {
        try { foreach ($db->select('stays', ['id', 'name'], ['id' => $stayIds]) ?: [] as $p) { $propMap[(int) $p['id']] = $p['name']; } } catch (\Throwable $e) {}
    }
    // Loyalty config (for the settings panel; owner-editable).
    $loyaltyCfg = ($c['org'] > 0 && function_exists('loyalty_config')) ? loyalty_config($db, $c['org']) : ['enabled' => false, 'points_per_currency' => 1.0];
    $isOwner = !empty(($oc = supplier_acting_context($db)) && !empty($oc['is_owner']));

    $title = 'Guests'; $description = ''; $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/guests/list.php";
    require_once views . "includes/footer.php";
});

// GET /supplier/guests/g/{id} — a STORED guest's profile (by stays_guests id). The detail
// page for guests without an email (no email token). Registered BEFORE the generic token
// route so 'g' is never mistaken for a token. If the guest HAS an email we redirect to the
// richer email-keyed page (history + loyalty); else we render the stored row + its bookings.
$router->get('/supplier/guests/g/([0-9]+)', function ($id) use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $c = _guests_ctx($db);
    if ($c === null) { header('Location: ' . root . 'login'); exit; }
    // SINGLE guest profile (a clerk viewing one guest they're serving) — gate on guests:view,
    // not supplier_can_orgwide which hard-denies 'selected'-scope front-desk staff (Report
    // 11.25 follow-up). Org-scoping is still enforced below. The bulk list keeps orgwide.
    if (!supplier_can($db, 'guests', 'view')) { _supplier_stays_deny('Not authorised.'); }
    $gid = (int) $id;
    $guest = ($c['org'] > 0) ? $db->get('stays_guests',
        ['id', 'display_name', 'phone', 'email', 'id_doc', 'nationality', 'contact_id', 'created_at'],
        ['id' => $gid, 'org_id' => (int) $c['org']]) : null;
    if (!$guest) { _supplier_stays_deny('Guest not found.'); }
    if (!empty($guest['email']) && function_exists('guest_token')) {
        header('Location: ' . root . 'supplier/guests/' . rawurlencode(guest_token((string) $guest['email']))); exit;
    }
    $stayIds = supplier_owned_stay_ids($db, $c['owner']);
    $bookings = [];
    try {
        $bookings = $db->select('bookings',
            ['invoice_id', 'booking_status', 'payment_status', 'price_markup', 'currency_markup', 'booking_data', 'created_at'],
            ['guest_id' => $gid, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 200]) ?: [];
    } catch (\Throwable $e) {}
    $linkedCustomer = (!empty($guest['contact_id']) && function_exists('contacts_get'))
        ? contacts_get($db, (int) $c['org'], (int) $guest['contact_id']) : null;
    $title = 'Guest — ' . ($guest['display_name'] ?? ''); $description = ''; $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/guests/detail-stored.php";
    require_once views . "includes/footer.php";
});

// GET /supplier/guests/search — JSON typeahead for the booking form (search a STORED guest
// by name / phone / email). Mirrors /supplier/customers/search. MUST be registered BEFORE
// the generic /supplier/guests/{token} GET route so 'search' isn't captured as a token.
$router->get('/supplier/guests/search', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    SUPPLIER_OR_STAFF_AUTH($db);
    $c = _guests_ctx($db);
    // SEARCH-TO-ATTACH (front desk): a property-scoped ('selected') clerk MUST be able to
    // find an existing guest to attach to a booking they're making at their own property.
    // supplier_can_orgwide() HARD-DENIES every 'selected'-scope staffer, so this returned an
    // EMPTY list for scoped front-desk staff — they couldn't see ANY existing guests (Report
    // 11.25 follow-up: "can't see existing guests/customers"). Gate on guests:view (the
    // permission-matrix check, scope-agnostic) instead — the result is only names/phones to
    // attach, scoped to the staffer's own org, not bulk org-wide data. The LIST/profile
    // pages that truly span properties keep supplier_can_orgwide.
    if ($c === null || !supplier_can($db, 'guests', 'view')) { echo json_encode(['results' => []]); exit; }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q === '' || (int) $c['org'] <= 0) { echo json_encode(['results' => []]); exit; }
    $rows = function_exists('guests_stored_list') ? guests_stored_list($db, (int) $c['org'], ['q' => $q, 'limit' => 20]) : [];
    $out = [];
    foreach ($rows as $g) {
        $out[] = [
            'id'    => (int) ($g['id'] ?? 0),
            'name'  => (string) ($g['display_name'] ?? ''),
            'phone' => (string) ($g['phone'] ?? ''),
            'email' => (string) ($g['email'] ?? ''),
            'contact_id' => (int) ($g['contact_id'] ?? 0), // already linked to a customer?
        ];
    }
    echo json_encode(['results' => $out]); exit;
});

// POST /supplier/guests/quick-create — create (or dedupe-find) a stored guest from
// name/phone/email and return it, so the front-desk "Add guest" popup can attach a
// guest_id without leaving the page (mirrors /supplier/customers/quick-create). REUSES
// guests_resolve_for_booking — the SAME create-or-find the booking engine uses — so a
// guest made here is identical to one made at submit time. Name + phone required.
$router->post('/supplier/guests/quick-create', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard(); // X-CSRF-TOKEN header (fetch) or csrf_token field; JSON 403 on fail
    $c = _guests_ctx($db);
    // GATE: creating a guest is authorised by EITHER front-desk OR guest-management
    // permission — because the "Add guest" popup is reachable from two legitimate places:
    //   • the reservation/group booking form (a FRONT-DESK act → reservations:edit), and
    //   • guest management (a GUEST-SERVICES act → guests:edit).
    // Report 11.25 #1: a staffer granted the "Guests" area (guests:edit) but NOT
    // "Reservations" edit was denied here with "Not authorised", because this gate only
    // accepted reservations:edit — so the permission an admin naturally grants to let
    // someone manage/create guests did nothing. Accept either. (We do NOT use the org-wide
    // gate, which hard-denies every 'selected'-scope staffer regardless of granted
    // permission — Report 11.20 #1. Creating a single contact to attach to a booking at the
    // staffer's own property is not org-spanning data, so it rides the per-area permission.
    // View/list/profile of ALL guests DOES span properties and stays on supplier_can_orgwide.)
    $__canCreateGuest = supplier_can($db, 'reservations', 'edit') || supplier_can($db, 'guests', 'edit');
    if ($c === null || (int) $c['org'] <= 0 || !$__canCreateGuest) {
        echo json_encode(['ok' => false, 'message' => 'Not authorised.']); exit;
    }
    $orgId = (int) $c['org'];
    $first = trim((string) ($_POST['first_name'] ?? ''));
    $last  = trim((string) ($_POST['last_name'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    if ($first === '' && $last === '') { echo json_encode(['ok' => false, 'message' => 'A guest name is required.']); exit; }
    if (!function_exists('supplier_valid_phone') || !supplier_valid_phone($phone)) {
        echo json_encode(['ok' => false, 'message' => 'A valid phone number is required (at least 7 digits).']); exit;
    }
    if (!function_exists('guests_resolve_for_booking')) {
        echo json_encode(['ok' => false, 'message' => 'Guest engine unavailable.']); exit;
    }
    $gid = (int) guests_resolve_for_booking($db, $orgId, [
        'first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'email' => $email,
    ]);
    if ($gid <= 0) { echo json_encode(['ok' => false, 'message' => 'Could not save the guest.']); exit; }
    $row = $db->get('stays_guests', ['id', 'display_name', 'phone', 'email', 'contact_id'], ['id' => $gid, 'org_id' => $orgId]);
    echo json_encode(['ok' => true, 'guest' => [
        'id'         => $gid,
        'name'       => (string) ($row['display_name'] ?? trim($first . ' ' . $last)),
        'phone'      => (string) ($row['phone'] ?? $phone),
        'email'      => (string) ($row['email'] ?? $email),
        'contact_id' => (int) ($row['contact_id'] ?? 0),
    ]]); exit;
});

// POST /supplier/guests/{id}/make-customer — one-click: promote a stored guest to a
// Customer (payer). If a customer with the same phone already exists in the org, LINK to
// it; otherwise create one from the guest's name/phone/email and link (guest.contact_id).
// Name + phone are mandatory on the guest, so the created customer always satisfies the
// customer name+phone rule. Returns JSON {ok, contact_id, name, already}.
$router->post('/supplier/guests/([0-9]+)/make-customer', function ($id) use ($SECURE, $db) {
    header('Content-Type: application/json');
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    $c = _guests_ctx($db);
    if ($c === null || !supplier_can_orgwide($db, 'customers', 'edit')) { echo json_encode(['ok' => false, 'message' => 'Not authorised.']); exit; }
    $orgId = (int) $c['org'];
    $gid = (int) $id;
    $g = $orgId > 0 ? $db->get('stays_guests', ['id', 'display_name', 'phone', 'email', 'contact_id'], ['id' => $gid, 'org_id' => $orgId]) : null;
    if (!$g) { echo json_encode(['ok' => false, 'message' => 'Guest not found.']); exit; }

    // Already linked → return that customer (idempotent).
    if ((int) ($g['contact_id'] ?? 0) > 0 && $db->has('stays_contacts', ['id' => (int) $g['contact_id'], 'org_id' => $orgId])) {
        echo json_encode(['ok' => true, 'already' => true, 'contact_id' => (int) $g['contact_id'],
            'name' => (string) ($db->get('stays_contacts', 'display_name', ['id' => (int) $g['contact_id']]) ?: $g['display_name'])]); exit;
    }

    $phone = trim((string) ($g['phone'] ?? ''));
    $name  = trim((string) ($g['display_name'] ?? ''));
    $email = trim((string) ($g['email'] ?? ''));
    if ($name === '' || !function_exists('supplier_valid_phone') || !supplier_valid_phone($phone)) {
        echo json_encode(['ok' => false, 'message' => 'This guest is missing a name or a valid phone.']); exit;
    }

    // LINK TO EXISTING customer with the same phone (owner-chosen), else create one.
    $contactId = 0;
    $already = false;
    $pk = function_exists('contacts_phone_key') ? contacts_phone_key($phone) : '';
    if ($pk !== '') {
        $hit = $db->get('stays_contacts', ['id'], ['org_id' => $orgId, 'phone_key' => $pk]);
        if ($hit) { $contactId = (int) $hit['id']; $already = true; }
    }
    if ($contactId <= 0 && function_exists('contacts_save')) {
        $res = contacts_save($db, $orgId, ['type' => 'individual', 'display_name' => $name, 'phone' => $phone, 'email' => $email], 0);
        if (empty($res['ok'])) { echo json_encode(['ok' => false, 'message' => $res['message'] ?? 'Could not create the customer.']); exit; }
        $contactId = (int) $res['id'];
    }
    if ($contactId <= 0) { echo json_encode(['ok' => false, 'message' => 'Could not resolve a customer.']); exit; }

    // Link the guest to the customer.
    try { $db->update('stays_guests', ['contact_id' => $contactId], ['id' => $gid, 'org_id' => $orgId]); }
    catch (\Throwable $e) { error_log('guest make-customer link: ' . $e->getMessage()); }

    echo json_encode(['ok' => true, 'already' => $already, 'contact_id' => $contactId,
        'name' => (string) ($db->get('stays_contacts', 'display_name', ['id' => $contactId]) ?: $name)]); exit;
});

// GET /supplier/guests/{token} — one guest's profile + history
$router->get('/supplier/guests/([A-Za-z0-9_-]+)', function ($token) use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    $c = _guests_ctx($db);
    if ($c === null) { header('Location: ' . root . 'login'); exit; }
    // SINGLE guest profile — gate on guests:view (not supplier_can_orgwide, which hard-denies
    // 'selected'-scope front-desk staff). Org-scoped below. Bulk list keeps orgwide. (11.25 fu)
    if (!supplier_can($db, 'guests', 'view')) { _supplier_stays_deny('Not authorised.'); }

    $email = function_exists('guest_token_decode') ? guest_email_key(guest_token_decode($token)) : '';
    if ($email === '') { _supplier_stays_deny('Unknown guest.'); }
    $stayIds = supplier_owned_stay_ids($db, $c['owner']);
    $data = function_exists('guest_history') ? guest_history($db, $stayIds, $email) : ['profile' => null, 'stays' => []];
    if (empty($data['profile'])) { _supplier_stays_deny('That guest has no bookings with you.'); }
    $meta = $c['org'] > 0 ? guest_profile_meta($db, $c['org'], $email) : ['vip' => 0, 'note' => '', 'tags' => ''];
    // Loyalty (inc S30): balance/tier + recent ledger + whether the org has it on.
    $loyalty = ['cfg' => ['enabled' => false], 'summary' => ['balance' => 0, 'lifetime_earned' => 0, 'tier' => 'Member'], 'ledger' => []];
    if ($c['org'] > 0 && function_exists('loyalty_config')) {
        $loyalty['cfg'] = loyalty_config($db, $c['org']);
        $loyalty['summary'] = loyalty_guest_summary($db, $c['org'], $email);
        $loyalty['ledger'] = loyalty_guest_ledger($db, $c['org'], $email);
    }
    $propMap = [];
    if (!empty($stayIds)) {
        try { foreach ($db->select('stays', ['id', 'name'], ['id' => $stayIds]) ?: [] as $p) { $propMap[(int) $p['id']] = $p['name']; } } catch (\Throwable $e) {}
    }
    $canEdit = supplier_can_orgwide($db, 'guests', 'edit');

    $title = 'Guest profile'; $description = ''; $header = true; $footer = true;
    require_once views . "includes/header.php";
    require_once views . "supplier/guests/detail.php";
    require_once views . "includes/footer.php";
});

// POST /supplier/guests/{token}/note — save owner note / VIP / tags
$router->post('/supplier/guests/([A-Za-z0-9_-]+)/note', function ($token) use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db);
    CSRF::guard();
    $c = _guests_ctx($db);
    if ($c === null) { header('Location: ' . root . 'login'); exit; }
    if (!supplier_can_orgwide($db, 'guests', 'edit')) { _supplier_stays_deny('Not authorised.'); }

    $email = function_exists('guest_token_decode') ? guest_email_key(guest_token_decode($token)) : '';
    $back = root . 'supplier/guests/' . rawurlencode($token);
    if ($email === '' || $c['org'] <= 0) { _supplier_stays_deny('Unknown guest / no org.'); }

    // Defense in depth: the guest must actually have a booking with this owner before
    // we attach a profile note (no arbitrary email note-spam).
    $stayIds = supplier_owned_stay_ids($db, $c['owner']);
    $hist = function_exists('guest_history') ? guest_history($db, $stayIds, $email) : ['profile' => null];
    if (empty($hist['profile'])) { _supplier_stays_deny('That guest has no bookings with you.'); }

    $ok = function_exists('guest_profile_save') && guest_profile_save($db, $c['org'], $email, [
        'vip' => isset($_POST['vip']), 'note' => $_POST['note'] ?? '', 'tags' => $_POST['tags'] ?? '',
        'preferences' => $_POST['preferences'] ?? '',
    ]);
    $_SESSION['message'] = ['type' => $ok ? 'success' : 'error', 'text' => $ok ? 'Guest profile saved.' : 'Could not save.'];
    header('Location: ' . $back); exit;
});

// POST /supplier/guests/loyalty/config — owner saves loyalty on/off + earn rate (OWNER only)
$router->post('/supplier/guests/loyalty/config', function () use ($SECURE, $db) {
    SUPPLIER_AUTH(); CSRF::guard();
    $c = _guests_ctx($db);
    $back = root . 'supplier/guests';
    // Owner-only: _guests_ctx resolves staff to the parent, but config is an owner act.
    $ctx = supplier_acting_context($db);
    if ($c === null || empty($ctx['is_owner']) || $c['org'] <= 0) { _supplier_stays_deny('Only the owner can configure loyalty.'); }
    $ok = function_exists('loyalty_config_save') && loyalty_config_save($db, $c['org'], isset($_POST['enabled']), (float) ($_POST['points_per_currency'] ?? 1), isset($_POST['redeem_value_per_point']) ? (float) $_POST['redeem_value_per_point'] : null);
    $_SESSION['message'] = ['type' => $ok ? 'success' : 'error', 'text' => $ok ? 'Loyalty settings saved.' : 'Could not save loyalty settings.'];
    header('Location: ' . $back); exit;
});

// POST /supplier/guests/{token}/loyalty — manual adjust / redeem for a guest
$router->post('/supplier/guests/([A-Za-z0-9_-]+)/loyalty', function ($token) use ($SECURE, $db) {
    SUPPLIER_OR_STAFF_AUTH($db); CSRF::guard();
    $c = _guests_ctx($db);
    if ($c === null) { header('Location: ' . root . 'login'); exit; }
    if (!supplier_can_orgwide($db, 'loyalty', 'edit')) { _supplier_stays_deny('Not authorised.'); }
    $email = function_exists('guest_token_decode') ? guest_email_key(guest_token_decode($token)) : '';
    $back = root . 'supplier/guests/' . rawurlencode($token);
    if ($email === '' || $c['org'] <= 0) { _supplier_stays_deny('Unknown guest / no org.'); }
    // Guest must have a booking with this owner (no points for arbitrary emails).
    $stayIds = supplier_owned_stay_ids($db, $c['owner']);
    $hist = function_exists('guest_history') ? guest_history($db, $stayIds, $email) : ['profile' => null];
    if (empty($hist['profile'])) { _supplier_stays_deny('That guest has no bookings with you.'); }

    $type = strtolower(trim((string) ($_POST['ltype'] ?? '')));
    $points = (int) ($_POST['points'] ?? 0);
    $res = function_exists('loyalty_manual') ? loyalty_manual($db, $c['org'], $email, $type, $points, (string) ($_POST['reason'] ?? '')) : ['ok' => false, 'message' => 'Unavailable'];
    $_SESSION['message'] = ['type' => !empty($res['ok']) ? 'success' : 'error', 'text' => $res['message'] ?? 'Done.'];
    header('Location: ' . $back); exit;
});
