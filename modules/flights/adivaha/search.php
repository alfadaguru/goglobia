<?php
// path: modules/flights/adivaha/search.php
// Adivaha B2C Flights — search (async → sync bridge) + offer normalisation.
// POST flights/adivaha/search
//
// Adivaha search is ASYNCHRONOUS: POST /flights/search returns a trace_id, then
// you POLL GET /flights/search-poll?trace_id=... until done==true. The rest of
// this platform's flight pipeline is synchronous (one POST returns the offers
// array), so this file hides the async-ness: it starts the search, polls
// server-side until done (or a safety deadline), then returns the normalised
// offers array in the SAME shape every other provider emits (array of offers,
// each with a `segments` array of legs, each leg an array of flight objects
// carrying a nested booking_data with the opaque offer id for revalidate/issue).
//
// Round trips: the platform's booking pipeline is SINGLE-TOKEN end to end — the
// review page revalidates one offer_id, and the price the customer pays is that
// one offer's price. So a round trip is only emitted as a combined trip when
// Adivaha returns ONE offer that already carries BOTH sectors — a package/combined
// offer (meta.is_package / leg_count >= 2; one offer_id books the whole journey,
// spec L44-46). Adivaha "2x" single-sector offers (leg_count == 1, separate
// outbound/return offer_ids) are each surfaced as their OWN one-way offer, priced
// and revalidated correctly on their own; we do NOT synthesise a two-token
// combined round trip from them (the platform cannot re-price/settle two tokens
// as one booking — attempting it undercharged the customer). True combined 2x
// round trips are a future phase needing real multi-token platform support.

if (!function_exists('adivaha_getduration_from_minutes')) {
    /** "Hh Mm" minutes → "H:MM" display, matching the platform's duration fields. */
    function adivaha_getduration_from_minutes($minutes)
    {
        $minutes = (int) $minutes;
        if ($minutes <= 0) return '';
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $h . ':' . str_pad((string) $m, 2, '0', STR_PAD_LEFT);
    }
}

// AUTHORITATIVE airline-name override — GATEWAY-LOCAL copy.
// The /modules/ gateway deliberately does NOT load app/lib/functions.php (see
// CLAUDE.md §2b), so airline_name_override() defined there is NOT callable here.
// This self-contained copy resolves a carrier CODE to the correct display name
// from the SAME `airline_name_overrides` table (created/seeded by the app side via
// ensureAirlineNameOverrides, and self-healed here too so the gateway works even
// if the app bootstrap hasn't run yet). Country-scoped: a row's name only applies
// when the flight touches that country, so an IATA code reused by a foreign carrier
// is never mislabelled. Behaviour is byte-identical to the functions.php resolver.
if (!function_exists('adivaha_airline_name_override')) {
    function adivaha_airline_name_override($db, string $code, string $origin = '', string $dest = ''): string
    {
        $code = strtoupper(trim($code));
        if ($code === '') return '';

        // Self-heal: ensure the table exists + is seeded (mirrors ensureAirlineNameOverrides).
        static $ensured = false;
        if (!$ensured) {
            $ensured = true;
            try {
                $db->query(
                    "CREATE TABLE IF NOT EXISTS `airline_name_overrides` (
                        `id` int(11) NOT NULL AUTO_INCREMENT,
                        `code` varchar(8) NOT NULL,
                        `country` varchar(64) NOT NULL DEFAULT '',
                        `name` varchar(120) NOT NULL,
                        `active` tinyint(1) NOT NULL DEFAULT 1,
                        `note` varchar(191) DEFAULT NULL,
                        `created_at` datetime NOT NULL DEFAULT current_timestamp(),
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `uq_code_country` (`code`,`country`),
                        KEY `code` (`code`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                if ((int) $db->count('airline_name_overrides') === 0) {
                    $db->insert('airline_name_overrides', [
                        ['code' => 'UN', 'country' => 'Nigeria', 'name' => 'United Nigeria Airlines', 'active' => 1, 'note' => 'IATA UN; stale seed showed defunct Transaero.'],
                        ['code' => 'QI', 'country' => 'Nigeria', 'name' => 'Ibom Air',                'active' => 1, 'note' => 'IATA QI; stale seed showed defunct Cimber Air.'],
                        ['code' => 'VK', 'country' => 'Nigeria', 'name' => 'ValueJet',                'active' => 1, 'note' => 'IATA VK (ICAO FVJ); shown as raw code.'],
                        ['code' => 'P4', 'country' => 'Nigeria', 'name' => 'Air Peace',               'active' => 1, 'note' => 'IATA P4; already correct, pinned.'],
                    ]);
                }
            } catch (\Throwable $e) {
                error_log('adivaha_airline_name_override (ensure): ' . $e->getMessage());
            }
        }

        static $rules = null;
        if ($rules === null) {
            $rules = [];
            try {
                foreach (($db->select('airline_name_overrides', ['code', 'country', 'name'], ['active' => 1]) ?: []) as $r) {
                    $rules[strtoupper(trim((string) $r['code']))][] = [
                        'country' => trim((string) ($r['country'] ?? '')),
                        'name'    => trim((string) ($r['name'] ?? '')),
                    ];
                }
            } catch (\Throwable $e) {
                error_log('adivaha_airline_name_override (load): ' . $e->getMessage());
            }
        }
        if (empty($rules[$code])) return '';

        $inCountry = function (string $airport, string $country) use ($db): bool {
            $airport = strtoupper(trim($airport));
            if ($airport === '' || $country === '') return false;
            try {
                $c = $db->get('flights_airports', 'country', ['code' => $airport]);
                return $c !== null && strcasecmp(trim((string) $c), $country) === 0;
            } catch (\Throwable $e) { return false; }
        };

        $globalName = '';
        foreach ($rules[$code] as $r) {
            if ($r['country'] === '') { $globalName = $r['name']; continue; }
            if ($r['name'] === '') continue;
            if ($inCountry($origin, $r['country']) || $inCountry($dest, $r['country'])) {
                return $r['name'];
            }
        }
        return $globalName;
    }
}

$router->post('flights/adivaha/search', function () use ($db) {

    // search_guard: release the session lock before the (potentially long) async
    // poll so other requests are not blocked; raise the time limit to cover it.
    @set_time_limit(120);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
        error_log('adivaha search_guard: session lock released');
    }
    if (connection_aborted()) {
        error_log('adivaha search_guard: request aborted early');
        exit;
    }

    header('Access-Control-Allow-Origin: *');
    header('Content-Type: application/json');

    try {

    $module = $db->get('modules', '*', ['name' => 'adivaha', 'type' => 'flights']);
    if (!$module) {
        echo json_encode(['status' => false, 'message' => 'Adivaha module not configured', 'response' => []]);
        exit;
    }

    $credentials = getAdivahaCredentials($db);
    if (!$credentials || $credentials['api_key'] === '') {
        echo json_encode(['status' => false, 'message' => 'Adivaha API key not configured. Configure the module in admin.', 'response' => []]);
        exit;
    }

    $bearer = adivahaBearer($db, $credentials);
    if ($bearer === '') {
        echo json_encode(['status' => false, 'message' => 'Adivaha authentication unavailable.', 'response' => []]);
        exit;
    }

    $currency = strtoupper($_POST['currency'] ?? 'USD');
    $type     = $_POST['type'] ?? ($_SESSION['flight_type'] ?? 'oneway');

    // ---- Validate inputs (same contract as every other flight provider) -----
    if ($type === 'multicity') {
        if (isset($_POST['routes']) && trim($_POST['routes']) !== '') {
            $routes = json_decode($_POST['routes'], true);
        } elseif (!empty($_SESSION['multicity_routes'])) {
            $routes = $_SESSION['multicity_routes'];
        } else {
            echo json_encode(['status' => false, 'message' => 'routes - param or value missing for multicity search']);
            exit;
        }
        if (empty($routes) || !is_array($routes)) {
            echo json_encode(['status' => false, 'message' => 'routes list cannot be empty']);
            exit;
        }
    } else {
        foreach (['origin', 'destination', 'departure_date'] as $req) {
            if (!isset($_POST[$req]) || trim((string) $_POST[$req]) === '') {
                echo json_encode(['status' => false, 'message' => $req . ' - param or value missing']);
                exit;
            }
        }
        if ($type !== 'oneway' && (!isset($_POST['return_date']) || trim((string) $_POST['return_date']) === '')) {
            echo json_encode(['status' => false, 'message' => 'return_date - param or value missing for round trip']);
            exit;
        }
    }
    foreach (['adults', 'childrens', 'infants', 'currency', 'type', 'class'] as $req) {
        if (!isset($_POST[$req]) || trim((string) $_POST[$req]) === '') {
            echo json_encode(['status' => false, 'message' => $req . ' - param or value missing']);
            exit;
        }
    }

    $adults   = max(0, (int) $_POST['adults']);
    $children = max(0, (int) $_POST['childrens']);
    $infants  = max(0, (int) $_POST['infants']);

    // Guard against same origin & destination (Adivaha certification negative case).
    if ($type !== 'multicity') {
        if (strtoupper(trim((string) $_POST['origin'])) === strtoupper(trim((string) $_POST['destination']))) {
            echo json_encode(['status' => false, 'message' => 'Origin and destination cannot be the same.']);
            exit;
        }
    }

    // ---- DATE guards (gaps 46 past-date, 45 return<departure) ----------------
    // Compare at DAY granularity so "today" is allowed. Applies to oneway/return
    // here; multicity leg dates are validated in the multicity block below.
    if ($type !== 'multicity') {
        $todayDay = strtotime(date('Y-m-d') . ' 00:00:00');
        $depTs = strtotime((string) $_POST['departure_date']);
        if ($depTs === false) {
            echo json_encode(['status' => false, 'message' => 'Departure date is not a valid date.']);
            exit;
        }
        if (strtotime(date('Y-m-d', $depTs) . ' 00:00:00') < $todayDay) {
            echo json_encode(['status' => false, 'message' => 'The departure date is in the past. Please choose a future date.']);
            exit;
        }
        if ($type !== 'oneway' && isset($_POST['return_date']) && trim((string) $_POST['return_date']) !== '') {
            $retTs = strtotime((string) $_POST['return_date']);
            if ($retTs === false) {
                echo json_encode(['status' => false, 'message' => 'Return date is not a valid date.']);
                exit;
            }
            if (strtotime(date('Y-m-d', $retTs) . ' 00:00:00') < strtotime(date('Y-m-d', $depTs) . ' 00:00:00')) {
                echo json_encode(['status' => false, 'message' => 'The return date cannot be before the departure date.']);
                exit;
            }
        }
    }

    // ---- Map the platform cabin class to Adivaha's cabin_class enum ----------
    // Adivaha: all | economy | premium_economy | business | first (spec L769).
    $cabinMap = [
        'economy'          => 'economy',
        'premium_economy'  => 'premium_economy',
        'premiumeconomy'   => 'premium_economy',
        'premium'          => 'premium_economy',
        'business'         => 'business',
        'first'            => 'first',
        'all'              => 'all',
    ];
    $rawClass = strtolower(trim((string) $_POST['class']));
    $cabinClass = $cabinMap[$rawClass] ?? 'economy';

    // ---- Build the Adivaha SearchRequest body --------------------------------
    // trip_type: oneway | round | multi (spec L748-751; accepts aliases). The
    // platform sends 'oneway' | 'return' | 'multicity'.
    $tripType = $type === 'multicity' ? 'multi' : ($type === 'oneway' ? 'oneway' : 'round');

    $searchBody = [
        'trip_type'   => $tripType,
        'cabin_class' => $cabinClass,
        'adults'      => max(1, $adults),
        'children'    => $children,
        'infants'     => $infants,
    ];

    if ($type === 'multicity') {
        $segments = [];
        foreach ($routes as $i => $route) {
            // Validate EACH route — a missing date would otherwise become
            // strtotime('')===false -> date(...,false) == today, silently
            // searching the wrong day; a missing/invalid O-D would 400 at Adivaha.
            $rFrom = strtoupper(trim((string) ($route['from'] ?? '')));
            $rTo   = strtoupper(trim((string) ($route['to'] ?? '')));
            $rDateRaw = trim((string) ($route['date'] ?? ''));
            $rTs = $rDateRaw !== '' ? strtotime($rDateRaw) : false;
            if ($rFrom === '' || $rTo === '' || $rTs === false) {
                echo json_encode(['status' => false, 'message' => 'Multicity route ' . ($i + 1) . ' is missing a valid origin, destination or date.']);
                exit;
            }
            if ($rFrom === $rTo) {
                echo json_encode(['status' => false, 'message' => 'Multicity route ' . ($i + 1) . ': origin and destination cannot be the same.']);
                exit;
            }
            $segments[] = [
                'origin'      => $rFrom,
                'destination' => $rTo,
                'depart_date' => date('Y-m-d', $rTs),
            ];
        }
        if (count($segments) < 2) {
            echo json_encode(['status' => false, 'message' => 'Multicity search needs at least 2 valid segments.']);
            exit;
        }
        $searchBody['segments'] = $segments;
    } else {
        $searchBody['origin']      = strtoupper(trim((string) $_POST['origin']));
        $searchBody['destination'] = strtoupper(trim((string) $_POST['destination']));
        $searchBody['depart_date'] = date('Y-m-d', strtotime((string) $_POST['departure_date']));
        if ($type !== 'oneway') {
            // Send only the four criteria; Adivaha derives the return leg and
            // returns BOTH directions (spec L28-53). Do NOT send `segments`.
            $searchBody['return_date'] = date('Y-m-d', strtotime((string) $_POST['return_date']));
        }
    }

    $base = $credentials['base_url'];

    // ---- Step 1: POST /flights/search → trace_id -----------------------------
    $startRes = adivahaApiRequest('POST', $base . '/flights/search', $searchBody, $bearer, [], 45);
    adivahaLog('search/start', $searchBody, $startRes['raw'], $startRes['http_code'], $startRes['curl_error']);

    // A 401 can mean an expired token — retry once with a freshly minted one.
    if ($startRes['http_code'] === 401 && $credentials['partner_id'] !== '') {
        $bearer = adivahaBearer($db, $credentials, true);
        $startRes = adivahaApiRequest('POST', $base . '/flights/search', $searchBody, $bearer, [], 45);
        adivahaLog('search/start-retry', $searchBody, $startRes['raw'], $startRes['http_code'], $startRes['curl_error']);
    }

    if (!$startRes['success'] || empty($startRes['data']['trace_id'])) {
        echo json_encode([
            'status'  => false,
            'message' => 'Adivaha search could not be started: ' . adivahaExtractError($startRes),
            'response' => [],
        ]);
        exit;
    }

    $traceId = (string) $startRes['data']['trace_id'];

    // Stamp the moment the trace was created. Adivaha's trace is valid ~15 min from
    // THIS point (not from when the customer later opens the booking page), so we
    // carry this epoch into every offer's booking_data and anchor the fare countdown
    // + the server-side pre-payment deadline gate to it — the only honest anchor.
    $traceStartedAt = time();

    // ---- Step 2: poll GET /flights/search-poll until done (safety deadline) --
    // Trace is valid ~15 min; we bound polling well under the request timeout.
    $pollUrl = $base . '/flights/search-poll?trace_id=' . urlencode($traceId)
        . '&display_currency=' . urlencode($currency);

    // Multi-city responses are MUCH larger (all legs × fares) and slower — a 286-712KB
    // poll body routinely blew past a 25s per-poll cURL timeout and returned rows=0.
    // Give multicity a longer per-poll timeout AND a longer overall deadline; oneway/
    // return keep the tight budget.
    $isMulti   = ($type === 'multicity');
    $pollTimeout = $isMulti ? 40 : 25;   // per-poll cURL seconds
    $deadline  = microtime(true) + ($isMulti ? 90 : 70);  // hard cap; front-end also re-queries
    $done      = false;
    $pollData  = null;
    $attempts  = 0;

    while (microtime(true) < $deadline) {
        if (connection_aborted()) { exit; }
        $attempts++;
        $pollRes = adivahaApiRequest('GET', $pollUrl, null, $bearer, [], $pollTimeout);
        if ($pollRes['success'] && is_array($pollRes['data'])) {
            $pollData = $pollRes['data'];
            if (!empty($pollData['done'])) { $done = true; break; }
        } else {
            adivahaLog('search/poll-error', ['trace_id' => $traceId, 'attempt' => $attempts], $pollRes['raw'], $pollRes['http_code'], $pollRes['curl_error']);
            // Transient poll failure: brief backoff, keep trying until the deadline.
        }
        usleep(1200000); // 1.2s between polls
    }

    adivahaLog('search/poll-final', ['trace_id' => $traceId, 'attempts' => $attempts, 'done' => $done], isset($pollData['total_results']) ? ('results=' . $pollData['total_results']) : 'none', 200, null);

    if (!is_array($pollData) || empty($pollData['offers']) || !is_array($pollData['offers'])) {
        // No offers (either genuinely none, or still not done at the deadline).
        echo json_encode([]);
        exit;
    }

    // ---- Step 3: normalise offers into the canonical platform shape ----------
    // The platform represents a trip as ONE offer whose `segments` array holds one
    // leg-group per direction: segments[0] = outbound, segments[1] = return (the
    // frontend normaliser reads f.segments[0]/f.segments[1], and TBO emits exactly
    // this). Adivaha, however, prices a round trip in one of two ways (spec L38-46,
    // round_trip.mode):
    //   • package/combined (meta.is_package / meta.leg_count >= 2): ONE offer that
    //     already carries both sectors and ONE offer_id books the whole journey.
    //   • 2x (meta.leg_count == 1): SEPARATE single-sector offers (outbound leaves
    //     the search origin, return leaves the destination), each with its OWN
    //     offer_id; you book by sending BOTH ids in legs[] (spec L41-49).
    // So we: build a reusable "leg group" per Adivaha offer; emit package offers as
    // a single two-leg platform offer; and emit each 2x single-sector offer as its
    // OWN one-way offer (we do NOT synthesise a two-token combined round trip — the
    // platform pipeline is single-token, so pairing would undercharge; see the file
    // header). A one-way / multi-city offer is emitted as-is.

    // Build one platform "leg group" (array of flight objects) from an Adivaha
    // offer's per-leg summary(ies), plus the priced booking_data for that offer.
    // Returns ['legs' => [ [flightObj], ... ], 'price' => float, 'actual' => float,
    //          'offer_id' => string, 'meta' => array] or null.
    $buildLegGroups = function (array $offer) use ($db, $module, $currency, $traceId, $traceStartedAt, $type, $rawClass) {
        $offerId = (string) ($offer['id'] ?? '');
        if ($offerId === '') return null;

        $meta = is_array($offer['meta'] ?? null) ? $offer['meta'] : [];

        // sell_base = what OUR tenant wallet is debited (our cost); mark it up for
        // the customer, consistent with every other provider (verified vs spec
        // L62/L443/L825-826: the wallet is debited the all-in `sell`).
        $sellBase     = (float) ($offer['sell_base'] ?? $offer['sell'] ?? 0);
        $baseCurrency = strtoupper((string) ($offer['base_currency'] ?? $offer['currency'] ?? $currency));

        $converted = CURRENCY_CONVERT($sellBase, $db, $baseCurrency, $currency);
        $markedUp  = MARKUP($sellBase, $module, $db, $baseCurrency, $currency);
        if (!is_array($converted) || !isset($converted['price'])) $converted = ['price' => $sellBase];
        if (!is_array($markedUp)  || !isset($markedUp['price']))  $markedUp  = ['price' => $sellBase];

        $priceMarked = number_format((float) $markedUp['price'], 2, '.', '');
        $priceActual = number_format((float) $converted['price'], 2, '.', '');

        // Per-leg summaries. meta.legs (0 = outbound, 1 = inbound) when present;
        // else synthesise a single leg from the top-level meta (one-way / 2x sector).
        $metaLegs = (isset($meta['legs']) && is_array($meta['legs']) && count($meta['legs']) > 0)
            ? $meta['legs']
            : [[
                'origin'           => $meta['origin']        ?? '',
                'destination'      => $meta['destination']   ?? '',
                'depart_date'      => $meta['depart_date']   ?? '',
                'depart_time'      => $meta['depart_time']   ?? '',
                'arrive_date'      => $meta['arrive_date']   ?? '',
                'arrive_time'      => $meta['arrive_time']   ?? '',
                'duration'         => $meta['duration']      ?? '',
                'duration_minutes' => $meta['duration_minutes'] ?? 0,
                'stops'            => $meta['stops']         ?? 0,
                'code'             => $meta['code']          ?? '',
                'airline'          => $meta['airline']       ?? '',
                'flight_number'    => $meta['flight_number'] ?? '',
            ]];

        $baggage = is_array($meta['baggage'] ?? null) ? $meta['baggage'] : [];
        $checkedBagDisplay = !empty($baggage['checkin']) ? (string) $baggage['checkin'] : '';
        $cabinBagDisplay   = !empty($baggage['cabin'])   ? (string) $baggage['cabin']   : '';

        // REAL operating carrier. Some fares come under a ticketing/virtual-carrier
        // shell code (e.g. meta.code "W1" = World Ticket) with an empty airline name,
        // which otherwise resolves to a wrong/foreign name. Adivaha carries the TRUE
        // operating airline per segment in meta.segments[].operated_by (verified live:
        // ABV->CBQ "W1" flights return operated_by "VK" = ValueJet). Prefer that code
        // so the customer sees the airline they actually fly. Falls back to the shell
        // code when operated_by is absent.
        $operatingCarrierCode = '';
        if (!empty($meta['segments']) && is_array($meta['segments'])) {
            foreach ($meta['segments'] as $segRow) {
                $ob = is_array($segRow) ? trim((string) ($segRow['operated_by'] ?? '')) : '';
                if ($ob !== '') { $operatingCarrierCode = $ob; break; }
            }
        }

        // ---- Expand to REAL per-flight segments ------------------------------
        // Adivaha's meta.legs is only a per-DIRECTION summary (often [] entirely),
        // while meta.segments[] carries every actual flight of the journey — the
        // connecting hops a traveller needs to see (e.g. LOS→CAI then CAI→JFK).
        // Verified live shape (meta.segments[] element):
        //   leg(0=outbound,1=return), from, to, depart_at, arrive_at, depart_date,
        //   arrive_date, depart_time, arrive_time, airline_code, airline_name,
        //   flight_number, cabin_class, operated_by, duration_min, layover_min, ...
        // Build ONE $flight per real segment, GROUPED into its leg, so the details
        // panel shows all connecting sectors + layovers. We map each segment onto the
        // same field names the leg loop below already reads (code/airline/origin/
        // destination/duration_minutes/...), so the existing carrier-resolution,
        // name-override and baggage logic keeps working unchanged.
        //
        // Falls back to the old per-leg-summary behaviour when meta.segments is
        // absent (older offers / other code paths) — never a regression on the
        // direct-flight path.
        $metaSegments = (isset($meta['segments']) && is_array($meta['segments']) && count($meta['segments']) > 0)
            ? $meta['segments'] : [];

        if ($metaSegments) {
            $units = [];       // flat list of per-segment "leg-shaped" arrays to render
            $unitLegIdx = [];  // parallel: which leg group each unit belongs to
            foreach ($metaSegments as $sg) {
                if (!is_array($sg)) continue;
                $units[] = [
                    'origin'           => (string) ($sg['from'] ?? ''),
                    'destination'      => (string) ($sg['to'] ?? ''),
                    'depart_at'        => $sg['depart_at'] ?? null,
                    'arrive_at'        => $sg['arrive_at'] ?? null,
                    'depart_date'      => $sg['depart_date'] ?? '',
                    'arrive_date'      => $sg['arrive_date'] ?? '',
                    'depart_time'      => $sg['depart_time'] ?? '',
                    'arrive_time'      => $sg['arrive_time'] ?? '',
                    // A single flown segment is always nonstop in itself.
                    'stops'            => 0,
                    'duration'         => '',
                    'duration_minutes' => (int) ($sg['duration_min'] ?? 0),
                    'code'             => (string) ($sg['airline_code'] ?? ''),
                    'airline'          => (string) ($sg['airline_name'] ?? ''),
                    'flight_number'    => (string) ($sg['flight_number'] ?? ''),
                    // Carry the per-segment operating carrier so the resolver below
                    // prefers the TRUE operator over a ticketing shell.
                    '_operated_by'     => (string) ($sg['operated_by'] ?? ''),
                    // Per-segment baggage/cabin when present (else meta-level used).
                    '_checkin_baggage' => (string) ($sg['checkin_baggage'] ?? ''),
                    '_cabin_baggage'   => (string) ($sg['cabin_baggage'] ?? ''),
                    '_cabin_class'     => (string) ($sg['cabin_class'] ?? ''),
                    // Per-segment terminals + aircraft (Phase 2/3: terminal-change flag
                    // + aircraft display). Carried through to the emitted $flight below.
                    '_terminal_from'   => (string) ($sg['terminal_from'] ?? ''),
                    '_terminal_to'     => (string) ($sg['terminal_to'] ?? ''),
                    '_aircraft'        => (string) ($sg['aircraft'] ?? ''),
                ];
                $unitLegIdx[] = (int) ($sg['leg'] ?? 0);
            }
            if ($units) {
                $metaLegs = $units;          // the loop below now iterates real segments
                $segLegMap = $unitLegIdx;    // segment i → leg group index
            } else {
                $segLegMap = null;
            }
        } else {
            $segLegMap = null;
        }

        // $legGroupsByLeg[legIdx] = [flight, flight, ...] so multiple connecting
        // segments collect into the same leg (outbound / return).
        $legGroupsByLeg = [];
        foreach ($metaLegs as $unitIdx => $leg) {
            if (!is_array($leg)) continue;
            // Which leg group this unit belongs to: when expanded from segments use
            // the segment's own `leg` field; otherwise one group per summary leg.
            $groupIdx = ($segLegMap !== null && isset($segLegMap[$unitIdx])) ? $segLegMap[$unitIdx] : $unitIdx;
            $legIdx = $groupIdx; // preserve the var name the body below uses for logs/leg_index

            $depAt = $leg['depart_at'] ?? null;
            $arrAt = $leg['arrive_at'] ?? null;

            $depDateDisplay = !empty($leg['depart_date'])
                ? date('d-m-Y', strtotime((string) $leg['depart_date']))
                : ($depAt ? date('d-m-Y', strtotime((string) $depAt)) : '');
            $arrDateDisplay = !empty($leg['arrive_date'])
                ? date('d-m-Y', strtotime((string) $leg['arrive_date']))
                : ($arrAt ? date('d-m-Y', strtotime((string) $arrAt)) : $depDateDisplay);
            $depTimeDisplay = !empty($leg['depart_time'])
                ? date('h:i a', strtotime((string) $leg['depart_time']))
                : ($depAt ? date('h:i a', strtotime((string) $depAt)) : '');
            $arrTimeDisplay = !empty($leg['arrive_time'])
                ? date('h:i a', strtotime((string) $leg['arrive_time']))
                : ($arrAt ? date('h:i a', strtotime((string) $arrAt)) : '');

            $durMinutes = (int) ($leg['duration_minutes'] ?? 0);
            $durDisplay = !empty($leg['duration']) ? (string) $leg['duration'] : adivaha_getduration_from_minutes($durMinutes);

            // Carrier the customer should see. Normally Adivaha's own leg/meta code +
            // name are correct. But when a fare comes under a ticketing/virtual shell
            // code (e.g. "W1" = World Ticket, with no real airline name), we instead
            // use the real operating-carrier code from meta.segments[].operated_by
            // (e.g. "VK" = ValueJet), so the logo + resolved name are the airline the
            // customer actually flies rather than the shell's wrong/foreign name.
            $legCode    = (string) ($leg['code'] ?? $meta['code'] ?? '');
            $legAirline = (string) ($leg['airline'] ?? $meta['airline'] ?? '');
            $legOrigin = strtoupper(trim((string) ($leg['origin'] ?? '')));
            $legDest   = strtoupper(trim((string) ($leg['destination'] ?? '')));

            // CARRIER RESOLUTION (rewritten 2026-11-11, verified against 842 live NG
            // offers — docs/research/ng-domestic-airline-mapping.md).
            //
            // Adivaha ALWAYS carries the TRUE operating carrier in segments[].operated_by
            // (0/842 offers were missing it). The displayed meta.code/airline is often a
            // ticketing SHELL (A1 "APG Airline", W1 "World Ticket") OR a correct code with
            // a STALE name (UN→"Transaero", QI→"Cimber Air"). So:
            //  (1) prefer operated_by as the operating code whenever it is present and
            //      differs from a detected shell — but NEVER invent a carrier (operated_by
            //      comes straight from Adivaha). The old code only swapped for codes the
            //      shell heuristic/DB-rule flagged; that missed named-shell cases.
            //  (2) resolve the final code to an AUTHORITATIVE name via
            //      airline_name_override() (country-scoped) so a stale flights_airlines row
            //      can't surface a defunct/foreign airline. '' = no override → keep what we
            //      have (Adivaha name, else the code for client-side lookup).
            // Shell detection: an empty name, a name equal to the code, or a known
            // ticketing-shell code (A1 = APG/GDS consolidator, W1 = World Ticket) — all
            // are NOT the airline the customer flies. flight_shell_rule_matches() lives in
            // functions.php which the gateway does not load, so we detect the known NG
            // shells inline too (self-contained).
            $__knownShell = in_array(strtoupper($legCode), ['A1', 'W1'], true);
            $shellCarrier = ($legAirline === '' || $legAirline === $legCode || $__knownShell);
            if (!$shellCarrier && function_exists('flight_shell_rule_matches')) {
                $shellCarrier = flight_shell_rule_matches($db, 'adivaha', $legCode, $legOrigin, $legDest);
            }
            // Prefer the TRUE operating carrier (operated_by). Verified against 842 live
            // offers: operated_by is always present and is the real operator. Swap when it
            // differs from a shell display code; never invent (operated_by is Adivaha's).
            // When expanded from segments, use THIS segment's own operated_by (each hop
            // can be a different carrier); else fall back to the offer-wide one.
            $segOperatedBy = (string) ($leg['_operated_by'] ?? '');
            $effectiveOperated = $segOperatedBy !== '' ? $segOperatedBy : $operatingCarrierCode;
            if ($effectiveOperated !== '' && $effectiveOperated !== $legCode && $shellCarrier) {
                $legCode    = $effectiveOperated;
                $legAirline = $effectiveOperated; // bare code; name resolved just below
            }

            // Authoritative name override on the FINAL operating code (fixes the stale
            // UN→Transaero / QI→Cimber / VK→raw-code names). Country-scoped so it only
            // applies on the intended routes and can never mislabel a foreign carrier
            // that happens to share the IATA code. Uses the gateway-local resolver
            // (functions.php is not loaded in /modules/).
            $__ovName = adivaha_airline_name_override($db, $legCode, $legOrigin, $legDest);
            if ($__ovName !== '') {
                $legAirline = $__ovName;
            }

            $flight = (object) [
                'img'               => $legCode,
                'flight_no'         => (string) ($leg['flight_number'] ?? $meta['flight_number'] ?? ''),
                'airline'           => $legAirline,
                // Per-segment cabin/baggage when expanded, else the offer-wide values.
                'class'             => (string) (($leg['_cabin_class'] ?? '') !== '' ? $leg['_cabin_class'] : ($meta['cabin'] ?? $rawClass)),
                'baggage'           => ($leg['_checkin_baggage'] ?? '') !== '' ? (string) $leg['_checkin_baggage'] : ($checkedBagDisplay !== '' ? $checkedBagDisplay : 'As per airline policy'),
                'cabin_baggage'     => ($leg['_cabin_baggage'] ?? '') !== '' ? (string) $leg['_cabin_baggage'] : ($cabinBagDisplay !== '' ? $cabinBagDisplay : 'As per airline policy'),
                'departure_airport' => (string) ($leg['origin'] ?? ''),
                'departure_time'    => $depTimeDisplay,
                'arrival_airport'   => (string) ($leg['destination'] ?? ''),
                'arrival_time'      => $arrTimeDisplay,
                'departure_date'    => $depDateDisplay,
                'arrival_date'      => $arrDateDisplay,
                // RAW ISO datetimes (carry the airport offset/UTC) so the e-ticket can
                // compute EXACT layover + total-journey times across timezones. The
                // display strings above are LOCAL-only; the ticket falls back to them
                // when these are absent (older bookings / other suppliers).
                'departure_iso'     => $depAt ? (string) $depAt : '',
                'arrival_iso'       => $arrAt ? (string) $arrAt : '',
                // Per-segment terminals + aircraft (empty when the provider omits them;
                // the client flag engine suppresses the terminal-change flag on empties).
                'terminal_from'     => (string) ($leg['_terminal_from'] ?? ''),
                'terminal_to'       => (string) ($leg['_terminal_to'] ?? ''),
                'aircraft'          => (string) ($leg['_aircraft'] ?? ''),
                // TRUE operating carrier when it differs from the DISPLAYED (marketing)
                // code — a genuine codeshare, e.g. a BA-marketed flight operated by AA.
                // '' when there's no codeshare (operating == marketing) or we already
                // swapped a ticketing shell to its operator above. Powers the client's
                // "Operated by X" note (EU 2111/2005 / DOT 257 disclosure).
                'operating_code'    => ($segOperatedBy !== '' && strtoupper($segOperatedBy) !== strtoupper($legCode)) ? strtoupper($segOperatedBy) : '',
                'departure_code'    => (string) ($leg['origin'] ?? ''),
                'arrival_code'      => (string) ($leg['destination'] ?? ''),
                'currency'          => $currency,
                'price'             => $priceMarked,
                'actual_price'      => $priceActual,
                'duration_time'     => $durDisplay,
                'total_duration'    => $durDisplay,
                'stops'             => (int) ($leg['stops'] ?? $meta['stops'] ?? 0),
                'adult_price'       => $priceMarked,
                'child_price'       => $priceMarked,
                'infant_price'      => $priceMarked,
                'actual_adult_price'  => $priceActual,
                'actual_child_price'  => $priceActual,
                'actual_infant_price' => $priceActual,
                'options'           => '',
                'booking_data'      => [
                    'trace_id'      => $traceId,
                    'trace_started_at' => $traceStartedAt,
                    'booking_token' => $offerId,
                    'offer_id'      => $offerId,
                    'supplier'      => 'adivaha',
                    'currency'      => $currency,
                    'base_currency' => $baseCurrency,
                    'amount'        => (float) $markedUp['price'],
                    'actual_amount' => (float) $converted['price'],
                    'sell_base'     => $sellBase,
                    'is_package'    => !empty($meta['is_package']),
                    'leg_index'     => (int) $legIdx,
                ],
                'redirect_url'    => '',
                'refundable'      => !empty($meta['refundable']) ? 'Refundable' : (string) ($offer['cancel_policy'] ?? ''),
                'supplier'        => 'adivaha',
                'type'            => $type,
                'has_ancillaries' => (int) ($module['ancillaries_enabled'] ?? 0) === 1,
                'fare_name'       => (string) ($meta['fare_name'] ?? ''),
                'is_series'       => !empty($meta['is_series']),
                'fare_label'      => (string) ($meta['fare_label'] ?? ''),
                'seats_remaining' => (int) ($meta['seats_remaining'] ?? $meta['seats_left'] ?? 0),
            ];
            // Collect into the leg's group (outbound segments together, return
            // segments together), preserving segment order.
            if (!isset($legGroupsByLeg[$groupIdx])) { $legGroupsByLeg[$groupIdx] = []; }
            $legGroupsByLeg[$groupIdx][] = $flight;
        }

        // Flatten the per-leg groups into the ordered 2D array the frontend expects:
        // legs[0] = outbound segments[], legs[1] = return segments[]. ksort keeps
        // leg 0 before leg 1 even if segments arrived interleaved.
        ksort($legGroupsByLeg);
        $legGroups = array_values($legGroupsByLeg);
        if (empty($legGroups)) return null;

        return [
            'legs'      => $legGroups,
            'price'     => (float) $markedUp['price'],
            'actual'    => (float) $converted['price'],
            'offer_id'  => $offerId,
            'leg_count' => (int) ($meta['leg_count'] ?? count($legGroups)),
            'is_package' => !empty($meta['is_package']),
            'meta'      => $meta,
        ];
    };

    $final_array = [];

    $packagedRT = 0;  // round-trip package offers emitted (one token, both sectors)
    $twoXsurfaced = 0; // 2x single sectors surfaced as one-ways

    foreach ($pollData['offers'] as $offer) {
        if (connection_aborted()) { exit; }
        if (!is_array($offer)) continue;
        $g = $buildLegGroups($offer);
        if ($g === null) continue;

        $isRoundSearch = ($type !== 'oneway' && $type !== 'multicity');

        if (!$isRoundSearch) {
            // One-way or multi-city: one offer, its leg group(s) as-is.
            // Surface the offer-level price so the listing never falls back to a leg price.
            $final_array[] = ['segments' => $g['legs'], 'price' => (float) ($g['price'] ?? 0), 'actual_price' => (float) ($g['actual'] ?? 0)];
            continue;
        }

        // ROUND SEARCH.
        //
        // The platform books exactly ONE offer_id per booking offer (the whole
        // review→revalidate→pay→issue pipeline is single-token: revalidate
        // re-prices one token, the charged price is that one offer's price). So a
        // round trip is only safe when Adivaha gives us ONE offer that already
        // carries BOTH sectors — a package/combined offer (meta.is_package /
        // leg_count >= 2, one offer_id books the whole journey, spec L44-46).
        if ($g['leg_count'] >= 2 || $g['is_package'] || count($g['legs']) >= 2) {
            // Package round trip: ONE offer, $g['price'] is the WHOLE-trip total (both
            // sectors). Surface it at offer level so the card shows the round-trip total,
            // not a single leg's figure (the one-way-looking-price bug). Do NOT sum legs.
            $final_array[] = ['segments' => $g['legs'], 'price' => (float) ($g['price'] ?? 0), 'actual_price' => (float) ($g['actual'] ?? 0)];  // one token, both legs
            $packagedRT++;
            continue;
        }

        // Adivaha "2x" single-sector offer (leg_count == 1): a separate outbound
        // OR return fare with its OWN offer_id. We deliberately DO NOT synthesise a
        // combined two-token round trip from these — the platform cannot re-price
        // or settle two tokens as one booking (doing so undercharged the customer
        // while both legs were booked). Instead we surface each sector as its own
        // one-way offer: each is fully revalidated and priced correctly on its own,
        // and the customer books each direction as a separate, correctly-priced
        // booking. (True combined 2x round trips are a deliberate future phase that
        // needs real multi-token support in the platform's revalidate/settle path.)
        // Single-sector offer surfaced as a one-way: its $g['price'] is that sector's
        // own correct price — surface it at offer level too.
        $final_array[] = ['segments' => $g['legs'], 'price' => (float) ($g['price'] ?? 0), 'actual_price' => (float) ($g['actual'] ?? 0)];
        $twoXsurfaced++;
    }

    if ($type !== 'oneway' && $type !== 'multicity') {
        error_log('adivaha search: round search -> ' . $packagedRT . ' package round-trip offer(s), '
            . $twoXsurfaced . ' single-sector (2x) offer(s) surfaced as one-ways.');
    }

    // Phase 2 (itinerary intelligence): attach origin/destination country + IANA
    // timezone to every segment from the master flights_airports table, so the
    // client flag engine can derive overnight/red-eye/connection-class/transit-visa.
    // One batch lookup; degrades to '' on unknown airports. Provider-agnostic helper.
    if (function_exists('flight_enrich_offer_segments')) {
        flight_enrich_offer_segments($db, $final_array);
    }

    echo json_encode($final_array);
    exit;

    } catch (Throwable $e) {
        // Never surface a raw 500 to the search frontend — degrade to a clean
        // empty/false envelope, like the other providers do.
        error_log('ADIVAHA SEARCH ERROR: ' . $e->getMessage());
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => false, 'message' => 'Adivaha search failed. Please try again.', 'response' => []]);
        exit;
    }
});
