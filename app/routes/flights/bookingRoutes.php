<?php
// ============================================================================
// FILE: app/routes/flights/booking.php
// FLIGHTS BOOKING ROUTES - All booking-related GET and POST endpoints
// ============================================================================
@$SECURE or die('Access Denied!');

if (!function_exists('flightExtractOfferToken')) {
    function flightExtractOfferToken(array $flightData): string
    {
        $bd = $flightData['booking_data'] ?? [];
        $token = trim(
            (string)($bd['FareSourceCode'] ?? $bd['fare_source_code'] ?? $bd['booking_token'] ?? $bd['offer_id'] ?? $bd['offering_id'] ?? $bd['search_id'] ?? '')
        );

        if ($token === '' && !empty($bd['key']) && is_array($bd['key']) && !empty($bd['key']['id'])) {
            $token = (string)$bd['key']['id'];
        }

        if ($token === '' && !empty($bd['flight']) && is_array($bd['flight'])) {
            $token = trim((string)($bd['flight']['id'] ?? $bd['flight']['booking_token'] ?? $bd['flight']['offer_id'] ?? $bd['flight']['offering_id'] ?? ''));
        }

        if ($token !== '' || empty($flightData['segments'])) {
            return $token;
        }

        $firstSegment = $flightData['segments'][0] ?? null;
        if (is_array($firstSegment) && isset($firstSegment[0]) && is_array($firstSegment[0])) {
            $firstSegment = $firstSegment[0];
        }
        if (!is_array($firstSegment)) {
            return '';
        }

        $segBd = $firstSegment['booking_data'] ?? [];
        return trim(
            (string)($segBd['offering_id'] ?? $segBd['booking_token'] ?? $segBd['offer_id'] ?? $segBd['search_id'] ?? $segBd['FareSourceCode'] ?? '')
        );
    }
}

if (!function_exists('flight_pax_age_on_date')) {
    /**
     * Whole-years age that a passenger born on $dobIso (YYYY-MM-DD) will be on the
     * travel date $travelIso. Returns null if either date is unusable.
     */
    function flight_pax_age_on_date(string $dobIso, string $travelIso): ?int
    {
        $dobTs = strtotime($dobIso);
        $travelTs = ($travelIso !== '' && strtotime($travelIso) !== false) ? strtotime($travelIso) : time();
        if ($dobTs === false || $dobTs > $travelTs) { return null; }
        $d = new DateTime('@' . $dobTs);
        $t = new DateTime('@' . $travelTs);
        return (int) $d->diff($t)->y;
    }
}

if (!function_exists('flight_resolve_pax_dob')) {
    /**
     * Resolve a passenger's DOB to YYYY-MM-DD from the shapes the booking stores
     * (ISO `dob`/`date_of_birth`, or split `dob_year`/`dob_month`/`dob_day`).
     * Returns '' when no valid DOB is present.
     */
    function flight_resolve_pax_dob(array $p): string
    {
        $iso = trim((string) ($p['dob'] ?? $p['date_of_birth'] ?? ''));
        if ($iso !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        if (!empty($p['dob_year']) && !empty($p['dob_month']) && !empty($p['dob_day'])) {
            $y = (string) $p['dob_year'];
            $mo = str_pad((string) $p['dob_month'], 2, '0', STR_PAD_LEFT);
            $da = str_pad((string) $p['dob_day'], 2, '0', STR_PAD_LEFT);
            $dob = "$y-$mo-$da";
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) && strtotime($dob) !== false ? $dob : '';
        }
        return '';
    }
}

if (!function_exists('flight_validate_pax_age_band')) {
    /**
     * REJECT-ON-MISMATCH age-band guard for flights. Each passenger is keyed
     * adult_N / child_N / infant_N; the airline (and Adivaha/Tiqwa) require, ON THE
     * TRAVEL DATE: adult >= 12, child 2..11, infant 0..1 (under 2). A DOB that puts a
     * passenger outside their category's band is rejected BEFORE payment so the
     * customer is never charged for a booking the supplier will refuse at /book.
     *
     * Validates name + DOB presence/format/not-future as well (superset of the older
     * per-supplier checks). Returns ['ok'=>bool,'message'=>string].
     *
     * @param array|string $travellers keyed passengers
     * @param string       $travelIso  departure date YYYY-MM-DD (age computed against it)
     */
    function flight_validate_pax_age_band($travellers, string $travelIso = ''): array
    {
        if (is_string($travellers)) { $travellers = json_decode($travellers, true); }
        if (!is_array($travellers)) { $travellers = []; }

        $n = 0;
        $countAdult = 0; $countChild = 0; $countInfant = 0;
        foreach ($travellers as $paxKey => $p) {
            if (!is_array($p) || !preg_match('/^(adult|child|infant)_\d+$/', (string) $paxKey, $cat)) { continue; }
            $n++;
            $category = $cat[1]; // adult | child | infant
            if ($category === 'adult')  $countAdult++;
            elseif ($category === 'child')  $countChild++;
            elseif ($category === 'infant') $countInfant++;
            $who = trim((string) ($p['first_name'] ?? '') . ' ' . (string) ($p['last_name'] ?? '')) ?: ('Traveller ' . $n);

            if (trim((string) ($p['first_name'] ?? '')) === '' || trim((string) ($p['last_name'] ?? '')) === '') {
                return ['ok' => false, 'message' => $who . ': first and last name are required.'];
            }

            $dob = flight_resolve_pax_dob($p);
            if ($dob === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) || strtotime($dob) === false) {
                return ['ok' => false, 'message' => $who . ': a valid date of birth (YYYY-MM-DD) is required for this flight.'];
            }
            if (strtotime($dob) > time()) {
                return ['ok' => false, 'message' => $who . ': the date of birth cannot be in the future.'];
            }

            $age = flight_pax_age_on_date($dob, $travelIso);
            if ($age === null) {
                return ['ok' => false, 'message' => $who . ': the date of birth is not valid for the travel date.'];
            }

            // Airline age bands on the travel date.
            if ($category === 'child' && ($age < 2 || $age > 11)) {
                return ['ok' => false, 'message' => $who . ': children must be between 2 and 11 years old on the travel date. This passenger would be ' . $age . '. Please search again with the correct passenger type (adult / child / infant).'];
            }
            if ($category === 'infant' && $age >= 2) {
                return ['ok' => false, 'message' => $who . ': infants must be under 2 years old on the travel date. This passenger would be ' . $age . '. Please search again with the correct passenger type.'];
            }
            if ($category === 'adult' && $age < 12) {
                return ['ok' => false, 'message' => $who . ': adults must be 12 or older on the travel date. This passenger would be ' . $age . '. Please search again with the correct passenger type.'];
            }
        }

        if ($n === 0) {
            return ['ok' => false, 'message' => 'No passengers found for this booking.'];
        }

        // ---- PASSENGER-COMPOSITION guards (gaps 38/39/40) --------------------
        // Airlines will not carry a child or an infant without an accompanying
        // adult, and a lap-infant must be accompanied 1:1 by an adult. Enforce
        // BEFORE payment so the customer is never charged for a booking the
        // supplier will refuse.
        // 40 — child travelling alone / 38 — infant without an adult:
        if ($countAdult === 0 && ($countChild > 0 || $countInfant > 0)) {
            return ['ok' => false, 'message' => 'At least one adult (12+) must travel with any child or infant. Please add an adult passenger.'];
        }
        // 39 — more lap infants than adults (each lap-infant needs its own adult):
        if ($countInfant > $countAdult) {
            return ['ok' => false, 'message' => 'Each infant must be accompanied by an adult (one lap-infant per adult). You have ' . $countInfant . ' infant(s) and ' . $countAdult . ' adult(s). Please reduce infants or add adults.'];
        }

        return ['ok' => true, 'message' => ''];
    }
}

if (!function_exists('flightResolveBookingData')) {
    /**
     * Prefer top-level flight_data.booking_data; fall back to first segment booking_data.
     */
    function flightResolveBookingData(array $flightData): array
    {
        $bd = $flightData['booking_data'] ?? [];
        if (is_array($bd) && (
            !empty($bd['search_id'])
            || !empty($bd['selections'])
            || !empty($bd['offering_id'])
            || !empty($bd['product_id'])
            || !empty($bd['FareSourceCode'])
            || !empty($bd['booking_token'])
            || !empty($bd['key'])
        )) {
            return $bd;
        }

        $firstSegment = $flightData['segments'][0] ?? null;
        if (is_array($firstSegment) && isset($firstSegment[0]) && is_array($firstSegment[0])) {
            $firstSegment = $firstSegment[0];
        }
        if (is_object($firstSegment)) {
            $firstSegment = (array) $firstSegment;
        }
        $segBd = is_array($firstSegment) ? ($firstSegment['booking_data'] ?? []) : [];
        return is_array($segBd) ? $segBd : [];
    }
}

if (!function_exists('flightCallSupplierRevalidate')) {
    function flightCallSupplierRevalidate($db, array $flightData, string $supplier, float $oldPrice, string $currency, array $searchParams = [], ?int $timeout = null): array
    {
        // $timeout (optional): hard cap in seconds for the supplier revalidate call.
        // When null (book-time / AI / API callers), the per-supplier default is used
        // (30s, or 90s for Travelport). The pay-later re-entry path passes a short cap
        // (~8s) so a slow supplier fails open quickly instead of stalling checkout.
        $supplier   = strtolower(trim($supplier));
        $moduleType = 'flights';
        $token      = flightExtractOfferToken($flightData);
        $bd         = flightResolveBookingData($flightData);

        if ($supplier === 'amadeus') {
            $flightOffer = null;
            if (!empty($bd['key']) && is_array($bd['key'])) {
                $flightOffer = $bd['key'];
            } elseif (!empty($bd['key']) && is_string($bd['key'])) {
                $flightOffer = json_decode($bd['key'], true);
            }
            if (!$flightOffer && !empty($flightData['segments'])) {
                $firstSegment = $flightData['segments'][0] ?? null;
                if (is_array($firstSegment) && isset($firstSegment[0]) && is_array($firstSegment[0])) {
                    $firstSegment = $firstSegment[0];
                }
                $segBd = is_array($firstSegment) ? ($firstSegment['booking_data'] ?? []) : [];
                if (!empty($segBd['key']) && is_array($segBd['key'])) {
                    $flightOffer = $segBd['key'];
                }
            }
            if (!$flightOffer) {
                return ['status' => false, 'message' => 'Flight offer not found in booking. Please search again.'];
            }
        } elseif ($supplier === 'travelport') {
            if (empty($bd['search_id']) && empty($bd['selections']) && empty($bd['offering_id'])) {
                return ['status' => false, 'message' => 'Travelport offer data not found in booking. Please search again.'];
            }
        } elseif ($token === '') {
            return ['status' => false, 'message' => 'Offer ID not found in booking. Please search again.'];
        }

        if ($oldPrice <= 0) {
            $oldPrice = (float)($flightData['actual_price'] ?? $flightData['price'] ?? 0);
        }
        if ($currency === '') {
            $currency = strtoupper($flightData['currency'] ?? 'USD');
        }

        $adults = max(1, (int) ($searchParams['adults'] ?? $searchParams['adult'] ?? $flightData['adults'] ?? 1));
        $children = (int) ($searchParams['childrens'] ?? $searchParams['children'] ?? $searchParams['child'] ?? $flightData['childrens'] ?? $flightData['children'] ?? 0);
        $infants = (int) ($searchParams['infants'] ?? $searchParams['infant'] ?? $flightData['infants'] ?? 0);

        $revalidateUrl = rtrim(root, '/') . '/modules/' . $moduleType . '/' . $supplier . '/revalidate';
        $postFields = [
            'FareSourceCode'   => $token,
            'fare_source_code' => $token,
            'booking_token'    => $token,
            'offer_id'         => $token,
            'old_price'        => $oldPrice,
            'currency'         => $currency,
            'adults'           => $adults,
            'childrens'        => $children,
            'children'         => $children,
            'infants'          => $infants,
        ];
        if ($supplier === 'amadeus' && !empty($flightOffer)) {
            $postFields['flight_offer'] = json_encode($flightOffer);
        }
        if ($supplier === 'seeru' && !empty($bd['flight'])) {
            $postFields['flight'] = json_encode($bd['flight']);
        }
        // TBO FareQuote needs the stored ResultId + TokenId + TrackingId session
        if ($supplier === 'tbo' && !empty($bd)) {
            $postFields['booking_data'] = json_encode($bd);
        }
        // Adivaha fare-quote needs the stored trace_id alongside the offer id.
        if ($supplier === 'adivaha' && !empty($bd)) {
            $postFields['booking_data'] = json_encode($bd);
            if (!empty($bd['trace_id'])) {
                $postFields['trace_id'] = $bd['trace_id'];
            }
        }
        // Travelport Air Price needs search_id + selections/product ids (not just offering token)
        if ($supplier === 'travelport' && !empty($bd)) {
            $postFields['booking_data'] = json_encode($bd);
            if (!empty($bd['search_id'])) {
                $postFields['search_id'] = $bd['search_id'];
            }
            if (!empty($bd['offering_id'])) {
                $postFields['offering_id'] = $bd['offering_id'];
            }
        }
        // Use JSON payload for Seeru, otherwise form‑encoded
        if ($supplier === 'seeru') {
            $postBody = json_encode($postFields);
            $headers = ['Content-Type: application/json'];
        } else {
            $postBody = http_build_query($postFields);
            $headers = ['Content-Type: application/x-www-form-urlencoded'];
        }

        $ch = curl_init($revalidateUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postBody,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => ($timeout !== null && $timeout > 0) ? $timeout : (($supplier === 'travelport') ? 90 : 30),
            CURLOPT_CONNECTTIMEOUT => ($timeout !== null && $timeout > 0) ? max(3, min(10, $timeout)) : 10,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);

        $raw      = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($httpCode === 404 || $httpCode === 0 || $curlErr) {
            return [
                'status'  => false,
                'message' => 'Unable to verify fare with supplier. Please try again.',
            ];
        }

        $result = json_decode($raw, true);
        if (!is_array($result)) {
            return ['status' => false, 'message' => 'Invalid revalidation response from supplier.'];
        }

        return $result;
    }
}

// ============================================================================
// GET: Booking page with hash
// GET /flights/booking/{hash}
// ============================================================================
// ============================================================================
// GET /flights/ticket/{invoiceId}  — PRINT-READY HTML e-ticket page
// ----------------------------------------------------------------------------
// The no-price travel document rendered as a BROWSER page (not mPDF), so the
// approved design renders pixel-exact (flexbox/emoji/fonts/connector line). The
// customer clicks "Print / Save as PDF" for a flawless PDF via the browser's own
// print engine. The server-side mPDF ticket still exists for email/WhatsApp
// attachments (this page is the on-screen/print experience, not a replacement).
// Gated by the SAME owner/admin/session/token access check as the ticket download.
// ============================================================================
$router->get('/flights/ticket/([A-Za-z0-9\-]+)', function ($invoiceId) use ($SECURE, $db) {
    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
    if (!$booking) { http_response_code(404); echo 'Ticket not found'; return; }

    // Same access gate the PDF download uses (exits/redirects on denial).
    if (function_exists('enforceInvoiceAccess')) {
        enforceInvoiceAccess($db, $booking);
    }

    $bookingData = json_decode((string) ($booking['booking_data'] ?? ''), true) ?: [];

    // Branding (mirror GENERATE_BOOKING_PDF so the page matches the PDF/email).
    $settings      = $db->get('settings', '*', ['id' => 1]) ?: [];
    $businessName  = function_exists('getBrandName') ? getBrandName($settings) : ($settings['business_name'] ?? 'GoGlobia');
    $businessEmail = $settings['contact_email'] ?? 'hi@goglobia.com';
    $businessPhone = $settings['contact_phone'] ?? '';
    $siteUrl       = rtrim((string) (defined('root') ? root : 'https://goglobia.com/'), '/');
    $logoSrc       = (defined('uploads') && is_file(uploads . 'global/logo.png')) ? (root . 'uploads/global/logo.png') : '';

    require_once views . 'flights/ticket_print.php';
});

$router->get('/flights/booking/([a-f0-9]{16})', function ($hash) use ($SECURE, $db) {
    // Get booking data from database
    $booking = $db->get('logs_bookings', ['hash', 'data', 'created_at'], ['hash' => $hash]);

    if (!$booking || empty($booking['data'])) {
        header('Location: ' . root . 'flights');
        exit;
    }

    // Decode booking data
    $bookingData = json_decode($booking['data'], true);

    if (!$bookingData) {
        header('Location: ' . root . 'flights');
        exit;
    }

    // Store in session for booking page
    $_SESSION['booking_data'] = $bookingData;
    $_SESSION['booking_hash'] = $hash;
    $_SESSION['booking_created_at'] = $booking['created_at'];

    // Render booking page
    $title = 'Complete Booking - ' . $GLOBALS['app']['home_title'];
    $description = "Complete your flight booking";
    require_once views."includes/header.php";
    require_once views."modules/flights/booking/index.php";
    require_once views."includes/footer.php";
});

// ============================================================================
// POST: AI document extraction (passport scan on flight booking)
// POST /flights/passport/extract
// ============================================================================
$router->post('/flights/passport/extract', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $csrfToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!CSRF::validateToken($csrfToken)) {
            http_response_code(403);
            echo json_encode([
                'status' => false,
                'message' => 'Security token expired. Please refresh the page and try again.',
                'error_code' => 'AI_CSRF_FAILED',
            ]);
            return;
        }

        $bookingHash = trim((string) ($_POST['booking_hash'] ?? ''));
        $passengerKey = trim((string) ($_POST['passenger_key'] ?? ''));

        // Accept either flight booking session OR AI trip package session.
        // A leftover $_SESSION['booking_hash'] from an earlier flight checkout must not
        // block passport scan on /ai-trip/booking/{hash}.
        $flightSessionHash = (string) ($_SESSION['booking_hash'] ?? '');
        $aiTripSessionHash = (string) ($_SESSION['ai_trip_booking_hash'] ?? '');
        $validSessionHashes = [];
        if ($flightSessionHash !== '') {
            $validSessionHashes[] = $flightSessionHash;
        }
        if ($aiTripSessionHash !== '' && !in_array($aiTripSessionHash, $validSessionHashes, true)) {
            $validSessionHashes[] = $aiTripSessionHash;
        }

        if ($bookingHash !== '' && !empty($validSessionHashes)) {
            $hashAllowed = false;
            foreach ($validSessionHashes as $sessionHash) {
                if (hash_equals($sessionHash, $bookingHash)) {
                    $hashAllowed = true;
                    break;
                }
            }
            if (!$hashAllowed) {
                http_response_code(403);
                echo json_encode([
                    'status' => false,
                    'message' => 'Invalid booking session.',
                    'error_code' => 'AI_INVALID_BOOKING',
                ]);
                return;
            }
        }
        if ($bookingHash === '') {
            $bookingHash = $flightSessionHash !== '' ? $flightSessionHash : $aiTripSessionHash;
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
        // they happen to be pulled in by an earlier GIA/AI code path, which is fragile
        // and DID fail here: prod error_log shows "[ai] extract endpoint error: Class
        // App\lib\ai\aiExtractionService not found" on cold flight-OCR requests. Load
        // them explicitly so this endpoint is self-contained (mirrors the visa route).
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
        }

        // Strip null error_code on success
        if (!empty($result['status'])) {
            unset($result['error_code']);
        }

        echo json_encode($result);
    } catch (Throwable $e) {
        error_log('[ai] extract endpoint error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'status' => false,
            'message' => 'Passport scanning failed. Please enter details manually.',
            'error_code' => 'AI_INTERNAL_ERROR',
        ]);
    }
});

// ============================================================================
// POST: Save booking draft
// POST /api/flight/booking/save-draft
// ============================================================================
$router->post('/api/flight/booking/save-draft', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || empty($input['flight_data'])) {
            throw new Exception('This flight is unavailable at the moment, please book another.');
        }

        // Generate secure hash (16 characters)
        $hash = bin2hex(random_bytes(8));

        // Save to database. Stamp the owner (audit #39) when logged in so submit can
        // verify the draft belongs to the acting user; guest drafts keep user_id NULL.
        $result = $db->insert('logs_bookings', [
            'hash' => $hash,
            'data' => json_encode($input),
            'user_id' => $_SESSION['user_id'] ?? null,
            'created_at' => date('Y-m-d H:i:s')
        ]);

        if ($result) {
            // Trigger draft created webhook
            triggerWebhook('flights/booking', 'flights.booking.draft_created', [
                'booking_hash' => $hash,
                'flight_data' => $input['flight_data'] ?? [],
                'timestamp' => date('Y-m-d H:i:s'),
                'user_id' => $_SESSION['user_data']['id'] ?? null,
                'session_id' => session_id()
            ]);
            
            echo json_encode([
                'success' => true,
                'hash' => $hash,
                'message' => 'Booking draft saved successfully'
            ]);
        } else {
            throw new Exception('Failed to save booking data');
        }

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
// POST /api/flight/booking/hold — BOOK-ON-HOLD (D-items 11-16)
// Reserve an existing unpaid/pending flight booking with the supplier WITHOUT
// paying, then flip it to booking_status='held' with the provider's expiry as the
// pay deadline. No money, no ticket. The customer pays later via the normal flow;
// the pay→issue path recognises the existing reserve and only issues on payment.
// ============================================================================
$router->post('/api/flight/booking/hold', function () use ($SECURE, $db) {
    header('Content-Type: application/json');
    try {
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) { $input = $_POST; }
        $invoiceId = trim((string) ($input['invoice_id'] ?? ''));
        if ($invoiceId === '') { throw new Exception('Invoice ID required'); }

        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
        if (!$booking) { throw new Exception('Booking not found'); }

        // Owner / creating-guest-session / admin only (same guard as the other
        // state-changing flight routes). Exits 403 JSON on denial.
        if (function_exists('enforceInvoiceAccess')) {
            enforceInvoiceAccess($db, $booking);
        }

        // CSRF (website session + JSON endpoint).
        $csrfToken = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (class_exists('CSRF') && !CSRF::validateToken($csrfToken)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Invalid security token']);
            exit;
        }

        // Only a fresh, unpaid, non-confirmed booking can be put on hold.
        if (strtolower((string) ($booking['payment_status'] ?? '')) === 'paid') {
            throw new Exception('This booking is already paid.');
        }
        $status = strtolower((string) ($booking['booking_status'] ?? ''));
        if ($status === 'held') {
            echo json_encode(['success' => true, 'held' => true, 'message' => 'Already on hold',
                'hold_expires_at' => (string) ($booking['hold_expires_at'] ?? '')]);
            exit;
        }
        if (!in_array($status, ['pending', ''], true)) {
            throw new Exception('This booking cannot be put on hold.');
        }

        // Resolve the REAL supplier. SUPPLIER-HIDING masks the name as an opaque
        // token in the search/booking_data, so booking_data.supplier is the token
        // (or null). The authoritative real name is the bookings.module column; fall
        // back to the nested flight_data.booking_data.supplier, then to decoding the
        // token. Never key hold on the token — modules.hold_enabled is by real name.
        $bd = json_decode((string) ($booking['booking_data'] ?? ''), true);
        if (!is_array($bd)) { $bd = []; }
        $supplier = strtolower(trim((string) ($booking['module'] ?? '')));
        if ($supplier === '' || $supplier === 'flights') {
            $__inner = $bd['flight_data']['booking_data']['supplier'] ?? ($bd['supplier'] ?? '');
            $supplier = strtolower(trim((string) $__inner));
        }
        if (($supplier === '' || $supplier === 'flights') && function_exists('supplier_from_url_token')) {
            $__tok = (string) ($bd['flight_data']['supplier'] ?? $bd['supplier'] ?? '');
            $__dec = supplier_from_url_token($__tok);
            if ($__dec !== '') { $supplier = strtolower($__dec); }
        }

        if (!function_exists('flight_hold_supported') || !flight_hold_supported($db, $supplier)) {
            throw new Exception('Book-on-Hold is not available for this airline.');
        }

        // Reserve with the supplier (no payment).
        $res = flight_hold_reserve($db, $booking, $supplier);
        if (empty($res['ok'])) {
            throw new Exception($res['message'] ?: 'Could not hold this flight.');
        }

        // The PROVIDER's expiry is the authority. If the supplier gave none, fall
        // back to a conservative 24h so the sweep still has a deadline.
        $expiresAt = trim((string) ($res['expires_at'] ?? ''));
        $deadline  = ($expiresAt !== '' && strtotime($expiresAt) !== false)
            ? date('Y-m-d H:i:s', strtotime($expiresAt))
            : date('Y-m-d H:i:s', time() + 24 * 3600);

        // Flip to held + set the deadline. Mirror into payment_due_at so the
        // existing pay-later sweep auto-cancels an unpaid expired hold (no new cron).
        $db->update('bookings', [
            'booking_status'  => 'held',
            'hold_expires_at' => $deadline,
            'payment_due_at'  => $deadline,
            'pay_later_status' => 'pending',
        ], ['invoice_id' => $invoiceId]);

        if (function_exists('triggerWebhook')) {
            try { triggerWebhook('flights/booking', 'flights.booking.held', ['invoice_id' => $invoiceId, 'expires_at' => $deadline]); } catch (\Throwable $e) {}
        }

        echo json_encode([
            'success' => true,
            'held' => true,
            'message' => 'Flight held. Pay before the deadline to confirm.',
            'hold_expires_at' => $deadline,
            'reference' => (string) ($res['reference'] ?? ''),
            'invoice_id' => $invoiceId,
        ]);
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
});


// ============================================================================
// POST: Resend invoice email
// ============================================================================
// GET: Download invoice PDF
// GET /api/flight/booking/download-invoice/{invoiceId}
// ============================================================================
$router->get('/api/flight/booking/download-invoice/([A-Z0-9]{8})', function ($invoiceId) use ($SECURE, $db) {
    try {
        // Check if booking exists
        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
        if (!$booking) {
            http_response_code(404);
            die('Booking not found');
        }

        // IDOR GUARD: the PDF contains customer PII + pricing. Restrict to
        // admin / owner / creating session / valid payment token. Was
        // previously unauthenticated. enforceInvoiceAccess() exits on denial.
        if (function_exists('enforceInvoiceAccess')) {
            enforceInvoiceAccess($db, $booking);
        }

        // Always generate/refresh PDF before download
        $pdfPath = GENERATE_BOOKING_PDF($invoiceId);

        if ($pdfPath && file_exists($pdfPath)) {
            // Serve PDF
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="flight_invoice_' . $invoiceId . '.pdf"');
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
// POST /api/flight/booking/resend-invoice
// ============================================================================
$router->post('/api/flight/booking/resend-invoice', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);
        $invoiceId = $input['invoice_id'] ?? '';

        if (empty($invoiceId)) {
            throw new Exception('Invoice ID is required');
        }

        // CSRF (customer-journey audit #7): this state-changing POST regenerates a
        // PDF and emails a ticket. The site JS attaches X-CSRF-TOKEN to all fetch/
        // XHR (assets/js/app.js), so the owner's browser passes transparently.
        $csrfToken = $input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!CSRF::validateToken($csrfToken)) {
            throw new Exception('Invalid security token');
        }

        // Get booking details
        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);

        if (!$booking) {
            throw new Exception('Booking not found');
        }

        // IDOR (customer-journey audit #7): flight invoice_ids are enumerable
        // (8-digit numeric). Without an ownership check an attacker could enumerate
        // ids and force a ticket-PDF email to any customer (inbox abuse + id oracle).
        // Mirror the umrah resend + the sibling cancellation route.
        if (function_exists('enforceInvoiceAccess')) {
            enforceInvoiceAccess($db, $booking);
        }

        // Generate or get existing PDF — the TRAVELLER's resend is the no-price
        // TICKET (travel document), not the payer's priced invoice.
        $pdfPath = GENERATE_BOOKING_PDF($invoiceId, 'ticket');

        // Send consolidated notification (Customer only)
        NOTIFY::resend('flights', [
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

        echo json_encode([
            'success' => true,
            'message' => 'Invoice has been resent successfully to ' . $booking['email']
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
// POST: Request cancellation
// POST /api/flight/booking/request-cancellation
// ============================================================================
$router->post('/api/flight/booking/request-cancellation', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);
        $invoiceId = $input['invoice_id'] ?? '';

        if (empty($invoiceId)) {
            throw new Exception('Invoice ID is required');
        }

        // Get booking details
        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);

        if (!$booking) {
            throw new Exception('Booking not found');
        }

        // OWNERSHIP GUARD: only the invoice owner / creating session / admin may
        // request cancellation. Was unauthenticated. enforceInvoiceAccess
        // auto-responds 403 JSON on an /api/ route and exits for a non-owner.
        if (function_exists('enforceInvoiceAccess')) {
            enforceInvoiceAccess($db, $booking);
        }

        // Check if already cancelled or cancellation requested
        if ($booking['booking_status'] === 'cancelled') {
            throw new Exception('This booking is already cancelled');
        }

        if ($booking['cancellation_request'] == 1) {
            throw new Exception('Cancellation request already submitted');
        }

        // Update cancellation request
        $db->update('bookings', [
            'cancellation_request' => 1
        ], [
            'invoice_id' => $invoiceId
        ]);

        // Send notification using NOTIFY library
        NOTIFY::cancellation('flights', [
            'email' => $booking['email'] ?? '',
            'phone' => $booking['phone'] ?? '',
            'first_name' => $booking['first_name'] ?? '',
            'last_name' => $booking['last_name'] ?? '',
            'country_code' => $booking['phone_country_code'] ?? ''
        ], [
            'invoice_id' => $invoiceId,
            'amount' => $booking['price_markup'] ?? 0,
            'currency' => $booking['currency'] ?? 'USD',
            'module_type' => 'Flight'
        ]);

        ob_clean();
        echo json_encode([
            'success' => true,
            'message' => 'Cancellation request submitted successfully'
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
// POST: Pre-payment revalidation (global — works for any supplier module)
// POST /api/flight/booking/revalidate
//
// Reads the booking draft, determines the supplier, and calls that supplier's
// revalidate endpoint (modules/{type}/{supplier}/revalidate) if it exists.
// If the supplier has no revalidate endpoint → passes through with status:true.
// Standardised response: { status, skipped, data: { is_valid, price_changed,
//                          new_price, actual_price, currency, fare_source_code } }
// ============================================================================
$router->post('/api/flight/booking/revalidate', function () use ($SECURE, $db) {
    while (ob_get_level()) {
        ob_end_clean();
    }
    ini_set('display_errors', '0');
    header('Content-Type: application/json; charset=utf-8');

    try {
        $bookingHash = trim($_POST['booking_hash'] ?? '');
        $oldPrice    = (float)($_POST['old_price'] ?? 0);
        $currency    = strtoupper(trim($_POST['currency'] ?? 'USD'));
        $purpose     = strtolower(trim($_POST['purpose'] ?? ''));

        if (empty($bookingHash)) {
            echo json_encode(['status' => false, 'message' => 'booking_hash is required']);
            exit;
        }

        $draft = $db->get('logs_bookings', ['id', 'data'], ['hash' => $bookingHash]);
        if (!$draft || empty($draft['data'])) {
            echo json_encode(['status' => false, 'message' => 'Booking draft not found. Please search again.']);
            exit;
        }

        $draftData  = json_decode($draft['data'], true) ?? [];
        $flightData = $draftData['flight_data'] ?? [];
        $supplierRaw = trim((string) ($flightData['supplier'] ?? ''));
        $bookingData = $flightData['booking_data'] ?? [];

        // SUPPLIER-HIDING DECODE: the draft's supplier is the OPAQUE token minted for
        // the browser, not the real module name. Decode it (from the ORIGINAL-CASE
        // value — the token is base64url+HMAC and case-sensitive, so decoding a
        // lowercased copy fails) BEFORE building the revalidate file path. Otherwise
        // modules/flights/<token>/revalidate.php never exists, the call returns
        // skipped:true, and the client's (requiresRevalidation && skipped) check then
        // WRONGLY blocks the booking as "fare no longer available" (this silently
        // broke Tiqwa book-on-hold + pay). supplier_from_url_token() returns '' for a
        // plaintext name, so a real name is left untouched.
        $supplier = strtolower($supplierRaw);
        if (function_exists('supplier_from_url_token')) {
            $__realSup = supplier_from_url_token($supplierRaw);
            if ($__realSup !== '') { $supplier = strtolower($__realSup); }
        }

        $revalidateFile     = __DIR__ . '/../../../modules/flights/' . $supplier . '/revalidate.php';
        $requiresRevalidate = !empty($supplier) && file_exists($revalidateFile);

        if (empty($supplier) || in_array($supplier, ['flight', 'flights', ''], true)) {
            echo json_encode(['status' => true, 'skipped' => true, 'message' => 'No supplier module — skipping revalidation']);
            exit;
        }

        if (!$requiresRevalidate) {
            echo json_encode(['status' => true, 'skipped' => true, 'message' => "Supplier '{$supplier}' has no revalidate endpoint — skipping"]);
            exit;
        }

        if ($supplier === 'mystifly') {
            $alreadyRevalidated = !empty($flightData['revalidated'])
                || !empty($bookingData['revalidated_at']);
            if ($alreadyRevalidated) {
                $currentFsc = flightExtractOfferToken($flightData);
                echo json_encode([
                    'status'  => true,
                    'skipped' => false,
                    'message' => 'Fare already revalidated.',
                    'data'    => [
                        'is_valid'          => true,
                        'supplier_is_valid' => true,
                        'fare_source_code'  => $currentFsc,
                        'FareSourceCode'    => $currentFsc,
                        'price_changed'     => false,
                        'old_price'         => $oldPrice,
                        'new_price'         => $flightData['price'] ?? $oldPrice,
                        'actual_price'      => $flightData['actual_price'] ?? $oldPrice,
                        'currency'          => $currency,
                        'extra_services'    => $bookingData['extra_services'] ?? [],
                    ],
                ]);
                exit;
            }
        }

        if ($purpose === 'ancillaries' && $supplier === 'mystifly') {
            $lastAncillaryRevalidate = $bookingData['ancillary_revalidated_at'] ?? null;
            $lastTimestamp = $lastAncillaryRevalidate ? strtotime($lastAncillaryRevalidate) : false;
            if ($lastTimestamp && (time() - $lastTimestamp) < 600) {
                $currentFsc = flightExtractOfferToken($flightData);
                echo json_encode([
                    'status'  => true,
                    'skipped' => false,
                    'message' => 'Fare already revalidated for ancillaries.',
                    'data'    => [
                        'is_valid'          => true,
                        'supplier_is_valid' => true,
                        'fare_source_code'  => $currentFsc,
                        'FareSourceCode'    => $currentFsc,
                        'price_changed'     => false,
                        'old_price'         => $oldPrice,
                        'new_price'         => $flightData['price'] ?? $oldPrice,
                        'actual_price'      => $flightData['actual_price'] ?? $oldPrice,
                        'currency'          => $currency,
                        'extra_services'    => $bookingData['extra_services'] ?? [],
                    ],
                ]);
                exit;
            }
        }

        $result = flightCallSupplierRevalidate(
            $db,
            $flightData,
            $supplier,
            $oldPrice,
            $currency,
            is_array($draftData['search_params'] ?? null) ? $draftData['search_params'] : []
        );

        if (empty($result['status'])) {
            echo json_encode([
                'status'  => false,
                'message' => $result['message'] ?? 'Selected fare is no longer available. Please search again.',
                'data'    => $result['data'] ?? null,
            ]);
            exit;
        }

        $fareSourceCode = flightExtractOfferToken($flightData);
        $newFsc         = $result['data']['fare_source_code'] ?? $result['data']['FareSourceCode'] ?? null;
        if (!isset($draftData['flight_data']['booking_data']) || !is_array($draftData['flight_data']['booking_data'])) {
            $draftData['flight_data']['booking_data'] = [];
        }
        if ($newFsc && $newFsc !== $fareSourceCode) {
            $draftData['flight_data']['booking_data']['FareSourceCode']   = $newFsc;
            $draftData['flight_data']['booking_data']['fare_source_code'] = $newFsc;
            $draftData['flight_data']['booking_data']['booking_token']    = $newFsc;
            $draftData['flight_data']['booking_data']['offer_id']         = $newFsc;
        }
        if (!empty($result['data']['flight_offer']) && is_array($result['data']['flight_offer'])) {
            $repricedOffer = $result['data']['flight_offer'];
            if ($supplier === 'seeru') {
                $draftData['flight_data']['booking_data']['flight'] = $repricedOffer;
            } else {
                $draftData['flight_data']['booking_data']['key'] = $repricedOffer;
            }
            $draftData['flight_data']['booking_data']['amount'] = $result['data']['new_price']
                ?? $draftData['flight_data']['booking_data']['amount'];
            $draftData['flight_data']['booking_data']['actual_amount'] = $result['data']['actual_price']
                ?? $draftData['flight_data']['booking_data']['actual_amount'];
        }

        if (!empty($result['data']['price_changed'])) {
            if (!empty($result['data']['actual_price'])) {
                $draftData['flight_data']['actual_price'] = $result['data']['actual_price'];
            }
            if (!empty($result['data']['new_price'])) {
                $draftData['flight_data']['price'] = $result['data']['new_price'];
            }

            $actualTotal = (float)($draftData['flight_data']['actual_price'] ?? 0);
            $markupTotal = (float)($draftData['flight_data']['price'] ?? 0);
            if (!isset($draftData['pricing_breakdown']) || !is_array($draftData['pricing_breakdown'])) {
                $draftData['pricing_breakdown'] = [];
            }
            if ($actualTotal > 0) {
                $draftData['pricing_breakdown']['actual_total'] = $actualTotal;
            }
            if ($markupTotal > 0) {
                $draftData['pricing_breakdown']['markup_total'] = $markupTotal;
                $draftData['pricing_breakdown']['markup_amount'] = round($markupTotal - $actualTotal, 2);
            }
        }

        if (!isset($draftData['flight_data']['booking_data']) || !is_array($draftData['flight_data']['booking_data'])) {
            $draftData['flight_data']['booking_data'] = [];
        }
        $draftData['flight_data']['booking_data']['revalidated_at'] = date('c');
        $draftData['flight_data']['revalidated'] = true;
        if ($purpose === 'ancillaries' && $supplier === 'mystifly') {
            $draftData['flight_data']['booking_data']['ancillary_revalidated_at'] = date('c');
        }
        if ($supplier === 'mystifly' && isset($result['data']['extra_services'])) {
            $draftData['flight_data']['booking_data']['extra_services'] = $result['data']['extra_services'];
        }

        // Save hold_allowed from revalidate response so issue.php can read it on ERREV011
        if (isset($result['data']['hold_allowed'])) {
            $holdRaw = $result['data']['hold_allowed'];
            $holdBool = is_string($holdRaw) ? (strtolower($holdRaw) === 'true') : (bool)$holdRaw;
            $draftData['flight_data']['booking_data']['hold_allowed'] = $holdBool;
            $draftData['flight_data']['hold_allowed']                 = $holdBool;
        }

        $db->update('logs_bookings', ['data' => json_encode($draftData)], ['hash' => $bookingHash]);

        echo json_encode([
            'status'  => true,
            'skipped' => false,
            'message' => $result['message'] ?? 'Fare revalidated successfully.',
            'data'    => $result['data'] ?? null,
        ]);

    } catch (Throwable $e) {
        error_log('FLIGHT REVALIDATE ROUTE ERROR: ' . $e->getMessage());
        $failMessage = trim($e->getMessage());
        echo json_encode([
            'status'  => false,
            'message' => $failMessage !== '' ? $failMessage : 'Revalidation failed. Please try again.',
        ]);
    }
    exit;
});

// ============================================================================
// POST: Submit final booking (complex - includes pricing, passengers, email, PDF)
// POST /api/flight/booking/submit
// ============================================================================
$router->post('/api/flight/booking/submit', function () use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        $input = json_decode(file_get_contents('php://input'), true);

        // CSRF: this submit creates a booking attributed to the session user (and
        // prices via their b2b/b2c context). Validate the token the site's own JS
        // sends — same guard tours/stays/umrah already use; flights was missing it.
        $csrfToken = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!CSRF::validateToken($csrfToken)) {
            throw new Exception('Invalid security token');
        }

        // Validate required fields
        if (!$input || empty($input['booking_hash'])) {
            throw new Exception('Invalid booking data');
        }

        // Get draft booking
        $draft = $db->get('logs_bookings', ['data', 'user_id'], ['hash' => $input['booking_hash']]);
        if (!$draft || empty($draft['data'])) {
            throw new Exception('Booking draft not found');
        }

        // OWNERSHIP (audit #39): a draft stamped with a user_id may only be submitted by
        // that user — the 16-char hash alone is not an authorization. Guest drafts
        // (user_id NULL) stay open. Prevents one logged-in user submitting another's draft.
        $draftOwner = trim((string) ($draft['user_id'] ?? ''));
        $actingUser = trim((string) ($_SESSION['user_id'] ?? ''));
        if ($draftOwner !== '' && $draftOwner !== $actingUser) {
            throw new Exception('This booking draft belongs to a different account. Please start a new search.');
        }

        $draftData = json_decode($draft['data'], true);
        $flightData = $draftData['flight_data'] ?? [];
        
        // Extract supplier name from flight data.
        // HARDENING (2026-11-11): search.php stamps the supplier in TWO places on
        // every live offer — flight_data.supplier AND flight_data.booking_data.supplier
        // (e.g. adivaha/search.php:419,430). If the top-level one is ever missing we
        // RECOVER from the nested copy (or a segment's) before defaulting. Defaulting
        // straight to 'flights' is NOT harmless: 'flights' is the own-inventory module
        // and is confirm-on-payment (pg_confirms_on_payment_module), so a real
        // supplier booking that lost its handle would be marked CONFIRMED without ever
        // issuing the ticket (charged, no ticket). Only fall back to own-inventory
        // 'flights' when NO supplier signal exists anywhere.
        $supplierName = trim((string) ($flightData['supplier'] ?? ''));
        if ($supplierName === '') {
            // 2nd source: the offer's own booking_data block.
            $__bdSup = is_array($flightData['booking_data'] ?? null)
                ? trim((string) ($flightData['booking_data']['supplier'] ?? '')) : '';
            // 3rd source: the first segment's booking_data block (round-trip/2x).
            if ($__bdSup === '' && !empty($flightData['segments'][0]) && is_array($flightData['segments'][0])) {
                $__seg0 = $flightData['segments'][0];
                $__segBd = is_array($__seg0['booking_data'] ?? null) ? $__seg0['booking_data'] : [];
                $__bdSup = trim((string) ($__segBd['supplier'] ?? ($__seg0['supplier'] ?? '')));
            }
            if ($__bdSup !== '') {
                $supplierName = $__bdSup;
                error_log('flight submit: top-level supplier empty — recovered "' . $supplierName . '" from booking_data for draft ' . ($input['booking_hash'] ?? '?'));
            } else {
                $supplierName = 'flights'; // genuine own-inventory (no supplier anywhere).
            }
        }

        // SUPPLIER-HIDING DECODE (money-path boundary): the draft's supplier value is the
        // OPAQUE token minted for the customer's browser (mask_supplier_identity_in_offers),
        // not the plaintext name. Decode it back to the real supplier here, BEFORE the
        // revalidate-path + no-revalidate whitelist checks below — otherwise those compare
        // against the token (e.g. "uV1Mrh…"), file_exists(modules/flights/<token>/revalidate.php)
        // is false, and in_array(<token>, ['flights']) is false, so an own-inventory ('flights')
        // fare is WRONGLY blocked as "unverifiable" and can never be booked. (supplier_from_url_token
        // returns '' for a non-token, so a genuine plaintext name is left untouched.)
        if (function_exists('supplier_from_url_token')) {
            $__realSup = supplier_from_url_token($supplierName);
            if ($__realSup !== '') {
                $supplierName = $__realSup;
            }
        }

        // Extract form data (guest_details contains the entire formData object)
        $formData = $input['guest_details'] ?? [];
        $primaryGuest = $formData['primary_guest'] ?? [];
        $passengers = $formData['passengers'] ?? [];

        if (empty($primaryGuest['first_name']) || empty($primaryGuest['last_name']) || empty($primaryGuest['email'])) {
            throw new Exception('Please fill in all required guest details.');
        }

        // VERIFY EMAIL (guest only, defense-in-depth): the client blocks a mismatch, but
        // the check is re-run here since the client can be bypassed. The e-ticket is
        // delivered to this address and a guest has no account to recover a typo. Only
        // enforced for a GUEST booking that actually supplied a confirmation value, so
        // the logged-in flow and older clients (no verify_email) are unaffected.
        if (($formData['booking_type'] ?? '') === 'guest'
            && isset($primaryGuest['verify_email']) && trim((string) $primaryGuest['verify_email']) !== ''
            && strtolower(trim((string) $primaryGuest['verify_email'])) !== strtolower(trim((string) $primaryGuest['email']))) {
            throw new Exception('Email addresses do not match. Please re-enter the same email address.');
        }

        $countryIso = resolveCountryIso($primaryGuest['country_code'] ?? '', $db) ?: 'US';
        $guestPhone = trim((string)($primaryGuest['phone'] ?? ''));
        if ($guestPhone === '') {
            throw new Exception('Phone number is required.');
        }

        if (!validatePhoneForCountry($guestPhone, $countryIso, $db)) {
            throw new Exception('Please enter a valid phone number matching the selected country code (e.g. 4155552671 for US, without mixing country codes).');
        }

        $primaryGuest['phone'] = normalizePhoneForStorage($guestPhone, $countryIso, $db);

        foreach ($passengers as $paxKey => $pax) {
            if (!empty($pax['phone'])) {
                if (!validatePhoneForCountry($pax['phone'], $countryIso, $db)) {
                    throw new Exception('Please enter a valid passenger phone number matching the selected country code.');
                }
                $passengers[$paxKey]['phone'] = normalizePhoneForStorage($pax['phone'], $countryIso, $db);
            }
        }

        // PRE-PAYMENT PASSENGER AGE-BAND VALIDATION (all suppliers). Run this BEFORE the
        // supplier revalidate call so a wrong DOB (e.g. a "child" whose DOB makes them an
        // adult) is rejected INSTANTLY with a clear message, instead of after a slow live
        // re-quote and — worse — after payment at the supplier /book (pay-then-refund).
        // Airlines require, on the TRAVEL date: adult >= 12, child 2..11, infant < 2.
        // Shared helper keeps this in sync with the API path + adivaha issue.php.
        if (function_exists('flight_validate_pax_age_band')) {
            $__travelIso = (string) (
                ($draftData['search_params']['departure_date'] ?? null)
                ?? ($flightData['departure_date'] ?? '')
            );
            $__ageVp = flight_validate_pax_age_band($passengers, $__travelIso);
            if (empty($__ageVp['ok'])) {
                throw new Exception($__ageVp['message']);
            }
        }

        $alreadyRevalidated = !empty($flightData['revalidated']);
        $revalidateFile = __DIR__ . '/../../../modules/flights/' . strtolower($supplierName) . '/revalidate.php';

        // GUARDRAIL (money-safety): a live supplier fare MUST be re-checked against the
        // supplier right before we take payment, or we risk charging a stale price and
        // desyncing from the supplier. If a supplier module has no revalidate.php we do
        // NOT silently book at the stale search price — we refuse. The only exception is
        // the internal 'flights' module (manually-created local fares with no external
        // supplier to re-quote). This protects us the day any live supplier without a
        // revalidate endpoint (e.g. amadeus_enterprise, kiwi, pkfare, sabre) is enabled.
        $noRevalidateAllowed = ['flights'];
        if (!$alreadyRevalidated && !file_exists($revalidateFile)
            && !in_array(strtolower($supplierName), $noRevalidateAllowed, true)) {
            error_log('flight booking BLOCKED: supplier "' . $supplierName . '" has no revalidate.php — refusing to book a stale/unverified fare.');
            throw new Exception('We could not re-confirm this fare with the airline, so nothing was charged. Please search again for current prices.');
        }

        if (!$alreadyRevalidated && file_exists($revalidateFile)) {
            $oldPrice = (float)($input['base_price'] ?? $flightData['actual_price'] ?? $flightData['price'] ?? 0);
            $currency = strtoupper($input['base_currency'] ?? $flightData['currency'] ?? 'USD');
            $revalidateResult = flightCallSupplierRevalidate(
                $db,
                $flightData,
                $supplierName,
                $oldPrice,
                $currency,
                is_array($draftData['search_params'] ?? null) ? $draftData['search_params'] : []
            );

            if (empty($revalidateResult['status'])) {
                throw new Exception($revalidateResult['message'] ?? 'Selected fare is no longer available. Please search again.');
            }

            if (!empty($revalidateResult['data']['price_changed'])) {
                if (!empty($revalidateResult['data']['actual_price'])) {
                    $input['base_price'] = $revalidateResult['data']['actual_price'];
                }
                if (!empty($revalidateResult['data']['new_price'])) {
                    $input['subtotal'] = $revalidateResult['data']['new_price'];
                }
            }
        }
        $fareType = $formData['fareType'] ?? 'standard';
        $paymentGateway = $formData['selected_payment'] ?? '';
        $specialRequests = $formData['special_requests'] ?? '';

        // Extract Ancillaries from root or form data
        $baggage = $input['baggage'] ?? $formData['baggage'] ?? [];
        $meals = $input['meals'] ?? $formData['meals'] ?? [];
        $selectedSeat = $input['seat'] ?? $formData['selectedSeat'] ?? null;
        $ancillaryData = $input['ancillary_data'] ?? [];

        // Count passengers
        $adultsCount = 0;
        $childrenCount = 0;
        $infantsCount = 0;
        $childAges = [];

        foreach ($passengers as $key => $pax) {
            if (strpos($key, 'adult_') === 0) $adultsCount++;
            if (strpos($key, 'child_') === 0) {
                $childrenCount++;
                $childAges[] = $pax['age'] ?? 0;
            }
            if (strpos($key, 'infant_') === 0) $infantsCount++;

            // Construct Date of Birth for database save
            if (isset($pax['dob_year']) && isset($pax['dob_month']) && isset($pax['dob_day'])) {
                $passengers[$key]['dob'] = $pax['dob_year'] . '-' . $pax['dob_month'] . '-' . $pax['dob_day'];
            }

            // Construct Passport Expiry Date for database save
            if (isset($pax['passport_expiry_year']) && isset($pax['passport_expiry_month']) && isset($pax['passport_expiry_day'])) {
                $passengers[$key]['passport_expiry'] = $pax['passport_expiry_year'] . '-' . $pax['passport_expiry_month'] . '-' . $pax['passport_expiry_day'];
            }

            // Construct Passport ISSUE Date for database save. Suppliers that enforce
            // document-required (international) routes — Tiqwa in particular — reject
            // the /book with "issuing_date: Not a valid date" when this is absent. The
            // booking form now collects it (passport_issue_{day,month,year}); assemble
            // the ISO date the same way as dob/expiry so it flows to the supplier.
            if (isset($pax['passport_issue_year']) && isset($pax['passport_issue_month']) && isset($pax['passport_issue_day'])) {
                $passengers[$key]['passport_issue'] = $pax['passport_issue_year'] . '-' . $pax['passport_issue_month'] . '-' . $pax['passport_issue_day'];
            }
        }

        // Generate invoice ID
        $invoiceId = str_pad(rand(0, 99999999), 8, '0', STR_PAD_LEFT);

        // Logged-in identity is users.user_id (e.g. USR…), not numeric PK.
        // Agent dashboard /bookings filter by bookings.user_id = $_SESSION['user_id'].
        $userId = (string)($_SESSION['user_id'] ?? '');
        if ($userId === '' && !empty($_SESSION['user_data']['user_id'])) {
            $userId = (string)$_SESSION['user_data']['user_id'];
        }
        // Never persist a numeric PK as user_id — dashboard will not match it
        if ($userId !== '' && ctype_digit($userId)) {
            $resolved = $db->get('users', 'user_id', ['id' => (int) $userId]);
            $userId = is_string($resolved) && $resolved !== '' ? $resolved : '';
        }
        // Logged-in agents/customers must be linked or the booking is invisible on /dashboard
        $sessionRole = strtolower((string) ($_SESSION['user_role'] ?? ''));
        if ($userId === '' && $sessionRole !== '') {
            throw new Exception('Your session is missing account identity. Please log out, log in again, and retry the booking.');
        }

        // ============================================================================
        // EXTRACT PRICING DATA FROM REQUEST
        // ============================================================================
        // All amounts in BASE CURRENCY (for payment processing and database storage)
        $actualPriceBase = (float)($input['base_price'] ?? 0);        // Original supplier price (BASE), fare only
        $markupAmount = (float)($input['markup_amount'] ?? 0);        // Commission/markup amount (BASE)
        $subtotal = (float)($input['subtotal'] ?? 0);                 // Markup price (BASE) - before tax
        $taxAmountBase = (float)($input['tax_amount'] ?? 0);          // Tax amount (BASE)

        $conversionRate = 1;
        if (isset($input['conversion_rate'])) {
            $conversionRate = (float)$input['conversion_rate'];
        }

        // ============================================================================
        // SECURITY (H3): price-tampering floor. The FARE cost (base_price, before
        // ancillaries) must cover at least 90% of the TRUSTED supplier price
        // captured server-side in the search draft ($flightData). Rejects a client
        // that lowers base_price to pay a fraction of the fare. 10% tolerance
        // absorbs currency-rounding / legitimate revalidation variance.
        $trustedBase = (float)($flightData['actual_price'] ?? $flightData['price'] ?? 0);

        // ─────────────────────────────────────────────────────────────────────
        // PRICE-TRUST GUARD (customer-journey audit, finding #2).
        // For the INTERNAL `flights` supplier the "$trustedBase" above is itself
        // client-controlled: the draft is save-draft(json_encode($input)) verbatim,
        // 'flights' is in $noRevalidateAllowed so no supplier re-quote refreshes it,
        // and the listing JS even converts the price with a client-supplied
        // conversionFactor. A customer could POST actual_price=1 so the 90% floor
        // compares 1 >= 1*0.9 and passes — buying a real local fare for ~nothing,
        // with no reconcile at issue (modules/flights/flights has no issue.php).
        // The authoritative fare lives in our own `flights` table, so re-derive it
        // here from (adult/child/infant price × pax) for the selected class,
        // converted server-side into the base currency (mirrors
        // modules/flights/flights/search.php:309-340). Live suppliers are untouched
        // (they revalidate and reconcile at issue).
        // ─────────────────────────────────────────────────────────────────────
        if (strtolower((string) $supplierName) === 'flights') {
            $fltBd = flightResolveBookingData($flightData);
            $fltId = (int) ($fltBd['flight_id'] ?? $flightData['booking_data']['flight_id'] ?? 0);
            $fltClass = strtolower((string) ($fltBd['class'] ?? $flightData['class'] ?? 'economy'));
            if ($fltId > 0) {
                $prefix = match ($fltClass) {
                    'business' => 'business_',
                    'first' => 'first_',
                    'premium_economy' => 'premium_economy_',
                    default => 'economy_',
                };
                $fltRow = $db->get('flights', [
                    $prefix . 'adult_price(ad)',
                    $prefix . 'child_price(ch)',
                    $prefix . 'infant_price(inf)',
                    'currency',
                ], ['id' => $fltId, 'status' => 1]);
                if (is_array($fltRow)) {
                    if (!function_exists('CURRENCY_CONVERT')) {
                        require_once dirname(__DIR__, 3) . '/modules/helpers.php';
                    }
                    $fltCur = !empty($fltRow['currency']) ? (string) $fltRow['currency'] : 'USD';
                    $toCur  = (string) ($input['base_currency'] ?? $flightData['currency'] ?? 'USD');
                    $cvA = CURRENCY_CONVERT((float) $fltRow['ad'], $db, $fltCur, $toCur);
                    $cvC = CURRENCY_CONVERT((float) $fltRow['ch'], $db, $fltCur, $toCur);
                    $cvI = CURRENCY_CONVERT((float) $fltRow['inf'], $db, $fltCur, $toCur);
                    $netA = is_array($cvA) ? (float) ($cvA['price'] ?? 0) : (float) $cvA;
                    $netC = is_array($cvC) ? (float) ($cvC['price'] ?? 0) : (float) $cvC;
                    $netI = is_array($cvI) ? (float) ($cvI['price'] ?? 0) : (float) $cvI;
                    $serverNet = round(($netA * $adultsCount) + ($netC * $childrenCount) + ($netI * $infantsCount), 2);
                    if ($serverNet > 0) {
                        if (abs($serverNet - $actualPriceBase) > 0.01) {
                            error_log(sprintf(
                                'FLIGHTS PRICE-TRUST | invoice=%s | flight_id=%d class=%s | client_base=%.2f server_net=%.2f',
                                $invoiceId, $fltId, $fltClass, $actualPriceBase, $serverNet
                            ));
                        }
                        // For internal fares we KNOW the true net — pin both the floor
                        // reference AND the fare the sell price is derived from to the
                        // DB value, so the client cannot undercut even within the 10%
                        // floor tolerance. (Honest bookings already equal $serverNet.)
                        $trustedBase     = $serverNet;
                        $actualPriceBase = $serverNet;
                    }
                }
            }
        }

        if ($trustedBase > 0 && ($actualPriceBase + 0.01) < ($trustedBase * 0.90)) {
            error_log(sprintf(
                'PRICE TAMPER BLOCKED | invoice=%s | client_base=%.2f trusted_base=%.2f',
                $invoiceId, $actualPriceBase, $trustedBase
            ));
            throw new Exception('The fare price could not be verified. Please search again and retry your booking.');
        }

        $baseCurrency = $input['base_currency'] ?? 'USD';

        // ============================================================================
        // MARKUP NORMALISATION (docs/MONEY-WALLET-AUDIT.md §C.4 step 6): re-derive
        // the sell price SERVER-SIDE via MARKUP() from the trusted fare cost, so the
        // agent's b2b rate + member-tier discount (and any custom user markup) are
        // honoured at checkout — NOT the client-submitted subtotal computed at
        // search time. Mirrors the mobile path (api/flights/bookingRoutes.php).
        // Done on the pure fare BEFORE ancillaries (ancillaries are not marked up).
        if (!function_exists('MARKUP')) {
            require_once dirname(__DIR__, 3) . '/modules/helpers.php';
        }
        if ($actualPriceBase > 0 && function_exists('MARKUP')) {
            $fltModule = $db->get('modules', '*', ['name' => $supplierName, 'type' => 'flights', 'status' => '1']);
            if (!$fltModule) {
                $fltModule = $db->get('modules', '*', ['name' => 'flights', 'type' => 'flights', 'status' => '1']);
            }
            $markedInfo = MARKUP($actualPriceBase, $fltModule ?: null, $db, $baseCurrency, $baseCurrency);
            if (!empty($markedInfo['price']) && $markedInfo['price'] > 0) {
                $subtotal     = round((float)$markedInfo['price'], 2);
                $markupAmount = round((float)($markedInfo['price'] - $actualPriceBase), 2);
            }
        }

        // Add Ancillary total to the fare cost and subtotal (ancillaries pass
        // through at cost — never marked up).
        $ancillaryTotal = (float)($ancillaryData['total_base'] ?? 0);
        $actualPriceBase += $ancillaryTotal;
        $subtotal += $ancillaryTotal;
        $ancillaryTotalDisplay = $ancillaryTotal * $conversionRate;

        // PRICE INTEGRITY (audit #37): tax is ALWAYS the server-computed amount on the
        // server-derived subtotal — never the client-supplied tax_amount. The fare has a
        // tamper floor above, but tax did not: a client could post tax_amount=0.01 and pay
        // almost no tax. Recompute server-side (mirrors stays bookingRoutes), discarding
        // the client value for pricing.
        if (function_exists('calculateTax')) {
            $taxInfo = calculateTax($subtotal, $supplierName, $db);
            $taxAmountBase = round((float) ($taxInfo['tax_amount'] ?? 0), 2);
        }

        // Final pre-tax + tax total.
        $finalTotalBase = $subtotal + $taxAmountBase;
        $displayCurrency = $input['display_currency'] ?? 'USD';
        
        // Calculate commission (markup amount) - already in base currency
        $commissionBase = $markupAmount;
        
        // Validate pricing data
        if ($subtotal <= 0) {
            throw new Exception('Invalid booking price. Please try again.');
        }
        
        // Get tax type from the specific supplier module configuration
        $moduleData = $db->get('modules', ['tax_type'], [
            'name' => $supplierName,
            'type' => 'flights',
            'status' => '1'
        ]);

        // Fallback to generic flights module if supplier module not found
        if (!$moduleData && $supplierName !== 'flights') {
            $moduleData = $db->get('modules', ['tax_type'], [
                'name' => 'flights',
                'type' => 'flights',
                'status' => '1'
            ]);
        }

        $taxType = $moduleData['tax_type'] ?? 'percentage';
        
        // Determine if user is agent (for commission tracking)
        $isAgent = false;
        $userRole = (string)($_SESSION['user_role'] ?? '');
        $userRowData = null;
        if (!empty($userId)) {
            $userRowData = $db->get('users', ['role', 'user_id', 'email', 'first_name', 'last_name'], ['user_id' => $userId]);
            if (is_array($userRowData) && !empty($userRowData['role'])) {
                $userRole = (string)$userRowData['role'];
            }
            $isAgent = strtolower($userRole) === 'agent';
        }
        
        // Calculate agent earning (for B2B agents only)
        // B2B agents earn the markup as commission
        $agentEarning = $isAgent ? $commissionBase : 0;

        // PROMO CODE HANDLING (audit money-integrity): recompute the discount
        // SERVER-SIDE from the promo row — never trust the client's promo_discount.
        // DISCOUNT + PROMO (unified engine). Flights are API/own (never a portal
        // supplier), so the stack is clamped so charged never drops below net.
        $promoCodeStr  = trim($input['promo_code'] ?? '');
        $promoDiscount = 0.0; $promoCodeJson = null; $promoData = null;
        $autoDiscount  = 0.0; $discountRow = null;
        if (function_exists('apply_booking_discounts')) {
            $dsc = apply_booking_discounts($db, [
                'base'         => (float) $finalTotalBase,
                'supplier_net' => (float) $actualPriceBase,
                'module'       => 'flights',
                'currency'     => (string) $baseCurrency,
                'promo_code'   => $promoCodeStr,
                'booking_data' => null,
                'provider'     => (string) ($supplierName ?? ''),
                'user_id'      => $userId ?: ($_SESSION['user_id'] ?? null),
                'user_email'   => $primaryGuest['email'] ?? null,
            ]);
            $finalTotalBase = (float) $dsc['total'];
            $promoDiscount  = (float) $dsc['promo_discount'];
            $autoDiscount   = (float) $dsc['auto_discount'];
            $promoCodeJson  = $dsc['promo_json'];
            $promoData      = $dsc['promo_row'];
            $discountRow    = $dsc['discount_row'];
        }

        // Prepare booking data (save flight routes data in booking_data column)
        $bookingDataJson = json_encode([
            'flight_data' => $flightData,
            'key' => $draftData['key'] ?? null,  // Preserve original flight offer for PNR issuing
            'search_support_log' => $flightData['booking_data']['support_log'] ?? ($draftData['flight_data']['booking_data']['support_log'] ?? null),
            'search_request' => $flightData['booking_data']['search_request'] ?? ($draftData['flight_data']['booking_data']['search_request'] ?? null),
            'search_response' => $flightData['booking_data']['search_response'] ?? ($draftData['flight_data']['booking_data']['search_response'] ?? null),
            'auth_request' => $flightData['booking_data']['auth_request'] ?? ($draftData['flight_data']['booking_data']['auth_request'] ?? null),
            'auth_response' => $flightData['booking_data']['auth_response'] ?? ($draftData['flight_data']['booking_data']['auth_response'] ?? null),
            'baggage' => $baggage,
            'meals' => $meals,
            'seat' => $selectedSeat,
            'ancillary_data' => $ancillaryData,
            'fare_type' => $fareType,
            'passengers' => $passengers,
            
            // Pricing breakdown (BASE currency)
            'base_price' => $actualPriceBase,
            'markup_amount' => $commissionBase,
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmountBase,
            'final_total' => $finalTotalBase,
            
            // Display amounts (for reference)
            'base_price_display' => ($input['base_price_display'] ?? 0) + $ancillaryTotalDisplay,
            'markup_amount_display' => $input['markup_amount_display'] ?? 0,
            'subtotal_display' => ($input['subtotal_display'] ?? 0) + $ancillaryTotalDisplay,
            'tax_amount_display' => $input['tax_amount_display'] ?? 0,
            'final_total_display' => $input['display_total'] ?? 0,
            
            // Currency info
            'base_currency' => $baseCurrency,
            'display_currency' => $displayCurrency
        ]);

        // Prepare travellers data
        $travellersJson = json_encode($passengers);

        // PRE-PAYMENT PASSENGER VALIDATION (Tiqwa) — Tiqwa /book ALWAYS requires a
        // valid date of birth for every passenger (domestic or international), so
        // reject here, BEFORE the customer pays, rather than failing post-payment at
        // /book (which would hold-for-review + auto-refund). The passport requirement
        // is route-dependent (document_required) and is enforced at the hold/issue
        // gate where the live confirm_price flag is authoritative. This DOB gate needs
        // no supplier call. (Other suppliers keep their own validation.)
        if (strtolower((string) $supplierName) === 'tiqwa') {
            if (!function_exists('tiqwa_validate_pax')) {
                $__tiqwaCreds = dirname(__DIR__, 2) . '/modules/flights/tiqwa/creds.php';
                if (is_file($__tiqwaCreds)) { require_once $__tiqwaCreds; }
            }
            if (function_exists('tiqwa_build_pax')) {
                // Validate DOB-only here (document_required=false) — passport is gated
                // later with the authoritative confirm_price flag. Build pax from the
                // same travellers shape the booking will store.
                $__paxForCheck = tiqwa_build_pax($db, ['travellers' => $travellersJson, 'email' => $primaryGuest['email'] ?? '', 'phone' => $guestPhone, 'country' => $countryIso]);
                $__vp = tiqwa_validate_pax($__paxForCheck, false);
                if (empty($__vp['ok'])) {
                    throw new Exception($__vp['message']);
                }
            }
        }

        // (Age-band validation already ran earlier, before the supplier revalidate.)

        // ────────────────────────────────────────────────────────────────────
        // BUILD the bookings-row payload. Kept as a named variable (not inlined
        // into $db->insert) so the SAME fully-computed row can be created either
        // HERE (legacy/transition) or — for the no-booking-before-payment design —
        // later, inside the payment callback AFTER payment verifies. Building it
        // here and inserting it later carries the IDENTICAL computed values, so
        // there is no pricing/data divergence between the two code paths.
        // ────────────────────────────────────────────────────────────────────
        $flightBookingRowPayload = [
            'invoice_id' => $invoiceId,
            'language' => getCurrentLanguage(),
            'booking_status' => 'pending',
            'payment_status' => 'unpaid',

            // Pricing breakdown (all in BASE currency)
            'price_original' => $actualPriceBase,      // ACTUAL PRICE IN BASE CURRENCY
            'price_markup' => $finalTotalBase,         // MARKUP PRICE + TAX IN BASE CURRENCY
            'agent_earning' => $agentEarning,          // Agent commission (B2B only)
            'tax_type' => $taxType,                    // Tax type from module config
            'tax' => $taxAmountBase,                   // TAX IN BASE CURRENCY
            'first_name' => $primaryGuest['first_name'] ?? '',
            'last_name' => $primaryGuest['last_name'] ?? '',
            'email' => $primaryGuest['email'] ?? '',
            'phone_country_code' => getPhoneCode($countryIso, $db),
            'phone' => $primaryGuest['phone'] ?? '',
            // Store the resolved guest country (ISO-2), not ''. This feeds the
            // supplier contact block at issue time — leaving it empty made the
            // Adivaha issue fall back to a hardcoded 'IN' (India) default, which
            // made their India-centric system apply Indian rules (e.g. PAN
            // required) to a non-Indian booking.
            'country' => $countryIso ?: '',
            'address' => $primaryGuest['address'] ?? '',
            'adults' => $adultsCount,
            'infants' => (string)$infantsCount,
            'childs' => $childrenCount,
            'child_ages' => implode(',', $childAges),
            'currency_markup' => $baseCurrency,        // BASE CURRENCY (for consistency with tours/stays)
            'paid_at' => null,                        // Set when payment confirmed
            'cancellation_request' => 0,
            'cancellation_status' => 0,
            'cancellation_response' => null,
            'booking_data' => $bookingDataJson,
            'transaction_id' => '',
            'user_id' => $userId,
            'user_data' => $userRowData ? json_encode($userRowData) : '',
            'travellers' => $travellersJson,
            'nationality' => '',
            'payment_gateway' => $paymentGateway,
            'module_type' => 'flights',
            'pnr' => '',
            'booking_response' => null,
            'error_response' => null,
            'commission' => $commissionBase,          // COMMISSION IN BASE CURRENCY (amount, not percentage)
            'module' => $supplierName,                 // Supplier name (duffel, amadeus, etc.)
            'special_requests' => $specialRequests,
            'created_at' => date('Y-m-d H:i:s'),
            'booking_date' => date('Y-m-d'),
            'promo_codes' => $promoCodeJson,
            'discount' => (int) round($autoDiscount)
        ];

        // ────────────────────────────────────────────────────────────────────
        // LAYER D — NO BOOKINGS ROW UNTIL PAYMENT (gateway path only).
        // Decide HERE whether to create the row now or defer it to pay-initiation:
        //   • GATEWAY payment (Paystack/Stripe, i.e. an external card/bank gateway)
        //     by a non-agent  → DEFER. Do NOT insert. Stash the fully-computed row
        //     payload into the draft; the row is created at /payment/process (the
        //     payment-intent moment) from this payload. No unpaid bookings row exists
        //     from merely clicking Confirm. Abandoned intents are swept (Layer B).
        //   • WALLET (internal_wallet) or AGENT  → create the row now, exactly as
        //     before — their settle pages (invoice summary / agent pay centre) READ
        //     the row, so they cannot be row-less. (Verified: agentBookingCentre:258,
        //     invoice/summary.php.)
        // The payload is IDENTICAL either way (built above) — no pricing/data
        // divergence between the deferred and the immediate path.
        // ────────────────────────────────────────────────────────────────────
        $__deferToPayment = false;
        try {
            $__isAgentActor = function_exists('payment_actor_is_agent') && payment_actor_is_agent($db);
            $__gwType = '';
            if (!$__isAgentActor && $paymentGateway !== '') {
                $__gwRow = $db->get('payment_gateways', ['type'], ['id' => $paymentGateway]);
                $__gwType = strtolower((string) ($__gwRow['type'] ?? ''));
            }
            // An external gateway = NOT internal_wallet and not one of the on-invoice
            // settle methods (pay_later / bank_transfer / cash / manual). Those keep a
            // row at submit like wallet. A real card/bank gateway (paystack/stripe/…)
            // with a non-wallet type is the deferrable one.
            $__nonDeferTypes = ['internal_wallet', 'pay_later', 'pay_small_small', 'bank_transfer', 'cash', 'manual_payment', 'voucher', 'invoice'];
            if (!$__isAgentActor && $__gwType !== '' && !in_array($__gwType, $__nonDeferTypes, true)) {
                $__deferToPayment = true;
            }
        } catch (\Throwable $__e) {
            // Any resolution error → fail SAFE to the legacy behaviour (create the row
            // now). Never let the defer decision break a booking.
            error_log('flight submit defer-decision: ' . $__e->getMessage());
            $__deferToPayment = false;
        }

        if ($__deferToPayment) {
            // DEFER: stash the ready-to-insert row payload INTO the draft, do NOT
            // create the bookings row. /payment/process will create it from here at
            // the payment-intent moment. Return success so the client proceeds to pay.
            try {
                $__draftData = is_array($draftData ?? null) ? $draftData : (json_decode($draft['data'] ?? '[]', true) ?: []);
                $__draftData['pending_booking_row'] = $flightBookingRowPayload;
                $__draftData['pending_invoice_id']  = $invoiceId;
                // Context the pay-intent row-creation needs to replicate the submit's
                // post-insert side-effects (promo/discount usage recording). Only the
                // small, serialisable facts — not objects.
                $__draftData['pending_ctx'] = [
                    'promo_code'     => $promoCodeStr ?? '',
                    'promo_discount' => (float) ($promoDiscount ?? 0),
                    'promo_data'     => is_array($promoData ?? null) ? $promoData : null,
                    'auto_discount'  => (float) ($autoDiscount ?? 0),
                    'discount_row'   => is_array($discountRow ?? null) ? $discountRow : null,
                    'user_id'        => (string) ($userId ?? ''),
                    'email'          => (string) ($primaryGuest['email'] ?? ''),
                    'base_currency'  => (string) ($baseCurrency ?? ''),
                ];
                $db->update('logs_bookings', ['data' => json_encode($__draftData)], ['hash' => $input['booking_hash']]);
            } catch (\Throwable $__e) {
                // If we cannot stash the payload, fail safe: create the row the old way
                // rather than losing the booking.
                error_log('flight submit defer-stash failed, creating row: ' . $__e->getMessage());
                $__deferToPayment = false;
            }
        }

        if ($__deferToPayment) {
            // No row created. Tell the client to open payment for this invoice_id;
            // the row is born at /payment/process from the stashed payload.
            ob_clean();
            echo json_encode([
                'success'       => true,
                'invoice_id'    => $invoiceId,
                'booking_hash'  => $input['booking_hash'],
                'defer_payment' => true,
                'redirect_url'  => null,
                'message'       => 'Proceed to payment',
            ]);
            exit;
        }

        // WALLET / AGENT path (or fail-safe): create the row now, as before.
        $db->insert('bookings', $flightBookingRowPayload);

        $bookingId = $db->id();

        if ($bookingId) {
            // DELETE THE DRAFT (replay / double-booking guard). Without this, the same
            // 16-char booking_hash can be POSTed repeatedly, each creating a NEW unpaid
            // bookings row + invoice for one draft (inventory/notification spam + a
            // double-booking vector). The mobile submit already deletes it
            // (app/routes/api/flights/bookingRoutes.php:982); the web path did not.
            // Delete once the booking row is confirmed created so a retry finds no draft.
            if (!empty($input['booking_hash'])) {
                $db->delete('logs_bookings', ['hash' => $input['booking_hash']]);
            }
            // Record promo code usage (idempotent per invoice; bumps used_count +
            // writes the per-user ledger row that enforces per_user_limit).
            if (!empty($promoCodeStr) && $promoDiscount > 0 && $promoData && function_exists('recordPromoUsage')) {
                recordPromoUsage($db, $promoData, (string) $invoiceId, $userId ?? null, $primaryGuest['email'] ?? null, (float) $promoDiscount, 'flights', (string) $baseCurrency);
            }
            // Record auto-discount use (bumps discounts.used_count).
            if ($autoDiscount > 0 && $discountRow && function_exists('discount_record_use')) {
                discount_record_use($db, $discountRow);
            }
            // LAYER A (no-booking-before-payment): do NOT fire the "booking confirmed"
            // webhook or generate the e-ticket PDF for an UNPAID order at submit. The
            // flights.booking.confirmed webhook routes to app/webhooks/flights/booking.php
            // which sends the customer a "Booking Received" email + PDF (NOTIFY::booking) —
            // that was going out BEFORE any payment (the owner's "booking without payment").
            // These now run ONLY after payment verifies: handle_payment_callback calls
            // pg_notify_customer_paid, and app/webhooks/flights/payment.php regenerates BOTH
            // the invoice + e-ticket PDFs and sends them (payment.php:52-53,82). So nothing
            // is lost — the premature, pre-payment notification is simply removed.
            // (Was: triggerWebhook flights.booking.confirmed + GENERATE_BOOKING_PDF +
            //  flights.invoice.pdf_generated webhook — all moved to the paid path.)

            // ================================================================
            // SEND NOTIFICATIONS USING NOTIFY LIBRARY
            // ================================================================
            
            // Prepare notification data
            $notifyBookingData = [
                'invoice_id' => $invoiceId,
                'amount' => $finalTotalBase,
                'currency' => $baseCurrency,
                'payment_status' => 'unpaid',
                'module_type' => 'Flight',
                'from' => $flightData['from'] ?? '',
                'to' => $flightData['to'] ?? '',
                'date' => $flightData['departure_date'] ?? date('Y-m-d'),
                'departure_date' => $flightData['departure_date'] ?? date('Y-m-d'),
                'flight_number' => $flightData['flight_number'] ?? ($flightData['routes'][0]['flight_number'] ?? ''),
                'airline_name' => $flightData['airline_name'] ?? ($flightData['routes'][0]['airline_name'] ?? ''),
                'booking_data' => $bookingDataJson,
                'booking_status' => 'pending',
                'currency_markup' => $baseCurrency,
                'price_markup' => $finalTotalBase
            ];

            // Send to Customer & Admin - HANDLED BY WEBHOOK
            // NOTIFY::booking('flights', [
            //     'email' => $primaryGuest['email'] ?? '',
            //     'phone' => $primaryGuest['phone'] ?? '',
            //     'first_name' => $primaryGuest['first_name'] ?? '',
            //     'last_name' => $primaryGuest['last_name'] ?? '',
            //     'country_code' => $primaryGuest['country_code'] ?? $primaryGuest['phone_country_code'] ?? ''
            // ], $notifyBookingData, $pdfPath);
            
            // ✅ SEND NOTIFICATION TO FLIGHT OWNER (If manual flight)
            try {
                $flightId = $flightData['id'] ?? $flightData['flight_id'] ?? 0;
                
                if ($flightId > 0) {
                    $flightInfo = $db->get('flights', ['user_id'], ['id' => $flightId]);
                    
                    if (!empty($flightInfo['user_id'])) {
                        $ownerDetails = $db->get('users', ['first_name', 'last_name', 'email', 'phone', 'phone_country_code'], ['user_id' => $flightInfo['user_id']]);
                        
                        if ($ownerDetails) {
                            NOTIFY::vendor('flights', $ownerDetails, $notifyBookingData);
                        }
                    }
                }
            } catch (Exception $e) {
                error_log("Failed to send flight owner notification: " . $e->getMessage());
            }
            
            // Let the (possibly guest) session that created this invoice view it —
            // otherwise enforceInvoiceAccess() bounces them to /login on their own
            // fresh invoice (see grantInvoiceSessionOwnership()).
            if (function_exists('grantInvoiceSessionOwnership')) {
                grantInvoiceSessionOwnership($invoiceId);
            }

            // AGENT ROUTING: when the booker is a travel agent (or active agency
            // staff), the booking lands UNPAID and must be settled from the AGENCY
            // WALLET via /agent/booking/{inv}/pay — NOT the customer invoice, whose
            // wallet widget reads the customer balance (shows 0 for the agency) and
            // dead-ends them at "insufficient balance". Send agents straight to the
            // wallet-settle page so the booking flow completes. Non-agents keep the
            // normal invoice redirect. (Guarded: agent_acting_context is loaded in
            // config.php; is_admin is excluded so admins see the invoice as before.)
            $agentRedirect = '';
            if (function_exists('agent_acting_context')) {
                try {
                    $__actx = agent_acting_context($db);
                    if ($__actx !== null && empty($__actx['is_admin'])) {
                        // Stamp agency attribution at CREATION so STAFF bookings (user_id
                        // != owner) are visible + settlable by the agency — not just the
                        // owner's own. Then route to the wallet-pay page.
                        if (function_exists('agent_stamp_booking_attribution')) { agent_stamp_booking_attribution($db, (string)$invoiceId); }
                        $agentRedirect = root . 'agent/booking/' . rawurlencode($invoiceId) . '/pay';
                    }
                } catch (\Throwable $e) { error_log('flight submit agent redirect: ' . $e->getMessage()); }
            }

            ob_clean();
            echo json_encode([
                'success' => true,
                'booking_id' => $bookingId,
                'invoice_id' => $invoiceId,
                'redirect_url' => $agentRedirect !== '' ? $agentRedirect : null,
                'message' => 'Booking created successfully'
            ]);
        } else {
            throw new Exception('Failed to create booking');
        }

    } catch (Exception $e) {
        error_log("FLIGHT BOOKING SUBMIT ERROR: " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
        http_response_code(400);
        ob_clean();
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
    }
    exit;
});
