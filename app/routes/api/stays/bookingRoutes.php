<?php
// ============================================================================
// FILE: app/routes/api/stays/bookingRoutes.php
// Supports ALL suppliers: hotels, ratehawk, hotelbeds, agoda, stuba, travelport, amadeus, hotelston
// ============================================================================

@$SECURE or die('Access Denied!');

require_once 'app/lib/jwt.php';


// ============================================================================
// GET: BOOKING DRAFT BY HASH
// GET /api/stays/booking/{hash}
// ============================================================================
$router->get('/api/stays/booking/([a-f0-9]{16})', function ($hash) use ($db) {

    header('Content-Type: application/json');

    try {

        $booking = $db->get('logs_bookings', ['hash', 'data'], [
            'hash' => $hash
        ]);

        if (!$booking || empty($booking['data'])) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'message' => 'Booking not found'
            ]);
            exit;
        }

        $bookingData = json_decode($booking['data'], true);

        if (!$bookingData) {
            throw new Exception('Invalid booking data');
        }

        // Resolve JWT token if passed
        if (!function_exists('MARKUP')) {
            require_once dirname(__DIR__, 4) . '/modules/helpers.php';
        }

        $allHeaders = function_exists('getallheaders') ? getallheaders() : [];
        $headersLower = [];
        foreach ($allHeaders as $k => $v) {
            $headersLower[strtolower($k)] = $v;
        }
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $hKey = strtolower(str_replace('_', '-', substr($k, 5)));
                $headersLower[$hKey] = $v;
            }
        }
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headersLower['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $authHeader = $headersLower['authorization'] ?? '';
        $token = '';
        if (!empty($authHeader)) {
            if (preg_match('/Bearer\s(\S+)/i', $authHeader, $matches)) {
                $token = $matches[1];
            } else {
                $token = trim($authHeader);
            }
        }
        if (empty($token)) {
            $token = $headersLower['token'] ?? $headersLower['jwt'] ?? $headersLower['x-access-token'] ?? '';
        }
        if (empty($token)) {
            $token = $_POST['token'] ?? $_POST['access_token'] ?? $_POST['jwt']
                  ?? $_GET['token'] ?? $_GET['access_token'] ?? $_GET['jwt']
                  ?? '';
        }

        // NOTE: we deliberately do NOT establish session identity here. This is a
        // read-only draft viewer; MARKUP() below resolves the Bearer token on its
        // own (to pick the viewer's markup tier) without us writing $_SESSION. The
        // previous code set $_SESSION['user_id']/['user_role'] from the token on a
        // GET — unnecessary, and it also honored EXPIRED tokens via a
        // decode($token,false) fallback (false = skip-expiry, not skip-signature).
        // Expired tokens must not authenticate; the fallback is removed.

        // Apply MARKUP to draft payload for response
        $actualAmt = floatval(
            $bookingData['actual_amount']
            ?? $bookingData['actual_price']
            ?? $bookingData['base_price']
            ?? $bookingData['price']
            ?? $bookingData['total_amount']
            ?? $bookingData['amount']
            ?? 0
        );
        $curr = $bookingData['currency'] ?? 'USD';

        if ($actualAmt > 0 && function_exists('MARKUP')) {
            $staysModule = $db->get('modules', '*', ['name' => 'hotels', 'type' => 'stays', 'status' => '1']);
            $marked = MARKUP($actualAmt, $staysModule ?: null, $db, $curr, $curr);
            if (!empty($marked['price']) && $marked['price'] > 0) {
                $bookingData['total_amount'] = round((float)$marked['price'], 2);
                $bookingData['actual_amount'] = round($actualAmt, 2);
                $bookingData['price'] = round((float)$marked['price'], 2);
                $bookingData['actual_price'] = round($actualAmt, 2);
                $bookingData['markup_amount'] = round((float)($marked['price'] - $actualAmt), 2);
            }
        }

        echo json_encode([
            'success' => true,
            'hash' => $hash,
            'booking_data' => $bookingData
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
// POST: SAVE BOOKING DRAFT
// POST /api/stays/booking/draft
// ============================================================================
$router->post('/api/stays/booking/draft', function () use ($db) {

    header('Content-Type: application/json');

    try {

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        if (!is_array($input)) {
            throw new Exception('Invalid booking data');
        }

        // SUPPLIER HIDING: the browser holds the supplier as an opaque TOKEN (search
        // results were masked). Decode every supplier token in the incoming booking
        // data back to the real name HERE — the single entry boundary — so all
        // downstream booking/issue logic (which branches on the real supplier name)
        // works unchanged. Non-token values (own-inventory 'hotels'/'stays', legacy)
        // pass through untouched.
        if (function_exists('decode_supplier_tokens_in_place')) {
            decode_supplier_tokens_in_place($input);
        }

        // Normalize 'id' to 'hotel_id'
        if (empty($input['hotel_id']) && !empty($input['id'])) {
            $input['hotel_id'] = $input['id'];
        }

        if (empty($input['hotel_id'])) {
            throw new Exception('Invalid booking data: hotel_id is required');
        }

        // --------------------------------------------------
        // RESOLVE LOGGED-IN USER / AGENT FROM JWT TOKEN
        // --------------------------------------------------
        if (!function_exists('MARKUP')) {
            require_once dirname(__DIR__, 4) . '/modules/helpers.php';
        }

        $allHeaders = function_exists('getallheaders') ? getallheaders() : [];
        $headersLower = [];
        foreach ($allHeaders as $k => $v) {
            $headersLower[strtolower($k)] = $v;
        }
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $hKey = strtolower(str_replace('_', '-', substr($k, 5)));
                $headersLower[$hKey] = $v;
            }
        }
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headersLower['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $authHeader = $headersLower['authorization'] ?? '';
        $token = '';
        if (!empty($authHeader)) {
            if (preg_match('/Bearer\s(\S+)/i', $authHeader, $matches)) {
                $token = $matches[1];
            } else {
                $token = trim($authHeader);
            }
        }

        if (empty($token)) {
            $token = $headersLower['token'] ?? $headersLower['jwt'] ?? $headersLower['x-access-token'] ?? '';
        }
        if (empty($token)) {
            $token = $_POST['token'] ?? $_POST['access_token'] ?? $_POST['jwt']
                  ?? $_GET['token'] ?? $_GET['access_token'] ?? $_GET['jwt']
                  ?? $input['token'] ?? $input['access_token'] ?? '';
        }

        if (!empty($token)) {
            try {
                $tokenData = JWT::verify($token);
                if (!$tokenData && method_exists('JWT', 'decode')) {
                    $tokenData = JWT::decode($token, false);
                }
                if ($tokenData && !empty($tokenData['user_id'])) {
                    $_SESSION['user_id'] = $tokenData['user_id'];
                    $_SESSION['user_role'] = $tokenData['role'] ?? null;
                }
            } catch (Exception $e) {
                // Silent fail
            }
        }

        // Apply MARKUP according to resolved user role / custom markup
        $actualAmt = floatval(
            $input['actual_amount']
            ?? $input['actual_price']
            ?? $input['base_price']
            ?? $input['price']
            ?? $input['total_amount']
            ?? $input['amount']
            ?? $input['subtotal']
            ?? 0
        );
        $curr = $input['currency'] ?? 'USD';

        if ($actualAmt > 0 && function_exists('MARKUP')) {
            $staysModule = $db->get('modules', '*', ['name' => 'hotels', 'type' => 'stays', 'status' => '1']);
            $marked = MARKUP($actualAmt, $staysModule ?: null, $db, $curr, $curr);
            if (!empty($marked['price']) && $marked['price'] > 0) {
                $input['total_amount'] = round((float)$marked['price'], 2);
                $input['actual_amount'] = round($actualAmt, 2);
                $input['price'] = round((float)$marked['price'], 2);
                $input['actual_price'] = round($actualAmt, 2);
                $input['markup_amount'] = round((float)($marked['price'] - $actualAmt), 2);
            }
        }

        // Generate secure hash (16 characters)
        $hash = bin2hex(random_bytes(8));
        if (strlen($hash) !== 16) {
            throw new Exception('Failed to generate valid booking hash');
        }

        // Save to database
        $result = $db->insert('logs_bookings', [
            'hash' => $hash,
            'data' => json_encode($input),
            'created_at' => date('Y-m-d H:i:s')
        ]);

        if (!$result) {
            throw new Exception('Failed to save booking data');
        }

        // ============================================================================
        // WEBHOOK: Booking Draft Created
        // ============================================================================
        triggerWebhook('stays/booking', 'stays.booking.draft_created', [
            'booking_hash' => $hash,
            'hotel_data' => $input['hotelData'] ?? [
                'name' => $input['hotel_name'] ?? '',
                'address' => $input['hotel_address'] ?? '',
                'stars' => $input['hotel_stars'] ?? 0
            ],
            'booking_details' => $input['bookingData'] ?? [
                'checkin' => $input['checkin'] ?? '',
                'checkout' => $input['checkout'] ?? '',
                'nights' => $input['nights'] ?? 1,
                'adults' => $input['adults'] ?? 2
            ],
            'user_data' => $input['userData'] ?? [],
            'total_amount' => $input['total_amount'] ?? 0,
            'timestamp' => date('Y-m-d H:i:s'),
            'user_id' => null
        ]);

        echo json_encode([
            'success' => true,
            'hash' => $hash,
            'message' => 'Booking draft saved successfully'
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
// POST: SUBMIT FINAL BOOKING
// POST /api/stays/booking/submit
// ============================================================================
$router->post('/api/stays/booking/submit', function () use ($db) {

    header('Content-Type: application/json');

    try {
        // --------------------------------------------------
        // OPTIONAL JWT AUTH (NOT REQUIRED)
        // --------------------------------------------------
        $userId = null;
        $userData = null;

        $allHeaders = function_exists('getallheaders') ? getallheaders() : [];
        $headersLower = [];
        foreach ($allHeaders as $k => $v) {
            $headersLower[strtolower($k)] = $v;
        }
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $hKey = strtolower(str_replace('_', '-', substr($k, 5)));
                $headersLower[$hKey] = $v;
            }
        }
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headersLower['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $authHeader = $headersLower['authorization'] ?? '';
        $token = '';
        if (!empty($authHeader)) {
            if (preg_match('/Bearer\s(\S+)/i', $authHeader, $matches)) {
                $token = $matches[1];
            } else {
                $token = trim($authHeader);
            }
        }

        if (empty($token)) {
            $token = $headersLower['token']
                  ?? $headersLower['jwt']
                  ?? $headersLower['x-access-token']
                  ?? '';
        }

        if (empty($token)) {
            $token = $_POST['token'] ?? $_POST['access_token'] ?? $_POST['jwt']
                  ?? $_GET['token'] ?? $_GET['access_token'] ?? $_GET['jwt']
                  ?? '';
        }

        if (!empty($token)) {
            try {
                // Verify signature AND expiry. Previously fell back to
                // JWT::decode($token,false) which skips the EXPIRY check (not the
                // signature) — i.e. it accepted expired-but-signed tokens. An
                // expired token must not authenticate; a failed verify falls
                // through to guest/email-based user resolution below.
                $tokenData = JWT::verify($token);
                if ($tokenData && !empty($tokenData['user_id'])) {
                    $userId = $tokenData['user_id'];
                    $whereClause = ['user_id' => (string)$userId];
                    if (is_numeric($userId)) {
                        $whereClause = [
                            'OR' => [
                                'user_id' => (string)$userId,
                                'id'      => (int)$userId
                            ]
                        ];
                    }
                    $userData = $db->get('users', '*', $whereClause);
                }
            } catch (Exception $e) {
                // Silent fail
            }
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        if (!$input || empty($input['booking_hash'])) {
            throw new Exception('Invalid booking submission');
        }

        $bookingHash = $input['booking_hash'];

        $guestDetails = $input['guest_details'] ?? [];
        if (!is_array($guestDetails)) {
            throw new Exception('Invalid guest_details payload');
        }

        // VALIDATE TERMS ACCEPTANCE
        if (empty($guestDetails['terms_accepted'])) {
            throw new Exception('Terms and conditions must be accepted');
        }

        $primaryGuest = $guestDetails['primary_guest'] ?? [];
        if (!is_array($primaryGuest)) {
            throw new Exception('Primary guest details are required');
        }

        // Sanitize inputs (XSS prevention)
        $firstName = htmlspecialchars(strip_tags(trim((string) ($primaryGuest['first_name'] ?? ''))), ENT_QUOTES, 'UTF-8');
        $lastName = htmlspecialchars(strip_tags(trim((string) ($primaryGuest['last_name'] ?? ''))), ENT_QUOTES, 'UTF-8');
        $email = filter_var(trim((string) ($primaryGuest['email'] ?? '')), FILTER_SANITIZE_EMAIL);
        $phone = preg_replace('/[^0-9+\-\s]/', '', (string) ($primaryGuest['phone'] ?? ''));
        $countryCode = trim((string) ($primaryGuest['country_code'] ?? ''));

        if ($firstName === '' || $lastName === '' || $email === '') {
            throw new Exception('Please fill in all required guest details');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Invalid email format');
        }

        $finalTotal = $input['final_total'] ?? 0;
        $displayTotal = $input['display_total'] ?? 0;
        $subtotal = $input['subtotal'] ?? 0;
        $taxAmount = $input['tax_amount'] ?? 0;
        $baseCurrency = $input['base_currency'] ?? 'USD';
        $displayCurrency = $input['display_currency'] ?? 'USD';

        // --------------------------------------------------
        // GET ORIGINAL BOOKING DATA FROM TEMP TABLE
        // --------------------------------------------------
        $booking = $db->get('logs_bookings', ['data'], ['hash' => $bookingHash]);
        if (!$booking || empty($booking['data'])) {
            throw new Exception('Booking not found');
        }

        $bookingData = json_decode($booking['data'], true);
        if (!is_array($bookingData)) {
            throw new Exception('Invalid booking draft data');
        }

        // --------------------------------------------------
        // GET PRICES FROM BOOKING DATA & APPLY USER MARKUP
        // --------------------------------------------------
        $actualPrice = floatval(
            $bookingData['actual_amount']
            ?? $bookingData['actual_price']
            ?? $bookingData['base_price']
            ?? $bookingData['price']
            ?? $bookingData['total_amount']
            ?? $bookingData['amount']
            ?? 0
        );
        $markupPrice = floatval(
            $bookingData['total_amount']
            ?? $bookingData['price']
            ?? $bookingData['amount']
            ?? $actualPrice
        );
        $currency = $bookingData['currency'] ?? 'USD';

        // PRICE INTEGRITY (own-inventory): recompute the NET server-side from
        // stays_rooms.room_options + the per-night calendar — never trust the client
        // draft's actual_amount. (Matches the web path fix; integration suppliers keep
        // their own CheckRate net.) A failed recompute REFUSES rather than falling back.
        $apiSupplierLc = strtolower(trim((string) ($bookingData['supplier'] ?? 'hotels')));
        if (in_array($apiSupplierLc, ['stays', 'hotels'], true)) {
            // MODERATION GATE (parity with web submit): own-inventory public bookings
            // only against a LIVE, ADMIN-APPROVED property. Blocks a hand-crafted POST
            // from pricing/holding a draft/queried/rejected listing. Owner/front-desk
            // walk-in uses the separate direct_booking path and is unaffected.
            $gateHotelId = (int) ($input['hotel_id'] ?? ($bookingData['hotel_id'] ?? 0));
            if ($gateHotelId > 0 && !$db->get('stays', ['id'], ['id' => $gateHotelId, 'status' => '1', 'listing_status' => 'approved'])) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'This property is not available for booking right now. Please search again.']);
                exit;
            }
            if (!function_exists('stays_recompute_net')) {
                $invLib = dirname(__DIR__, 3) . '/lib/stays_inventory.php';
                if (is_file($invLib)) { require_once $invLib; }
            }
            if (function_exists('stays_recompute_net')) {
                $selForNet = $bookingData['selected_rooms'] ?? ($input['selected_rooms'] ?? []);
                $hotelIdForNet = (int) ($input['hotel_id'] ?? ($bookingData['hotel_id'] ?? 0));
                $ciForNet = (string) ($bookingData['checkin'] ?? '');
                $coForNet = (string) ($bookingData['checkout'] ?? '');
                if ($hotelIdForNet > 0 && is_array($selForNet) && !empty($selForNet) && $ciForNet !== '' && $coForNet !== '') {
                    // $currency is the draft's base currency; convert the net into it
                    // (room_options.price is in the hotel's own currency).
                    $netRes = stays_recompute_net($db, $hotelIdForNet, $selForNet, $ciForNet, $coForNet, (string) $currency);
                    if (empty($netRes['ok'])) {
                        http_response_code(409);
                        echo json_encode(['success' => false, 'message' => $netRes['message'] ?? 'This room is no longer available at the displayed price. Please search again.']);
                        exit;
                    }
                    $actualPrice = (float) $netRes['net'];
                    $bookingData['actual_amount'] = $actualPrice;

                    // MODULE 06: enforce booking RESTRICTIONS (min/max stay, CTA/CTD,
                    // advance window) server-side — the web submit does this but the mobile
                    // API never did (audit #12), so app clients could book dates the owner
                    // explicitly closed. Check EVERY selected room (audit #13 parity), not
                    // just the first. Load the self-contained rates lib idempotently.
                    if (!function_exists('rate_restrictions_check')) {
                        $ratesLib = dirname(__DIR__, 3) . '/lib/supplier_rates.php';
                        if (is_file($ratesLib)) { require_once $ratesLib; }
                    }
                    if (function_exists('rate_restrictions_check')) {
                        $losN = max(1, (int) ((strtotime($coForNet) - strtotime($ciForNet)) / 86400));
                        $leadN = max(0, (int) floor((strtotime($ciForNet) - strtotime(date('Y-m-d'))) / 86400));
                        foreach ($selForNet as $sel) {
                            $rc = rate_restrictions_check($db, $hotelIdForNet, [
                                'checkin' => $ciForNet, 'checkout' => $coForNet, 'los' => $losN, 'lead_days' => $leadN,
                                'room_id' => (int) ($sel['room_id'] ?? 0),
                                'option_id' => (int) ($sel['option']['option_id'] ?? ($sel['option_id'] ?? 0)),
                            ]);
                            if (empty($rc['ok'])) {
                                http_response_code(409);
                                echo json_encode(['success' => false, 'message' => $rc['message'] ?? 'These dates cannot be booked under the property\'s rules.']);
                                exit;
                            }
                        }
                    }
                } else {
                    http_response_code(409);
                    echo json_encode(['success' => false, 'message' => 'Could not verify room pricing. Please search again.']);
                    exit;
                }
            }
        }

        // Set session user context for MARKUP() calculation
        if ($userId) {
            $_SESSION['user_id'] = $userId;
            if (!empty($userData['role'])) {
                $_SESSION['user_role'] = $userData['role'];
            }
        }

        if (!function_exists('MARKUP')) {
            require_once dirname(__DIR__, 4) . '/modules/helpers.php';
        }

        // Enforce user/role-based MARKUP on actual base cost. OWN-INVENTORY routes
        // through the per-property own-inventory markup rule (NULL = platform default,
        // 0 = waived, N = custom) for parity with the marketplace + white-label surfaces
        // (Report 12.1 #1); third-party integration stays keep the platform MARKUP().
        if ($actualPrice > 0 && function_exists('MARKUP')) {
            $__apiSupplier = $bookingData['supplier'] ?? 'hotels';
            $__apiHotelId  = (int) ($input['hotel_id'] ?? ($bookingData['hotel_id'] ?? 0));
            $staysModule = $db->get('modules', '*', ['name' => 'hotels', 'type' => 'stays', 'status' => '1']);
            if (function_exists('stays_is_own_inventory_supplier') && stays_is_own_inventory_supplier($__apiSupplier)
                && function_exists('stays_own_markup_apply') && $__apiHotelId > 0) {
                $markupPrice = stays_own_markup_apply($db, $__apiHotelId, (float)$actualPrice, $staysModule ?: null, (string)$currency);
            } else {
                $markedInfo = MARKUP($actualPrice, $staysModule ?: null, $db, $currency, $currency);
                if (!empty($markedInfo['price']) && $markedInfo['price'] > 0) {
                    $markupPrice = round((float)$markedInfo['price'], 2);
                }
            }
        }

        // PRICE INTEGRITY: the room price (subtotal) is ALWAYS the server-computed
        // marked-up price — never the client-supplied `subtotal`. A client could
        // otherwise post a smaller/zero subtotal and shrink the tax base + total.
        // The client value is ignored for pricing (it is only an echo for display).
        $subtotal = $markupPrice;

        // GENERATE 8-CHARACTER UUID FOR INVOICE
        $invoiceId = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));

        // GET NATIONALITY FULL NAME FROM COUNTRIES TABLE
        $nationalityData = $db->get('countries', 'nicename', ['iso' => $bookingData['nationality'] ?? '']);
        $nationalityName = $nationalityData ?? ($bookingData['nationality'] ?? '');

        // --------------------------------------------------
        // COUNT ADULTS AND CHILDREN FROM BOOKING DATA
        // --------------------------------------------------
        $totalAdults = 0;
        $totalChildren = 0;
        $childAges = [];
        foreach (($bookingData['rooms_data'] ?? []) as $room) {
            $totalAdults += $room['adults'] ?? 0;
            $totalChildren += $room['children'] ?? 0;
            if (!empty($room['childAges'])) {
                $childAges = array_merge($childAges, $room['childAges']);
            }
        }

        // --------------------------------------------------
        // CALCULATE TAX DETAILS
        // --------------------------------------------------
        $supplierName = $bookingData['supplier'] ?? 'hotels';
        // SELF-MANAGED TAX for OWN-INVENTORY stays (parity with the web booking path):
        // use the SUPPLIER's own tax profile (per-property → org default → none=0%),
        // honouring inclusive|exclusive — not the single admin modules.tax. Third-party/
        // integration stays keep calculateTax(). $taxTypeForRow is ALWAYS set (every
        // branch) so the booking INSERT (tax_type => $taxTypeForRow) can't hit an
        // undefined variable.
        $taxIsInclusive = false;
        $taxTypeForRow = 'exclusive';
        $__ownStay = in_array(strtolower(trim((string) $supplierName)), ['stays', 'hotels'], true);
        $__taxHotelId = (int) ($input['hotel_id'] ?? ($bookingData['hotel_id'] ?? 0));
        if ($__ownStay && $__taxHotelId > 0 && function_exists('supplier_tax_resolve')
            && function_exists('supplier_property_org')) {
            $__taxOrg = (int) supplier_property_org($db, $__taxHotelId);
            if ($__taxOrg > 0) {
                $tr = supplier_tax_resolve($db, $__taxOrg, $__taxHotelId, (float) $subtotal, 0, '');
                $calculatedTaxAmount = round((float) $tr['tax'], 2);
                $taxIsInclusive = ((string) $tr['mode'] === 'inclusive');
                $taxTypeForRow = $taxIsInclusive ? 'inclusive' : 'exclusive';
            } else {
                $taxInfo = calculateTax($subtotal, $supplierName, $db);
                $calculatedTaxAmount = $taxInfo['tax_amount'] ?? 0;
                $taxTypeForRow = (string) ($taxInfo['tax_type'] ?? 'exclusive');
            }
        } else {
            $taxInfo = calculateTax($subtotal, $supplierName, $db);
            $calculatedTaxAmount = $taxInfo['tax_amount'] ?? 0;
            $taxTypeForRow = (string) ($taxInfo['tax_type'] ?? 'exclusive');
        }

        // PRICE INTEGRITY: tax is ALWAYS the server-computed amount on the server
        // subtotal — never the client-supplied `tax_amount`. Previously a client
        // could post tax_amount=0 (or any value) and have it flow straight into the
        // charged total (`$finalTotalWithTax` below) and stored `bookings.tax`,
        // paying little or no tax. The client value is discarded for pricing.
        $taxAmount = $calculatedTaxAmount;

        // CALCULATE COMMISSION (MARKUP MINUS ACTUAL PRICE)
        $commission = round($markupPrice - $actualPrice, 2);

        // CALCULATE FINAL TOTAL WITH TAX. INCLUSIVE: the markup already contains the tax
        // → total = markup (the tax is the extracted portion, never added on top, or we'd
        // double-charge). EXCLUSIVE: markup + tax.
        $finalTotalWithTax = !empty($taxIsInclusive)
            ? round($markupPrice, 2)
            : round($markupPrice + $taxAmount, 2);

        // --------------------------------------------------
        // PRICES ARE ALREADY IN BASE CURRENCY (FROM DRAFT)
        // --------------------------------------------------
        $actualPriceBase = round($actualPrice, 2);
        $markupPriceBase = round($markupPrice, 2);
        $taxAmountBase = round($taxAmount, 2);
        $commissionBase = $commission;
        $finalTotalWithTaxBase = $finalTotalWithTax;

        // --------------------------------------------------
        // PROMO CODE HANDLING — recompute the discount SERVER-SIDE (never trust
        // the client's promo_discount). Enforces module/targeting/usage/per-user.
        // --------------------------------------------------
        $promoCodeStr = trim($input['promo_code'] ?? '');
        $promoDiscount = 0.0;
        $promoCodeJson = null;
        $promoData = null;
        if ($promoCodeStr !== '' && function_exists('promoResolveForBooking')) {
            $pr = promoResolveForBooking($db, $promoCodeStr, (float) $finalTotalWithTaxBase, 'stays', (string) $baseCurrency, [
                'item_id'    => (int) ($input['hotel_id'] ?? 0),
                'user_id'    => $userId ?? ($_SESSION['user_id'] ?? null),
                'user_email' => $email ?? null,
            ]);
            $promoDiscount = (float) $pr['discount'];
            $promoData     = $pr['promo'];
            $promoCodeJson = $pr['json'];
        }

        // APPLY PROMO DISCOUNT TO FINAL TOTAL
        if ($promoDiscount > 0 && $promoData) {
            $finalTotalWithTaxBase = round($finalTotalWithTaxBase - $promoDiscount, 2);
        }

        $baseCurrency = resolveBaseCurrency($db, $bookingData['currency'] ?? null, $baseCurrency);
        $displayCurrency = requireAppDisplayCurrency($db, $input);
        $conversionRate = getCurrencyConversionRate($db, $baseCurrency, $displayCurrency);
        $displayFinalTotal = convertCurrencyAmount($db, $finalTotalWithTaxBase, $baseCurrency, $displayCurrency);
        $bookingData['base_currency'] = $baseCurrency;
        $bookingData['display_currency'] = $displayCurrency;
        $bookingData['conversion_rate'] = $conversionRate;
        $bookingData['final_total_display'] = $displayFinalTotal;
        $bookingData['subtotal_display'] = convertCurrencyAmount($db, $markupPriceBase, $baseCurrency, $displayCurrency);
        $bookingData['tax_amount_display'] = convertCurrencyAmount($db, $taxAmountBase, $baseCurrency, $displayCurrency);

        // --------------------------------------------------
        // PREPARE TRAVELLERS
        // --------------------------------------------------
        $travellersData = [
            'primary_guest' => [
                'title' => trim((string) ($primaryGuest['title'] ?? '')),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'phone' => $phone,
                'country_code' => getPhoneCode($countryCode, $db)
            ],
            'travelers' => $guestDetails['travelers'] ?? [],
            'booking_for_someone_else' => $guestDetails['booking_for_someone_else'] ?? false
        ];

        // --------------------------------------------------
        // USER RESOLUTION
        // --------------------------------------------------
        if ($userId) {
            $userData = $db->get('users', '*', ['user_id' => $userId]);
        } else {
            $existingUser = $db->get('users', '*', ['email' => $email]);
            if ($existingUser) {
                $userId = $existingUser['user_id'];
                $userData = $existingUser;
            } else {
                $newUserId = 'USR' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
                $generatedPassword = bin2hex(random_bytes(4));
                $created = $db->insert('users', [
                    'user_id' => $newUserId,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => $email,
                    'password' => password_hash($generatedPassword, PASSWORD_DEFAULT),
                    'phone' => $phone,
                    'phone_country_code' => getPhoneCode($countryCode, $db),
                    'status' => 'active',
                    'role' => 'user',
                    'created_at' => date('Y-m-d H:i:s'),
                    'email_verified' => 0
                ]);
                if ($created) {
                    $userId = $newUserId;
                    $userData = $db->get('users', '*', ['user_id' => $newUserId]);
                }
            }
        }


        // --------------------------------------------------
        // REAL AVAILABILITY HOLD (manual stays only) — no-oversell spine (inc 6)
        // --------------------------------------------------
        // Only our OWN-INVENTORY stays (module 'stays'/'hotels') participate;
        // integration suppliers (hotelbeds/ratehawk/…) manage their own stock, so
        // we never hold against them. The hold is placed per (room_id, stable
        // option_id) across [checkin, checkout). A FAILED hold REJECTS the booking
        // (we cannot oversell own inventory).
        //
        // SOURCE OF ROOM IDENTIFIERS: the authoritative selection is `selected_rooms`
        // (each entry has room_id, quantity, and option.option_id — the STABLE id the
        // rooms API now emits and the calendar/inventory key on). `rooms_data` holds
        // only the occupancy config (adults/children) and carries NO identifiers, so
        // reading it meant NO hold was ever placed on the live own-inventory path —
        // the no-oversell spine was effectively dormant. We now read selected_rooms,
        // and fall back to rooms_data only for a legacy payload that happens to carry
        // ids. If NO identifiers are found at all we log and proceed (so a legacy or
        // malformed client still books) — that single remaining gap is logged loudly.
        $staysHoldIds = [];
        $staysModule = strtolower((string) ($bookingData['supplier'] ?? 'stays'));
        $isManualStay = in_array($staysModule, ['stays', 'hotels'], true);
        if ($isManualStay && function_exists('stays_hold_create')) {
            $hotelId  = (int) ($input['hotel_id'] ?? ($bookingData['hotel_id'] ?? 0));
            $checkin  = (string) ($bookingData['checkin'] ?? '');
            $checkout = (string) ($bookingData['checkout'] ?? '');

            // Normalise the room list into {room_id, option_id, qty} triples from
            // selected_rooms first, then rooms_data as a legacy fallback.
            $holdTriples = [];
            $selectedRooms = $bookingData['selected_rooms'] ?? ($input['selected_rooms'] ?? []);
            if (is_array($selectedRooms)) {
                foreach ($selectedRooms as $sr) {
                    $roomId = (int) ($sr['room_id'] ?? 0);
                    // Stable option_id rides inside the option object (API-emitted);
                    // accept a top-level option_id too for forward-compat.
                    $optionId = (int) ($sr['option']['option_id'] ?? ($sr['option_id'] ?? 0));
                    $qty = max(1, (int) ($sr['quantity'] ?? ($sr['qty'] ?? ($sr['rooms'] ?? 1))));
                    if ($roomId > 0 && $optionId > 0) {
                        $holdTriples[] = ['room_id' => $roomId, 'option_id' => $optionId, 'qty' => $qty];
                    }
                }
            }
            if (empty($holdTriples) && is_array($bookingData['rooms_data'] ?? null)) {
                foreach ($bookingData['rooms_data'] as $rd) {
                    $roomId   = (int) ($rd['room_id'] ?? 0);
                    $optionId = (int) ($rd['option_id'] ?? 0);
                    $qty      = max(1, (int) ($rd['qty'] ?? ($rd['rooms'] ?? 1)));
                    if ($roomId > 0 && $optionId > 0) {
                        $holdTriples[] = ['room_id' => $roomId, 'option_id' => $optionId, 'qty' => $qty];
                    }
                }
            }

            if ($hotelId > 0 && $checkin !== '' && $checkout !== '' && !empty($holdTriples)) {
                foreach ($holdTriples as $t) {
                    $hold = stays_hold_create($db, $hotelId, $t['room_id'], $t['option_id'], $checkin, $checkout, $t['qty'], $invoiceId);
                    if (empty($hold['ok'])) {
                        // Release any holds already placed for this booking, then fail.
                        foreach ($staysHoldIds as $hid) { stays_hold_release($db, $hid); }
                        http_response_code(409);
                        echo json_encode([
                            'success' => false,
                            'message' => $hold['message'] ?? 'Sorry, those dates are no longer available.',
                        ]);
                        exit;
                    }
                    $staysHoldIds[] = (int) $hold['hold_id'];
                }
            } else {
                // OWN inventory with no resolvable room_id/option_id → REFUSE rather than
                // book unprotected (parity with the web path; prevents silent oversell).
                // Integration suppliers never reach here ($isManualStay gate above).
                error_log('stays booking: own-inventory stay without resolvable room_id/option_id (invoice ' . $invoiceId . ', hotel ' . $hotelId . ') — REFUSING to book without a hold.');
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'message' => 'We could not confirm room availability for this selection. Please search again and reselect your room.',
                ]);
                exit;
            }
        }

        // --------------------------------------------------
        // INSERT INTO BOOKINGS TABLE
        // --------------------------------------------------
        $db->insert('bookings', [
            'invoice_id' => $invoiceId,
            'language' => getCurrentLanguage(),
            'booking_date' => date('Y-m-d H:i:s'),
            'booking_status' => 'pending',
            'price_original' => $actualPriceBase,
            'price_markup' => $finalTotalWithTaxBase,
            'agent_earning' => 0,
            'tax' => $taxAmountBase,
            'tax_type' => $taxTypeForRow,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'address' => '',
            'phone_country_code' => getPhoneCode($countryCode, $db),
            'phone' => $phone,
            'country' => $countryCode,
            'adults' => $totalAdults,
            'infants' => 0,
            'childs' => $totalChildren,
            'child_ages' => json_encode($childAges),
            'currency_markup' => $baseCurrency,
            'cancellation_request' => 0,
            'cancellation_status' => 0,
            'booking_data' => json_encode($bookingData),
            'payment_status' => 'unpaid',
            'transaction_id' => null,
            'user_id' => $userId,
            'user_data' => $userData ? json_encode($userData) : null,
            'travellers' => json_encode($travellersData),
            'nationality' => $nationalityName,
            'payment_gateway' => $guestDetails['selected_payment'] ?? '',
            'module_type' => 'stays',
            'pnr' => null,
            'booking_response' => null,
            'error_response' => null,
            'commission' => $commissionBase,
            'module' => $bookingData['supplier'] ?? 'stays',
            'special_requests' => $guestDetails['special_requests'] ?? null,
            'promo_codes' => $promoCodeJson
        ]);

        $bookingResult = $db->id();

        if (!$bookingResult) {
            throw new Exception('Failed to save booking');
        }

        // AGENT API — wallet settlement (no-op unless agent-API request).
        agent_api_settle_booking($db, 'stays', $bookingResult, $invoiceId, (float) $finalTotalWithTaxBase);

        // Record promo code usage (idempotent per invoice; bumps used_count +
        // writes the per-user ledger row that enforces per_user_limit).
        if (!empty($promoCodeStr) && $promoDiscount > 0 && $promoData && function_exists('recordPromoUsage')) {
            recordPromoUsage($db, $promoData, (string) $invoiceId, $userId ?? null, $email ?? null, (float) $promoDiscount, 'stays', (string) $baseCurrency);
        }

        // DELETE TEMPORARY BOOKING DATA
        $db->delete('logs_bookings', ['hash' => $bookingHash]);

        // ============================================================================
        // WEBHOOK: Booking Confirmed
        // ============================================================================
        triggerWebhook('stays/booking', 'stays.booking.confirmed', [
            'booking_id' => $bookingResult,
            'invoice_id' => $invoiceId,
            'user_id' => $userId,
            'hotel_data' => [
                'name' => $bookingData['hotel_name'] ?? '',
                'address' => $bookingData['address'] ?? ($bookingData['hotel_address'] ?? ''),
                'city' => $bookingData['city'] ?? '',
                'country' => $bookingData['country'] ?? '',
                'stars' => $bookingData['stars'] ?? ($bookingData['hotel_stars'] ?? 3),
                'images' => $bookingData['images'] ?? ($bookingData['hotel_images'] ?? [])
            ],
            'booking_details' => [
                'checkin' => $bookingData['checkin'] ?? '',
                'checkout' => $bookingData['checkout'] ?? '',
                'nights' => $bookingData['nights'] ?? 1,
                'rooms' => $bookingData['rooms_count'] ?? 1,
                'adults' => $totalAdults,
                'children' => $totalChildren,
                'room_type' => $bookingData['room_type'] ?? 'Standard Room',
                'board_type' => $bookingData['board_type'] ?? 'Room Only'
            ],
            'pricing' => [
                'subtotal' => $subtotal,
                'markup' => 0,
                'tax' => $taxAmount,
                'commission' => $commission,
                'final_total' => $finalTotal,
                'currency' => $baseCurrency
            ],
            'customer_data' => [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'phone' => $phone,
                'country' => $countryCode
            ],
            'payment' => [
                'gateway' => $guestDetails['selected_payment'] ?? '',
                'status' => 'unpaid'
            ],
            'module' => 'stays',
            'supplier' => $bookingData['supplier'] ?? 'stays',
            'timestamp' => date('Y-m-d H:i:s'),
            'invoice_url' => root . 'invoice/stays/' . $invoiceId
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'Booking confirmed successfully',
            'booking_id' => $invoiceId,
            'amount' => $displayFinalTotal,
            'amount_base' => $finalTotalWithTaxBase,
            'currency' => $displayCurrency,
            'base_currency' => $baseCurrency,
            'display_currency' => $displayCurrency,
            'conversion_rate' => $conversionRate,
            'redirect_url' => root . 'invoice/stays/' . $invoiceId . '?currency=' . urlencode($displayCurrency)
        ]);

    } catch (Exception $e) {

        // RELEASE ANY INVENTORY HOLDS placed for this booking (audit #1). If the bookings
        // INSERT (or anything after the holds were placed) threw, the holds would otherwise
        // survive as state='held' and phantom-block those room-nights across web/GIA/every
        // API client until their ~60-min TTL expires — a sold-out with no booking behind it.
        // Release by the specific hold ids we captured (id-release only frees 'held' rows,
        // so it can never free a legitimately consumed/paid seat from another flow). The
        // booking failed → no payment was taken → these holds are unconfirmed. Idempotent
        // and best-effort: never let cleanup mask the original error.
        if (!empty($staysHoldIds) && function_exists('stays_hold_release')) {
            foreach ($staysHoldIds as $hid) {
                try { stays_hold_release($db, (int) $hid); } catch (\Throwable $ignore) {}
            }
        }

        // ============================================================================
        // WEBHOOK: Booking Failed
        // ============================================================================
        triggerWebhook('stays/booking', 'stays.booking.failed', [
            'booking_hash' => $bookingHash ?? null,
            'error_message' => $e->getMessage(),
            'error_code' => $e->getCode(),
            'user_data' => $guestDetails ?? [],
            'booking_details' => $bookingData ?? [],
            'timestamp' => date('Y-m-d H:i:s'),
            'failure_stage' => 'booking_submission'
        ]);

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
    }

    exit;
});


// ============================================================================
// GET: Download invoice PDF
// GET /api/Stays/booking/download-invoice/{invoiceId}
// ============================================================================

$router->get('/api/stays/booking/download-invoice/([A-Z0-9]{8})', function ($invoiceId) use ($SECURE, $db) {

    try {

        // --------------------------------------------------
        // CHECK BOOKING EXISTS
        // --------------------------------------------------
        $booking = $db->get('bookings', '*', [
            'invoice_id' => $invoiceId
        ]);

        if (!$booking) {
            http_response_code(404);
            die('Booking not found');
        }

        // IDOR GUARD: the PDF contains customer PII + pricing. Restrict to
        // admin / owner / creating session / valid payment token. enforceInvoiceAccess()
        // exits on denial. FAIL-CLOSED: if the guard helper is somehow not loaded we
        // must NOT serve the PDF (the old function_exists wrapper silently skipped
        // the check — fail-open — when the helper was absent).
        if (!function_exists('enforceInvoiceAccess')) {
            http_response_code(500);
            die('Access control unavailable');
        }
        enforceInvoiceAccess($db, $booking);

        // --------------------------------------------------
        // GENERATE / REFRESH PDF
        // --------------------------------------------------
        $pdfPath = GENERATE_BOOKING_PDF($invoiceId);

        if ($pdfPath && file_exists($pdfPath)) {

            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="invoice_' . $invoiceId . '.pdf"');
            header('Content-Length: ' . filesize($pdfPath));
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');

            readfile($pdfPath);
            exit;
        }

        throw new Exception('Failed to generate or find invoice PDF');

    } catch (Exception $e) {
        http_response_code(500);
        die('Error downloading invoice');
    }
});


/*
|--------------------------------------------------------------------------
| RESEND INVOICE
| POST /api/stays/invoice/resend
|--------------------------------------------------------------------------
*/
$router->post('/api/stays/invoice/resend', function () use ($db) {

    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);
        $invoiceId = $input['invoice_id'] ?? '';

        if (!$invoiceId) {
            throw new Exception('Invoice ID required');
        }

        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
        if (!$booking) {
            throw new Exception('Booking not found');
        }

        // SECURITY: resend is owner/admin only. Sends to the booking's own email.
        // enforceInvoiceAccess() emits 403 JSON + exit for a non-owner on an /api/
        // route. FAIL-CLOSED: deny if the guard helper is unavailable (the old
        // function_exists wrapper skipped the check entirely when it was absent).
        if (!function_exists('enforceInvoiceAccess')) {
            throw new Exception('Access control unavailable');
        }
        enforceInvoiceAccess($db, $booking);

        $pdfPath = GENERATE_BOOKING_PDF($invoiceId, 'ticket');

        NOTIFY::resend('stays', [
            'email' => $booking['email'],
            'phone' => $booking['phone'],
            'first_name' => $booking['first_name'],
            'last_name' => $booking['last_name'],
            'country_code' => $booking['phone_country_code']
        ], [
            'invoice_id' => $invoiceId,
            'amount' => $booking['price_markup'],
            'currency' => $booking['currency_markup'],
            'payment_status' => $booking['payment_status']
        ], $pdfPath);

        echo json_encode(['success' => true, 'message' => 'Invoice resent']);

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
});


/*
|--------------------------------------------------------------------------
| REQUEST CANCELLATION
| POST /api/stays/booking/cancel
|--------------------------------------------------------------------------
*/
$router->post('/api/stays/booking/cancel', function () use ($db) {

    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);
        $invoiceId = $input['invoice_id'] ?? '';

        if (!$invoiceId) {
            throw new Exception('Invoice ID required');
        }

        $booking = $db->get('bookings', '*', [
            'invoice_id' => $invoiceId,
            'module_type' => 'stays'
        ]);

        if (!$booking) {
            throw new Exception('Booking not found');
        }

        // OWNERSHIP GUARD (IDOR): only the invoice owner / creating session /
        // admin may flag a booking for cancellation. Anyone who knew an invoice id
        // could otherwise flag another customer's booking and trigger a cancellation
        // notification to them. enforceInvoiceAccess() auto-responds 403 JSON on an
        // /api/ route and exits for a non-owner. FAIL-CLOSED: deny if the guard
        // helper is unavailable (the old function_exists wrapper skipped it).
        if (!function_exists('enforceInvoiceAccess')) {
            throw new Exception('Access control unavailable');
        }
        enforceInvoiceAccess($db, $booking);

        $db->update('bookings', ['cancellation_request' => 1], [
            'invoice_id' => $invoiceId
        ]);

        NOTIFY::cancellation('stays', [
            'email' => $booking['email'] ?? '',
            'phone' => $booking['phone'] ?? '',
            'first_name' => $booking['first_name'] ?? '',
            'last_name' => $booking['last_name'] ?? '',
            'country_code' => $booking['phone_country_code'] ?? ''
        ], [
            'invoice_id' => $invoiceId,
            'amount' => $booking['price_markup'] ?? 0,
            'currency' => $booking['currency_markup'] ?? 'USD',
            'payment_status' => $booking['payment_status'] ?? 'unpaid'
        ]);

        echo json_encode(['success' => true, 'message' => 'Cancellation requested']);

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
});
