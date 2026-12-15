<?php
// app/routes/globalRoutes.php
@$SECURE or die('Access Denied!');

// ========================================================= referral landing  /r/{code}
// A shareable referral link. Remembers the code (cookie + session, 30 days) so the
// referrer gets credited even if the friend browses around before signing up, then
// sends them to signup with the code pre-filled. No-op if the code is malformed.
$router->get('/r/([A-Za-z0-9]{4,32})', function ($code) use ($SECURE, $db) {
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $code));
    if ($code !== '') {
        $_SESSION['pending_ref_code'] = $code;
        // 30-day cookie, site-wide, lax so it survives the signup navigation.
        @setcookie('gg_ref', $code, [
            'expires'  => time() + 30 * 86400,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            // Read server-side only (signup handler reads $_COOKIE['gg_ref']); no JS
            // needs it, so httponly keeps it out of reach of any XSS (referral-fraud hardening).
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    header('Location: ' . root . 'signup?ref=' . urlencode($code));
    exit;
});

// ========================================================= flights-airport-suggestion
$router->post('/flights-airport-suggestion', function () use ($SECURE, $db) {
    // Clean all output buffers and disable profiler
    while (ob_get_level()) {
        ob_end_clean();
    }

    // Set JSON headers before any output
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    // Get and validate query
    $query = isset($_POST['query']) ? trim($_POST['query']) : '';

    if (empty($query)) {
        echo json_encode([]);
        exit(0);
    }

    // Initialize cURL
    try {
    $ch = curl_init();

    $url = 'https://www.kayak.com/mvm/smartyv2/search?f=j&s=airportonly&where=' . urlencode($query);

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'Accept: application/json',
            'Accept-Language: en-US,en;q=0.9',
        ],
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    // Handle errors
    if ($error || $httpCode !== 200 || empty($response)) {
        echo json_encode([]);
        exit(0);
    }

    // Validate JSON before sending
    $decoded = json_decode($response);
    if (json_last_error() !== JSON_ERROR_NONE) {
        echo json_encode([]);
        exit(0);
    }

    // Send valid JSON response
    echo $response;
    exit(0);
    } catch (\Throwable $e) {
        error_log("AIRPORT_SUGGESTION ERROR: " . $e->getMessage());
        echo json_encode([]);
        exit(0);
    }
});


// ========================================================= API: Store booking data in session
$router->post('/api/store-booking', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $bookingData = json_decode(file_get_contents('php://input'), true);

        if (!$bookingData) {
            throw new Exception('Invalid booking data');
        }

        // Store in session
        $_SESSION['flight_booking_data'] = $bookingData;

        echo json_encode(['success' => true]);

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => $e->getMessage()
        ]);
    }
    exit;
});

// ========================================================= API: Clear checkout session
$router->post('/api/clear-checkout', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    unset($_SESSION['flight_checkout_data']);
    unset($_SESSION['flight_checkout_time']);

    echo json_encode(['success' => true]);
    exit;
});

// ========================================================= flights-airlines (single or batch)
$router->post('/flights-airlines', function () use ($SECURE, $db) {

    // Set JSON headers before any output
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    // Check if batch request (multiple codes)
    if (isset($_POST['codes']) && is_array($_POST['codes'])) {
        // BATCH REQUEST - return multiple airlines
        $codes = array_filter($_POST['codes']);

        if (empty($codes)) {
            echo json_encode([]);
            exit(0);
        }

        // Fetch all airlines in one query
        $airlines = $db->select("flights_airlines", ["code", "name"], [
            "code" => $codes
        ]);

        // Create associative array: code => name
        $result = [];
        foreach ($airlines as $airline) {
            $result[$airline['code']] = $airline['name'];
        }

        echo json_encode($result);
        exit(0);
    }

    // SINGLE REQUEST - backward compatibility
    $code = $_POST['code'] ?? '';

    if (empty($code)) {
        echo json_encode('');
        exit(0);
    }

    $airlines = $db->select("flights_airlines", "*", [
        "code" => $code
    ], [
        "ORDER" => ["name" => "ASC"]
    ]);

    echo json_encode($airlines[0]['name'] ?? $code);
    exit(0);

});

// ========================================================= CHANGE LANGUAGE
$router->get('/lang', function () use ($SECURE, $db) {

    $lang_code = $_GET['lang'] ?? null;

    // // Validate and get language from database
    if ($lang_code) {
        $language = $db->get("languages", "*", [
            "lang_code" => $lang_code,
            "status" => "1"
        ]);

        if ($language) {
            $_SESSION['app_language'] = $language['lang_code'];
            $_SESSION['app_language_dir'] = $language['type'];
            $_SESSION['app_language_name'] = $language['name'];
        }
    }

    header("Location: " . ($_SERVER['HTTP_REFERER'] ?? '/'));
    exit;
});

// ========================================================= CHANGE CURRENCY
$router->get('/currency', function () use ($SECURE, $db) {

    $currency_code = $_GET['currency'] ?? null;

    // Validate and get currency from database with country name
    if ($currency_code) {
        $currency = $db->get("currencies", [
            "[>]countries" => ["country" => "iso"]
        ], [
            "currencies.name",
            "currencies.rate",
            "currencies.country",
            "countries.nicename(country_name)"
        ], [
            "currencies.name" => $currency_code,
            "currencies.status" => "1"
        ]);

        if ($currency) {
            $_SESSION['app_currency'] = $currency['name'];
            $_SESSION['app_currency_rate'] = $currency['rate'];
            $_SESSION['app_currency_country'] = $currency['country'];
            $_SESSION['app_currency_country_name'] = $currency['country_name'];
            $_SESSION['app_currency_changed'] = true;
        }
    }

    header("Location: " . ($_SERVER['HTTP_REFERER'] ?? '/'));
    exit;
});

// ========================================================= LAZY SEARCH FORM PARTIALS
// RETURNS A MODULE'S COMPLETE, UNMODIFIED SEARCH FORM FOR THE HOMEPAGE TABS —
// FETCHED ONLY WHEN A TAB IS ACTIVATED SO THE FORMS ARE NOT IN THE FIRST-PAINT DOM.
$router->get('/partials/search/([a-z]+)', function ($type) use ($SECURE, $db) {

    $enabled = array_column($GLOBALS['modules'] ?? [], 'type');
    $searchFile = views . 'modules/' . $type . '/' . $type . '-search.php';

    if (!in_array($type, $enabled, true) || !file_exists($searchFile)) {
        http_response_code(404);
        exit;
    }

    include_once $searchFile;
    exit;
});

// ========================================================= LAZY HTML PARTIALS
// SERVED ON DEMAND (E.G. WHEN A HEADER DROPDOWN OPENS) TO KEEP FIRST-PAINT DOM SMALL.
// ROUTE PATTERN RESTRICTS NAMES TO [a-z-] SO NO PATH TRAVERSAL IS POSSIBLE.
$router->get('/partials/([a-z-]+)', function ($partial) use ($SECURE, $db) {

    $file = __DIR__ . "/../views/partials/{$partial}.php";

    if (!file_exists($file)) {
        http_response_code(404);
        exit;
    }

    require $file;
    exit;
});

// ========================================================= MODULE ENDPOINTS
$router->get('/modules/([^/]+)/([^/]+)/([^/]+)', function ($moduleType, $moduleName, $endpoint) use ($SECURE, $db) {

    // Sanitize parameters to prevent directory traversal
    $moduleType = preg_replace('/[^a-zA-Z0-9_-]/', '', $moduleType);
    $moduleName = preg_replace('/[^a-zA-Z0-9_-]/', '', $moduleName);
    $endpoint = preg_replace('/[^a-zA-Z0-9_-]/', '', $endpoint);

    // Build the file path
    $filePath = 'modules/' . $moduleType . '/' . $moduleName . '/' . $endpoint . '.php';

    // Check if file exists and is readable
    if (file_exists($filePath) && is_readable($filePath)) {
        // Include the module endpoint file
        include $filePath;
        exit;
    } else {
        // Return 404 if file not found
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'message' => 'Module endpoint not found',
            'endpoint' => $moduleType . '/' . $moduleName . '/' . $endpoint
        ]);
        exit;
    }
});

$router->post('/modules/([^/]+)/([^/]+)/([^/]+)', function ($moduleType, $moduleName, $endpoint) use ($SECURE, $db) {

    // Sanitize parameters to prevent directory traversal
    $moduleType = preg_replace('/[^a-zA-Z0-9_-]/', '', $moduleType);
    $moduleName = preg_replace('/[^a-zA-Z0-9_-]/', '', $moduleName);
    $endpoint = preg_replace('/[^a-zA-Z0-9_-]/', '', $endpoint);

    // Build the file path
    $filePath = 'modules/' . $moduleType . '/' . $moduleName . '/' . $endpoint . '.php';

    // Check if file exists and is readable
    if (file_exists($filePath) && is_readable($filePath)) {
        // Include the module endpoint file
        include $filePath;
        exit;
    } else {
        // Return 404 if file not found
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'message' => 'Module endpoint not found',
            'endpoint' => $moduleType . '/' . $moduleName . '/' . $endpoint
        ]);
        exit;
    }
});

// Process Payment POST
$router->post('/payment/process', function () use ($SECURE, $db) {
    require_once 'app/lib/payment-gateway.php';

    // INLINE mode (one-page checkout): the booking/invoice page may call this with
    // inline=1 via fetch() to get the Paystack access_code as JSON (no page hop).
    // CRITICAL: every money-safety guard below historically did header('Location')
    // + exit — a 302. A fetch() silently FOLLOWS a 302, so the client never learns
    // it was blocked and the customer is stranded (spinner, unpaid booking). When
    // inline, a block/notice must come back as JSON {status:false, message, redirect}
    // so the client can show it / hard-navigate. $__wantsInline is detected here (not
    // at line ~660) so the CSRF, missing-data and ownership guards honour it too.
    $__wantsInline = (($_POST['inline'] ?? $_GET['inline'] ?? '') === '1')
        || (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false);
    // Emit a JSON block (inline) OR a 302 redirect (classic) + exit. Used by every
    // guard so the behaviour is identical whichever gateway/flow is in play.
    $__blockOrRedirect = function (string $msg, string $redirectUrl) use ($__wantsInline) {
        if ($__wantsInline) {
            if (!headers_sent()) { header('Content-Type: application/json'); }
            echo json_encode(['status' => false, 'message' => $msg, 'redirect' => $redirectUrl]);
            exit;
        }
        header('Location: ' . $redirectUrl);
        exit;
    };

    // CSRF (F-04): this mints a payment token + transaction-log row, a state
    // change, so require a valid CSRF token. The token rides in the `csrf_token`
    // form field (added by processPayment()) OR the X-CSRF-TOKEN header; read any
    // transport via tokenFromRequest(). On failure, bounce back to the invoice.
    if (class_exists('CSRF')) {
        if (!CSRF::validateToken(CSRF::tokenFromRequest())) {
            paylog('process:ABORT csrf-failed', ['invoice_id' => $_POST['invoice_id'] ?? '']);
            $__inv = (string) ($_POST['invoice_id'] ?? '');
            $_SESSION['payment_notice'] = ['type' => 'error', 'title' => 'Session Expired', 'message' => 'Your session expired. Please reload the page and try the payment again.'];
            $__blockOrRedirect('Your session expired. Please reload the page and try the payment again.', root . 'invoice/' . $__inv);
        }
    }

    $invoiceId = $_POST['invoice_id'] ?? '';
    $gatewayId = $_POST['gateway_id'] ?? '';
    paylog('process:ENTER', ['invoice_id' => $invoiceId, 'gateway_id' => $gatewayId]);

    if (!$invoiceId || !$gatewayId) {
        paylog('process:ABORT missing-payment-data', ['invoice_id' => $invoiceId, 'gateway_id' => $gatewayId]);
        if ($__wantsInline) { header('Content-Type: application/json'); echo json_encode(['status' => false, 'message' => 'Missing payment data.']); exit; }
        echo "Missing payment data";
        exit;
    }

    // Get booking and gateway details
    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
    $gateway = $db->get('payment_gateways', '*', ['id' => $gatewayId]);

    // LAYER D — PAYMENT-INTENT ROW CREATION (flights deferred gateway path).
    // When the flights booking was deferred (no bookings row created at submit —
    // the one-screen "no booking before payment" flow), the client sends the draft
    // hash. Create the row NOW from the stashed payload: this is the payment-intent
    // moment (the customer committed to pay, the token/popup is about to run). The
    // helper is IDEMPOTENT (reuses an existing row), so a retry/second Pay is safe.
    // Abandoned intents (popup closed, never paid) are swept by abandoned_booking_sweep.
    if (!$booking && !empty($_POST['booking_hash'])) {
        require_once 'app/lib/flight_deferred_booking.php';
        $__defRes = flight_create_deferred_booking($db, (string) $_POST['booking_hash'], (string) $invoiceId);
        paylog('process:DEFERRED-ROW', ['invoice_id' => $invoiceId, 'ok' => $__defRes['ok'] ?? false, 'created' => $__defRes['created'] ?? false, 'msg' => $__defRes['message'] ?? '']);
        if (!empty($__defRes['ok']) && is_array($__defRes['booking'] ?? null)) {
            $booking = $__defRes['booking'];
        }
    }

    if (!$booking || !$gateway) {
        paylog('process:ABORT invalid-payment-data', ['invoice_id' => $invoiceId, 'booking' => (bool) $booking, 'gateway' => (bool) $gateway]);
        if ($__wantsInline) { header('Content-Type: application/json'); echo json_encode(['status' => false, 'message' => 'Invalid payment data.']); exit; }
        echo "Invalid payment data";
        exit;
    }

    // OWNERSHIP (F-04): only the booking owner (session user, Bearer user, owning
    // agency, the guest session that created it, or an admin) may mint a payment
    // token for this invoice. Without this, any user could POST another user's
    // invoice_id and drive its payment flow / consume its attempt cap. On a web
    // POST enforceInvoiceAccess() redirects a non-owner to /login (or root) and
    // exits; a guest who just created the booking still passes via owned_invoices.
    if (function_exists('enforceInvoiceAccess')) {
        enforceInvoiceAccess($db, $booking, root . 'invoice/' . $invoiceId);
    }
    paylog('process:LOADED', ['invoice_id' => $invoiceId, 'gateway' => $gateway['name'] ?? '?', 'gw_dev_mode' => $gateway['dev_mode'] ?? '?', 'booking_ccy' => $booking['currency_markup'] ?? '?', 'module' => $booking['module'] ?? '?', 'module_type' => $booking['module_type'] ?? '?', 'pay_status' => $booking['payment_status'] ?? '?']);

    // ────────────────────────────────────────────────────────────────────────
    // SERVER-SIDE MONEY GUARDS (customer-journey audit #4).
    // This live payment path does NOT call process_payment(); historically the
    // already-paid / unbookable-supplier / actor / currency-routing guards lived
    // ONLY inside process_payment() (dead on the web flow) and in the chooser UI,
    // so a client POSTing a chosen gateway_id straight to /payment/process
    // bypassed all of them (e.g. driving a non-NGN booking to an NGN-only
    // gateway → card charged in the wrong currency, verify then rejects it,
    // money taken for an unpaid booking). Enforce the same guards here, before a
    // token is minted. Mirrors app/lib/payment-gateway.php:82-145.
    // ────────────────────────────────────────────────────────────────────────
    $__payBlock = function (string $msg) use ($invoiceId, $__blockOrRedirect) {
        paylog('process:BLOCKED (redirect back to invoice)', ['invoice_id' => $invoiceId, 'reason' => $msg]);
        $_SESSION['payment_notice'] = ['type' => 'error', 'title' => 'Payment Blocked', 'message' => $msg];
        // Inline → JSON {status:false, message, redirect}; classic → 302. Either way
        // the customer ends on the invoice page with the notice — never a dead spinner.
        $__blockOrRedirect($msg, root . 'invoice/' . $invoiceId);
    };
    // (a) already paid — no second charge.
    if (strtolower((string) ($booking['payment_status'] ?? '')) === 'paid') {
        $__payBlock('This invoice has already been paid.');
    }
    // (b) affiliate/redirect/stub supplier with no local issue path — never charge.
    if (function_exists('payment_supplier_is_unbookable') && payment_supplier_is_unbookable($booking)) {
        error_log('/payment/process BLOCKED unbookable supplier module=' . ($booking['module'] ?? '') . ' invoice=' . $invoiceId);
        $__payBlock('This item is booked directly with the provider and cannot be paid here.');
    }
    // Overlay per-service gateway credentials so the actor/currency checks and the
    // charge itself use the correct account (no-op when none configured).
    if (function_exists('payment_gateway_apply_service_creds')) {
        payment_gateway_apply_service_creds($db, $gateway, $booking);
    }
    // (c) actor rule: an agent may pay ONLY from their wallet.
    if (function_exists('payment_gateway_allowed_for_actor') && !payment_gateway_allowed_for_actor($db, $gateway)) {
        if (function_exists('payment_actor_is_agent') && payment_actor_is_agent($db)) {
            $__payBlock('Agents can only pay from their wallet. Please top up your wallet and pay from it.');
        }
        $__payBlock('This payment method is not available for your account.');
    }
    // (d) currency routing: the external gateway must support the booking currency.
    if (function_exists('payment_gateway_allowed_for_currency')) {
        $__payCurrency = strtoupper(trim((string) ($booking['currency_markup'] ?? '')));
        if ($__payCurrency !== '' && !payment_gateway_allowed_for_currency($db, $gateway, $__payCurrency)) {
            $__payBlock('This payment method does not support ' . $__payCurrency . ' payments. Please choose the payment method for your currency.');
        }
    }

    // (d-bis) INDEPENDENT FLIGHT DEADLINE GATE (2026-11-27) — the money-safe guard
    // that does NOT depend on the supplier answering. Adivaha's search trace dies
    // ~15 min after the SEARCH; we stamped that search epoch onto the booking as
    // booking_data.flight_data.booking_data.trace_started_at. If the booking is now
    // older than (fare_timer_minutes*60 − fare_timer_buffer_sec), the trace is at or
    // past its safe window, so we BLOCK the charge here — fail CLOSED, no supplier
    // round-trip, no timeout risk. This is what closes the "revalidate timed out →
    // charged a dead fare" gap. Only runs for flight suppliers that have the timer
    // enabled (Adivaha); own-inventory and no-timer modules are untouched.
    if (strtolower((string) ($booking['module_type'] ?? '')) === 'flights') {
        try {
            $__dgSupplier = strtolower(trim((string) ($booking['module'] ?? '')));
            if ($__dgSupplier !== '' && $__dgSupplier !== 'flights') {
                $__dgRow = $db->get('modules', ['fare_timer_enabled', 'fare_timer_minutes', 'fare_timer_buffer_sec'], [
                    'name' => $__dgSupplier, 'type' => 'flights',
                ]);
                if ($__dgRow && ((string) ($__dgRow['fare_timer_enabled'] ?? '0')) === '1') {
                    $__dgMin = (int) ($__dgRow['fare_timer_minutes'] ?? 15);
                    if ($__dgMin < 1)  $__dgMin = 1;
                    if ($__dgMin > 15) $__dgMin = 15;
                    $__dgBuf = (int) ($__dgRow['fare_timer_buffer_sec'] ?? 180);
                    if ($__dgBuf < 0)   $__dgBuf = 0;
                    if ($__dgBuf > 600) $__dgBuf = 600;

                    // Anchor: the real search time stamped at search; fall back to the
                    // booking's created_at (never newer, so this is conservative).
                    $__dgBd = json_decode((string) ($booking['booking_data'] ?? '[]'), true) ?: [];
                    $__dgFd = is_array($__dgBd['flight_data'] ?? null) ? $__dgBd['flight_data'] : [];
                    $__dgInner = is_array($__dgFd['booking_data'] ?? null) ? $__dgFd['booking_data'] : [];
                    if (empty($__dgInner['trace_started_at']) && !empty($__dgFd['segments'][0]['booking_data']['trace_started_at'])) {
                        $__dgInner = $__dgFd['segments'][0]['booking_data'];
                    }
                    $__dgAnchor = !empty($__dgInner['trace_started_at'])
                        ? (int) $__dgInner['trace_started_at']
                        : (strtotime((string) ($booking['created_at'] ?? 'now')) ?: time());

                    $__dgAgeSec = time() - $__dgAnchor;
                    $__dgLimit  = ($__dgMin * 60) - $__dgBuf;   // e.g. 15*60 − 180 = 720s (12 min)
                    if ($__dgLimit < 30) { $__dgLimit = 30; }   // always allow a minimal window
                    if ($__dgAgeSec > $__dgLimit) {
                        error_log('/payment/process FLIGHT DEADLINE GATE — blocked stale trace | invoice=' . $invoiceId . ' supplier=' . $__dgSupplier . ' age=' . $__dgAgeSec . 's limit=' . $__dgLimit . 's');
                        $__payBlock('This fare has expired (flight fares are held for about ' . $__dgMin . ' minutes after you search). Please search again to see current prices — your card has not been charged.');
                    }
                }
            }
        } catch (\Throwable $__dge) {
            // A gate error must not wedge checkout; the supplier revalidate below is
            // the backstop. Log and fall through.
            error_log('/payment/process flight-deadline-gate error ' . $invoiceId . ': ' . $__dge->getMessage());
        }
    }

    // (e) BUG 1a FIX (2026-11-10): FLIGHT fare freshness at pay-time — on the LIVE
    // web path. A supplier search trace (e.g. Adivaha) hard-expires ~15 min after
    // search with NO token refresh; if the customer reaches pay late, the /book at
    // issue returns HTTP 400 "search is older than 15 minutes" → charged, no ticket
    // (observed live, invoice 85244545). The equivalent guard existed only inside
    // process_payment() (DEAD on this web path, see the header note above), so it
    // never ran. Re-validate the offer HERE, before minting the token:
    //   • DEFINITIVELY EXPIRED / invalid offer → BLOCK (do not charge; ask to re-search).
    //   • Price rose beyond 2% → BLOCK for review (never silently re-charge).
    //   • Transient/network error, or valid → FAIL-OPEN (never block a legit payment).
    // DB-gated via settings.flight_repay_revalidate (default ON). Own-inventory
    // 'flights' (no supplier/revalidate.php) is skipped.
    if (strtolower((string) ($booking['module_type'] ?? '')) === 'flights'
        && function_exists('flightCallSupplierRevalidate')) {
        try {
            $__frEnabled = $db->get('settings', 'flight_repay_revalidate', ['id' => 1]);
            $__frEnabled = ($__frEnabled === null || $__frEnabled === '') ? '1' : (string) $__frEnabled;
            $__frSupplier = strtolower(trim((string) ($booking['module'] ?? '')));
            $__frFile = dirname(__DIR__, 2) . '/modules/flights/' . $__frSupplier . '/revalidate.php';
            if ($__frEnabled === '1' && $__frSupplier !== '' && $__frSupplier !== 'flights' && is_file($__frFile)) {
                $__frBd    = json_decode((string) ($booking['booking_data'] ?? '[]'), true) ?: [];
                $__frFd    = is_array($__frBd['flight_data'] ?? null) ? $__frBd['flight_data'] : [];
                $__frSp    = is_array($__frBd['search_params'] ?? null) ? $__frBd['search_params']
                           : (is_array($__frBd['flight_data']['search_params'] ?? null) ? $__frBd['flight_data']['search_params'] : []);
                // COMPARE LIKE-FOR-LIKE. The supplier revalidate returns new_price =
                // the MARKED-UP price (actual_price = the net). So old_price MUST also
                // be the marked-up price the customer agreed to (bookings.price_markup
                // — which is exactly what Paystack charges, see line ~699), NOT the net
                // price_original. Passing the net here compared net-old vs marked-up-new
                // and reported a phantom "fare changed" on EVERY revalidate equal to the
                // markup margin (e.g. a flat +3% on tiqwa) — which, with a 0% tolerance,
                // blocked every payment. Verified live: 6/6 tiqwa offers drift 0.00% at
                // confirm, yet the net-vs-marked compare fired "fare changed".
                // Fall back to net only if no marked-up price is stored.
                $__frMarked = (float) ($booking['price_markup'] ?? 0);
                $__frOld   = $__frMarked > 0 ? $__frMarked : (float) ($booking['price_original'] ?? 0);
                $__frCur   = strtoupper((string) ($booking['currency_markup'] ?? $booking['currency_original'] ?? 'USD'));
                if (!empty($__frFd)) {
                    $__rv     = flightCallSupplierRevalidate($db, $__frFd, $__frSupplier, $__frOld, $__frCur, $__frSp, 8);
                    $__rvData = is_array($__rv['data'] ?? null) ? $__rv['data'] : [];
                    $__rvExp  = !empty($__rv['expired']) || !empty($__rvData['expired']);
                    $__rvInv  = array_key_exists('is_valid', $__rvData) && $__rvData['is_valid'] === false;
                    // DEFINITIVE expiry/invalid → block (do NOT charge a dead fare).
                    if (is_array($__rv) && empty($__rv['status']) && ($__rvExp || $__rvInv)) {
                        error_log('/payment/process FLIGHT OFFER EXPIRED — blocked (search stale) | invoice=' . $invoiceId . ' supplier=' . $__frSupplier);
                        $__payBlock('This fare has expired (flight fares are held for about 15 minutes). Please search again to see current prices — your card has not been charged.');
                    }
                    // Price rose beyond the PER-MODULE tolerance → block for review
                    // (never silent re-charge). Uses modules.fare_tolerance_pct so
                    // Adivaha=2% (its own accept_token band) and Tiqwa=0% apply here
                    // exactly as they do at issue-time reconciliation.
                    if (is_array($__rv) && !empty($__rv['status']) && !empty($__rvData['price_changed'])) {
                        $__frNew = (float) ($__rvData['new_price'] ?? 0);
                        $__frTol = function_exists('reconcileModuleTolerancePct')
                            ? reconcileModuleTolerancePct($db, $booking)
                            : 2.0;
                        if ($__frOld > 0 && $__frNew > 0 && (($__frNew - $__frOld) / $__frOld) * 100.0 > $__frTol) {
                            error_log('/payment/process FLIGHT FARE CHANGED — blocked for review | invoice=' . $invoiceId . ' old=' . $__frOld . ' new=' . $__frNew . ' ' . $__frCur . ' tol=' . $__frTol . '%');
                            $__payBlock('The fare for this flight has changed since you booked. Please review the updated price and book again — your card has not been charged.');
                        }
                    }
                    // else: transient error or valid offer → fall through.
                    // NOTE on fail-open here: the INDEPENDENT deadline gate (d-bis)
                    // already ran and fail-CLOSED on staleness, so reaching this point
                    // means the trace is still inside its safe window. A transient
                    // supplier blip at that moment almost certainly means the fare is
                    // still valid, so we do NOT block a legitimate customer for a
                    // network hiccup — the money-safety fail-closed decision is carried
                    // by the deadline gate, not by punishing supplier flakiness.
                }
            }
        } catch (\Throwable $__e) {
            // FAIL-OPEN: a revalidate error must never block a legitimate payment.
            error_log('/payment/process flight-revalidate (fail-open) ' . $invoiceId . ': ' . $__e->getMessage());
        }
    }

    // (f) GENERIC PRE-PAYMENT DEADLINE GATE (2026-11-28) — for supplier-sourced
    // NON-FLIGHT services whose offer can go stale (ferries/rail/cars/tours). These
    // modules do NOT stamp a supplier search timestamp (only flights do, via
    // trace_started_at), so the only honest anchor is the booking draft's created_at.
    // This gate is OPT-IN per module: modules.pay_deadline_minutes (default 0 = OFF,
    // never blocks). When an admin sets it to what they know of that supplier's real
    // offer TTL, we block payment once the draft is older than that many minutes —
    // card NEVER charged — instead of charging then failing at the supplier's issue
    // (the "charged-then-failed" window for rail/cartrawler that cannot safely
    // re-quote). Flights are intentionally EXCLUDED here: they have their own
    // trace_started_at deadline gate + supplier revalidate above.
    $__pdType = strtolower((string) ($booking['module_type'] ?? ''));
    if ($__pdType !== '' && $__pdType !== 'flights') {
        try {
            $__pdMod = strtolower(trim((string) ($booking['module'] ?? '')));
            if ($__pdMod !== '') {
                $__pdRow = $db->get('modules', ['pay_deadline_minutes'], ['name' => $__pdMod, 'type' => $__pdType]);
                $__pdMin = (int) ($__pdRow['pay_deadline_minutes'] ?? 0);
                if ($__pdMin > 0) {
                    $__pdAnchor = strtotime((string) ($booking['created_at'] ?? 'now')) ?: time();
                    $__pdAgeSec = time() - $__pdAnchor;
                    if ($__pdAgeSec > ($__pdMin * 60)) {
                        error_log('/payment/process DEADLINE GATE — blocked stale ' . $__pdType . '/' . $__pdMod . ' draft | invoice=' . $invoiceId . ' age=' . $__pdAgeSec . 's limit=' . ($__pdMin * 60) . 's');
                        $__payBlock('This offer has expired (prices are held for about ' . $__pdMin . ' minutes). Please search again for the latest price — your card has not been charged.');
                    }
                }
            }
        } catch (\Throwable $__pde) {
            // A gate error must never wedge a legitimate payment — log and fall through.
            error_log('/payment/process generic-deadline-gate error ' . $invoiceId . ': ' . $__pde->getMessage());
        }
    }

    // Mozio hosted_checkout: never charge a site gateway (would double-bill).
    if (strtolower((string)($booking['module_type'] ?? '')) === 'cars' && strtolower((string)($booking['module'] ?? '')) === 'mozio') {
        require_once 'modules/cars/mozio/lib.php';

        if (mozioIsHostedCheckout($db)) {
            $issueResult = mozioIssueReservation($db, (string)$invoiceId);

            if (!empty($issueResult['status'])) {
                if (!empty($issueResult['requires_mozio_payment']) && !empty($issueResult['mozio_redirect_url'])) {
                    mozioRememberPendingCheckout((string)$invoiceId, (string)($issueResult['search_id'] ?? ''));
                    header('Location: ' . $issueResult['mozio_redirect_url']);
                    exit;
                }

                header('Location: ' . root . 'invoice/cars/' . $invoiceId);
                exit;
            }

            $_SESSION['error'] = 'Could not start Mozio checkout: ' . ($issueResult['message'] ?? 'Unknown error');
            header('Location: ' . root . 'invoice/cars/' . $invoiceId);
            exit;
        }

        $mozioCfg = mozioModuleConfig($db);

        // Direct card tokenization (payment mode #2 in Mozio's docs) needs a
        // Mozio-issued Stripe publishable key and a documented reservation
        // field name for the resulting token — neither is available yet, so
        // block rather than silently charge through the wrong path.
        if ($mozioCfg && $mozioCfg['payment_mode'] === 'tokenized') {
            $_SESSION['error'] = 'Direct card payment for Mozio bookings is not yet available. Please choose a different payment mode in the Mozio module settings.';
            header('Location: ' . root . 'invoice/cars/' . $invoiceId);
            exit;
        }
    }

    paylog('process:GUARDS-PASSED creating token', ['invoice_id' => $invoiceId]);
    // Create payment token
    $token = create_payment_token($booking, $gateway);
    paylog('process:TOKEN-CREATED', ['invoice_id' => $invoiceId, 'token_len' => is_string($token) ? strlen($token) : gettype($token)]);

    // Log payment transaction and check attempt limit
    $logResult = log_payment_transaction($booking, $gateway, $token);
    paylog('process:TXN-LOGGED', ['invoice_id' => $invoiceId, 'ok' => (bool) ($logResult['success'] ?? false), 'hash' => $logResult['hash'] ?? null, 'msg' => $logResult['message'] ?? null]);

    if (!$logResult['success']) {
        paylog('process:ABORT txn-log-failed (redirect to invoice)', ['invoice_id' => $invoiceId, 'msg' => $logResult['message'] ?? null]);
        // Attempt limit reached or error
        $_SESSION['payment_notice'] = [
            'type' => 'error',
            'title' => 'Payment Blocked',
            'message' => $logResult['message']
        ];
        $__blockOrRedirect((string) ($logResult['message'] ?? 'Payment blocked.'), root . 'invoice/' . $invoiceId);
    }

    // INLINE PAYSTACK (redesign 3/3): when the client asks for inline mode AND the
    // gateway is Paystack, skip the /payment/{hash} -> /payment/gateway page hops and
    // return the Paystack access_code as JSON so the caller can open the InlineJS popup
    // right on the invoice/booking page (one-click, no redirect). ALL the money-safety
    // guards above (already-paid, unbookable, actor, currency, flight fare-freshness,
    // token mint, txn log) have already run — this only changes HOW we hand off to
    // Paystack, not WHETHER we're allowed to. Any other gateway, or no inline flag,
    // falls through to the existing redirect (unchanged) so nothing else is affected.
    // ($__wantsInline is detected at the top of the route so the guards above honour it.)
    $__gwName = strtolower((string) ($gateway['name'] ?? ''));
    if ($__wantsInline && $__gwName === 'paystack') {
        header('Content-Type: application/json');
        $__inlineFail = function (string $msg) use ($invoiceId) {
            paylog('process:INLINE-FAIL', ['invoice_id' => $invoiceId, 'msg' => $msg]);
            echo json_encode(['status' => false, 'message' => $msg]);
            exit;
        };
        // Reuse the SAME init the paystack gateway view uses: resolve creds + amount,
        // call transaction/initialize, return access_code. Credentials map: c1=secret,
        // c2=public (per the paystack gateway view).
        $__secret = (string) ($gateway['c1'] ?? '');
        $__public = (string) ($gateway['c2'] ?? '');
        if ($__secret === '') { $__inlineFail('Paystack is not configured.'); }

        $__email    = (string) ($booking['email'] ?? ($_SESSION['user_email'] ?? 'customer@goglobia.com'));
        $__currency = strtoupper((string) ($booking['currency_markup'] ?? 'NGN'));
        // Amount in minor units — computed EXACTLY as the paystack gateway view does
        // (paystack.php:79: round(price_markup * 100)). Paystack only settles NGN/USD,
        // both 100-subunit, so *100 is correct here (this branch is Paystack-only; the
        // zero-decimal currencies that break *100 are never routed to Paystack).
        $__amountMinor = (int) round((float) ($booking['price_markup'] ?? $booking['price_original'] ?? 0) * 100);
        $__reference = 'PSK-' . $booking['invoice_id'] . '-' . time();
        $__cbUrl = root . 'invoice/' . $booking['invoice_id']
            . '?token=' . urlencode((string) $token)
            . '&payment_status=success&gateway=paystack&trxref=' . $__reference
            . '&transaction_id=' . $__reference;

        $__ch = curl_init('https://api.paystack.co/transaction/initialize');
        curl_setopt_array($__ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'email' => $__email, 'amount' => $__amountMinor, 'currency' => $__currency,
                'reference' => $__reference, 'callback_url' => $__cbUrl,
            ]),
            CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$__secret}", 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $__resp = curl_exec($__ch);
        $__err  = curl_error($__ch);
        curl_close($__ch);
        if ($__err) { $__inlineFail('Could not reach Paystack. Please try again.'); }
        $__r = json_decode((string) $__resp, true);
        if (!($__r && !empty($__r['status']) && isset($__r['data']['access_code']))) {
            $__inlineFail('Payment could not be started: ' . ($__r['message'] ?? 'Paystack error'));
        }
        paylog('process:INLINE-OK (access_code returned for in-page popup)', ['invoice_id' => $invoiceId, 'ref' => $__reference]);
        echo json_encode([
            'status'         => true,
            'access_code'    => (string) $__r['data']['access_code'],
            'public_key'     => $__public,
            'reference'      => $__reference,
            'callback_url'   => $__cbUrl,
            'authorization_url' => (string) ($__r['data']['authorization_url'] ?? ''),
        ]);
        exit;
    }

    // Redirect to secure payment page with hash (default, unchanged).
    paylog('process:REDIRECT -> /payment/{hash}', ['invoice_id' => $invoiceId, 'hash' => $logResult['hash']]);
    header('Location: ' . root . 'payment/' . $logResult['hash']);
    exit;
});

// ============================================================================
// SECURE PAYMENT PAGE ROUTE - /payment/{hash}
// Displays payment page with logged transaction data
// MUST BE BEFORE generic /payment/(.+) route
// ============================================================================
$router->get('/payment/([a-f0-9]{32})', function ($hash) use ($SECURE, $db) {
    require_once 'app/lib/payment-gateway.php';
    paylog('paypage:ENTER /payment/{hash}', ['hash' => $hash]);

    // Get transaction from logs
    $transaction = get_payment_transaction($hash);

    if (!$transaction || !$transaction['data']) {
        paylog('paypage:ABORT invalid/expired link', ['hash' => $hash]);
        $_SESSION['message'] = [
            'type' => 'error',
            'text' => 'Invalid or expired payment link'
        ];
        header('Location: ' . root);
        exit;
    }

    $transactionData = $transaction['data'];
    $booking = $transactionData['booking_data'];
    $gateway = $transactionData['gateway_config'];
    $token = $transactionData['token'];

    // Prepare payment data for gateway — module-aware callback URL
    $_mType = $booking['module_type'] ?? '';
    $_iPrefix = match($_mType) {
        'ferries' => 'invoice/ferries/',
        'tours'   => 'invoice/tours/',
        'flights' => 'invoice/flights/',
        'stays'   => 'invoice/stays/',
        'cars'    => 'invoice/cars/',
        'visa'    => 'invoice/visa/',
        'esim'    => 'invoice/esim/',
        'bus'     => 'invoice/bus/',
        'rail'    => 'invoice/rail/',
        'insurance' => 'invoice/insurance/',
        default   => 'invoice/',
    };
    $callbackBase = root . $_iPrefix . $booking['invoice_id'] . '?token=' . urlencode($token) . '&payment_status=';
    $paymentData = [
        'booking' => $booking,
        'gateway' => $gateway,
        'token' => $token,
        'success_url' => $callbackBase . 'success',
        'cancel_url' => $callbackBase . 'cancel',
        'failure_url' => $callbackBase . 'failure',
    ];

    // Prepare legacy payload format for gateways. Charge the amount DUE NOW
    // (deposit/installment-aware for umrah), not always the full total (M7).
    $payload = [
        'booking_ref_no' => $booking['ref'] ?? $booking['invoice_id'],
        'invoice_id' => $booking['invoice_id'],
        'client_email' => $booking['email'],
        'price' => function_exists('payment_amount_due') ? payment_amount_due($booking, $db) : $booking['price_markup'],
        'currency' => $booking['currency_markup'],
        'invoice_url' => root . 'invoice/' . $booking['invoice_id']
    ];
    $_POST['payload'] = base64_encode(json_encode((object) $payload));
    $_POST['success_url'] = $paymentData['success_url'];
    $_POST['cancel_url'] = $paymentData['cancel_url'];
    $_POST['failure_url'] = $paymentData['failure_url'];

    // Render payment page (standalone - no header/footer)
    $title = 'Proceed to Payment - ' . $GLOBALS['app']['home_title'];
    $description = 'Complete your payment for invoice ' . $booking['invoice_id'];

    paylog('paypage:RENDER pay_view (user sees Proceed button)', ['invoice_id' => $booking['invoice_id'], 'gateway' => $gateway['name'] ?? '?']);
    require_once views . 'payment-gateways/pay_view.php';
});

// ============================================================================
// GATEWAY LOADER ROUTE - /payment/gateway/{hash}
// Loads gateway content via AJAX
// MUST BE BEFORE generic /payment/(.+) route
// ============================================================================
$router->get('/payment/gateway/([a-f0-9]{32})', function ($hash) use ($SECURE, $db) {
    require_once 'app/lib/payment-gateway.php';
    paylog('gatewayloader:ENTER /payment/gateway/{hash} (Proceed clicked)', ['hash' => $hash]);

    // Get transaction from logs
    $transaction = get_payment_transaction($hash);

    if (!$transaction || !$transaction['data']) {
        paylog('gatewayloader:ABORT invalid/expired link', ['hash' => $hash]);
        echo '<p style="color:red;text-align:center;">Invalid or expired payment link</p>';
        exit;
    }

    $transactionData = $transaction['data'];
    $booking = $transactionData['booking_data'];
    $gateway = $transactionData['gateway_config'];
    $token = $transactionData['token'];

    // Prepare payment data for gateway — module-aware callback URL
    $_mType2 = $booking['module_type'] ?? '';
    $_iPrefix2 = match($_mType2) {
        'ferries' => 'invoice/ferries/',
        'tours'   => 'invoice/tours/',
        'flights' => 'invoice/flights/',
        'stays'   => 'invoice/stays/',
        'cars'    => 'invoice/cars/',
        'visa'    => 'invoice/visa/',
        'esim'    => 'invoice/esim/',
        'bus'     => 'invoice/bus/',
        'rail'    => 'invoice/rail/',
        'insurance' => 'invoice/insurance/',
        default   => 'invoice/',
    };
    $callbackBase = root . $_iPrefix2 . $booking['invoice_id'] . '?token=' . urlencode($token) . '&payment_status=';
    $paymentData = [
        'booking' => $booking,
        'gateway' => $gateway,
        'token' => $token,
        'success_url' => $callbackBase . 'success',
        'cancel_url' => $callbackBase . 'cancel',
        'failure_url' => $callbackBase . 'failure',
    ];

    // Prepare legacy payload format. Charge the amount DUE NOW (deposit/
    // installment-aware for umrah), not always the full total (M7).
    $payload = [
        'booking_ref_no' => $booking['ref'] ?? $booking['invoice_id'],
        'invoice_id' => $booking['invoice_id'],
        'client_email' => $booking['email'],
        'price' => function_exists('payment_amount_due') ? payment_amount_due($booking, $db) : $booking['price_markup'],
        'currency' => $booking['currency_markup'],
        'invoice_url' => root . 'invoice/' . $booking['invoice_id']
    ];
    $_POST['payload'] = base64_encode(json_encode((object) $payload));
    $_POST['success_url'] = $paymentData['success_url'];
    $_POST['cancel_url'] = $paymentData['cancel_url'];
    $_POST['failure_url'] = $paymentData['failure_url'];

    // Get full gateway record from database
    $gatewayFull = $db->get('payment_gateways', '*', ['id' => $gateway['id']]);
    if ($gatewayFull) {
        $gateway = $gatewayFull;
        // Update paymentData with full gateway info
        $paymentData['gateway'] = $gatewayFull;
    }

    // Load gateway file
    $gatewayName = strtolower(str_replace(' ', '_', $gateway['name']));
    $gatewayFile = __DIR__ . '/../views/payment-gateways/' . $gatewayName . '.php';

    if (file_exists($gatewayFile)) {
        // If the page "keeps loading" here, the BEFORE line will appear with NO
        // AFTER line — i.e. the gateway view (its supplier cURL) is the hang point.
        paylog('gatewayloader:BEFORE include ' . $gatewayName . '.php (gateway view runs; any supplier cURL happens here)', ['invoice_id' => $booking['invoice_id'] ?? '?', 'gateway' => $gateway['name'] ?? '?', 'amount' => $payload['price'] ?? '?', 'currency' => $payload['currency'] ?? '?']);
        include $gatewayFile;
        paylog('gatewayloader:AFTER include ' . $gatewayName . '.php (gateway view returned)', ['invoice_id' => $booking['invoice_id'] ?? '?']);
    } else {
        paylog('gatewayloader:ABORT gateway file missing', ['gateway' => $gatewayName]);
        echo '<p style="color:red;text-align:center;">Payment gateway not supported</p>';
    }
    exit;
});

// Payment selection handler (placed after specific routes to avoid conflicts)
$router->get('/payment/(.+)', function ($invoiceId) use ($SECURE, $db) {
    // Show payment selection page
    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
    if (!$booking) {
        echo "<h3>Invoice not found</h3>";
        echo "<a href='" . root . "'>Back to Home</a>";
        exit;
    }

    // SECURITY (IDOR): this legacy fallback page echoed the invoice amount and a
    // payment form for ANY invoice_id, leaking pricing/existence of other
    // customers' bookings. Restrict to admin / owner / creating session / valid
    // payment token (the real flow uses /payment/process -> /payment/{hash}).
    if (function_exists('enforceInvoiceAccess')) {
        enforceInvoiceAccess($db, $booking);
    }
    // Reflected-XSS: $invoiceId was echoed raw into HTML/attribute below.
    $safeInvoiceId = htmlspecialchars((string) $invoiceId, ENT_QUOTES, 'UTF-8');

    $gateways = $db->select('payment_gateways', ['id', 'name', 'display_name'], ['status' => 1]);

    echo "<h3>Payment for Invoice: {$safeInvoiceId}</h3>";
    echo "<p>Amount: " . htmlspecialchars((string) $booking['currency_markup'], ENT_QUOTES, 'UTF-8') . " " . number_format((float) $booking['price_markup'], 2) . "</p>";
    echo "<form method='POST' action='" . root . "payment/process'>";
    echo "<input type='hidden' name='invoice_id' value='{$safeInvoiceId}'>";
    echo "<select name='gateway_id' required>";
    foreach ($gateways as $gateway) {
        echo "<option value='" . htmlspecialchars((string) $gateway['id'], ENT_QUOTES, 'UTF-8') . "'>" . htmlspecialchars(getGatewayDisplayName($gateway)) . "</option>";
    }
    echo "</select>";
    echo "<button type='submit'>Continue to Payment</button>";
    echo "</form>";
    exit;
});

// Generic invoice route - auto-detects module and redirects
$router->get('/invoice/([a-zA-Z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    // Get booking to determine module type
    $booking = $db->get('bookings', ['module_type', 'module'], ['invoice_id' => $invoiceId]);

    if (!$booking) {
        header('Location: ' . root);
        exit;
    }

    // Redirect to module-specific invoice route
    $moduleType = $booking['module_type'] ?? 'stays';
    header('Location: ' . root . 'invoice/' . $moduleType . '/' . $invoiceId . (isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
    exit;
});

// ADD TO CALENDAR — per-booking .ics download (D3 gap fix). Owner-gated like the
// invoice page; builds a VCALENDAR event from the booking's stored travel dates.
$router->get('/booking/([a-zA-Z0-9]+)/calendar\.ics', function ($invoiceId) use ($SECURE, $db) {
    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
    if (!$booking) {
        http_response_code(404);
        exit;
    }
    // Only the owner / creating guest session / admin may download it.
    if (function_exists('enforceInvoiceAccess')) {
        enforceInvoiceAccess($db, $booking);
    }

    $ics = function_exists('bookingIcsBody') ? bookingIcsBody($booking, (string) $invoiceId) : '';
    if ($ics === '') {
        // No usable travel date on this booking — nothing to add to a calendar.
        http_response_code(204);
        exit;
    }

    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="booking-' . preg_replace('/[^A-Za-z0-9]/', '', (string) $invoiceId) . '.ics"');
    header('Cache-Control: private, no-store');
    echo $ics;
    exit;
});

// Debug session-destroy leftover. A bare GET here let any cross-site <img src=".../sd">
// force-log-out a logged-in user (CSRF logout / harassment vector). It has ZERO
// legitimate callers (the real logout route is elsewhere), so neutralize the GET:
// only destroy the session on an explicit, CSRF-validated POST.
$router->get('sd', function () use ($SECURE,$db) {
    header('Location: ' . root);
    exit;
});
$router->post('sd', function () use ($SECURE,$db) {
    if (!CSRF::validateToken($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        http_response_code(403);
        echo 'Invalid security token.';
        exit;
    }
    session_destroy();
    echo "Session destroyed.";
});