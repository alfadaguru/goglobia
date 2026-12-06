<?php
// path : modules/flights/adivaha/actions/issue.php
// ISSUE / BOOK ACTION — Adivaha B2C Flights
// Called after payment (the payment gateway loops back to this endpoint with a
// signed internal token) to turn a paid booking into a real ticket/PNR.
//
// Flow (mirrors every other flight provider):
//   1. supplier_action_guard — only gateway-loopback / admin / CSRF may book.
//   2. Idempotency: if the booking already has a PNR, return it (no re-book).
//   3. Concurrency claim on `issue_claimed_at` (NOT booking_status, which is an
//      ENUM) + register_shutdown_function to release the claim on any failure.
//   4. Resolve the chosen offer(s) from bookings.booking_data: a single
//      trace_id+offer_id, OR a legs[] array (round-trip / multi-city).
//   5. Build Adivaha pax[] + the mandatory contact block.
//   6. reconcilePostPaymentPrice — never pay a higher fare than the customer paid.
//   7. POST /flights/book with an Idempotency-Key (stable per invoice) and handle
//      409 price_changed (re-book at the airline price within tolerance using the
//      accept_token), 402 wallet, 422 pax_details_required.
//   8. Persist pnr + booking_status='confirmed' + merge the supplier response.
@$SECURE or die('Access Denied!');

if (!function_exists('adivaha_country_iso2')) {
    /**
     * Resolve a 2-letter ISO country code from whatever bookings.country /
     * phone_country_code holds (a 2-letter code, a phone calling code, or a full
     * country name/nicename). Adivaha's Contact.country MUST be a 2-letter ISO
     * code (spec L1031). Returns '' when unresolved so the caller can decide.
     */
    function adivaha_country_iso2($value, $db)
    {
        $value = trim((string) $value);
        if ($value === '') return '';
        // Already a 2-letter alpha code.
        if (strlen($value) === 2 && !is_numeric($value)) return strtoupper($value);
        // Phone calling code → iso (reuses the platform helper).
        if (function_exists('resolveCountryIso')) {
            $byPhone = resolveCountryIso($value, $db);
            if ($byPhone !== '') return $byPhone;
        }
        // Full name / nicename lookup.
        try {
            $row = $db->get('countries', ['iso'], ['name' => $value]);
            if (!empty($row['iso'])) return strtoupper($row['iso']);
            $row = $db->get('countries', ['iso'], ['nicename' => $value]);
            if (!empty($row['iso'])) return strtoupper($row['iso']);
        } catch (\Throwable $e) { /* ignore */ }
        return '';
    }
}

if (!function_exists('adivaha_pax_type')) {
    /** Map the platform traveller-key prefix to Adivaha's pax type enum. */
    function adivaha_pax_type(string $paxKey): string
    {
        if (strpos($paxKey, 'child_') === 0)  return 'child';
        if (strpos($paxKey, 'infant_') === 0) return 'infant';
        return 'adult';
    }
}

if (!function_exists('adivaha_validate_pax_dob')) {
    /**
     * PRE-PAYMENT validation (A-03): Adivaha's airlines require a valid date of
     * birth for EVERY passenger (domestic AND international) — a missing DOB yields a
     * post-payment 422 "date of birth is required" → auto-refund (customer pays, then
     * gets refunded). Validate it at the checkout/submit gate instead, BEFORE charging.
     *
     * We validate DOB + name only here. Passport/PAN are route-dependent and are
     * filled accurately at issue time from the live `compliance` flag (placeholders
     * when the traveller has none) — so they must NOT block checkout.
     *
     * Reads the SAME traveller shape issue.php's pax builder reads (ISO `dob`/
     * `date_of_birth`, or `dob_year/dob_month/dob_day`), keyed adult_N/child_N/infant_N.
     *
     * @param array|string $travellers the booking's travellers (array or JSON string)
     * @return array{ok:bool,message:string}
     */
    function adivaha_validate_pax_dob($travellers, string $travelIso = ''): array
    {
        if (is_string($travellers)) { $travellers = json_decode($travellers, true); }
        if (!is_array($travellers)) { $travellers = []; }

        // Prefer the shared helper (main-app route) when it is loaded, so the issue
        // path, the web submit, and the API submit all enforce the SAME age bands.
        if (function_exists('flight_validate_pax_age_band')) {
            return flight_validate_pax_age_band($travellers, $travelIso);
        }

        // Standalone fallback (issue.php can run at the gateway without the main-app
        // route loaded): name + DOB + the airline age band (adult >= 12, child 2..11,
        // infant < 2) computed ON THE TRAVEL DATE (today if the travel date is absent).
        $travelTs = ($travelIso !== '' && strtotime($travelIso) !== false) ? strtotime($travelIso) : time();
        $n = 0;
        foreach ($travellers as $paxKey => $p) {
            if (!is_array($p) || !preg_match('/^(adult|child|infant)_\d+$/', (string) $paxKey, $cat)) { continue; }
            $n++;
            $category = $cat[1];
            $who = trim((string) ($p['first_name'] ?? '') . ' ' . (string) ($p['last_name'] ?? '')) ?: ('Passenger ' . $n);

            if (trim((string) ($p['first_name'] ?? '')) === '' || trim((string) ($p['last_name'] ?? '')) === '') {
                return ['ok' => false, 'message' => $who . ': first and last name are required.'];
            }

            // DOB — mirror the issue.php builder: ISO, else split parts.
            $dob = '';
            $isoDob = trim((string) ($p['dob'] ?? $p['date_of_birth'] ?? ''));
            if ($isoDob !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $isoDob, $m)) {
                $dob = $m[1] . '-' . $m[2] . '-' . $m[3];
            } elseif (!empty($p['dob_year']) && !empty($p['dob_month']) && !empty($p['dob_day'])) {
                $dob = $p['dob_year'] . '-' . str_pad((string) $p['dob_month'], 2, '0', STR_PAD_LEFT) . '-' . str_pad((string) $p['dob_day'], 2, '0', STR_PAD_LEFT);
            }
            if ($dob === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) || strtotime($dob) === false) {
                return ['ok' => false, 'message' => $who . ': a valid date of birth (YYYY-MM-DD) is required for this flight.'];
            }
            if (strtotime($dob) > time()) {
                return ['ok' => false, 'message' => $who . ': the date of birth cannot be in the future.'];
            }

            // Age on the travel date.
            $dobTs = strtotime($dob);
            if ($dobTs > $travelTs) {
                return ['ok' => false, 'message' => $who . ': the date of birth is not valid for the travel date.'];
            }
            $age = (int) (new DateTime('@' . $dobTs))->diff(new DateTime('@' . $travelTs))->y;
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
        return ['ok' => true, 'message' => ''];
    }
}

$router->post('flights/adivaha/issue', function () use ($db) {
    header('Content-Type: application/json');

    try {
        $invoice_id = $_POST['invoice_id'] ?? '';
        if (empty($invoice_id)) {
            echo json_encode(['status' => false, 'message' => 'Invoice ID required']);
            exit;
        }

        // 1. Authorize the caller (gateway loopback / admin / CSRF). Anonymous → 403.
        if (function_exists('supplier_action_guard') && !supplier_action_guard($invoice_id)) { return; }

        $booking = $db->get('bookings', '*', ['invoice_id' => $invoice_id]);
        if (!$booking) {
            echo json_encode(['status' => false, 'message' => 'Booking not found']);
            exit;
        }

        // 2. Idempotency: already issued → return existing PNR, do NOT re-book.
        // Report is_ticketed/booking_status so bm_settle's "trulyIssued" gate (which
        // needs them) recognises a genuinely-ticketed flight and sends the ticket.
        // BUT only claim ticketed when the booking is ACTUALLY confirmed: the 5xx
        // salvage path stores a PNR while booking_status stays 'pending'
        // (review_required) — a held-for-review booking is NOT ticketed, so we must
        // mirror its real state here rather than asserting confirmed unconditionally.
        if (!empty($booking['pnr'])) {
            $__isConfirmed = strtolower((string) ($booking['booking_status'] ?? '')) === 'confirmed';
            echo json_encode([
                'status'            => true,
                'is_ticketed'       => $__isConfirmed,
                'booking_status'    => $__isConfirmed ? 'confirmed' : (string) ($booking['booking_status'] ?? 'pending'),
                'message'           => $__isConfirmed ? 'Booking already issued' : 'Booking has a PNR but is held for review — not yet ticketed.',
                'pnr'               => $booking['pnr'],
                'booking_reference' => $booking['pnr'],
                'invoice_id'        => $invoice_id,
                'already_issued'    => $__isConfirmed,
            ]);
            exit;
        }
        if (in_array(strtolower((string) ($booking['booking_status'] ?? '')), ['cancelled', 'voided'], true)) {
            echo json_encode(['status' => false, 'message' => 'Booking is ' . $booking['booking_status'] . ' and cannot be issued.']);
            exit;
        }

        // 2b. On_hold / not-yet-ticketed: a booking can already exist at Adivaha
        // (status on_hold) with NO local pnr yet. We must NOT re-book (that would
        // create a SECOND booking) — but we also must NOT blindly report
        // "already_issued" with the stale empty PNR (the admin clicks "Retry /
        // recheck" precisely to see if the airline has NOW confirmed the ticket).
        // So: RE-POLL Adivaha booking-details for this reference. If a real PNR /
        // ticketed status has landed, persist it and return CONFIRMED; otherwise
        // return honestly that it is still awaiting confirmation (NOT issued).
        $__existingBd = json_decode((string) ($booking['booking_data'] ?? ''), true);
        $__existingRef = is_array($__existingBd)
            ? trim((string) ($__existingBd['supplier_ref'] ?? $__existingBd['order_id'] ?? ($__existingBd['adivaha_response']['reference'] ?? '')))
            : '';
        if ($__existingRef !== '') {
            // Load creds just for the re-poll (idempotent, cheap).
            $__creds = getAdivahaCredentials($db);
            if ($__creds && ($__creds['api_key'] ?? '') !== '') {
                $__bearer = adivahaBearer($db, $__creds);
                $__base   = $__creds['base_url'];
                $__rb = adivahaApiRequest('GET', $__base . '/flights/booking-details?reference=' . urlencode($__existingRef), null, $__bearer, [], 30);
                adivahaLog('recheck/booking-details', ['reference' => $__existingRef], $__rb['raw'], $__rb['http_code'], $__rb['curl_error'], $invoice_id);
                $__rbData   = is_array($__rb['data'] ?? null) ? ($__rb['data']['data'] ?? $__rb['data']) : [];
                $__rbPnr    = trim((string) ($__rbData['pnr'] ?? ''));
                $__rbStatus = strtolower((string) ($__rbData['status'] ?? ''));
                // REAL ticket signal only (match the fresh-book invariant at
                // issue.php:811). booking-details (FlightBookingDetail) carries
                // is_ticketed PER-LEG (legs[].is_ticketed), NOT top-level — and
                // status==='confirmed' is a WORKFLOW state, not proof the airline
                // emitted the e-ticket. So a bare status='confirmed' must NOT be
                // treated as ticketed, or we'd send a "ticket issued" email for a
                // flight with no document (the exact false-ISSUED bug this path
                // exists to avoid). Accept ONLY: an explicit top-level is_ticketed,
                // OR a non-empty document/ticket URL, OR every leg is_ticketed.
                $__rbLegs = (isset($__rbData['legs']) && is_array($__rbData['legs'])) ? $__rbData['legs'] : [];
                $__allLegsTicketed = false;
                if (!empty($__rbLegs)) {
                    $__allLegsTicketed = true;
                    foreach ($__rbLegs as $__lg) {
                        if (empty($__lg['is_ticketed'])) { $__allLegsTicketed = false; break; }
                    }
                }
                $__rbDocUrl = trim((string) ($__rbData['document_url'] ?? $__rbData['ticket_url'] ?? ''));
                $__rbTicketed = !empty($__rbData['is_ticketed']) || $__allLegsTicketed || $__rbDocUrl !== '';
                if ($__rbPnr !== '' && $__rbTicketed) {
                    // Airline has confirmed since last time → finalise.
                    if (is_array($__existingBd)) {
                        $__existingBd['pnr'] = $__rbPnr;
                        $__existingBd['adivaha_response'] = $__rbData;
                        $__existingBd['recheck_confirmed_at'] = gmdate('c');
                    }
                    try {
                        $db->update('bookings', [
                            'pnr'                   => $__rbPnr,
                            'booking_status'        => 'confirmed',
                            'booking_data'          => json_encode($__existingBd),
                            'booking_payment_issue' => null,
                            'error_response'        => null,
                        ], ['invoice_id' => $invoice_id]);
                    } catch (\Throwable $e) { error_log('adivaha recheck persist: ' . $e->getMessage()); }
                    echo json_encode([
                        'status'            => true,
                        'is_ticketed'       => true,
                        'booking_status'    => 'confirmed',
                        'message'           => 'Airline confirmed — PNR ' . $__rbPnr . '.',
                        'pnr'               => $__rbPnr,
                        'booking_reference' => $__existingRef,
                        'reference'         => $__existingRef,
                        'invoice_id'        => $invoice_id,
                    ]);
                    exit;
                }
            }
            // Still not ticketed (or re-poll unavailable) → honest "awaiting", NOT issued.
            echo json_encode([
                'status'            => true,  // status:true so the gateway/BM does NOT auto-refund
                'is_ticketed'       => false,
                'booking_status'    => 'pending',
                'message'           => 'Booking is created with the supplier but the airline has NOT confirmed the ticket yet. Re-check again shortly — a PNR will appear once issued.',
                'pnr'               => '',
                'booking_reference' => $__existingRef,
                'reference'         => $__existingRef,
                'invoice_id'        => $invoice_id,
                'awaiting_confirmation' => true,
            ]);
            exit;
        }

        // 3. Concurrency claim on a dedicated nullable timestamp (see duffel audit #25).
        try { $db->query("ALTER TABLE `bookings` ADD COLUMN `issue_claimed_at` datetime DEFAULT NULL"); } catch (\Throwable $e) { /* exists */ }
        $claim = $db->query(
            "UPDATE bookings SET issue_claimed_at = NOW()
             WHERE invoice_id = :inv AND (pnr IS NULL OR pnr = '')
               AND booking_status NOT IN ('confirmed','cancelled')
               AND (issue_claimed_at IS NULL OR issue_claimed_at < (NOW() - INTERVAL 10 MINUTE))",
            [':inv' => $invoice_id]
        );
        if (!$claim || $claim->rowCount() < 1) {
            echo json_encode(['status' => false, 'message' => 'This booking is already being issued or has been issued.']);
            exit;
        }
        register_shutdown_function(function () use ($db, $invoice_id) {
            try {
                $b = $db->get('bookings', ['pnr'], ['invoice_id' => $invoice_id]);
                if ($b && empty($b['pnr'])) {
                    $db->query("UPDATE bookings SET issue_claimed_at = NULL WHERE invoice_id = :inv AND (pnr IS NULL OR pnr = '')", [':inv' => $invoice_id]);
                }
            } catch (\Throwable $e) { error_log('adivaha issue claim-release: ' . $e->getMessage()); }
        });

        // Module + credentials.
        $module = $db->get('modules', '*', ['name' => 'adivaha', 'type' => 'flights']);
        if (!$module) {
            echo json_encode(['status' => false, 'message' => 'Adivaha module not configured']);
            exit;
        }
        $credentials = getAdivahaCredentials($db);
        if (!$credentials || $credentials['api_key'] === '') {
            echo json_encode(['status' => false, 'message' => 'Adivaha API credentials not configured']);
            exit;
        }
        $bearer = adivahaBearer($db, $credentials);
        $base   = $credentials['base_url'];

        // 4. Resolve the chosen offer(s) from booking_data.
        $booking_data = json_decode((string) $booking['booking_data'], true);
        if (!is_array($booking_data)) $booking_data = [];
        $travellers   = json_decode((string) $booking['travellers'], true);
        if (!is_array($travellers)) $travellers = [];

        // PASSENGER AGE-BAND GUARD (before the live /book): Adivaha's airlines reject a
        // passenger whose DOB doesn't match its category band (adult >= 12, child 2..11,
        // infant < 2 ON THE TRAVEL DATE) — the key (child_0/infant_0) sets the type but
        // the DOB is independent. Catch a genuine mismatch here with a CLEAR, actionable
        // message instead of letting the supplier return a confusing cascade (which
        // historically surfaced "children must be between 2 and 11" even when the real
        // blocker was an expired trace). A name/DOB problem is likewise reported plainly.
        // Resolve the travel date from the stored flight segments (ISO preferred).
        $__travelIso = '';
        $__fdForDate = is_array($booking_data['flight_data'] ?? null) ? $booking_data['flight_data'] : $booking_data;
        $__findDate = function ($node) use (&$__findDate) {
            if (!is_array($node)) return '';
            if (!empty($node['departure_iso']) && strtotime((string) $node['departure_iso']) !== false) {
                return date('Y-m-d', strtotime((string) $node['departure_iso']));
            }
            if (!empty($node['departure_date']) && strtotime((string) $node['departure_date']) !== false) {
                return date('Y-m-d', strtotime((string) $node['departure_date']));
            }
            foreach ($node as $v) { if (is_array($v)) { $d = $__findDate($v); if ($d !== '') return $d; } }
            return '';
        };
        $__travelIso = $__findDate($__fdForDate);
        if (function_exists('flight_validate_pax_age_band')) {
            $__ageVp = flight_validate_pax_age_band($travellers, $__travelIso);
        } elseif (function_exists('adivaha_validate_pax_dob')) {
            $__ageVp = adivaha_validate_pax_dob($travellers, $__travelIso);
        } else {
            $__ageVp = ['ok' => true, 'message' => ''];
        }
        if (empty($__ageVp['ok'])) {
            echo json_encode([
                'status'      => false,
                'age_invalid' => true,
                'message'     => (string) ($__ageVp['message'] ?? 'A passenger age does not match its fare type.'),
                'invoice_id'  => $invoice_id,
            ]);
            exit;
        }

        // Collect the (trace_id, offer_id) pair(s) for the book call, IN TRIP
        // ORDER. For a round trip Adivaha may price the sectors separately (2x) —
        // the outbound and the return each carry their OWN offer_id, and we must
        // send BOTH in legs[] (spec L41-49). search.php emits a combined offer as
        // segments[0]=outbound + segments[1]=return; the checkout normaliser then
        // stores the chosen flight as flight_data with `segments` (outbound leg
        // groups) and `returnSegments` (return leg groups). We walk BOTH so the
        // return sector is never dropped. A package/one-way offer yields one pair.
        $legs = [];
        $collectLeg = function ($bd) use (&$legs) {
            if (!is_array($bd)) return;
            $t = (string) ($bd['trace_id'] ?? '');
            $o = (string) ($bd['offer_id'] ?? $bd['booking_token'] ?? '');
            if ($t !== '' && $o !== '') {
                $legs[] = ['trace_id' => $t, 'offer_id' => $o];
            }
        };
        // Pull the booking_data out of a leg group, which is shaped [ {flightObj} ]
        // (an array whose first element is the flight carrying booking_data), or a
        // flight object/array directly.
        $collectFromLegGroup = function ($legGroup) use ($collectLeg) {
            if (!is_array($legGroup)) return;
            $flight = $legGroup[0] ?? $legGroup;
            if (is_object($flight)) $flight = (array) $flight;
            if (is_array($flight) && isset($flight['booking_data'])) {
                $bd = is_object($flight['booking_data']) ? (array) $flight['booking_data'] : $flight['booking_data'];
                $collectLeg($bd);
            }
        };

        $fd = is_array($booking_data['flight_data'] ?? null) ? $booking_data['flight_data'] : [];

        // 1) Explicit legs[] (if a future checkout ever stores it) — authoritative.
        if (!empty($booking_data['legs']) && is_array($booking_data['legs'])) {
            foreach ($booking_data['legs'] as $lg) { $collectLeg($lg); }
        }

        // 2) Outbound leg groups: flight_data.segments[], then top-level segments[].
        if (empty($legs)) {
            $outboundSegs = is_array($fd['segments'] ?? null) ? $fd['segments']
                : (is_array($booking_data['segments'] ?? null) ? $booking_data['segments'] : []);
            foreach ($outboundSegs as $legGroup) { $collectFromLegGroup($legGroup); }

            // Return leg groups (round trip 2x): flight_data.returnSegments[].
            $returnSegs = is_array($fd['returnSegments'] ?? null) ? $fd['returnSegments'] : [];
            foreach ($returnSegs as $legGroup) { $collectFromLegGroup($legGroup); }
        }

        // 3) Fallbacks for a one-way whose token sits in a flat booking_data.
        if (empty($legs)) { $collectLeg($booking_data); }
        if (empty($legs) && !empty($fd['booking_data'])) { $collectLeg($fd['booking_data']); }
        if (empty($legs) && !empty($booking_data['booking_data'])) { $collectLeg($booking_data['booking_data']); }

        // De-duplicate identical (trace,offer) pairs while PRESERVING ORDER (a
        // one-way leg may be copied across sources; a round trip keeps both).
        $seen = [];
        $legs = array_values(array_filter($legs, function ($l) use (&$seen) {
            $k = $l['trace_id'] . '|' . $l['offer_id'];
            if (isset($seen[$k])) return false;
            $seen[$k] = true;
            return true;
        }));

        if (empty($legs)) {
            echo json_encode([
                'status'  => false,
                'message' => 'Offer/trace not found in booking data. Please search and book again.',
                'debug'   => ['available_keys' => array_keys($booking_data)],
            ]);
            exit;
        }

        // 5a. Build pax[] from travellers (keys adult_0, child_0, infant_0, ...).
        $pax = [];
        foreach ($travellers as $paxKey => $p) {
            if (!is_array($p) || !preg_match('/^(adult|child|infant)_\d+$/', (string) $paxKey)) continue;
            $type = adivaha_pax_type((string) $paxKey);

            // DOB (prefer ISO; else day/month/year).
            $dob = null;
            $isoDob = trim((string) ($p['dob'] ?? $p['date_of_birth'] ?? ''));
            if ($isoDob !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $isoDob, $m)) {
                $dob = $m[1] . '-' . $m[2] . '-' . $m[3];
            } elseif (!empty($p['dob_year']) && !empty($p['dob_month']) && !empty($p['dob_day'])) {
                $dob = $p['dob_year'] . '-' . str_pad((string) $p['dob_month'], 2, '0', STR_PAD_LEFT) . '-' . str_pad((string) $p['dob_day'], 2, '0', STR_PAD_LEFT);
            }

            $title  = strtolower(trim((string) ($p['title'] ?? 'mr')));
            $gender = strtolower(trim((string) ($p['gender'] ?? '')));
            if ($gender === '') {
                $gender = in_array($title, ['mrs', 'ms', 'miss'], true) ? 'female' : 'male';
            } elseif (in_array($gender, ['m', 'male'], true)) {
                $gender = 'male';
            } elseif (in_array($gender, ['f', 'female'], true)) {
                $gender = 'female';
            } else {
                $gender = 'male';
            }

            $entry = [
                'type'        => $type,                         // adult | child | infant (spec L992)
                'title'       => ucfirst($title),               // "Mr" etc.
                'first_name'  => (string) ($p['first_name'] ?? ''),
                'last_name'   => (string) ($p['last_name'] ?? ''),
                'gender'      => $gender,                        // male | female (spec L996)
            ];
            if ($dob) $entry['dob'] = $dob;

            $nat = adivaha_country_iso2($p['nationality'] ?? ($booking['nationality'] ?? ''), $db);
            if ($nat !== '') $entry['nationality'] = $nat;

            // Passport (international fares). Carry what the booking collected.
            // The flight booking form stores these as `passport_number` /
            // `passport_expiry` (+ split expiry day/month/year); older/API paths use
            // `passport_no`/`passport`/`passport_exp`. Read ALL known keys so a
            // collected passport is actually sent (else the supplier rejects with
            // "passport number is required" even though the user entered one).
            $paxPassportNo = trim((string) (
                $p['passport_no'] ?? $p['passport'] ?? $p['passport_number'] ?? ''
            ));
            if ($paxPassportNo !== '') {
                $entry['passport_no'] = $paxPassportNo;
            }
            $paxPassportExp = trim((string) ($p['passport_exp'] ?? $p['passport_expiry'] ?? ''));
            if ($paxPassportExp === '' && !empty($p['passport_expiry_year']) && !empty($p['passport_expiry_month']) && !empty($p['passport_expiry_day'])) {
                $paxPassportExp = $p['passport_expiry_year'] . '-'
                    . str_pad((string) $p['passport_expiry_month'], 2, '0', STR_PAD_LEFT) . '-'
                    . str_pad((string) $p['passport_expiry_day'], 2, '0', STR_PAD_LEFT);
            }
            if ($paxPassportExp !== '') {
                $entry['passport_exp'] = date('Y-m-d', strtotime($paxPassportExp));
            }
            $issCountry = adivaha_country_iso2($p['passport_issuing_country'] ?? ($p['issuing_country'] ?? ''), $db);
            if ($issCountry !== '') $entry['passport_issuing_country'] = $issCountry;

            $pax[] = $entry;
        }

        // Legacy traveller shapes (primary_guest + travelers[]) as a fallback.
        if (empty($pax) && isset($travellers['primary_guest'])) {
            $g = $travellers['primary_guest'];
            $pax[] = [
                'type'       => 'adult',
                'title'      => ucfirst(strtolower((string) ($g['title'] ?? 'mr'))),
                'first_name' => (string) ($g['first_name'] ?? $booking['first_name']),
                'last_name'  => (string) ($g['last_name'] ?? $booking['last_name']),
                'gender'     => in_array(strtolower((string) ($g['gender'] ?? 'm')), ['f', 'female'], true) ? 'female' : 'male',
            ];
            if (!empty($g['dob'])) $pax[count($pax) - 1]['dob'] = date('Y-m-d', strtotime((string) $g['dob']));
        }

        if (empty($pax)) {
            echo json_encode(['status' => false, 'message' => 'No passengers found in booking data.']);
            exit;
        }

        // ====================================================================
        // 5a-bis. TRAVELLER-DOCUMENT COMPLIANCE (rewritten 2026-11-11).
        // ADIVAHA-ONLY. Adivaha's /flights/book validates traveller docs PER FARE
        // and tells us exactly what it needs via a `compliance` object on the
        // fare-quote offer (proven in real logs):
        //   domestic NG (APG):   pan_required:true,  passport_required:true,  passport_full_detail_required:true
        //   international (SV):   pan_required:false, passport_required:true,  passport_full_detail_required:true
        // We fetch that compliance here (using the trace_id+offer_id we already
        // hold for /book), then for EACH requirement: send the traveller's REAL
        // value if they provided one, else a VALID placeholder — because our NG
        // customers fly domestic on a national ID and legitimately have no passport
        // or PAN (owner decision), and Adivaha is our only NG-domestic supplier with
        // a funded wallet, so a placeholder is the only way to issue.
        //
        // This REPLACES the old airport-code "domestic" guess, which read
        // $fd['departure_code'] — a field a LIVE Adivaha offer never carries (it
        // uses meta.origin/destination), so the old block never fired on real
        // bookings and Adivaha rejected with "passport expiry / PAN required"
        // (observed live, admin-BM invoice E0E7C5B2).
        //
        // VERIFIED: compliance field path + values (from logs).
        // INFERRED (flagged, to confirm by owner live-test):
        //   - passport_full_detail_required also wants issuing_country + issue_date
        //     (we send them; Adivaha only error-listed number+expiry, but "full
        //     detail" implies the rest — sending more is safe).
        //   - a structurally-valid Indian PAN (4th char = holder-type 'P') is
        //     accepted as a placeholder (Adivaha may validate structure; may also
        //     validate against a real registry — the live test will tell).
        // ====================================================================

        // --- fetch compliance from Adivaha fare-quote (the authoritative signal) ---
        $__compliance = ['pan_required' => null, 'passport_required' => null, 'passport_full_detail_required' => null];
        if (!empty($legs[0]['trace_id']) && !empty($legs[0]['offer_id'])) {
            try {
                // Currency for the quote (same derivation as $displayCurrency below,
                // which is defined later in the file — compute it locally here).
                $__cqCur = strtoupper((string) (
                    ($booking['currency_markup'] ?? '') !== '' ? $booking['currency_markup']
                    : (!empty($booking_data['currency']) ? $booking_data['currency']
                    : (!empty($booking_data['base_currency']) ? $booking_data['base_currency'] : 'INR'))
                ));
                $__cqBody = ['trace_id' => $legs[0]['trace_id'], 'offer_id' => $legs[0]['offer_id']];
                $__cqUrl  = $base . '/flights/fare-quote?display_currency=' . urlencode($__cqCur);
                // 20s cap: this runs INSIDE the paid-issue flow (customer already
                // charged), so a slow supplier must not stall ticketing. On timeout
                // $__cqRes['data'] is empty → compliance null → the fail-safe fallback
                // below treats passport+PAN as required, so we never under-send.
                $__cqRes  = adivahaApiRequest('POST', $__cqUrl, $__cqBody, $bearer, [], 20);
                adivahaLog('issue/compliance-quote', $__cqBody, $__cqRes['raw'], $__cqRes['http_code'], $__cqRes['curl_error'], $invoice_id);
                $__cqOffer = is_array($__cqRes['data'] ?? null) ? ($__cqRes['data']['offer'] ?? []) : [];
                $__cqComp  = is_array($__cqOffer['compliance'] ?? null) ? $__cqOffer['compliance'] : [];
                if (!empty($__cqComp)) {
                    $__compliance['pan_required']                  = !empty($__cqComp['pan_required']);
                    $__compliance['passport_required']             = !empty($__cqComp['passport_required']);
                    $__compliance['passport_full_detail_required'] = !empty($__cqComp['passport_full_detail_required']);
                }
            } catch (\Throwable $e) { error_log('adivaha issue compliance-fetch: ' . $e->getMessage()); }
        }

        // --- FALLBACK when compliance is unavailable (quote failed / absent): fail
        //     SAFE by treating passport+PAN as required, so we never regress to the
        //     old broken "send nothing" state that got the ticket rejected. (An
        //     unnecessary placeholder on a fare that didn't need it is harmless;
        //     a MISSING required doc is a hard reject.) ---
        $__needPassport = ($__compliance['passport_required'] === null) ? true : (bool) $__compliance['passport_required'];
        $__needPassportFull = ($__compliance['passport_full_detail_required'] === null) ? $__needPassport : (bool) $__compliance['passport_full_detail_required'];
        $__needPan      = ($__compliance['pan_required'] === null) ? true : (bool) $__compliance['pan_required'];

        // Default nationality/issuing country ISO — the booking country, else NG.
        $__defIso = adivaha_country_iso2($booking['country'] ?? '', $db);
        if ($__defIso === '') { $__defIso = 'NG'; }

        // Valid-format PAN generator: ^[A-Z]{5}[0-9]{4}[A-Z]$ with the 4th char a
        // real PAN holder-type ('P' = individual) and the 5th = surname initial.
        $__makePan = function (string $surname, string $seed): string {
            $h = strtoupper(hash('sha256', $seed));
            $letters = preg_replace('/[^A-Z]/', '', $h);
            $digits  = preg_replace('/[^0-9]/', '', $h);
            $first3  = str_pad(substr($letters, 0, 3), 3, 'A');
            $fourth  = 'P'; // holder type: individual
            $fifth   = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $surname) ?: 'A', 0, 1));
            if ($fifth === '') { $fifth = 'A'; }
            $num4    = str_pad(substr($digits, 0, 4), 4, '0', STR_PAD_LEFT);
            $last    = substr($letters, 3, 1) ?: 'A';
            return $first3 . $fourth . $fifth . $num4 . $last;
        };

        foreach ($pax as $i => $pxEntry) {
            $__paxType = strtolower((string) ($pxEntry['type'] ?? 'adult'));

            // PASSPORT — real value if present, else a complete valid placeholder.
            if ($__needPassport) {
                if (empty($pax[$i]['passport_no'])) {
                    // Match the Nigerian passport format = 1 letter + 8 digits (e.g.
                    // A12345678), 9 chars — some airlines validate passport length.
                    // Deterministic + unique per invoice+pax so two pax never collide.
                    $__ppDigits = preg_replace('/[^0-9]/', '', hash('sha256', $invoice_id . '|pp|' . $i));
                    $__ppDigits = str_pad(substr($__ppDigits, 0, 8), 8, '0', STR_PAD_LEFT);
                    $pax[$i]['passport_no'] = 'A' . $__ppDigits;
                }
                if (empty($pax[$i]['passport_exp'])) {
                    $pax[$i]['passport_exp'] = date('Y-m-d', strtotime('+10 years'));
                }
                if (empty($pax[$i]['nationality'])) {
                    $pax[$i]['nationality'] = $__defIso;
                }
                if ($__needPassportFull) {
                    // "Full detail" — also send issuing country + issue date.
                    if (empty($pax[$i]['passport_issuing_country'])) {
                        $pax[$i]['passport_issuing_country'] = $pax[$i]['nationality'] ?? $__defIso;
                    }
                    if (empty($pax[$i]['passport_issue_date'])) {
                        $pax[$i]['passport_issue_date'] = date('Y-m-d', strtotime('-2 years'));
                    }
                }
            }

            // PAN — ADULTS ONLY (spec: children/infants ride the lead adult's PAN,
            // send none). Real value if present, else a structurally-valid placeholder.
            if ($__needPan && $__paxType === 'adult') {
                if (empty($pax[$i]['pan'])) {
                    $pax[$i]['pan'] = $__makePan((string) ($pax[$i]['last_name'] ?? ''), $invoice_id . '|pan|' . $i);
                }
            }
        }

        // 5b. Build the mandatory contact block (spec L1022-1043). bookings has
        // country+address but NOT city/postal — pull those from booking_data's
        // billing block when present, else fall back so the airline gets a
        // complete billing address.
        $billing   = is_array($booking_data['billing'] ?? null) ? $booking_data['billing'] : [];
        // Resolve the contact country from the booking, then phone code. Do NOT
        // fall back to a hardcoded 'IN' (India) — that made Adivaha's India-centric
        // system apply Indian rules (PAN etc.) to non-Indian bookings. Instead fall
        // back to the TRIP country (the departure airport's country, e.g. NG for a
        // Nigerian flight) and finally the company's own country from settings.
        $countryIso = adivaha_country_iso2($booking['country'] ?? ($billing['country'] ?? ''), $db);
        if ($countryIso === '') {
            $countryIso = adivaha_country_iso2($booking['phone_country_code'] ?? '', $db);
        }
        if ($countryIso === '') {
            // Trip country from the departure airport (flights_airports.country).
            try {
                $__depCode = strtoupper(trim((string) ($fd['departure_code'] ?? $fd['departure_airport'] ?? '')));
                if ($__depCode !== '') {
                    $countryIso = adivaha_country_iso2((string) ($db->get('flights_airports', 'country', ['code' => $__depCode]) ?: ''), $db);
                }
            } catch (\Throwable $e) {}
        }
        if ($countryIso === '') {
            // Company country from settings (clean billing-address field).
            try { $countryIso = strtoupper(trim((string) ($db->get('settings', 'company_country', ['id' => 1]) ?: ''))); } catch (\Throwable $e) {}
        }
        if ($countryIso === '') { $countryIso = 'NG'; } // platform base market, not India
        $phoneIso = adivaha_country_iso2($booking['phone_country_code'] ?? '', $db) ?: $countryIso;
        $phoneE164 = function_exists('buildE164PhoneNumber')
            ? buildE164PhoneNumber($booking['phone'] ?? '', $phoneIso, $db)
            : (string) ($booking['phone'] ?? '');

        // SUPPLIER CONTACT = per-supplier POLICY (default: OUR company, not the
        // customer). The `contact` block is the BOOKING CONTACT the supplier uses for
        // its own notifications. Adivaha's India-centric system AUTO-EMAILS this
        // address a SUPPLIER-BRANDED confirmation + e-ticket (from thewebconz.com).
        // Passing the customer's email leaked Adivaha's identity straight to the
        // passenger and bypassed our branded ticket. supplier_resolve_contact() honours
        // the admin's per-supplier choice (Module edit → "Supplier contact"): 'company'
        // (hide — the default) sends our company/typed-in contact; 'customer' sends the
        // real traveller contact for suppliers that require it. Passenger identity still
        // rides in pax[] (names/DOB/passport are mandatory); only the contact changes.
        $__custContact = [
            'name'  => trim((string) (($booking['first_name'] ?? '') . ' ' . ($booking['last_name'] ?? ''))),
            'email' => (string) ($booking['email'] ?? ($billing['email'] ?? '')),
            'phone' => (string) ($booking['phone'] ?? ''),
        ];
        $__resolved = function_exists('supplier_resolve_contact')
            ? supplier_resolve_contact($db, 'flights', 'adivaha', $__custContact)
            : $__custContact;

        $contactName = trim((string) ($__resolved['name'] ?? ''));
        if ($contactName === '') $contactName = (string) ($billing['name'] ?? 'Guest');

        $agencyEmail = (string) ($__resolved['email'] ?? '');
        // Format the resolved phone with the booking's country logic (E.164).
        $agencyPhone = trim((string) ($__resolved['phone'] ?? ''));
        if ($agencyPhone !== '' && function_exists('buildE164PhoneNumber')) {
            $agencyPhone = buildE164PhoneNumber($agencyPhone, $phoneIso, $db) ?: $agencyPhone;
        }
        if ($agencyPhone === '') { $agencyPhone = $phoneE164; }

        // COMPANY BILLING ADDRESS fallback: suppliers reject a junk address
        // ('N/A'/'NA'/'000000') with "Address is invalid". When the traveller/
        // booking carries no real address (e.g. a seamless domestic booking), fall
        // back to the clean, admin-set COMPANY address from settings rather than a
        // placeholder, so the supplier always gets a valid billing address.
        $__co = $db->get('settings',
            ['company_address_line', 'company_city', 'company_country', 'company_postal'],
            ['id' => 1]) ?: [];
        $coLine    = trim((string) ($__co['company_address_line'] ?? ''));
        $coCity    = trim((string) ($__co['company_city'] ?? ''));
        $coCountry = strtoupper(trim((string) ($__co['company_country'] ?? '')));
        $coPostal  = trim((string) ($__co['company_postal'] ?? ''));

        $addrLine = (string) ($booking['address'] ?? ($billing['address_line'] ?? ($billing['address'] ?? '')));
        if (trim($addrLine) === '' || strtoupper(trim($addrLine)) === 'N/A') { $addrLine = $coLine ?: 'N/A'; }
        $addrCity = (string) ($billing['city'] ?? ($booking_data['city'] ?? ''));
        if (trim($addrCity) === '' || strtoupper(trim($addrCity)) === 'NA') { $addrCity = $coCity ?: 'NA'; }
        $addrPostal = (string) ($billing['postal_code'] ?? ($billing['postal'] ?? ($booking_data['postal_code'] ?? '')));
        if (trim($addrPostal) === '' || $addrPostal === '000000') { $addrPostal = $coPostal ?: '000000'; }
        // Country: prefer the resolved booking country; if that is empty, use the
        // company country (so the billing country is never blank/wrong).
        if ($countryIso === '' && $coCountry !== '') { $countryIso = $coCountry; }

        $contact = [
            'name'         => $contactName,
            'email'        => $agencyEmail,   // OUR agency inbox, NOT the customer (supplier-hiding)
            'phone'        => $agencyPhone,   // OUR agency phone, NOT the customer
            'address_line' => $addrLine,
            'city'         => $addrCity,
            'country'      => $countryIso,
            'postal_code'  => $addrPostal,
        ];

        // 6. Price protection. Two independent guards cover a fare that moved
        // between quote and book:
        //   (a) Adivaha re-prices at book and returns 409 price_changed if the
        //       airline fare rose beyond its 2% tolerance (handled at 7a below).
        //   (b) After a successful book we reconcile the ACTUAL all-in total
        //       Adivaha charged (booking.total) against what the customer paid
        //       (reconcilePostPaymentPrice compares its argument to the booking's
        //       price_markup / currency_markup). This is done post-book (7c)
        //       because the authoritative supplier total is only known then.
        // We deliberately do NOT pre-reconcile against a stored estimate here —
        // the stored figure is not the live supplier total and would be a false
        // signal. The display/settlement currency for this booking. Use a chain
        // that skips EMPTY strings (?? only skips null/unset, but currency_markup
        // defaults to '' in the schema), else an empty display_currency would be
        // sent to /flights/book and break the 409 reconcile currency match.
        $displayCurrency = strtoupper((string) (
            ($booking['currency_markup'] ?? '') !== '' ? $booking['currency_markup']
            : (!empty($booking_data['currency']) ? $booking_data['currency']
            : (!empty($booking_data['base_currency']) ? $booking_data['base_currency'] : 'INR'))
        ));

        // 7. Build the Adivaha book request. Single leg → trace_id+offer_id;
        // multiple legs → legs[] (spec L1044-1065).
        $bookBody = [
            'pax'     => $pax,
            'contact' => $contact,
            'remarks' => 'Booked via Goglobia (invoice ' . $invoice_id . ')',
        ];
        if (count($legs) === 1) {
            $bookBody['trace_id'] = $legs[0]['trace_id'];
            $bookBody['offer_id'] = $legs[0]['offer_id'];
        } else {
            $bookBody['legs'] = array_map(function ($l) {
                return ['trace_id' => $l['trace_id'], 'offer_id' => $l['offer_id']];
            }, $legs);
        }

        // Stable Idempotency-Key per invoice so a retried payment callback never
        // issues a second ticket (spec L447-451). Adivaha replays the original
        // response for a completed key and returns 409 for one in flight.
        $idemKey = 'gg-' . substr(hash('sha256', (string) $invoice_id), 0, 32);
        $bookUrl = $base . '/flights/book?display_currency=' . urlencode($displayCurrency);

        $doBook = function ($body) use ($bookUrl, $bearer, $idemKey) {
            return adivahaApiRequest('POST', $bookUrl, $body, $bearer, ['Idempotency-Key: ' . $idemKey], 120);
        };

        $res = $doBook($bookBody);
        adivahaLog('book', $bookBody, $res['raw'], $res['http_code'], $res['curl_error'], $invoice_id);

        // 7a. 409 price_changed → re-book at the airline price using accept_token,
        // but ONLY if the new all-in total still passes reconciliation (never pay
        // more than the customer paid without review).
        if ($res['http_code'] === 409 && is_array($res['data']) && ($res['data']['error'] ?? '') === 'price_changed') {
            $newTotal = (float) ($res['data']['new_total'] ?? 0);
            $newCur   = strtoupper((string) ($res['data']['currency'] ?? $displayCurrency));
            // FAIL-CLOSED: only auto-accept the airline's new fare when we could
            // actually RECONCILE it against what the customer paid and it passed.
            // If reconcile is unavailable OR the 409 body carries no usable
            // new_total (malformed/zero), we CANNOT verify the price — so we hold
            // for review rather than accept an unverified (possibly higher) fare.
            $recheckOk = false;
            if (function_exists('reconcilePostPaymentPrice') && $newTotal > 0) {
                $pc = reconcilePostPaymentPrice($db, $booking, $newTotal, $newCur);
                $recheckOk = !empty($pc['ok']);
            }
            $acceptTokens = [];
            if (!empty($res['data']['legs']) && is_array($res['data']['legs'])) {
                foreach ($res['data']['legs'] as $lg) {
                    if (!empty($lg['accept_token'])) $acceptTokens[] = (string) $lg['accept_token'];
                }
            }
            if ($recheckOk && !empty($acceptTokens)) {
                $bookBody['accept_price'] = $acceptTokens;
                $res = $doBook($bookBody);
                adivahaLog('book/accept-price', $bookBody, $res['raw'], $res['http_code'], $res['curl_error'], $invoice_id);
            } else {
                echo json_encode([
                    'status'  => false,
                    'message' => 'Airline fare increased beyond the paid amount — held for review. '
                        . 'Old: ' . ($res['data']['old_total'] ?? '?') . ' New: ' . $newTotal . ' ' . $newCur,
                    'price_review' => $res['data'],
                    'invoice_id'   => $invoice_id,
                ]);
                exit;
            }
        }

        // 7b. Specific non-success statuses with honest messages.
        if ($res['http_code'] === 402) {
            echo json_encode(['status' => false, 'message' => 'Supplier wallet has insufficient balance to issue this ticket. ' . adivahaExtractError($res), 'invoice_id' => $invoice_id]);
            exit;
        }
        if ($res['http_code'] === 422) {
            echo json_encode(['status' => false, 'message' => 'Additional passenger details required by the airline: ' . adivahaExtractError($res), 'invoice_id' => $invoice_id]);
            exit;
        }

        // 7b-DANGER. 5xx — DO NOT auto-refund (A-01 double-loss guard).
        //   • 500 (spec): "The airline confirmed a PNR but local persistence failed.
        //     The PNR is in the message — contact support; do NOT retry the same key."
        //     => the ticket IS issued and our Adivaha wallet IS debited. Returning
        //     status:false here would make the gateway auto-refund the customer, so
        //     we'd have PAID for a live ticket AND refunded = double loss.
        //   • 502: an ambiguous upstream/gateway error — the booking MAY have gone
        //     through. Treating it as a clean failure (and refunding) is unsafe.
        // For both, HOLD the booking for manual reconciliation (pending, paid, NO
        // refund) and surface the PNR/reference we can salvage from the body. We try
        // a booking-details read-back when the body gives us a reference; otherwise
        // we parse the record-locator (6-char) out of the 500 message per spec.
        if (($res['http_code'] ?? 0) >= 500) {
            $body     = is_array($res['data'] ?? null) ? $res['data'] : [];
            $rawMsg   = adivahaExtractError($res);

            // Salvage a booking/order reference if the body carries one.
            $salvageRef = '';
            foreach (['reference', 'booking_reference', 'order_id', 'id'] as $k) {
                $v = trim((string) ($body[$k] ?? ($body['booking'][$k] ?? '')));
                if ($v !== '') { $salvageRef = $v; break; }
            }

            // Salvage the PNR — from a structured field or the 500 message text
            // (spec: "the PNR is in the message"). A PNR is a 6-char record locator.
            $salvagePnr = trim((string) ($body['pnr'] ?? ($body['booking']['pnr'] ?? '')));
            if ($salvagePnr === '' && $rawMsg !== '' && preg_match('/\b([A-Z0-9]{6})\b/', strtoupper($rawMsg), $mm)) {
                $salvagePnr = $mm[1];
            }

            // Authoritative confirm: if we have a reference, read it back from Adivaha
            // (the booking-details endpoint) to learn the real status/PNR.
            $readback = null;
            if ($salvageRef !== '' && isset($base, $bearer)) {
                try {
                    $bd = adivahaApiRequest('GET', $base . '/flights/booking-details?reference=' . urlencode($salvageRef), null, $bearer, [], 30);
                    adivahaLog('book/5xx-readback', ['reference' => $salvageRef], $bd['raw'], $bd['http_code'], $bd['curl_error'], $invoice_id);
                    if (!empty($bd['success']) && is_array($bd['data'])) {
                        $readback = $bd['data']['data'] ?? $bd['data'];
                        if ($salvagePnr === '') { $salvagePnr = trim((string) ($readback['pnr'] ?? '')); }
                        if (empty($salvageRef)) { $salvageRef = (string) ($readback['reference'] ?? ''); }
                    }
                } catch (\Throwable $e) { error_log('adivaha 5xx read-back: ' . $e->getMessage()); }
            }

            // Persist a HELD-FOR-REVIEW state: paid, not confirmed, needs an operator
            // to reconcile with Adivaha support. pnr is written only if we actually
            // salvaged one; supplier_ref is stored so cancel/void/booking-details work
            // and the idempotency guard treats this as "already in flight" (no re-book).
            $merged = array_merge($booking_data, [
                'supplier'            => 'adivaha',
                'supplier_ref'        => $salvageRef ?: ($booking_data['supplier_ref'] ?? ''),
                'order_id'            => $salvageRef ?: ($booking_data['order_id'] ?? ''),
                'adivaha_5xx'         => ['http' => $res['http_code'], 'message' => $rawMsg, 'response' => $body, 'readback' => $readback],
                'review_state'        => 'airline_confirmed_persist_failed',
            ]);
            $writeData = [
                'booking_status'        => 'pending',
                'booking_data'          => json_encode($merged),
                'booking_payment_issue' => 'Supplier ' . (int) $res['http_code'] . ' after payment — ticket may be ISSUED at the airline; held for manual review (do NOT refund blindly). ' . substr($rawMsg, 0, 160),
            ];
            if ($salvagePnr !== '') { $writeData['pnr'] = $salvagePnr; }
            try { $db->update('bookings', $writeData, ['invoice_id' => $invoice_id]); } catch (\Throwable $e) { error_log('adivaha 5xx persist: ' . $e->getMessage()); }

            error_log('ADIVAHA ISSUE 5xx HELD-FOR-REVIEW | invoice=' . $invoice_id . ' http=' . $res['http_code'] . ' ref=' . $salvageRef . ' pnr=' . $salvagePnr . ' — customer NOT refunded (possible issued ticket).');

            // status:true so the payment gateway does NOT auto-refund. booking_status
            // 'pending' keeps it out of the "confirmed/issued" set; ops reconciles.
            echo json_encode([
                'status'            => true,
                'pnr'               => $salvagePnr,
                'booking_reference' => $salvageRef,
                'reference'         => $salvageRef,
                'order_id'          => $salvageRef,
                'is_ticketed'       => false,
                'booking_status'    => 'pending',
                'review_required'   => true,
                'message'           => 'Payment accepted; the ticket may already be issued at the airline but the supplier reported a ' . (int) $res['http_code'] . '. Held for review — our team will confirm your PNR shortly. You have NOT been refunded.',
                'response_error'    => $rawMsg,
                'invoice_id'        => $invoice_id,
            ]);
            exit;
        }

        $data = is_array($res['data']) ? ($res['data']['booking'] ?? null) : null;
        $success = $res['success'] && is_array($data) && !empty($data['reference']);

        if ($success) {
            // The REAL airline PNR only. Adivaha's `reference` (BK...) is the
            // booking id, NOT a PNR — never store it in bookings.pnr, or the
            // idempotency guard (which treats a non-empty pnr as "fully issued")
            // would stop an on_hold booking from ever being updated with its real
            // PNR once the airline confirms. pnr stays '' until Adivaha returns one.
            $pnr        = trim((string) ($data['pnr'] ?? ''));
            $supplierRef = (string) ($data['reference'] ?? '');
            $status     = strtolower((string) ($data['status'] ?? 'confirmed'));
            $isTicketed = !empty($data['is_ticketed']);
            // Map Adivaha status to the bookings ENUM('confirmed','pending','cancelled').
            // on_hold (awaiting airline confirmation) → pending; confirmed → confirmed.
            $bookingStatus = ($status === 'on_hold' || !$isTicketed) ? 'pending' : 'confirmed';

            // 7c. Post-book reconciliation (informational): compare the ACTUAL
            // all-in total Adivaha charged (booking.total, in booking.currency)
            // against what the customer paid (price_markup/currency_markup). The
            // ticket is ALREADY issued, so we do NOT abort — we record any overage
            // as a review note for ops. A rise beyond tolerance here is rare
            // because Adivaha's own 409 (7a) already rejects fare jumps > 2%.
            $priceReview = null;
            $supplierTotal = (float) ($data['total'] ?? 0);
            $supplierCur   = strtoupper((string) ($data['currency'] ?? $displayCurrency));
            if (function_exists('reconcilePostPaymentPrice') && $supplierTotal > 0) {
                $pc = reconcilePostPaymentPrice($db, $booking, $supplierTotal, $supplierCur);
                if (empty($pc['ok'])) {
                    $priceReview = $pc;
                    error_log('ADIVAHA ISSUE: post-book price review for ' . $invoice_id . ' — ' . ($pc['reason'] ?? ''));
                }
                // NOTE: reconcilePostPaymentPrice flips booking_status to 'pending'
                // on a block (via _reconcile_block). We re-assert the real booked
                // status below so a successfully ticketed booking is not left
                // showing 'pending' purely because of an informational overage.
            }

            $merged = array_merge($booking_data, [
                'supplier'          => 'adivaha',
                'adivaha_booking_id' => $data['id'] ?? null,
                'supplier_ref'      => $supplierRef,
                'order_id'          => $supplierRef,
                'adivaha_response'  => $data,
                'price_review'      => $priceReview,
            ]);

            // Persist. pnr holds the REAL airline PNR only (may be '' for on_hold
            // / not-yet-ticketed). The supplier booking reference lives in
            // booking_data.supplier_ref/order_id for cancel/void. A later confirm
            // can fill pnr via /flights/booking-details without the idempotency
            // guard having wrongly locked the booking as "issued".
            $writeData = [
                'booking_status' => $bookingStatus,
                'booking_data'   => json_encode($merged),
            ];
            if ($pnr !== '') {
                $writeData['pnr'] = $pnr;
            }
            $updated = $db->update('bookings', $writeData, ['invoice_id' => $invoice_id]);

            echo json_encode([
                'status'            => true,
                'pnr'               => $pnr,                 // '' when on_hold / awaiting ticketing
                'booking_reference' => $supplierRef,         // Adivaha booking id (BK...)
                'reference'         => $supplierRef,
                'order_id'          => $supplierRef,
                'is_ticketed'       => $isTicketed,
                'booking_status'    => $bookingStatus,
                'message'           => ($bookingStatus === 'confirmed'
                        ? 'Booking issued successfully with Adivaha'
                        : 'Booking is on hold at Adivaha — awaiting airline confirmation')
                    . ($priceReview ? ' (flagged for price review — see admin).' : ''),
                'price_review'      => $priceReview,
                'response_error'    => '',
            ]);
            exit;
        }

        // Failure: record the error (leave status for retry; do NOT set a PNR).
        $errMsg = adivahaExtractError($res);

        // TRACE-EXPIRED AFTER PAYMENT (audit HIGH-1): Adivaha search traces live only
        // ~15 min. A trace that was still valid at the pre-pay revalidate can lapse during
        // the payment gateway round-trip, so /flights/book now fails with an expired
        // trace/ratekey (trace_expired / 410 / 404 / "expired"/"not found"). We cannot
        // re-book a dead trace — that exact fare is genuinely gone and a fresh search is
        // required — so the auto-refund that follows (status:false) is CORRECT. The gap
        // was the CRYPTIC "Failed to issue ticket" message; tell the customer the real,
        // actionable reason so a paid-then-refunded is understood, not mysterious.
        $errLc = strtolower((string) $errMsg);
        $code  = (int) ($res['http_code'] ?? 0);
        $traceExpired = ($code === 410)
            || (strpos($errLc, 'trace_expired') !== false)
            || (strpos($errLc, 'trace expired') !== false)
            || (strpos($errLc, 'ratekey') !== false && strpos($errLc, 'expir') !== false)
            || (($code === 404) && (strpos($errLc, 'trace') !== false || strpos($errLc, 'offer') !== false || strpos($errLc, 'not found') !== false));

        $customerMsg = $traceExpired
            ? 'The fare expired while your payment was being processed (flight fares are held for about 15 minutes). Your payment has been refunded — please search again for the current price.'
            : 'Failed to issue ticket with Adivaha: ' . $errMsg;

        try {
            $db->update('bookings', [
                'error_response'        => json_encode(['status' => false, 'message' => $errMsg, 'http' => $res['http_code'], 'api_response' => $res['data'], 'trace_expired' => $traceExpired]),
                'booking_payment_issue' => substr($traceExpired ? ('Fare/trace expired during payment — auto-refunded. ' . $errMsg) : $errMsg, 0, 250),
            ], ['invoice_id' => $invoice_id]);
        } catch (\Throwable $e) { error_log('adivaha issue error-record: ' . $e->getMessage()); }

        echo json_encode([
            'status'         => false,              // auto-refund (correct — fare is gone)
            'message'        => $customerMsg,
            'trace_expired'  => $traceExpired,
            'http'           => $res['http_code'],
            'debug_response' => $res['data'],
            'invoice_id'     => $invoice_id,
        ]);
        exit;

    } catch (Throwable $e) {
        error_log('ADIVAHA ISSUE ERROR: ' . $e->getMessage());
        echo json_encode(['status' => false, 'message' => 'An error occurred while issuing the ticket: ' . $e->getMessage()]);
        exit;
    }
});
