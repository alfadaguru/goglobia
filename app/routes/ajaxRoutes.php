<?php
// app/routes/ajaxRoutes.php
@$SECURE or die('Access Denied!');

$router->post('/ajax', function () use ($SECURE,$db) {
    // Get JSON input to check action type
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true);
    
    // Fallback for form-urlencoded (preventing scanner false positives)
    if (!$input && !empty($_POST)) {
        $input = $_POST;
    }

    $action = $input['action'] ?? '';

    // CRUD-related actions - delegate to CRUD library
    $crud_actions = ['toggle_status', 'set_default', 'unset_default', 'check_default', 'delete_record'];
    if (in_array($action, $crud_actions)) {
        
        // 1. Authentication & Role Check
        if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Forbidden: Admin access required']);
            exit();
        }

        // 2. CSRF Protection
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $isAjax = (isset($headers['X-Requested-With']) && strtolower($headers['X-Requested-With']) === 'xmlhttprequest') || 
                  (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
        
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $isSameOrigin = !empty($referer) && parse_url($referer, PHP_URL_HOST) === $host;

        if (!$isAjax && !$isSameOrigin) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'CSRF validation failed']);
            exit();
        }

        // 3. Strict Table Whitelist
        $allowed_tables = [
            'blog_categories', 'blogs', 'bookings', 'cars', 'cars_settings', 'cms',
            'countries', 'credits', 'currencies', 'deposit', 'favorites', 'flights',
            'flights_airlines', 'flights_airports', 'languages', 'locations',
            'logs_bookings', 'logs_searches', 'logs_transactions', 'logs_users',
            'logs_webhooks', 'modules', 'payment_gateways', 'promo_codes', 'stays', 'stays_rooms',
            'stays_settings', 'tickets', 'tours', 'tours_settings', 'transactions',
            'umrah', 'umrah_settings', 'users', 'users_roles', 'visa', 'visa_bookings', 'visa_settings',
            'insurance_plans',
            'airalo_packages', 'airalo_countries',
            'bus', 'bus_routes', 'bus_operators', 'bus_settings',
            'ai_suggestions',
            'flight_shell_carriers'
        ];

        $table = $input['table'] ?? '';

        // TBO Holidays content hotels live in the module content DB
        if ($table === 'tbo_hotels') {
            require_once __DIR__ . '/../../modules/stays/tbo-holidays/api.php';
            $tboModule = tboHolidaysGetModule($db);
            if (!$tboModule) {
                header('Content-Type: application/json');
                echo json_encode(['status' => 'error', 'message' => 'TBO Holidays module not found']);
                exit();
            }
            try {
                $contentDb = tboHolidaysContentDb($tboModule);
                CRUD::handleAjax($contentDb);
            } catch (Exception $e) {
                header('Content-Type: application/json');
                echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            }
            exit();
        }

        if (empty($table) || !in_array($table, $allowed_tables)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid table specified']);
            exit();
        }

        CRUD::handleAjax($db);
        exit();
    }

    // Clean any output buffer and start fresh for non-CRUD actions
    while (ob_get_level()) {
        ob_end_clean();
    }
    ob_start();

    // Set JSON header first
    header('Content-Type: application/json');

    // Handle other non-CRUD actions below
    // Add your custom AJAX handlers here

    // Sitemap generation action
    if ($action === 'generate_sitemap') {
        $result = generateSitemap($db);
        ob_end_clean();
        echo json_encode($result);
        exit();
    }
    
    // Server-side validation to reject unknown actions with an error instead of success
    // This stops scanners from reporting false positives on "insert_record" or "update_record"
    if (!empty($action) && $action !== 'generate_sitemap') {
        ob_end_clean();
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid or unsupported action: ' . htmlspecialchars($action),
        ]);
        exit();
    }

    // Default response for other actions
    ob_end_clean();
    echo json_encode([
        'status' => 'success',
        'message' => 'AJAX route is working!',
    ]);
    exit();

});

$router->post('/markup_calculate', function () use ($SECURE, $db) {
    // ADMIN ONLY: MARKUP() returns the platform's COST + MARGIN (base_price, markup,
    // markup_percentage/value) — competitive-intel that must never be exposed to the
    // public. This endpoint is a pricing-admin helper (no customer flow calls it:
    // verified zero callers), so gate it. An unauthenticated caller previously got the
    // full margin breakdown for any price/module.
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (!CSRF::validateToken($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Invalid security token']);
        exit;
    }
    // Get POST data
    $price = floatval($_POST['price'] ?? 0);
    $type = $_POST['type'] ?? '';

    // Clean any output buffer
    while (ob_get_level()) {
        ob_end_clean();
    }
    ob_start();

    // Set JSON header
    header('Content-Type: application/json');

    try {
        // Call MARKUP function
        $result = MARKUP($price, $type, $db);

        // Return result as JSON
        ob_end_clean();
        echo json_encode([
            'status' => 'success',
            'data' => $result,
        ]);
    } catch (Exception $e) {
        // Handle errors
        ob_end_clean();
        echo json_encode([
            'status' => 'error',
            'message' => $e->getMessage(),
        ]);
    }
    exit();
});

// ====================================
// AJAX LOGOUT ENDPOINT
// ====================================
$router->post('/ajax/logout', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    // auth fresh-audit LOW: this state-changing POST had NO CSRF check (the only
    // auth POST missing it), so any page could force-logout the user / DoS the
    // session. Require a valid token (header X-CSRF-TOKEN or JSON/POST body), the
    // same gate /ajax/login uses. SameSite=Lax already blunts it; this closes it.
    if (class_exists('CSRF') && !CSRF::validateToken(CSRF::tokenFromRequest())) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid or missing CSRF token']);
        exit;
    }

    try {
        // Check if user is logged in
        if (!isset($_SESSION['user_id']) && !isset($_SESSION['admin_logged_in'])) {
            echo json_encode([
                'success' => false,
                'message' => 'Not logged in'
            ]);
            exit;
        }

        // LOG RECORDS
        if (isset($_SESSION['user_id'])) {
            $db->insert('logs_users', [
                'user_id' => $_SESSION['user_id'] ?? null,
                'type' => 'logout',
                'description' => 'User logged out successfully via AJAX',
                'user_ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
                'created_at' => date('Y-m-d H:i:s')
            ]);
        }

        // Destroy all session data
        session_destroy();

        // Start new session for future use
        session_start();
        $_SESSION['theme'] = 'default';

        // Clear Remember Me cookie
        setcookie('remember_me', '', time() - 3600, '/', '', isset($_SERVER['HTTPS']), true);

        echo json_encode([
            'success' => true,
            'message' => 'Logged out successfully'
        ]);

    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'Logout failed: ' . $e->getMessage()
        ]);
    }
    exit;
});

// ====================================
// AJAX LOGIN ENDPOINT
// ====================================
$router->post('/ajax/login', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        // CSRF (auth re-audit finding #B): every other login path validates CSRF;
        // this one did not. Required so a cross-site request can't force a
        // login-CSRF. Accepts the token from JSON body / X-CSRF-TOKEN header / POST.
        if (!class_exists('CSRF') || !CSRF::validateToken(CSRF::tokenFromRequest())) {
            echo json_encode(['success' => false, 'message' => 'Security check failed. Please refresh and try again.']);
            exit;
        }

        $input = json_decode(file_get_contents('php://input'), true);

        $email = trim($input['email'] ?? '');
        $password = trim($input['password'] ?? '');

        if (empty($email) || empty($password)) {
            echo json_encode([
                'success' => false,
                'message' => 'Email and password are required'
            ]);
            exit;
        }

        $user = $db->get('users', '*', ['email' => $email]);
        if (!$user) {
            // auth fresh-audit MEDIUM (enumeration/timing): a real account runs a
            // bcrypt password_verify (~tens of ms) while an unknown email returned
            // instantly — a timing oracle. Burn a comparable bcrypt against a fixed
            // dummy hash so the unknown-email path costs the same, THEN return the
            // SAME message the wrong-password path uses. No existence leak either way.
            password_verify($password, auth_dummy_bcrypt_hash());
            echo json_encode([
                'success' => false,
                'message' => 'Invalid email or password'
            ]);
            exit;
        }

        $userId = (int)$user['id'];

        // Check if account is locked
        if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
            echo json_encode([
                'success' => false,
                'message' => 'Account is locked. Please try again later.'
            ]);
            exit;
        }

        // Verify password
        if (password_verify($password, $user['password'])) {
            // Check email verification
            if (!$user['email_verified']) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Please verify your email address first'
                ]);
                exit;
            }

            // Check account status
            if ($user['status'] !== 'active') {
                echo json_encode([
                    'success' => false,
                    'message' => 'Account is not active'
                ]);
                exit;
            }

            if ($user['banned']) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Account has been banned'
                ]);
                exit;
            }

            // Reset login attempts
            $db->update('users', [
                'login_attempts' => 0,
                'locked_until' => null,
                'last_login' => date('Y-m-d H:i:s')
            ], ['id' => $userId]);

            // Session-fixation defence (auth re-audit finding #C): regenerate the
            // session id on login — every other login path does this; /ajax/login
            // was missing it.
            if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
                session_regenerate_id(true);
            }

            // Set session variables
            $_SESSION['user_id'] = $user['user_id'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['user_name'] = $user['first_name'] . ' ' . $user['last_name'];
            $_SESSION['user_role'] = $user['role'];
            $_SESSION['login_time'] = time();
            // Scheme consistency (auth re-audit, completing finding #1).
            $_SESSION['user_logged_in'] = true;

            if ($user['role'] === 'admin') {
                $_SESSION['admin_logged_in'] = true;
            }

            // Log activity
            $db->insert('logs_users', [
                'user_id' => $user['user_id'] ?? null,
                'type' => 'login',
                'description' => 'User logged in successfully via AJAX',
                'user_ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
                'created_at' => date('Y-m-d H:i:s')
            ]);

            echo json_encode([
                'success' => true,
                'message' => 'Login successful',
                'user' => [
                    'name' => $user['first_name'] . ' ' . $user['last_name'],
                    'email' => $user['email'],
                    'role' => $user['role']
                ]
            ]);

        } else {
            // Invalid password - increment login attempts
            $newAttempts = ($user['login_attempts'] ?? 0) + 1;
            $maxAttempts = 5;
            $updateData = ['login_attempts' => $newAttempts];

            if ($newAttempts >= $maxAttempts) {
                $lockUntil = date('Y-m-d H:i:s', time() + (30 * 60));
                $updateData['locked_until'] = $lockUntil;

                $db->update('users', $updateData, ['id' => $userId]);

                echo json_encode([
                    'success' => false,
                    'message' => 'Too many failed attempts. Account locked for 30 minutes.'
                ]);
            } else {
                $db->update('users', $updateData, ['id' => $userId]);

                // auth fresh-audit MEDIUM (enumeration): the attempts-remaining count
                // is only ever shown for a REAL account, so it confirmed the email
                // exists. Return the SAME uniform message as the unknown-email path.
                echo json_encode([
                    'success' => false,
                    'message' => 'Invalid email or password'
                ]);
            }
        }

    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'Login error: ' . $e->getMessage()
        ]);
    }
    exit;
});

// ====================================
// UPDATE BOOKING PAYMENT GATEWAY
// ====================================
$router->post('/api/booking/update-payment-gateway', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        // ── Input validation (read first so we can resolve the invoice owner) ──
        $input = json_decode(file_get_contents('php://input'), true);
        $invoiceIdEarly = trim((string) ($input['invoice_id'] ?? ''));

        // ── Authentication ──────────────────────────────────────────────────
        // GUEST-OWNER FIX: the normal customer paying their OWN booking is often a
        // GUEST (not logged in). The old hard `user_id` requirement 401'd every
        // guest, so this persist (which just records the chosen gateway on the
        // booking) failed on the real checkout path and spammed the console with a
        // 401. Allow EITHER a logged-in user OR a same-site web-client guest who
        // OWNS this invoice (grantInvoiceSessionOwnership stores it in
        // $_SESSION['owned_invoices'] — the same mechanism enforceInvoiceAccess
        // uses). This is non-sensitive (it only changes which gateway the booking
        // will be paid with; the actual charge still re-validates everything).
        $sessionUserId = (int) ($_SESSION['user_id'] ?? 0);
        $isAdmin       = !empty($_SESSION['admin_logged_in'])
                      || (strtolower($_SESSION['user_role'] ?? '') === 'admin');
        $isWebClient   = !empty($_SESSION['is_web_client']);
        $ownsInvoice   = $invoiceIdEarly !== ''
            && !empty($_SESSION['owned_invoices'])
            && is_array($_SESSION['owned_invoices'])
            && in_array($invoiceIdEarly, $_SESSION['owned_invoices'], true);

        if ($sessionUserId === 0 && !$isAdmin && !($isWebClient && $ownsInvoice)) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Unauthorized']);
            exit;
        }

        // CSRF: cookie-session mutation (changes a booking's payment gateway).
        // Was authenticated but had no CSRF token.
        $updGwCsrf = ($input['csrf_token'] ?? null) ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!CSRF::validateToken((string) $updGwCsrf)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid security token']);
            exit;
        }

        $invoiceId      = trim((string) ($input['invoice_id']      ?? ''));
        $paymentGateway = trim((string) ($input['payment_gateway'] ?? ''));

        if ($invoiceId === '' || $paymentGateway === '') {
            throw new Exception('Invoice ID and payment gateway are required');
        }

        // Reject obviously malformed invoice IDs
        if (!preg_match('/^[A-Za-z0-9\-_]+$/', $invoiceId)) {
            throw new Exception('Invalid invoice ID format');
        }

        // ── Validate gateway exists in DB (accepts gateway id or name) ──────
        $gatewayExists = $db->has('payment_gateways', ['name' => $paymentGateway])
            || (ctype_digit($paymentGateway) && $db->has('payment_gateways', ['id' => (int)$paymentGateway]));
        if (!$gatewayExists) {
            throw new Exception('Invalid payment gateway');
        }

        // ── Ownership check ──────────────────────────────────────────────────
        $booking = $db->get('bookings', ['user_id', 'invoice_id'], ['invoice_id' => $invoiceId]);

        if (!$booking) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Booking not found']);
            exit;
        }

        // Owner = admin, OR the logged-in user who owns it, OR a web-client guest
        // who owns this invoice in their session (owned_invoices, resolved above).
        $ownerOk = $isAdmin
            || ($sessionUserId > 0 && (int) $booking['user_id'] === $sessionUserId)
            || ($isWebClient && $ownsInvoice);
        if (!$ownerOk) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Forbidden']);
            exit;
        }

        // ── Update ───────────────────────────────────────────────────────────
        $result = $db->update('bookings', [
            'payment_gateway' => $paymentGateway
        ], [
            'invoice_id' => $invoiceId
        ]);

        if ($result) {
            // Resolve the chosen gateway's TYPE once for the method-specific hooks.
            $gwRow = ctype_digit($paymentGateway)
                ? $db->get('payment_gateways', ['type'], ['id' => (int) $paymentGateway])
                : $db->get('payment_gateways', ['type'], ['name' => $paymentGateway]);
            $gwType = (string) ($gwRow['type'] ?? '');

            // PAY-LATER: stamp the payment deadline from the scope's rule so the
            // reminder/auto-cancel cron can act on it. No-op for other gateways.
            $payLaterDue = null;
            if ($gwType === 'pay_later' && function_exists('pay_later_apply_to_booking')) {
                $fullBooking = $db->get('bookings', ['invoice_id', 'module_type', 'module', 'payment_status', 'payment_due_at'], ['invoice_id' => $invoiceId]);
                if ($fullBooking) { $payLaterDue = pay_later_apply_to_booking($db, $fullBooking); }
            }

            // PAYSMALLSMALL: for a NON-umrah booking, build the generic installment
            // schedule from the scope's rule so payment charges the first slice and
            // the rest is tracked. (Umrah uses its own umrah_payment_plans schedule
            // created at checkout — skip it here.) Idempotent: no-op if a schedule
            // already exists or the method isn't enabled for the scope.
            $paySmallSmall = null;
            if ($gwType === 'pay_small_small') {
                $fb = $db->get('bookings', ['invoice_id', 'module_type', 'module', 'price_markup', 'currency_markup', 'payment_status'], ['invoice_id' => $invoiceId]);
                $mt = strtolower((string) ($fb['module_type'] ?? ''));
                if ($fb && $mt !== 'umrah' && ($fb['payment_status'] ?? '') !== 'paid'
                    && function_exists('pay_small_small_is_enabled_for') && pay_small_small_is_enabled_for($db, $mt, (string) ($fb['module'] ?? ''))
                    && function_exists('installments_create_schedule') && !installments_active_for($db, $invoiceId)) {
                    $rule = pay_small_small_rule_for($db, $mt, (string) ($fb['module'] ?? ''));
                    if ($rule) {
                        $sched = installments_create_schedule($db, $invoiceId, (float) ($fb['price_markup'] ?? 0), (string) ($fb['currency_markup'] ?? 'USD'), $rule);
                        if (!empty($sched['ok'])) {
                            $paySmallSmall = ['first_amount' => installments_amount_due($db, $invoiceId), 'parts' => count($sched['installments'] ?? [])];
                        }
                    }
                }
            }
            echo json_encode(['success' => true, 'message' => 'Payment gateway updated successfully', 'payment_due_at' => $payLaterDue, 'pay_small_small' => $paySmallSmall]);
        } else {
            throw new Exception('Failed to update payment gateway');
        }

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
});

// ====================================
// RESEND INVOICE ENDPOINT (UNIFIED)
// ====================================
$router->post('/api/booking/resend-invoice', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);
        $invoiceId = trim($input['invoice_id'] ?? '');

        if (empty($invoiceId)) {
            throw new Exception('Invoice ID is required');
        }

        // 1. Find Booking
        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
        if (!$booking) {
            throw new Exception('Booking not found');
        }

        // SECURITY (invoice exfiltration IDOR): this endpoint was unauthenticated
        // AND honoured a client-supplied `customer_email` override — so anyone who
        // knew/guessed an invoice id could have another customer's invoice PDF
        // (name, contact, PNR, itinerary, amount) emailed to an attacker-controlled
        // address. Restrict to admin / owner / creating session / valid payment
        // token, and IGNORE the override entirely: a resend always goes to the
        // booking's OWN email on file. enforceInvoiceAccess() emits 403 JSON + exit
        // on an /api/ route for a non-owner.
        if (function_exists('enforceInvoiceAccess')) {
            enforceInvoiceAccess($db, $booking);
        }
        $emailOverride = ''; // never trust a client-supplied recipient

        // 2. Identify Module
        $module = strtolower($booking['module_type'] ?? $booking['module'] ?? 'stays');
        if ($module === 'hotels') { $module = 'stays'; }
        if ($module === 'amadeus') { $module = 'flights'; }

        // 3. Prepare Customer Data
        $customerEmail = !empty($emailOverride) ? $emailOverride : $booking['email'];
        $customerData = [
            'email' => $customerEmail,
            'phone' => $booking['phone'] ?? '',
            'first_name' => $booking['first_name'] ?? '',
            'last_name' => $booking['last_name'] ?? '',
            'country_code' => $booking['phone_country_code'] ?? ''
        ];

        // 4. Generate PDF — customer resend gets the no-price TICKET (travel
        // document), not the payer's priced invoice.
        $pdfPath = GENERATE_BOOKING_PDF($invoiceId, 'ticket');

        // 5. Send Notification (Customer only)
        $notifData = [
            'invoice_id' => $invoiceId,
            'amount' => $booking['price_markup'] ?? $booking['price_original'] ?? 0,
            'currency' => $booking['currency_markup'] ?? $booking['currency'] ?? 'USD',
            'payment_status' => $booking['payment_status'] ?? 'unpaid',
            'pnr' => $booking['pnr'] ?? '',
            'first_name' => $booking['first_name'] ?? '',
            'last_name' => $booking['last_name'] ?? '',
            'adults' => (int)($booking['adults'] ?? 0),
            'childs' => (int)($booking['childs'] ?? 0),
        ];

        // Merge module-specific data if available
        $bDataDecoded = json_decode($booking['booking_data'] ?? '{}', true);
        if (!empty($bDataDecoded)) {
            $notifData = array_merge($bDataDecoded, $notifData);
        }

        NOTIFY::resend($module, $customerData, $notifData, $pdfPath);

        echo json_encode([
            'success' => true,
            'message' => 'Invoice resent successfully to ' . $customerEmail
        ]);

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
    }
    exit;
});


// ============================================================================
// GET /api/booking/download-ticket/{invoiceId}
// ----------------------------------------------------------------------------
// Customer-facing download of the NO-PRICE travel document (the "ticket").
// Cross-service (reads module_type); serves ticket_<id>.pdf via the shared
// GENERATE_BOOKING_PDF ticket mode. The PRICED invoice stays on the separate
// per-service download-invoice routes. Gated by enforceInvoiceAccess (same
// owner/admin/session/token gate the invoice uses — the ticket still carries
// PII/PNR, just no price), so this is the self-serve way a customer re-gets
// their travel document (e.g. from the invoice page or a GIA chat link) if the
// emailed copy is lost.
// ============================================================================
$router->get('/api/booking/download-ticket/([A-Za-z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    try {
        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
        if (!$booking) {
            http_response_code(404);
            die('Booking not found');
        }

        // Owner/admin/session/token gate (exits on denial). Same gate as the
        // invoice download; the ticket is PII, it just omits price.
        if (function_exists('enforceInvoiceAccess')) {
            enforceInvoiceAccess($db, $booking);
        }

        $pdfPath = function_exists('GENERATE_BOOKING_PDF')
            ? GENERATE_BOOKING_PDF($invoiceId, 'ticket')
            : null;

        if ($pdfPath && file_exists($pdfPath)) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="ticket_' . $invoiceId . '.pdf"');
            header('Content-Length: ' . filesize($pdfPath));
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');
            readfile($pdfPath);
            exit;
        }

        throw new Exception('Failed to generate ticket PDF');
    } catch (Exception $e) {
        http_response_code(500);
        die('Error downloading ticket');
    }
});

// ============================================================================
// GET /ticket-file/{invoiceId}?exp=...&sig=...  — PUBLIC, HMAC-SIGNED ticket PDF
// ----------------------------------------------------------------------------
// A session-FREE ticket link so an external service can FETCH the no-price ticket
// by URL. This exists specifically so WhatsApp (Green API's sendFileByUrl, which
// pulls the file from a public URL) can deliver the ticket — the upload host
// (media.green-api.com) is unreliable/times out, but sendFileByUrl via the API
// host works. Security: NO session; access is granted ONLY by a short-lived
// HMAC token (ticket_public_token) bound to the invoice + expiry, so the link
// can't be reused forever or point at a different booking. Still the no-price
// TICKET only (never the priced invoice). Not cached by shared proxies.
// ============================================================================
$router->get('/ticket-file/([A-Za-z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    try {
        $exp = (int) ($_GET['exp'] ?? 0);
        $sig = (string) ($_GET['sig'] ?? '');
        if ($exp <= 0 || $sig === ''
            || !function_exists('ticket_public_token_valid')
            || !ticket_public_token_valid((string) $invoiceId, $exp, $sig)) {
            http_response_code(403);
            die('Invalid or expired ticket link');
        }

        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
        if (!$booking) { http_response_code(404); die('Booking not found'); }

        $pdfPath = function_exists('GENERATE_BOOKING_PDF')
            ? GENERATE_BOOKING_PDF($invoiceId, 'ticket')
            : null;

        if ($pdfPath && file_exists($pdfPath)) {
            header('Content-Type: application/pdf');
            // inline so WhatsApp/preview can render it; filename still set.
            header('Content-Disposition: inline; filename="ticket_' . $invoiceId . '.pdf"');
            header('Content-Length: ' . filesize($pdfPath));
            header('Cache-Control: private, no-store, max-age=0');
            header('Pragma: no-cache');
            readfile($pdfPath);
            exit;
        }
        throw new Exception('Failed to generate ticket PDF');
    } catch (Exception $e) {
        http_response_code(500);
        die('Error fetching ticket');
    }
});

// ============================================================================
// GET /esim/qr/{invoiceId}?exp=...&sig=...  — PUBLIC, HMAC-SIGNED bare QR image
// ----------------------------------------------------------------------------
// A session-FREE link that renders the eSIM's ACTIVATION QR as a bare PNG (not
// the PDF), so WhatsApp/GIA (Green API sendFileByUrl) can deliver it as an inline
// image. The QR is generated OFFLINE from the stored LPA:1$smdp$matching string
// (reveals no supplier). Access is granted ONLY by a short-lived HMAC token bound
// to the invoice + expiry (esim_qr_public_token). Bad/expired sig => 403.
// ============================================================================
$router->get('/esim/qr/([A-Za-z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    try {
        $exp = (int) ($_GET['exp'] ?? 0);
        $sig = (string) ($_GET['sig'] ?? '');
        if ($exp <= 0 || $sig === ''
            || !function_exists('esim_qr_public_token_valid')
            || !esim_qr_public_token_valid((string) $invoiceId, $exp, $sig)) {
            http_response_code(403);
            die('Invalid or expired QR link');
        }

        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId, 'module_type' => 'esim']);
        if (!$booking) { http_response_code(404); die('eSIM booking not found'); }

        $act = function_exists('esim_resolve_activation') ? esim_resolve_activation($booking) : ['lpa' => ''];
        $png = ($act['lpa'] ?? '') !== '' && function_exists('esim_render_qr_png')
            ? esim_render_qr_png((string) $act['lpa'])
            : null;

        if ($png === null) {
            // Not provisioned yet (or GD/QR unavailable) — 404 so the caller can
            // fall back to the hosted qrcode_url / the PDF voucher.
            http_response_code(404);
            die('Activation QR not available yet');
        }

        header('Content-Type: image/png');
        header('Content-Disposition: inline; filename="esim-qr-' . $invoiceId . '.png"');
        header('Content-Length: ' . strlen($png));
        header('Cache-Control: private, no-store, max-age=0');
        echo $png;
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        die('Error generating QR');
    }
});

// ============================================================================
// GET /umrah-doc/{id}?exp=...&sig=...  — PUBLIC, HMAC-SIGNED umrah document
// ----------------------------------------------------------------------------
// Session-free fetch of an uploaded UMRAH document (visa/ticket PDF/image) so
// WhatsApp (Green API sendFileByUrl) can deliver it when the admin approves a
// visa / issues a ticket. The files live behind Deny-all; access here is granted
// ONLY by a short-lived HMAC token bound to the document id + expiry. Streams the
// file inline. Expired/tampered/bad-sig => 403.
// ============================================================================
$router->get('/umrah-doc/([0-9]+)', function ($docId) use ($SECURE, $db) {
    try {
        $docId = (int) $docId;
        $exp = (int) ($_GET['exp'] ?? 0);
        $sig = (string) ($_GET['sig'] ?? '');
        if ($docId <= 0 || $exp <= 0 || $sig === ''
            || !function_exists('umrah_doc_token_valid')
            || !umrah_doc_token_valid($docId, $exp, $sig)) {
            http_response_code(403);
            die('Invalid or expired document link');
        }
        $doc = $db->get('umrah_documents', ['file_path', 'original_name', 'mime'], ['id' => $docId]);
        if (!$doc || empty($doc['file_path'])) { http_response_code(404); die('Document not found'); }
        $rel = ltrim((string) $doc['file_path'], '/');
        $abs = dirname(__DIR__, 2) . '/' . $rel;   // app/routes -> repo root
        if (!is_file($abs)) { http_response_code(404); die('File missing'); }
        $mime = (string) ($doc['mime'] ?? '');
        if ($mime === '') {
            $mime = (strtolower(pathinfo($abs, PATHINFO_EXTENSION)) === 'pdf') ? 'application/pdf' : 'application/octet-stream';
        }
        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="' . basename((string) ($doc['original_name'] ?: $rel)) . '"');
        header('Content-Length: ' . filesize($abs));
        header('Cache-Control: private, no-store, max-age=0');
        readfile($abs);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        die('Error fetching document');
    }
});


// ====================================
// GET USER WALLET BALANCE
// ====================================
$router->get('/api/user/wallet-balance', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        if (empty($_SESSION['user_id'])) {
            throw new Exception('User not logged in');
        }

        $userId = $_SESSION['user_id'];

        $user = $db->get('users', ['balance', 'currency'], ['user_id' => $userId]);
        if (!$user) {
            throw new Exception('User not found');
        }

        // Read the SPINE balance (wallets.balance via wallet_balance()), NOT the
        // legacy users.balance mirror. users.balance is only maintained for
        // CUSTOMERS; for an AGENT it stays 0 (agent wallet movements mirror to the
        // `credits` ledger instead). The old `users.balance` read returned 0 for
        // every agent, so this display showed "Insufficient balance" AND the invoice
        // page disabled the Make Payment button — blocking a funded agent wallet
        // outright, even though the actual settle (app/views/payment-gateways/
        // wallet_balance.php) already uses wallet_balance()/wallet_spend() correctly.
        // Mirror that exact source here so the pre-check matches what will be charged.
        // Currency: prefer the booking/invoice currency the caller passes (the amount
        // actually due is in that currency); fall back to the user's currency. Wallet
        // balances are per-currency, so this must match the settle's currency.
        $currency = strtoupper(trim((string) (
            $_GET['currency'] ?? $_POST['currency'] ?? ($user['currency'] ?? '')
        )));

        if (function_exists('wallet_balance')) {
            $balance = (float) wallet_balance($db, (string) $userId, $currency);
        } else {
            // Defensive fallback only if the wallet lib is somehow unavailable.
            $balance = (float) ($user['balance'] ?? 0);
        }

        echo json_encode([
            'success'  => true,
            'balance'  => $balance,
            'currency' => $currency !== '' ? $currency : ($user['currency'] ?? 'USD')
        ]);

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
    }
    exit;
});

// ====================================
// GET USER CREDITS BALANCE
// ====================================
$router->get('/api/user/credits-balance', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        if (empty($_SESSION['user_id'])) {
            throw new Exception('User not logged in');
        }

        $userId = $_SESSION['user_id'];

        // Calculate available credits: SUM(credit) - SUM(debit)
        $creditSum = $db->sum('credits', 'credits', [
            'user_id' => $userId,
            'type' => 'credit'
        ]);

        $debitSum = $db->sum('credits', 'credits', [
            'user_id' => $userId,
            'type' => 'debit'
        ]);

        // Ensure values are properly converted to float, default to 0 if null/false/empty
        $creditSum = floatval($creditSum ?: 0);
        $debitSum = floatval($debitSum ?: 0);
        $availableCredits = $creditSum - $debitSum;

        // Get user's currency
        $user = $db->get('users', ['currency'], ['user_id' => $userId]);
        $currency = $user['currency'] ?? 'USD';

        echo json_encode([
            'success' => true,
            'credits' => floatval($availableCredits),
            'currency' => $currency
        ]);

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
    }
    exit;
});

// ====================================
// DEPOSIT REQUEST SUBMISSION
// ====================================
$router->post('/api/deposit/add', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        // ====================================
        // AUTHENTICATION CHECK
        // ====================================
        if (empty($_SESSION['user_id'])) {
            http_response_code(401);
            echo json_encode([
                'status' => 'error',
                'message' => T::login_required ?? 'Authentication required. Please log in.'
            ]);
            exit;
        }

        $userId = $_SESSION['user_id'];

        // ====================================
        // AUTHORIZATION CHECK - AGENT ONLY
        // ====================================
        $user = $db->get('users', ['id', 'user_id', 'role', 'email', 'first_name', 'last_name'], ['user_id' => $userId]);

        if (!$user || $user['role'] !== 'agent') {
            http_response_code(403);
            echo json_encode([
                'status' => 'error',
                'message' => T::access_denied ?? 'Access Denied - Agents Only'
            ]);
            exit;
        }

        // CSRF: cookie-session mutation (agent submits a deposit request with an
        // attachment). Was authenticated but had no CSRF token.
        $depCsrf = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!CSRF::validateToken((string) $depCsrf)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid security token']);
            exit;
        }

        // ====================================
        // VALIDATE INPUT
        // ====================================
        $amount = floatval($_POST['amount'] ?? 0);
        $currency = trim($_POST['currency'] ?? '');
        $transactionId = trim($_POST['transaction_id'] ?? '');
        $paymentMethod = trim($_POST['payment_method'] ?? '');
        $details = trim($_POST['details'] ?? '');

        if ($amount <= 0) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => T::invalid_amount ?? 'Invalid amount. Please enter a valid amount.'
            ]);
            exit;
        }

        if (empty($currency) || empty($transactionId) || empty($paymentMethod)) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => T::missing_fields ?? 'All required fields must be filled.'
            ]);
            exit;
        }

        // ====================================
        // VALIDATE FILE UPLOAD
        // ====================================
        if (empty($_FILES['attachment']) || $_FILES['attachment']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => T::upload_required ?? 'Payment proof is required.'
            ]);
            exit;
        }

        $file = $_FILES['attachment'];
        $allowedExtensions = ['jpg', 'jpeg', 'png', 'pdf'];
        $maxFileSize = 5 * 1024 * 1024; // 5MB

        $fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        if (!in_array($fileExtension, $allowedExtensions)) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => T::invalid_file_type ?? 'Invalid file type. Only JPG, PNG, and PDF files are allowed.'
            ]);
            exit;
        }

        if ($file['size'] > $maxFileSize || $file['size'] <= 0) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => T::file_too_large ?? 'File size exceeds 5MB limit.'
            ]);
            exit;
        }

        // SECURITY: verify the REAL MIME (finfo) matches an allowed type and the
        // extension. Blocks a .php renamed .pdf or a spoofed Content-Type.
        $allowedMime = [
            'jpg'  => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'png'  => ['image/png'],
            'pdf'  => ['application/pdf'],
        ];
        $realMime = function_exists('finfo_open')
            ? (function () use ($file) { $f = finfo_open(FILEINFO_MIME_TYPE); $m = finfo_file($f, $file['tmp_name']); finfo_close($f); return $m; })()
            : '';
        if (!is_uploaded_file($file['tmp_name'])
            || $realMime === ''
            || !in_array($realMime, $allowedMime[$fileExtension] ?? [], true)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid or unsupported file content.']);
            exit;
        }
        // Reject smuggled PHP inside the upload.
        $depHead = @file_get_contents($file['tmp_name'], false, null, 0, 8192);
        if ($depHead !== false && (stripos($depHead, '<?php') !== false || stripos($depHead, '<?=') !== false)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid file content.']);
            exit;
        }

        // ====================================
        // CREATE UPLOAD DIRECTORY IF NOT EXISTS
        // ====================================
        $uploadDir = 'uploads/deposit/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        // ====================================
        // GENERATE UNIQUE FILENAME
        // ====================================
        $uniqueId = 'DEP_' . bin2hex(random_bytes(8));
        $fileName = $uniqueId . '.' . $fileExtension;
        $uploadPath = $uploadDir . $fileName;

        // ====================================
        // MOVE UPLOADED FILE
        // ====================================
        if (!move_uploaded_file($file['tmp_name'], $uploadPath)) {
            http_response_code(500);
            echo json_encode([
                'status' => 'error',
                'message' => T::upload_failed ?? 'Failed to upload file. Please try again.'
            ]);
            exit;
        }

        // ====================================
        // GENERATE DEPOSIT ID
        // ====================================
        $depositId = 'TXN' . strtoupper(substr(uniqid(), -7));

        // ====================================
        // INSERT DEPOSIT RECORD
        // ====================================
        $result = $db->insert('deposit', [
            'id' => $depositId,
            'user_id' => $userId,
            'amount' => $amount,
            'currency' => $currency,
            'transaction_id' => $transactionId,
            'payment_method' => $paymentMethod,
            'status' => 'pending',
            'details' => $details,
            'attachment' => $uploadPath,
            'created_at' => date('Y-m-d H:i:s')
        ]);

        if ($result) {
            // ====================================
            // LOG ACTIVITY (OPTIONAL)
            // ====================================
            $db->insert('logs_users', [
                'user_id' => $userId,
                'type' => 'deposit_request',
                'description' => 'Deposit request submitted: ' . $depositId . ' - ' . $currency . ' ' . $amount,
                'user_ip' => $_SERVER['REMOTE_ADDR'] ?? 'Unknown',
                'created_at' => date('Y-m-d H:i:s'),
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'
            ]);

            // ====================================
            // SEND NOTIFICATION
            // ====================================
            $depositData = [
                'id' => $depositId,
                'amount' => $amount,
                'currency' => $currency,
                'transaction_id' => $transactionId,
                'payment_method' => $paymentMethod,
                'details' => $details
            ];
            NOTIFY::deposit('new_request', $depositData, $user);

            echo json_encode([
                'status' => 'success',
                'message' => T::deposit_success ?? 'Your deposit request has been submitted successfully and is pending approval.',
                'deposit_id' => $depositId
            ]);
        } else {
            // Delete uploaded file if database insert fails
            if (file_exists($uploadPath)) {
                unlink($uploadPath);
            }

            http_response_code(500);
            echo json_encode([
                'status' => 'error',
                'message' => T::database_error ?? 'Database error. Please try again later.'
            ]);
        }

    } catch (Exception $e) {
        // Delete uploaded file if it exists
        if (isset($uploadPath) && file_exists($uploadPath)) {
            unlink($uploadPath);
        }

        // Log the full detail server-side; never leak file/line/message to the client
        // (internal path + line number = reconnaissance aid). Give the caller a generic
        // error only.
        error_log('[deposit/add] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Something went wrong processing your deposit. Please try again.',
        ]);
    }
    exit;
});

// ============================================================================
// GET DEPOSIT DETAILS - For viewing deposit in modal
// ============================================================================
$router->get('/api/deposit/get', function () {
    global $db;

    try {
        // Check if user is logged in
        if (!isset($_SESSION['user_id'])) {
            http_response_code(401);
            echo json_encode([
                'status' => 'error',
                'message' => 'Unauthorized. Please login first.'
            ]);
            exit;
        }

        $depositId = $_GET['id'] ?? '';

        if (empty($depositId)) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => 'Deposit ID is required'
            ]);
            exit;
        }

        // Fetch deposit record
        $deposit = $db->get('deposit', '*', [
            'id' => $depositId,
            'user_id' => $_SESSION['user_id']
        ]);

        if (!$deposit) {
            http_response_code(404);
            echo json_encode([
                'status' => 'error',
                'message' => 'Deposit not found'
            ]);
            exit;
        }

        echo json_encode([
            'status' => 'success',
            'deposit' => $deposit
        ]);

    } catch (Exception $e) {
        error_log("Get Deposit Error: " . $e->getMessage());

        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to load deposit details'
        ]);
    }
    exit;
});

// ============================================================================
// ADMIN: GET DEPOSIT DETAILS - For admin view/edit modal
// ============================================================================
$router->get('/api/admin/deposit/get', function () {
    global $db;

    header('Content-Type: application/json');

    try {
        // Check if admin is logged in
        if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'message' => 'Unauthorized access'
            ]);
            exit;
        }

        $depositId = $_GET['id'] ?? '';

        if (empty($depositId)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Deposit ID is required'
            ]);
            exit;
        }

        // Fetch deposit record
        $deposit = $db->get('deposit', '*', ['id' => $depositId]);

        if (!$deposit) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'message' => 'Deposit not found'
            ]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'deposit' => $deposit
        ]);

    } catch (Exception $e) {
        error_log("Admin Get Deposit Error: " . $e->getMessage());

        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Failed to load deposit details'
        ]);
    }
    exit;
});

// ============================================================================
// ADMIN: UPDATE DEPOSIT STATUS - Approve or Reject deposits
// ============================================================================
$router->post('/api/admin/deposit/update-status', function () {
    global $db;

    header('Content-Type: application/json');

    try {
        // ====================================
        // AUTHENTICATION CHECK - ADMIN ONLY
        // ====================================
        if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'message' => 'Unauthorized access'
            ]);
            exit;
        }

        // CSRF: approving a deposit credits an agent's wallet (moves money), so
        // this state-changing admin endpoint must not be triggerable cross-site.
        // The admin UI calls it via fetch(), which app.js tags with X-CSRF-TOKEN,
        // so this is transparent to the UI. (Missed by the bulk CSRF pass because
        // it lives in ajaxRoutes.php under an /api/admin/ path, not app/routes/admin/.)
        if (class_exists('CSRF')) {
            CSRF::guard();
        }

        // ====================================
        // VALIDATE INPUT
        // ====================================
        $input = json_decode(file_get_contents('php://input'), true);
        $depositId = trim($input['deposit_id'] ?? '');
        $newStatus = strtolower(trim($input['status'] ?? ''));

        if (empty($depositId)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Deposit ID is required'
            ]);
            exit;
        }

        if (!in_array($newStatus, ['approved', 'rejected'])) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Invalid status. Must be "approved" or "rejected"'
            ]);
            exit;
        }

        // ====================================
        // FETCH DEPOSIT RECORD
        // ====================================
        $deposit = $db->get('deposit', '*', ['id' => $depositId]);

        if (!$deposit) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'message' => 'Deposit not found'
            ]);
            exit;
        }

        // ====================================
        // CHECK IF ALREADY PROCESSED
        // ====================================
        if (strtolower($deposit['status']) !== 'pending') {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'This deposit has already been processed'
            ]);
            exit;
        }

        // ====================================
        // FETCH USER DETAILS
        // ====================================
        $user = $db->get('users', ['id', 'user_id', 'email', 'first_name', 'last_name', 'balance', 'currency'], [
            'user_id' => $deposit['user_id']
        ]);

        if (!$user) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'message' => 'User not found'
            ]);
            exit;
        }

        // ====================================
        // START TRANSACTION
        // ====================================
        $db->pdo->beginTransaction();

        try {
            // ====================================
            // UPDATE DEPOSIT STATUS — ATOMIC CLAIM (money-flow audit L1)
            // ====================================
            // Guard status='pending' IN THE WHERE so only the FIRST of two
            // concurrent approves (double-click / two admins) actually transitions
            // the row. The old unconditional UPDATE let both pass the earlier
            // read-check and both insert a duplicate 'credit' audit row
            // (reporting/reconciliation drift). If we didn't win the claim, bail
            // before any audit/credit side-effect. (The spendable credit is already
            // spine-idempotent via DEPOSIT-{id}; this closes the audit-row dup.)
            $__depClaim = $db->update('deposit',
                ['status' => $newStatus],
                ['id' => $depositId, 'status' => 'pending']);
            if (!$__depClaim || $__depClaim->rowCount() < 1) {
                $db->pdo->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'This deposit is already being processed.']);
                exit;
            }

            // ====================================
            // IF APPROVED - ADD TO TRANSACTIONS AND UPDATE BALANCE
            // ====================================
            if ($newStatus === 'approved') {
                $amount = floatval($deposit['amount']);

                // Generate unique transaction ID
                $transactionId = 'DEP-' . strtoupper(uniqid());

                // Insert into transactions table (audit record of the approval)
                $db->insert('transactions', [
                    'user_id' => $deposit['user_id'],
                    'trx_id' => $transactionId,
                    'type' => 'credit',
                    'amount' => $amount,
                    'currency' => $deposit['currency'],
                    'description' => 'Deposit approved - ' . $deposit['payment_method'] . ' (Ref: ' . $deposit['transaction_id'] . ')',
                    'status' => 'approved',
                    'date' => date('Y-m-d H:i:s'),
                    'created_at' => date('Y-m-d H:i:s'),
                    'created_by' => $deposit['user_id'],
                    'client_email' => $user['email']
                ]);

                // NOTE: do NOT write users.balance directly here. Deposits are
                // agent-only, and an agent's balance lives in the `credits` ledger
                // (users.balance MUST stay 0 for agents) — a raw users.balance +=
                // amount left agents with wrong dead data that violates that
                // invariant. The authoritative credit happens via the money spine
                // (wallet_topup_success below, after commit), which routes to the
                // credits ledger for agents / users.balance mirror for customers.
            }

            // ====================================
            // COMMIT TRANSACTION
            // ====================================
            $db->pdo->commit();

            // ====================================
            // MONEY SPINE — credit the approved deposit into the user's WALLET so
            // it is actually spendable (docs/MONEY-WALLET-AUDIT.md §C.4 step 2).
            // Done AFTER the commit above (wallet_apply opens its own DB
            // transaction; PDO/MySQL does not nest). Idempotent on the deposit id
            // so a re-approve can never double-credit. This is the fix for the
            // critical "deposit != wallet" disconnect: previously an approved
            // deposit only touched users.balance / transactions and never reached
            // the credits/wallet balance that bookings spend from.
            if ($newStatus === 'approved' && function_exists('wallet_topup_success') && function_exists('txn_create')) {
                try {
                    $amt = floatval($deposit['amount']);
                    $cur = strtoupper(trim((string) ($deposit['currency'] ?? ''))) ?: wallet_default_currency($db);
                    $idem = 'DEPOSIT-' . $depositId;
                    $txn = txn_create($db, [
                        'user_id'         => (string) $deposit['user_id'],
                        'direction'       => 'credit',
                        'reason'          => 'wallet_topup',
                        'amount'          => $amt,
                        'currency'        => $cur,
                        'method'          => 'manual', // agent uploaded proof; admin approved
                        'invoice_id'      => null,
                        'idempotency_key' => $idem,
                        'description'     => 'Wallet top-up from approved deposit #' . $depositId,
                    ]);
                    // Mark it sent->success and credit the wallet (idempotent: if the
                    // txn was already success from a prior approve, this is a no-op).
                    if (($txn['status'] ?? '') !== 'success') {
                        txn_advance($db, (int) $txn['id'], 'sent', 'deposit approved by admin');
                        wallet_topup_success($db, (int) $txn['id'], (string) ($deposit['transaction_id'] ?? ''));
                    }
                } catch (\Throwable $walletEx) {
                    // Never fail the approval because of a wallet-credit hiccup; log it.
                    error_log('deposit wallet credit: ' . $walletEx->getMessage());
                }
            }

            // ====================================
            // SEND EMAIL NOTIFICATION
            // ====================================
            // Trigger deposit notification (Approved/Rejected)
            NOTIFY::deposit($newStatus, $deposit, $user);

            echo json_encode([
                'success' => true,
                'message' => $newStatus === 'approved'
                    ? 'Deposit approved successfully. User balance updated.'
                    : 'Deposit rejected successfully.'
            ]);

        } catch (Exception $e) {
            // Rollback on error
            $db->pdo->rollBack();
            throw $e;
        }

    } catch (Exception $e) {
        error_log("Update Deposit Status Error: " . $e->getMessage());

        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Failed to update deposit status: ' . $e->getMessage()
        ]);
    }
    exit;
});

// Agency Update
$router->post('/api/agency/update', function() use ($db) {
    if (!isset($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    // CSRF: cookie-session mutation of the user's agency profile. Was
    // authenticated but had no CSRF token. Validate the token the form sends.
    $agencyCsrf = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!CSRF::validateToken((string) $agencyCsrf)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid security token']);
        exit;
    }

    try {
        $user_id = $_SESSION['user_id'];
        
        // Validation
        $required_fields = ['agency_name', 'license_number', 'city', 'country', 'phone', 'address', 'email'];
        foreach ($required_fields as $field) {
            if (empty($_POST[$field])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => ucfirst(str_replace('_', ' ', $field)) . ' is required']);
                exit;
            }
        }

        // Email validation
        if (!filter_var($_POST['email'], FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid email format']);
            exit;
        }

        // Handle logo upload
        $logo_path = null;
        if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
            $max_size = 2 * 1024 * 1024; // 2MB

            // SECURITY: verify the REAL MIME via finfo (not the client-supplied
            // $_FILES['logo']['type'], which is trivially spoofed) and derive a
            // safe extension from it. Prevents uploading an executable .php as a
            // fake "image/png".
            $logoCheck = secureImageFileCheck($_FILES['logo']['tmp_name'], (int) $_FILES['logo']['size'], $max_size);
            if (!$logoCheck['ok']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => $logoCheck['error'] ?? 'Invalid image file']);
                exit;
            }

            $upload_dir = __DIR__ . '/../../uploads/agencies/';
            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $filename = bin2hex(random_bytes(8)) . '_' . time() . '.' . $logoCheck['ext'];
            $target_path = $upload_dir . $filename;

            if (move_uploaded_file($_FILES['logo']['tmp_name'], $target_path)) {
                @chmod($target_path, 0644);
                $logo_path = 'uploads/agencies/' . $filename;
            }
        }

        // Prepare data
        $data = [
            'agency_name' => $_POST['agency_name'],
            'license_number' => $_POST['license_number'],
            'city' => $_POST['city'],
            'address' => $_POST['address'],
            'country' => $_POST['country'],
            'phone' => $_POST['phone'],
            'email' => $_POST['email'],
            'updated_at' => date('Y-m-d H:i:s')
        ];

        if ($logo_path) {
            $data['logo'] = $logo_path;
        }

        // Check if agency exists
        $existing = $db->get('agencies', '*', ['user_id' => $user_id]);

        if ($existing) {
            // Update existing
            $db->update('agencies', $data, ['user_id' => $user_id]);
        } else {
            // Insert new
            $data['user_id'] = $user_id;
            $data['created_at'] = date('Y-m-d H:i:s');
            $db->insert('agencies', $data);
        }

        echo json_encode([
            'success' => true,
            'message' => 'Agency details updated successfully'
        ]);

    } catch (Exception $e) {
        error_log("Agency Update Error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Failed to update agency details: ' . $e->getMessage()
        ]);
    }
    exit;
});

// ====================================
// SEARCH USERS - For ticket creation
// ====================================
$router->get('/api/users/search', function() use ($db) {
    header('Content-Type: application/json');

    try {
        // Check if admin/support is logged in
        if (!isset($_SESSION['user_id'])) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Unauthorized']);
            exit;
        }

        // Get search query
        $query = trim($_GET['q'] ?? '');
        
        if (strlen($query) < 2) {
            echo json_encode(['success' => true, 'users' => []]);
            exit;
        }

        // Search users by name or email
        $sql = "SELECT user_id, 
                       CONCAT(first_name, ' ', last_name) as name, 
                       email, 
                       phone 
                FROM users 
                WHERE (CONCAT(first_name, ' ', last_name) LIKE :query OR email LIKE :query) 
                AND status = 'active' 
                ORDER BY first_name ASC 
                LIMIT 20";
        
        $stmt = $db->pdo->prepare($sql);
        $stmt->execute(['query' => "%{$query}%"]);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'users' => $users
        ]);

    } catch (Exception $e) {
        error_log("User Search Error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Search failed: ' . $e->getMessage()
        ]);
    }
    exit;
});