<?php
// ============================================================================
// app/routes/api/supplier/authRoutes.php
// GlobiaStay OS mobile — supplier auth (Phase 1).
//   POST /api/supplier/auth/login   — email/phone + password → access + refresh
//   POST /api/supplier/auth/refresh — refresh token → new access token
//
// Mirrors the platform's existing JWT pattern (JWT::generate/verify + the
// hashed refresh token stored in users.refresh_token), but ONLY admits a
// supplier owner or an active staff member of a supplier.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_is_supplier_login')) {
    /**
     * True when this user may use the GlobiaStay OS app: a supplier OWNER
     * (role=supplier) OR an ACTIVE staff member of a supplier (resolved via the
     * same supplier_staff_context the web uses). Keeps the app supplier-only.
     */
    function _supplier_api_is_supplier_login($db, array $user): bool
    {
        if (($user['role'] ?? '') === 'supplier') { return true; }
        if (function_exists('supplier_staff_context')) {
            $staff = supplier_staff_context($db, (string) ($user['user_id'] ?? ''));
            return is_array($staff);
        }
        return false;
    }
}

if (!function_exists('_supplier_api_issue_tokens')) {
    /** Issue an access token + a refresh token, persisting the hashed refresh. */
    function _supplier_api_issue_tokens($db, array $user): array
    {
        $accessTtl  = 30 * 60;            // 30 min — a desk session re-ups via refresh
        $refreshTtl = 30 * 24 * 60 * 60;  // 30 days

        $access = JWT::generate([
            'user_id' => (string) $user['user_id'],
            'role'    => (string) ($user['role'] ?? ''),
            'scope'   => 'supplier',
            'type'    => 'access',
        ], $accessTtl);

        $refresh = JWT::generate([
            'user_id' => (string) $user['user_id'],
            'type'    => 'refresh',
        ], $refreshTtl);

        // Persist the HASH of the refresh token (never the raw), same as the
        // existing user refresh flow (refreshRoutes.php).
        try {
            $db->update('users', [
                'refresh_token'         => hash('sha256', $refresh),
                'refresh_token_expires' => date('Y-m-d H:i:s', time() + $refreshTtl),
            ], ['user_id' => (string) $user['user_id']]);
        } catch (\Throwable $e) {
            error_log('supplier auth refresh-persist: ' . $e->getMessage());
        }

        return [
            'access_token'  => $access,
            'refresh_token' => $refresh,
            'token_type'    => 'Bearer',
            'expires_in'    => $accessTtl,
        ];
    }
}

// ---- POST /api/supplier/auth/login -----------------------------------------
$router->post('/api/supplier/auth/login', function () use ($SECURE, $db) {
    $in       = supplier_api_body();
    $email    = trim((string) ($in['email'] ?? ''));
    $password = (string) ($in['password'] ?? '');

    if ($email === '' || $password === '') {
        supplier_api_json(['status' => false, 'message' => 'Email and password are required.'], 422);
    }

    // Resolve the login identifier (email or phone) the same way the user API does.
    $resolved = function_exists('resolveLoginIdentifier') ? resolveLoginIdentifier($db, $email) : $email;
    if ($resolved === null || $resolved === false) {
        supplier_api_json(['status' => false, 'message' => 'Invalid email or password.'], 401);
    }
    $lookup = is_string($resolved) ? $resolved : $email;

    $user = $db->get('users',
        ['user_id', 'email', 'password', 'first_name', 'last_name', 'role', 'status'],
        ['email' => $lookup]);

    // Timing-safe miss: still run a bcrypt so an unknown email isn't faster.
    if (!$user) {
        if (function_exists('auth_dummy_bcrypt_hash')) { @password_verify($password, auth_dummy_bcrypt_hash()); }
        supplier_api_json(['status' => false, 'message' => 'Invalid email or password.'], 401);
    }
    if (!password_verify($password, (string) $user['password'])) {
        supplier_api_json(['status' => false, 'message' => 'Invalid email or password.'], 401);
    }

    // Must be a supplier owner or active staff.
    if (!_supplier_api_is_supplier_login($db, $user)) {
        supplier_api_json(['status' => false, 'message' => 'This account is not a hotel supplier on GlobiaStay OS.'], 403);
    }

    // Pending owners can log in (read-only) — mirror the web, which lets a pending
    // supplier see their area but blocks writes via supplier_can(). We surface the
    // status so the app can show the "awaiting approval" state.
    $tokens = _supplier_api_issue_tokens($db, $user);

    supplier_api_json([
        'status'  => true,
        'message' => 'Logged in.',
        'data'    => $tokens + [
            'user' => [
                'user_id'    => (string) $user['user_id'],
                'first_name' => (string) ($user['first_name'] ?? ''),
                'last_name'  => (string) ($user['last_name'] ?? ''),
                'email'      => (string) ($user['email'] ?? ''),
                'role'       => (string) ($user['role'] ?? ''),
                'status'     => (string) ($user['status'] ?? ''),
            ],
        ],
    ]);
});

// ---- POST /api/supplier/auth/refresh ---------------------------------------
$router->post('/api/supplier/auth/refresh', function () use ($SECURE, $db) {
    $in      = supplier_api_body();
    $refresh = trim((string) ($in['refresh_token'] ?? ''));
    if ($refresh === '') {
        supplier_api_json(['status' => false, 'message' => 'Refresh token is required.'], 422);
    }

    $data = JWT::verify($refresh);
    if (!$data || ($data['type'] ?? '') !== 'refresh') {
        supplier_api_json(['status' => false, 'message' => 'Invalid refresh token.'], 401);
    }
    $userId = (string) ($data['user_id'] ?? '');

    $row = $db->get('users',
        ['user_id', 'email', 'first_name', 'last_name', 'role', 'status', 'refresh_token', 'refresh_token_expires'],
        ['user_id' => $userId]);

    if (!$row
        || (string) ($row['refresh_token'] ?? '') !== hash('sha256', $refresh)
        || strtotime((string) ($row['refresh_token_expires'] ?? '0')) < time()) {
        supplier_api_json(['status' => false, 'message' => 'Refresh token is invalid or expired. Please log in again.'], 401);
    }
    if (!_supplier_api_is_supplier_login($db, $row)) {
        supplier_api_json(['status' => false, 'message' => 'This account is no longer a hotel supplier.'], 403);
    }

    // Rotate: issue a fresh access + refresh pair (persists the new refresh hash).
    $tokens = _supplier_api_issue_tokens($db, $row);
    supplier_api_json(['status' => true, 'message' => 'Token refreshed.', 'data' => $tokens]);
});
