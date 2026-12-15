<?php
// FILE: app/routes/users/travellersRoutes.php
// Customer "Saved Travellers" — a CRUD page over the EXISTING user_travellers
// store (app/lib/ai/gia_travellers.php, already used by GIA). Reuses
// gia_travellers_list/get/forget; adds an explicit add/edit that writes the full
// row directly (the GIA upsert only fills blanks, which is wrong for a user who
// wants to CORRECT a value). Everything is scoped to the session user.

@$SECURE or die('Access Denied!');

require_once 'app/lib/ai/gia_travellers.php';

// ---- GET /travellers : the page ----
$router->get('/travellers', function () use ($SECURE, $db) {
    if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
        $_SESSION['login_error'] = 'required';
        header('Location: ' . root . 'login');
        exit;
    }
    CHECK_AGENT($db);
    $user_id = $_SESSION['user_id'];
    $user    = $db->get('users', '*', ['user_id' => $user_id]);

    $travellers = function_exists('gia_travellers_list') ? gia_travellers_list($db, (string) $user_id, 50) : [];

    $dashboardData = [
        'total_bookings' => user_real_booking_count($db, (string) $user_id), // Layer C: real bookings only
        'member_since'   => $user['created_at'] ?? 'N/A',
        'currency'       => strtoupper((string) ($user['currency'] ?? 'USD')),
        'is_agent'       => strtolower((string) ($user['role'] ?? '')) === 'agent',
    ];
    $travellersData = ['travellers' => $travellers];

    $title       = 'Saved Travellers';
    $description = 'People you book for';
    $header      = true;
    $footer      = true;

    require_once views . 'includes/header.php';
    require_once views . 'auth/travellers.php';
    require_once views . 'includes/footer.php';
});

// ---- POST /travellers/save : add or edit (JSON, CSRF-guarded) ----
$router->post('/travellers/save', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
        http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Login required']); exit;
    }
    $input = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    if (!class_exists('CSRF') || !CSRF::validateToken($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Invalid security token']); exit;
    }
    if (function_exists('ensureGiaTravellersSchema')) { ensureGiaTravellersSchema($db); }

    $uid   = (string) $_SESSION['user_id'];
    $id    = (int) ($input['id'] ?? 0);
    $first = trim((string) ($input['first_name'] ?? ''));
    if ($first === '') { echo json_encode(['ok' => false, 'message' => 'First name is required']); exit; }

    // Normalise (bounded lengths; passport/dob optional). htmlspecialchars NOT
    // applied here — stored raw, escaped on output (manual-escaping convention).
    $dateOrNull = function ($v) {
        $v = trim((string) $v);
        if ($v === '') { return null; }
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : null;
    };
    $row = [
        'title'           => substr(trim((string) ($input['title'] ?? '')), 0, 16) ?: null,
        'first_name'      => substr($first, 0, 120),
        'middle_name'     => substr(trim((string) ($input['middle_name'] ?? '')), 0, 120) ?: null,
        'last_name'       => substr(trim((string) ($input['last_name'] ?? '')), 0, 120) ?: null,
        'gender'          => substr(trim((string) ($input['gender'] ?? '')), 0, 8) ?: null,
        'dob'             => $dateOrNull($input['dob'] ?? ''),
        'nationality'     => substr(trim((string) ($input['nationality'] ?? '')), 0, 80) ?: null,
        'passport_number' => substr(trim((string) ($input['passport_number'] ?? '')), 0, 64) ?: null,
        'passport_expiry' => $dateOrNull($input['passport_expiry'] ?? ''),
        'email'           => substr(trim((string) ($input['email'] ?? '')), 0, 255) ?: null,
        'phone'           => substr(trim((string) ($input['phone'] ?? '')), 0, 40) ?: null,
        'relationship'    => substr(trim((string) ($input['relationship'] ?? '')), 0, 40) ?: null,
        'is_self'         => !empty($input['is_self']) ? 1 : 0,
    ];

    try {
        if ($id > 0) {
            // EDIT — ownership-scoped: only touches a row that belongs to this user.
            $own = $db->get('user_travellers', ['id'], ['user_id' => $uid, 'id' => $id]);
            if (!$own) { http_response_code(404); echo json_encode(['ok' => false, 'message' => 'Traveller not found']); exit; }
            $row['updated_at'] = date('Y-m-d H:i:s');
            $db->update('user_travellers', $row, ['user_id' => $uid, 'id' => $id]);
        } else {
            // ADD — compute the same dedupe key the lib uses so it dovetails with GIA.
            $key = function_exists('gia_traveller_dedupe_key') ? gia_traveller_dedupe_key($row) : ('nm:' . strtolower($first));
            $existing = $db->get('user_travellers', ['id'], ['user_id' => $uid, 'dedupe_key' => $key]);
            if ($existing) {
                $row['updated_at'] = date('Y-m-d H:i:s');
                $db->update('user_travellers', $row, ['id' => (int) $existing['id']]);
            } else {
                $db->insert('user_travellers', array_merge($row, [
                    'user_id'      => $uid,
                    'dedupe_key'   => $key,
                    'source'       => 'manual',
                    'use_count'    => 1,
                    'last_used_at' => date('Y-m-d H:i:s'),
                    'created_at'   => date('Y-m-d H:i:s'),
                ]));
            }
        }
        $list = function_exists('gia_travellers_list') ? gia_travellers_list($db, $uid, 50) : [];
        echo json_encode(['ok' => true, 'travellers' => $list]);
    } catch (\Throwable $e) {
        error_log('TRAVELLERS_SAVE: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Could not save the traveller. Please check the details and try again.']);
    }
    exit;
});

// ---- POST /travellers/delete : remove one (JSON, CSRF-guarded) ----
$router->post('/travellers/delete', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
        http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Login required']); exit;
    }
    $input = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    if (!class_exists('CSRF') || !CSRF::validateToken($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Invalid security token']); exit;
    }
    $uid = (string) $_SESSION['user_id'];
    $id  = (int) ($input['id'] ?? 0);
    if ($id <= 0) { echo json_encode(['ok' => false, 'message' => 'Missing traveller']); exit; }

    $okDel = function_exists('gia_travellers_forget') ? gia_travellers_forget($db, $uid, $id) : false;
    $list  = function_exists('gia_travellers_list') ? gia_travellers_list($db, $uid, 50) : [];
    echo json_encode(['ok' => (bool) $okDel, 'travellers' => $list]);
    exit;
});

// ============================================================================
// REUSABLE DOCUMENT VAULT — documents attached to a saved traveller, reused across
// bookings. Logged-in only, user-scoped, CSRF-guarded. Files are served ONLY through
// the guarded /vault/document/{id} route below (never the public uploads URL).
// See app/lib/traveller_vault.php + docs/VISA-DOCUMENT-VAULT-SCOPE-2026-11-30.
// ============================================================================
if (!function_exists('__vault_require_lib')) {
    function __vault_require_lib() {
        if (!function_exists('vault_docs_list')) {
            $p = dirname(__DIR__, 2) . '/lib/traveller_vault.php';
            if (is_file($p)) { require_once $p; }
        }
    }
}
if (!function_exists('__vault_uid')) {
    function __vault_uid() { return isset($_SESSION['user_id']) ? (string) $_SESSION['user_id'] : ''; }
}

// ---- POST /travellers/documents/upload : add a document to a saved traveller ----
$router->post('/travellers/documents/upload', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    $uid = __vault_uid();
    if ($uid === '') { http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Login required']); exit; }
    if (!class_exists('CSRF') || !CSRF::validateToken($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Invalid security token']); exit;
    }
    __vault_require_lib();
    if (!function_exists('vault_doc_add')) { http_response_code(500); echo json_encode(['ok' => false, 'message' => 'Vault unavailable']); exit; }

    $travellerId = (int) ($_POST['traveller_id'] ?? 0);
    $docType     = (string) ($_POST['doc_type'] ?? 'other');
    $title       = trim((string) ($_POST['title'] ?? ''));
    $expiresOn   = trim((string) ($_POST['expires_on'] ?? ''));
    if ($travellerId <= 0 || !isset($_FILES['file'])) {
        echo json_encode(['ok' => false, 'message' => 'Missing traveller or file']); exit;
    }
    $res = vault_doc_add($db, $uid, $travellerId, $_FILES['file'], $docType, $title !== '' ? $title : null, $expiresOn !== '' ? $expiresOn : null);
    if (empty($res['ok'])) { http_response_code(400); }
    echo json_encode(array_merge($res, ['documents' => vault_docs_list($db, $uid, $travellerId)]));
    exit;
});

// ---- POST /travellers/documents/delete : remove a vault document ----
$router->post('/travellers/documents/delete', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    $uid = __vault_uid();
    if ($uid === '') { http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Login required']); exit; }
    $input = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    if (!class_exists('CSRF') || !CSRF::validateToken($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Invalid security token']); exit;
    }
    __vault_require_lib();
    $id = (int) ($input['id'] ?? 0);
    $travellerId = (int) ($input['traveller_id'] ?? 0);
    $ok = function_exists('vault_doc_delete') && vault_doc_delete($db, $uid, $id);
    echo json_encode(['ok' => $ok, 'documents' => ($travellerId > 0 && function_exists('vault_docs_list')) ? vault_docs_list($db, $uid, $travellerId) : []]);
    exit;
});

// ---- POST /travellers/documents/attach : copy a vault doc into a booking's upload ----
// Returns a booking-scoped web path (a COPY), so a later vault deletion never corrupts
// the booking. Used by the booking-form "use a saved document" picker.
$router->post('/travellers/documents/attach', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    $uid = __vault_uid();
    if ($uid === '') { http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Login required']); exit; }
    $input = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    if (!class_exists('CSRF') || !CSRF::validateToken($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Invalid security token']); exit;
    }
    __vault_require_lib();
    $id = (int) ($input['id'] ?? 0);
    // Only a small allow-list of destination subtrees (web-relative, under uploads/).
    $destMap = ['visa' => 'uploads/visa/'];
    $dest = $destMap[strtolower((string) ($input['module'] ?? 'visa'))] ?? 'uploads/visa/';
    $path = function_exists('vault_doc_copy_to') ? vault_doc_copy_to($db, $uid, $id, $dest) : '';
    if ($path === '') { http_response_code(400); echo json_encode(['ok' => false, 'message' => 'Could not attach document']); exit; }
    // PRIVACY: uploads/visa/ is read-denied by Apache — grant this session so the
    // form can preview the attached (copied-in) vault doc via the guarded route.
    if (function_exists('visa_doc_grant')) { visa_doc_grant($path); }
    echo json_encode(['ok' => true, 'file_path' => $path]);
    exit;
});

// ---- GET /vault/document/{id} : GUARDED serve (owner + realpath containment) ----
// Vault files are NOT served from the public uploads URL. This streams a file only to
// its owner, after confirming it lives inside uploads/vault/.
$router->get('/vault/document/([0-9]+)', function ($id) use ($SECURE, $db) {
    $uid = __vault_uid();
    if ($uid === '') { http_response_code(401); die('Login required'); }
    __vault_require_lib();
    $row = function_exists('vault_doc_get') ? vault_doc_get($db, $uid, (int) $id) : null;
    if (!$row) { http_response_code(404); die('Not found'); }

    $rel = str_replace('\\', '/', ltrim((string) ($row['file_path'] ?? ''), '/'));
    if (strpos($rel, 'uploads/vault/') !== 0 || strpos($rel, '..') !== false) { http_response_code(404); die('Not found'); }
    $full = rtrim((string) uploads, '/') . '/' . substr($rel, strlen('uploads/'));
    $real = realpath($full);
    $base = realpath(rtrim((string) uploads, '/') . '/vault');
    if ($real === false || $base === false || strpos($real, $base) !== 0 || !is_file($real)) { http_response_code(404); die('Not found'); }

    $ext  = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    $mime = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="document.' . $ext . '"');
    header('Content-Length: ' . filesize($real));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    readfile($real);
    exit;
});

// ---- GET /travellers/documents/list?traveller_id= : list a traveller's vault docs ----
$router->get('/travellers/documents/list', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    $uid = __vault_uid();
    if ($uid === '') { http_response_code(401); echo json_encode(['ok' => false, 'documents' => []]); exit; }
    __vault_require_lib();
    $travellerId = (int) ($_GET['traveller_id'] ?? 0);
    $docs = ($travellerId > 0 && function_exists('vault_docs_list')) ? vault_docs_list($db, $uid, $travellerId) : [];
    echo json_encode(['ok' => true, 'documents' => $docs]);
    exit;
});

// ---- POST /travellers/documents/save-from-upload : SAVE an already-uploaded booking
// file into the vault (the symmetric "save to my documents"). Logged-in + CSRF. Creates
// / finds the saved-traveller identity from the posted name/passport, then copies the
// file in. Deduped. Best-effort — a failure here never blocks the booking.
$router->post('/travellers/documents/save-from-upload', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    $uid = __vault_uid();
    if ($uid === '') { http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Login required']); exit; }
    $input = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    if (!class_exists('CSRF') || !CSRF::validateToken($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Invalid security token']); exit;
    }
    __vault_require_lib();
    if (!function_exists('vault_save_from_path') || !function_exists('vault_resolve_traveller_id')) {
        http_response_code(500); echo json_encode(['ok' => false, 'message' => 'Vault unavailable']); exit;
    }
    $srcPath = (string) ($input['file_path'] ?? '');
    $docType = (string) ($input['doc_type'] ?? 'passport');
    $identity = is_array($input['identity'] ?? null) ? $input['identity'] : [];
    $originalName = isset($input['original_name']) ? (string) $input['original_name'] : null;
    if ($srcPath === '') { http_response_code(422); echo json_encode(['ok' => false, 'message' => 'Missing file']); exit; }
    $travellerId = vault_resolve_traveller_id($db, $uid, $identity);
    if ($travellerId <= 0) {
        echo json_encode(['ok' => false, 'message' => 'Add the traveller name (and passport) to save the document.']); exit;
    }
    $res = vault_save_from_path($db, $uid, $travellerId, $srcPath, $docType, $originalName);
    if (empty($res['ok'])) { http_response_code(400); }
    echo json_encode($res);
    exit;
});
