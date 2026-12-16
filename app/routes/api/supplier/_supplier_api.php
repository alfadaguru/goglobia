<?php
// ============================================================================
// app/routes/api/supplier/_supplier_api.php
// GlobiaStay OS mobile — shared helpers for the /api/supplier/* token API.
//
// This is the thin bridge between a native app (JWT bearer) and the EXISTING
// supplier engine (app/lib/supplier_*.php). It does NOT re-implement any PMS
// logic — it authenticates the token, pins the session to that user so the
// existing supplier_acting_context()/supplier_can() hooks resolve unchanged,
// then the route calls the proven functions and returns JSON.
// ============================================================================
@$SECURE or die('Access Denied!');

if (!function_exists('supplier_api_json')) {
    /** Emit a JSON response and exit. */
    function supplier_api_json($payload, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload);
        exit;
    }
}

if (!function_exists('supplier_api_body')) {
    /** Parse a JSON request body (falls back to form POST). */
    function supplier_api_body(): array
    {
        $raw = file_get_contents('php://input');
        $in  = json_decode((string) $raw, true);
        if (is_array($in)) { return $in; }
        return $_POST ?: [];
    }
}

if (!function_exists('supplier_api_bearer')) {
    /** Extract the Bearer token from the Authorization header (or null). */
    function supplier_api_bearer(): ?string
    {
        $hdr = '';
        if (function_exists('getallheaders')) {
            $h = getallheaders();
            $hdr = $h['Authorization'] ?? $h['authorization'] ?? '';
        }
        if ($hdr === '') { $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''; }
        if ($hdr !== '' && preg_match('/Bearer\s+(\S+)/i', $hdr, $m)) { return $m[1]; }
        return null;
    }
}

if (!function_exists('supplier_api_authenticate')) {
    /**
     * Authenticate the request by its Bearer JWT and resolve the SUPPLIER context.
     * On success returns ['ctx' => <supplier_acting_context>, 'user_id' => string].
     * On failure emits a 401 and exits — so a route can just call this first.
     *
     * Mechanism: verify the access token → load the user → pin $_SESSION['user_id']
     * + user_role so the EXISTING supplier_acting_context()/supplier_can() hooks
     * resolve exactly as they do on the web (owner OR active staff of an owner).
     * A non-supplier/non-staff token is rejected (403) — this API is supplier-only.
     */
    function supplier_api_authenticate($db): array
    {
        $token = supplier_api_bearer();
        if ($token === null) {
            supplier_api_json(['status' => false, 'message' => 'Authorization bearer token required.'], 401);
        }
        $data = JWT::verify($token);
        if (!$data || ($data['type'] ?? '') !== 'access') {
            supplier_api_json(['status' => false, 'message' => 'Invalid or expired token.'], 401);
        }
        $userId = (string) ($data['user_id'] ?? '');
        if ($userId === '') {
            supplier_api_json(['status' => false, 'message' => 'Token is missing an identity.'], 401);
        }
        // Pin the session so the existing supplier hooks resolve. The token carries
        // the role we stamped at login; re-read role from the user row as the
        // source of truth (a role change since issue is honoured).
        $u = $db->get('users', ['user_id', 'role', 'status', 'first_name', 'last_name', 'email'], ['user_id' => $userId]);
        if (!$u) {
            supplier_api_json(['status' => false, 'message' => 'Account not found.'], 401);
        }
        $_SESSION['user_id']        = (string) $u['user_id'];
        $_SESSION['user_role']      = (string) ($u['role'] ?? '');
        $_SESSION['user_logged_in'] = true;

        $ctx = function_exists('supplier_acting_context') ? supplier_acting_context($db) : null;
        if ($ctx === null || !empty($ctx['is_admin'])) {
            // Admins use the admin panel; this API is for suppliers + their staff.
            supplier_api_json(['status' => false, 'message' => 'This account is not a hotel supplier.'], 403);
        }
        return ['ctx' => $ctx, 'user' => $u];
    }
}

if (!function_exists('supplier_api_permissions')) {
    /**
     * A compact permission map for the app's permission-aware UI. The SERVER still
     * re-checks supplier_can() on every write — this map only drives what the app
     * shows/hides so a staffer isn't offered actions they'll be denied.
     * Modules mirror the supplier RBAC used by the web routes.
     */
    function supplier_api_permissions($db): array
    {
        $mods = ['hotels', 'rooms', 'rates', 'calendar', 'reservations', 'rms'];
        $acts = ['view', 'add', 'edit', 'delete'];
        $out = [];
        foreach ($mods as $m) {
            $out[$m] = [];
            foreach ($acts as $a) {
                $out[$m][$a] = function_exists('supplier_can_orgwide')
                    ? (bool) supplier_can_orgwide($db, $m, $a)
                    : (function_exists('supplier_can') ? (bool) supplier_can($db, $m, $a) : false);
            }
        }
        return $out;
    }
}
