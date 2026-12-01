<?php
// ============================================================================
// FILE: app/routes/visa/bookingRoutes.php
// VISA BOOKING ROUTES - API endpoints for booking submission
// ============================================================================
@$SECURE or die('Access Denied!');

// ============================================================================
// POST: Save booking draft
// POST /api/visa/booking/save-draft
// ============================================================================
$router->post('/api/visa/booking/save-draft', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || empty($input['from_country'])) {
            throw new Exception('Invalid booking data');
        }

        // customer-flow audit #16: this draft-write was fully open (no CSRF, and on
        // a default install with empty settings.api_key verifyApiKey permits all),
        // so anyone could POST arbitrary JSON into logs_bookings and bloat the table.
        // Require the same-origin CSRF token the site JS already attaches to every
        // fetch; a cross-site / scripted writer can't supply it. (Draft content is
        // still re-validated + re-priced at /submit, so this is a bloat/DoS guard.)
        $csrfToken = $input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!CSRF::validateToken($csrfToken)) {
            throw new Exception('Invalid security token. Please refresh and try again.');
        }

        // Generate secure hash (16 characters)
        $hash = bin2hex(random_bytes(8));

        // Save to database
        $result = $db->insert('logs_bookings', [
            'hash' => $hash,
            'data' => json_encode($input),
            'created_at' => date('Y-m-d H:i:s')
        ]);

        if ($result) {
            // Bind this draft to the creating session so the passport-OCR endpoint
            // (/visa/passport/extract) can confirm the caller owns the hash it scans
            // against — a stranger with a leaked hash must not be able to burn our
            // AI quota / probe it. Tracked here; the scan route checks it.
            $_SESSION['visa_booking_hash'] = $hash;

            echo json_encode([
                'success' => true,
                'hash' => $hash,
                'redirect_url' => root . 'visa/booking/' . $hash
            ]);
        } else {
            throw new Exception('Failed to save booking draft');
        }

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage(),
            'supplier_error' => [
                'supplier' => 'visa',
                'message' => $e->getMessage()
            ],
            'raw_response' => null
        ]);
    }
    exit;
});

// ============================================================================
// POST: Submit final visa booking
// POST /api/visa/booking/submit
// ============================================================================
$router->post('/api/visa/booking/submit', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || empty($input['booking_hash'])) {
            throw new Exception('Invalid booking data');
        }

        // VALIDATE CSRF TOKEN
        $csrfToken = $input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!CSRF::validateToken($csrfToken)) {
            throw new Exception('Invalid security token. Please refresh and try again.');
        }

        $bookingHash = $input['booking_hash'];
        $guestDetails = $input['guest_details'] ?? [];
        $travelers = $input['travelers'] ?? [];
        $finalTotal = $input['final_total'] ?? 0;
        $subtotal = $input['subtotal'] ?? 0;
        $taxAmount = $input['tax_amount'] ?? 0;
        $currency = $input['currency'] ?? 'USD';
        $specialRequests = $input['special_requests'] ?? '';

        // VALIDATE TERMS ACCEPTANCE
        if (empty($guestDetails['terms_accepted'])) {
            throw new Exception('Please accept the terms and conditions');
        }

        // customer-flow audit #17: guard primary_guest BEFORE the draft is consumed
        // below. Reading $guestDetails['primary_guest'] unchecked (line ~112) then
        // dereferencing ['email']/['first_name'] either 400'd AFTER the draft was
        // atomically deleted (burning the hash so the user had to restart) or
        // inserted a junk booking with null name/email. Validate up front; the
        // site's own JS always sends it, so this only rejects tampered/partial posts.
        if (empty($guestDetails['primary_guest']) || !is_array($guestDetails['primary_guest'])) {
            throw new Exception('Primary applicant details are required.');
        }

        // customer-flow audit #9: enforce admin-required documents SERVER-SIDE. The
        // requirement was enforced only in the Alpine JS; this web submit endpoint
        // (/api/visa/booking/submit) never checked it, despite a booking.php comment
        // claiming a server mirror (the real check guards the DIFFERENT 's' mobile
        // path /api/visas/). A curl / JS-disabled / tampered client could create a
        // visa booking with no mandatory passport/national-ID, leaving visa staff
        // without files they must have. Mirror the mobile check here, BEFORE the
        // draft is consumed so a non-compliant post doesn't burn the hash.
        $__visaDocReq = $db->get('settings', ['visa_passport_required', 'visa_national_id_required'], ['id' => 1]);
        $__reqPassport = (($__visaDocReq['visa_passport_required'] ?? '0') === '1');
        $__reqNatId    = (($__visaDocReq['visa_national_id_required'] ?? '0') === '1');
        if ($__reqPassport || $__reqNatId) {
            foreach (($travelers ?: []) as $__i => $__t) {
                $__n = (int) $__i + 1;
                if ($__reqPassport && empty($__t['passport_copy'])) {
                    throw new Exception("Passport copy is required for traveler $__n");
                }
                if ($__reqNatId && (empty($__t['national_id_front_copy']) || empty($__t['national_id_back_copy']))) {
                    throw new Exception("National ID (front and back) is required for traveler $__n");
                }
            }
        }

        // GET ORIGINAL BOOKING DATA FROM TEMP TABLE
        $booking = $db->get('logs_bookings', ['data'], ['hash' => $bookingHash]);
        if (!$booking) {
            throw new Exception('Booking session expired. Please start again.');
        }
        $bookingData = json_decode($booking['data'], true);

        // DOUBLE-CREATE GUARD (audit #52): consume the draft ATOMICALLY up front. The
        // draft was only deleted at the end (line ~366), so two concurrent submits of the
        // same hash both passed the read above and each created a booking (and each
        // recorded promo usage). Delete-then-check-rowCount makes exactly one request the
        // owner; a racing duplicate deletes 0 rows and is rejected. (Mirrors umrah.)
        $claimDraft = $db->delete('logs_bookings', ['hash' => $bookingHash]);
        if (!$claimDraft || $claimDraft->rowCount() < 1) {
            throw new Exception('This booking is already being processed.');
        }

        // GENERATE 8-CHARACTER INVOICE ID
        $invoiceId = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));

        // EXTRACT PRIMARY GUEST DETAILS
        $primaryGuest = $guestDetails['primary_guest'];
        
        // ==========================================================
        // VISA PRICING & INSERTION LOGIC (FIXED DATABASE PRICING)
        // ==========================================================
        // 1. Get Default Currency
        $defaultCurrencyData = $db->get('currencies', ['name', 'rate'], ['default' => 1]);
        $defaultCurrency = $defaultCurrencyData['name'] ?? 'USD';
        
        // 2. Resolve Country IDs based on ISO codes from booking data
        $bFromIso = $bookingData['from_country'];
        $bToIso = $bookingData['to_country'];
        $bVisaType = $bookingData['visa_type'];
        $bSpeed = $bookingData['processing_speed'];
        
        $cFromId = $db->get('countries', 'id', ['iso' => $bFromIso]);
        $cToId = $db->get('countries', 'id', ['iso' => $bToIso]);
        
        // 3. Fetch Visa Info to get Fees
        $visaInfoRaw = $db->get('visa', '*', [
            'from_country_id' => $cFromId,
            'to_country_id' => $cToId,
            'status' => 1
        ]);
        
        $govtFeeOriginal = 0;   // "Visa Fee" -> price_original
        $serviceFeeOriginal = 0; // "Commission" -> commission
        $totalPriceOriginal = 0; // "Total Price" -> price_markup
        $visaOriginalCurrency = 'USD';
        
        if ($visaInfoRaw && !empty($visaInfoRaw['prices'])) {
            $pricesJson = json_decode($visaInfoRaw['prices'], true);
            if (is_array($pricesJson)) {
                foreach ($pricesJson as $variant) {
                    if ($variant['visa_type'] === $bVisaType && $variant['processing_speed'] === $bSpeed) {
                        $govtFeeOriginal = (float)$variant['govt_fee'];
                        $serviceFeeOriginal = (float)$variant['service_fee'];
                        $totalPriceOriginal = (float)$variant['total_price'];
                        $visaOriginalCurrency = $variant['currency'] ?: 'USD';
                        break;
                    }
                }
            }
        }
        
        // 4. Convert All Fees to Default Currency
        $costConversion = CURRENCY_CONVERT($govtFeeOriginal, $db, $visaOriginalCurrency, $defaultCurrency);
        $govtFeeDefault = $costConversion['price'];
        
        $commConversion = CURRENCY_CONVERT($serviceFeeOriginal, $db, $visaOriginalCurrency, $defaultCurrency);
        $serviceFeeDefault = $commConversion['price'];
        
        $totalConversion = CURRENCY_CONVERT($totalPriceOriginal, $db, $visaOriginalCurrency, $defaultCurrency);
        $totalPriceDefault = $totalConversion['price'];
        
        
        // Total Calculations based on Travelers Count
        $travelersCount = count($travelers);
        
        $finalPriceOriginal = $govtFeeDefault * $travelersCount;      // Total Cost (Visa Fees)
        $finalCommission = $serviceFeeDefault * $travelersCount;      // Total Commission
        $finalPriceMarkup = $totalPriceDefault * $travelersCount;     // Total Selling Price

        // NO TAX OR MARKUP FOR VISA - USE DIRECT PRICING (Legacy comment updated)
        $taxAmount = 0;

        // AGENT COMMISSION (docs/MONEY-WALLET-AUDIT.md §C.4c): visa has a fixed
        // customer price (govt + service fee), so we do NOT change what the
        // customer pays. Instead an AGENT earns a commission out of that margin:
        //   - agent b2b markup % of the selling total; OR
        //   - the full service fee if no b2b markup is configured.
        // The commission is capped at the available service-fee margin.
        // NOTE: unlike sell-price markup, the member-tier does NOT reduce this —
        // here b2b% is the agent's REWARD, not a cost, so a tier discount would
        // perversely shrink a higher-tier agent's earning (and could zero it when
        // the tier % exceeds the b2b %). Higher tiers instead earn a small BONUS.
        // Customers earn nothing (agent_earning = 0).
        $visaAgentEarning = 0.0;
        // Detect the acting AGENCY via agent_acting_context() — the SAME source the
        // search/booking-form summary uses (views/modules/visa/booking.php, AS-2). This
        // catches agency STAFF too (session role 'customer'), so the commission shown in
        // search is the commission actually credited here. The tier belongs to the agency
        // OWNER, so resolve + look up the tier against $visaAgentOwner, not the actor.
        $visaAgentOwner = '';
        if (function_exists('agent_acting_context')) {
            $__vctx = agent_acting_context($db);
            if (is_array($__vctx) && empty($__vctx['is_admin']) && !empty($__vctx['owner'])) {
                $visaAgentOwner = (string) $__vctx['owner'];
            }
        }
        if ($visaAgentOwner !== '') {
            $visaModuleRow = $db->get('modules', ['markup_b2b', 'markup_type_b2b'], ['type' => 'visa']);
            $b2bVal  = (float)($visaModuleRow['markup_b2b'] ?? 0);
            $b2bType = strtolower((string)($visaModuleRow['markup_type_b2b'] ?? 'percentage'));
            if ($b2bVal > 0) {
                if ($b2bType === 'percentage') {
                    // Tier adds a small earning BONUS (not a reduction) — on the OWNER's tier.
                    if (!function_exists('agent_tier_discount_percent')) {
                        $walletLib = dirname(__DIR__, 3) . '/lib/wallet.php';
                        if (file_exists($walletLib)) { require_once $walletLib; }
                    }
                    $tierBonus = function_exists('agent_tier_discount_percent')
                        ? (float) agent_tier_discount_percent($db, $visaAgentOwner) : 0.0;
                    $effPct = $b2bVal + $tierBonus;
                    $visaAgentEarning = round($finalPriceMarkup * $effPct / 100, 2);
                } else {
                    $visaAgentEarning = round($b2bVal * $travelersCount, 2);
                }
            } else {
                // No b2b markup set → agent earns the platform service fee.
                $visaAgentEarning = round($finalCommission, 2);
            }
            // Never pay out more than the platform's own margin (service fee).
            $visaAgentEarning = max(0.0, min($visaAgentEarning, (float)$finalCommission));
        }

        // GET COUNTRY NAMES
        $fromCountryData = $db->get('countries', 'nicename', ['iso' => $bookingData['from_country']]);
        $toCountryData = $db->get('countries', 'nicename', ['iso' => $bookingData['to_country']]);
        
        // GET VISA TYPE AND PROCESSING SPEED NAMES
        $visaTypeData = $db->get('visa_settings', 'name', ['value' => $bookingData['visa_type'], 'setting_type' => 'visa_type']);
        $processingSpeedData = $db->get('visa_settings', 'name', ['value' => $bookingData['processing_speed'], 'setting_type' => 'processing_speed']);

        // PREPARE BOOKING DATA JSON
        $completeBookingData = [
            'from_country' => $bookingData['from_country'],
            'from_country_name' => $fromCountryData ?? $bookingData['from_country'],
            'to_country' => $bookingData['to_country'],
            'to_country_name' => $toCountryData ?? $bookingData['to_country'],
            'visa_type' => $bookingData['visa_type'],
            'visa_type_name' => $visaTypeData ?? $bookingData['visa_type'],
            'processing_speed' => $bookingData['processing_speed'],
            'processing_speed_name' => $processingSpeedData ?? $bookingData['processing_speed'],
            'entry_date' => $bookingData['entry_date'] ?? '',
            'travelers_count' => count($travelers),
            'travelers' => $travelers,
            'special_requests' => $specialRequests,
            'price_per_traveler' => $totalPriceDefault, // Store Unit Selling Price in Default Currency
            'currency' => $defaultCurrency,             // Store Default Currency
            'subtotal' => $finalPriceMarkup,            // Subtotal is the total selling price
            'tax_amount' => $taxAmount,
            'total_amount' => $finalPriceMarkup
        ];

        // CREATE USER IF GUEST CHECKOUT
        $userId = null;
        if (!empty($guestDetails['booking_type']) && $guestDetails['booking_type'] === 'guest') {
            // Check if user exists
            $existingUser = $db->get('users', 'user_id', ['email' => $primaryGuest['email']]);
            
            if ($existingUser) {
                $userId = $existingUser;
            } else {
                // Create new user
                $generatedUserId = 'USR' . strtoupper(substr(uniqid(), -8));
                $generatedPassword = bin2hex(random_bytes(8));
                
                $userInsert = $db->insert('users', [
                    'user_id' => $generatedUserId,
                    'first_name' => $primaryGuest['first_name'],
                    'last_name' => $primaryGuest['last_name'],
                    'email' => $primaryGuest['email'],
                    'phone' => $primaryGuest['phone'] ?? '',
                    'phone_country_code' => $primaryGuest['country_code'] ?? '',
                    'password' => password_hash($generatedPassword, PASSWORD_BCRYPT),
                    'status' => 'active',
                    'role' => 'user',
                    'created_at' => date('Y-m-d H:i:s')
                ]);

                if ($userInsert) {
                    $userId = $generatedUserId;
                }
            }
        } else {
            // Logged in user
            $userId = $_SESSION['user_id'] ?? null;
        }

        // PROMO CODE HANDLING — recompute the discount SERVER-SIDE (never trust a
        // client number). Enforces module/targeting/usage/min-order/per-user.
        // DISCOUNT + PROMO (unified engine). Visa is admin-managed → clamped so
        // charged never drops below net; closes promo leak. Passes the visa id
        // (item_id) so PRODUCT-scope discounts can target a specific visa type —
        // this fixes the prior gap where visa sent no item_id.
        $promoCodeStr  = trim($input['promo_code'] ?? '');
        $promoDiscount = 0.0; $promoData = null; $promoCodeJson = null;
        $autoDiscount  = 0.0; $discountRow = null;
        if (function_exists('apply_booking_discounts')) {
            $dsc = apply_booking_discounts($db, [
                'base'         => (float) $finalPriceMarkup,
                'supplier_net' => (float) $finalPriceOriginal,
                'module'       => 'visa',
                'currency'     => (string) $defaultCurrency,
                'promo_code'   => $promoCodeStr,
                'booking_data' => null,
                'item_id'      => (int) ($visaInfoRaw['id'] ?? 0),
                'provider'     => 'visa',
                'user_id'      => $userId ?: ($_SESSION['user_id'] ?? null),
                'user_email'   => $primaryGuest['email'] ?? null,
            ]);
            $finalPriceMarkup = (float) $dsc['total'];
            $promoDiscount    = (float) $dsc['promo_discount'];
            $autoDiscount     = (float) $dsc['auto_discount'];
            $promoData        = $dsc['promo_row'];
            $promoCodeJson    = $dsc['promo_json'];
            $discountRow      = $dsc['discount_row'];
        }

        // INSERT BOOKING INTO DATABASE
        $bookingInsert = $db->insert('bookings', [
            'invoice_id' => $invoiceId,
            'language' => getCurrentLanguage(),
            'user_id' => $userId,
            'module' => 'visa',
            'module_type' => 'visa',
            'booking_status' => 'pending',
            'payment_status' => 'unpaid',
            'first_name' => $primaryGuest['first_name'],
            'last_name' => $primaryGuest['last_name'],
            'email' => $primaryGuest['email'],
            'phone' => $primaryGuest['phone'] ?? '',
            'phone_country_code' => $primaryGuest['country_code'] ?? '',
            
            // KEY CURRENCY FIELDS UPDATE
            'currency_markup' => $defaultCurrency,
            
            // price_original = The COST price (Govt Fee / Visa Fee)
            'price_original' => $finalPriceOriginal, 
            
            // price_markup = The SELLING price (Total Price)
            'price_markup' => $finalPriceMarkup, 
            
            // commission = The Profit (Service Fee)
            'commission' => $finalCommission,

            // agent_earning = the agent's share of that margin (0 for customers)
            'agent_earning' => $visaAgentEarning,

            'tax' => $taxAmount,
            'tax_type' => $taxInfo['tax_type'] ?? 'fixed',
            'travellers' => json_encode($travelers),
            'child_ages' => '[]',
            'country' => $primaryGuest['country_code'] ?? '',
            'address' => '',
            'booking_data' => json_encode($completeBookingData),
            'special_requests' => $specialRequests,
            'promo_codes' => $promoCodeJson,
            'discount' => (int) round($autoDiscount),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
            'booking_date' => date('Y-m-d')
        ]);

        if (!$bookingInsert) {
            throw new Exception('Failed to create booking. Please try again.');
        }

        // Stamp agency attribution at CREATION when an agent/staff is acting, so a
        // STAFF booking (user_id != owner) is visible + settlable by the agency.
        if (function_exists('agent_stamp_booking_attribution')) { agent_stamp_booking_attribution($db, (string) $invoiceId); }

        // Record promo code usage (idempotent per invoice; bumps used_count +
        // writes the per-user ledger row that enforces per_user_limit).
        if (!empty($promoCodeStr) && $promoDiscount > 0 && $promoData && function_exists('recordPromoUsage')) {
            recordPromoUsage($db, $promoData, (string) $invoiceId, $userId ?: null, $primaryGuest['email'] ?? null, (float) $promoDiscount, 'visa', (string) $defaultCurrency);
        }
        // Record auto-discount use (bumps discounts.used_count).
        if ($autoDiscount > 0 && $discountRow && function_exists('discount_record_use')) {
            discount_record_use($db, $discountRow);
        }

        // (Draft already consumed atomically at the top — audit #52. No delete here.)

        // CLEAR SESSION
        unset($_SESSION['booking_data']);
        unset($_SESSION['booking_hash']);

        // CHECKOUT-HANG FIX (same root cause as eSIM): do NOT generate the PDF
        // (mPDF) or send NOTIFY::booking (synchronous SMTP/WhatsApp/SMS) HERE. Under
        // mod_php (no fastcgi_finish_request) a slow/unreachable mail host blocks
        // the response, so the checkout loader spins and never reaches the invoice
        // page to pay. Redundant too: the booking is UNPAID at submit, and the
        // customer is notified AFTER payment by bm_notify_paid (payment-callback
        // fallback for webhookless services incl. visa). Respond fast instead.

        // Let the (possibly guest) session that created this invoice view it —
        // otherwise enforceInvoiceAccess() bounces them to /login on their own
        // fresh invoice (see grantInvoiceSessionOwnership()).
        if (function_exists('grantInvoiceSessionOwnership')) {
            grantInvoiceSessionOwnership($invoiceId);
        }

        echo json_encode([
            'success' => true,
            'message' => 'Visa inquiry submitted successfully! Our team will contact you shortly.',
            'invoice_id' => $invoiceId,
            'redirect_url' => root . 'invoice/visa/' . $invoiceId
        ]);

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage(),
            'supplier_error' => [
                'supplier' => 'visa',
                'message' => $e->getMessage()
            ],
            'raw_response' => null
        ]);
    }
    exit;
});

// ============================================================================
// POST: Passport OCR auto-fill (visa booking)
// POST /visa/passport/extract
// Reuses the shared passport-OCR engine (app/lib/ai/aiExtractionService.php),
// mirroring the proven flights integration (app/routes/flights/bookingRoutes.php).
// The customer uploads/snaps a passport image on the visa traveller form; we read
// it and return normalized fields for the form to auto-fill. Advisory only — every
// field stays editable and /submit re-validates server-side. CSRF-guarded, scoped
// to the session that owns the draft hash, rate-limited by the engine (10/15min).
// ============================================================================
$router->post('/visa/passport/extract', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $csrfToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!class_exists('CSRF') || !CSRF::validateToken($csrfToken)) {
            http_response_code(403);
            echo json_encode([
                'status' => false,
                'message' => 'Security token expired. Please refresh the page and try again.',
                'error_code' => 'AI_CSRF_FAILED',
            ]);
            return;
        }

        $bookingHash  = trim((string) ($_POST['booking_hash'] ?? ''));
        $passengerKey = trim((string) ($_POST['passenger_key'] ?? ''));

        // OWNERSHIP: the scan must run against a draft THIS session created. We bind the
        // minted hash to the session in save-draft ($_SESSION['visa_booking_hash']); the
        // scan hash must match it. This stops a stranger with a leaked hash burning our
        // AI quota or probing the engine. (The engine also re-checks the hash exists in
        // logs_bookings + enforces the rate limit.)
        $sessionHash = (string) ($_SESSION['visa_booking_hash'] ?? '');
        if ($bookingHash === '') {
            $bookingHash = $sessionHash;
        }
        if ($bookingHash === '' || $sessionHash === '' || !hash_equals($sessionHash, $bookingHash)) {
            http_response_code(403);
            echo json_encode([
                'status' => false,
                'message' => 'Invalid booking session. Please reload the page and try again.',
                'error_code' => 'AI_INVALID_BOOKING',
            ]);
            return;
        }

        if (!isset($_FILES['passport_image'])) {
            echo json_encode([
                'status' => false,
                'message' => 'Please upload or capture a passport image.',
                'error_code' => 'AI_UPLOAD_FAILED',
            ]);
            return;
        }

        // The App\lib\ai\* classes are NOT in the composer autoloader (there is no
        // App\ PSR-4 map) and nothing requires them in the bootstrap — in production
        // they happen to be pulled in by an earlier GIA/AI code path, which is fragile.
        // Load them explicitly here so this endpoint is self-contained and works on a
        // cold request. (aiHttp.php is already required by functions.php.)
        if (!class_exists('\\App\\lib\\ai\\aiExtractionService')) {
            $__aiDir = dirname(__DIR__, 2) . '/lib/ai/';
            foreach ([
                'aiProviderInterface.php',
                'passportExtractionHelpers.php',
                'openAiProvider.php',
                'claudeProvider.php',
                'geminiProvider.php',
                'aiExtractionService.php',
            ] as $__f) {
                if (is_file($__aiDir . $__f)) { require_once $__aiDir . $__f; }
            }
        }

        $service = new \App\lib\ai\aiExtractionService($db);
        $result = $service->extractFromUpload($_FILES['passport_image'], $bookingHash, $passengerKey);

        if (empty($result['status'])) {
            http_response_code(400);
        } else {
            unset($result['error_code']); // strip null error_code on success
        }

        echo json_encode($result);
    } catch (\Throwable $e) {
        error_log('[ai] visa passport extract error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'status' => false,
            'message' => 'Passport scanning failed. Please enter details manually.',
            'error_code' => 'AI_INTERNAL_ERROR',
        ]);
    }
    exit;
});

// ============================================================================
// POST: Passport PHOTO compliance check (visa booking) — Tier 1 AI photo tool
// POST /visa/photo/check
// Sends the customer's head-shot to the configured vision model and returns an
// advisory verdict (per-rule pass/warn/fail) against common ICAO/visa-photo rules.
// Advisory ONLY — never blocks submission, never claims embassy acceptance. Same
// guards as the OCR endpoint: CSRF + session-owned draft hash + engine rate limit.
// ============================================================================
$router->post('/visa/photo/check', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $csrfToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!class_exists('CSRF') || !CSRF::validateToken($csrfToken)) {
            http_response_code(403);
            echo json_encode(['status' => false, 'message' => 'Security token expired. Please refresh the page and try again.', 'error_code' => 'AI_CSRF_FAILED']);
            return;
        }

        $bookingHash = trim((string) ($_POST['booking_hash'] ?? ''));
        $sessionHash = (string) ($_SESSION['visa_booking_hash'] ?? '');
        if ($bookingHash === '') { $bookingHash = $sessionHash; }
        if ($bookingHash === '' || $sessionHash === '' || !hash_equals($sessionHash, $bookingHash)) {
            http_response_code(403);
            echo json_encode(['status' => false, 'message' => 'Invalid booking session. Please reload the page and try again.', 'error_code' => 'AI_INVALID_BOOKING']);
            return;
        }

        if (!isset($_FILES['photo'])) {
            echo json_encode(['status' => false, 'message' => 'Please upload or capture a photo.', 'error_code' => 'AI_UPLOAD_FAILED']);
            return;
        }

        // App\lib\ai\* classes are NOT in the composer autoloader and nothing loads them
        // in the bootstrap — require them explicitly so this endpoint is self-contained.
        if (!class_exists('\\App\\lib\\ai\\aiPhotoCheckService')) {
            $__aiDir = dirname(__DIR__, 2) . '/lib/ai/';
            if (is_file($__aiDir . 'aiPhotoCheckService.php')) { require_once $__aiDir . 'aiPhotoCheckService.php'; }
        }

        $service = new \App\lib\ai\aiPhotoCheckService($db);
        $result = $service->checkUpload($_FILES['photo'], $bookingHash);

        if (empty($result['status'])) {
            http_response_code(400);
        } else {
            unset($result['error_code']);
        }
        echo json_encode($result);
    } catch (\Throwable $e) {
        error_log('[ai] visa photo check error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'message' => 'Photo check failed. You can still upload your photo manually.', 'error_code' => 'AI_INTERNAL_ERROR']);
    }
    exit;
});

// ============================================================================
// POST: Passport PHOTO background fix (visa booking) — Tier 3 (self-hosted rembg)
// POST /visa/photo/generate
// Removes the background via the LOCAL rembg sidecar (the face never leaves our infra),
// composites onto plain white + crops to the passport spec, stores the result and
// returns its path so the form can use it. Same guards as the check endpoint; off unless
// photo_bg_enabled + a configured sidecar URL. Advisory — the customer can still upload
// a photo manually.
// ============================================================================
$router->post('/visa/photo/generate', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $csrfToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!class_exists('CSRF') || !CSRF::validateToken($csrfToken)) {
            http_response_code(403);
            echo json_encode(['status' => false, 'message' => 'Security token expired. Please refresh the page and try again.', 'error_code' => 'AI_CSRF_FAILED']);
            return;
        }

        $bookingHash = trim((string) ($_POST['booking_hash'] ?? ''));
        $sessionHash = (string) ($_SESSION['visa_booking_hash'] ?? '');
        if ($bookingHash === '') { $bookingHash = $sessionHash; }
        if ($bookingHash === '' || $sessionHash === '' || !hash_equals($sessionHash, $bookingHash)) {
            http_response_code(403);
            echo json_encode(['status' => false, 'message' => 'Invalid booking session. Please reload the page and try again.', 'error_code' => 'AI_INVALID_BOOKING']);
            return;
        }

        if (!isset($_FILES['photo'])) {
            echo json_encode(['status' => false, 'message' => 'Please upload or capture a photo.', 'error_code' => 'AI_UPLOAD_FAILED']);
            return;
        }

        if (!class_exists('\\App\\lib\\ai\\aiPhotoGenerateService')) {
            $__aiDir = dirname(__DIR__, 2) . '/lib/ai/';
            if (is_file($__aiDir . 'aiPhotoGenerateService.php')) { require_once $__aiDir . 'aiPhotoGenerateService.php'; }
        }

        $service = new \App\lib\ai\aiPhotoGenerateService($db);
        $result = $service->generate($_FILES['photo'], $bookingHash);

        if (empty($result['status'])) {
            http_response_code(400);
            echo json_encode($result);
            return;
        }

        // Store the finished image under uploads/visa/ and return its web path (the FS
        // path is the `uploads` constant, NOT the `root` URL).
        $dir = rtrim((string) uploads, '/') . '/visa/';
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
        $fname = 'visa_photo_bg_' . bin2hex(random_bytes(8)) . '.jpg';
        if (@file_put_contents($dir . $fname, (string) $result['image']) === false) {
            http_response_code(500);
            echo json_encode(['status' => false, 'message' => 'Could not save the processed photo.', 'error_code' => 'AI_INTERNAL_ERROR']);
            return;
        }
        @chmod($dir . $fname, 0644);

        // PRIVACY: uploads/visa/ is read-denied by Apache — grant this session so
        // the form can preview the generated photo back through the guarded route.
        if (function_exists('visa_doc_grant')) { visa_doc_grant('uploads/visa/' . $fname); }

        echo json_encode(['status' => true, 'message' => (string) $result['message'], 'file_path' => 'uploads/visa/' . $fname]);
    } catch (\Throwable $e) {
        error_log('[ai] visa photo generate error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'message' => 'Background fix failed. You can still upload and crop your photo manually.', 'error_code' => 'AI_INTERNAL_ERROR']);
    }
    exit;
});
