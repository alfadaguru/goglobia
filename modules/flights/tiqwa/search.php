<?php
// path: modules/flights/tiqwa/search.php
// Tiqwa Flights — offer search + normalisation.
// POST flights/tiqwa/search
//
// Tiqwa search is SYNCHRONOUS (unlike adivaha's async trace/poll): one GET
// /v1/flight/search returns the offers array directly; multi-city is a POST
// /v1/flight/multi_city/search. We normalise each offer into the SAME canonical
// shape every other provider emits: an array of { segments: [ [flightObj], ... ] },
// where segments[0] = outbound leg-group and segments[1] = inbound (round trip),
// each flightObj carrying a booking_data blob with the opaque Tiqwa `flight_id`
// (offer id) that revalidate/book reuse in the URL path.
//
// PRICING (audit decision A): our MARKUP() is the SINGLE source of truth. Tiqwa's
// own account-side markup must be left zero/deactivated (managed via the admin
// console in utilities.php) so we never mark up twice. Tiqwa offer.amount is the
// TOTAL for ALL passengers; the per-passenger fare we surface comes from
// travelers_price[] (per-type {adult/child/infant}), consistent with how the
// platform treats a per-pax offer price.

if (!function_exists('tiqwa_fmt_time')) {
    function tiqwa_fmt_time($iso) {
        $iso = trim((string) $iso);
        return $iso !== '' ? date('h:i a', strtotime($iso)) : '';
    }
}
if (!function_exists('tiqwa_fmt_date')) {
    function tiqwa_fmt_date($iso) {
        $iso = trim((string) $iso);
        return $iso !== '' ? date('d-m-Y', strtotime($iso)) : '';
    }
}
if (!function_exists('tiqwa_dur_display')) {
    /** minutes → "H:MM" (matches the platform's duration display). */
    function tiqwa_dur_display($minutes) {
        $minutes = (int) $minutes;
        if ($minutes <= 0) return '';
        return intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }
}

$router->post('flights/tiqwa/search', function () use ($db) {

    @set_time_limit(90);
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }

    header('Access-Control-Allow-Origin: *');
    header('Content-Type: application/json');

    try {
        $module = getTiqwaModule($db);
        if (!$module) {
            echo json_encode(['status' => false, 'message' => 'Tiqwa module not configured', 'response' => []]);
            exit;
        }
        $credentials = getTiqwaCredentials($db);
        if (!$credentials || $credentials['api_token'] === '') {
            echo json_encode(['status' => false, 'message' => 'Tiqwa access token not configured. Configure the module in admin.', 'response' => []]);
            exit;
        }
        $token = $credentials['api_token'];
        $base  = $credentials['flight_base'];

        $currency = strtoupper($_POST['currency'] ?? 'NGN');
        $type     = $_POST['type'] ?? ($_SESSION['flight_type'] ?? 'oneway');

        // Fare-hold timer anchor — stamped once, the instant this search runs, and
        // carried on every returned offer's booking_data (mirrors adivaha). The
        // booking page counts the per-module fare window down from here. Unix seconds.
        $traceStartedAt = time();

        // ---- Map platform cabin class to Tiqwa's cabin enum --------------------
        // Tiqwa cabin values (Flight.v1.json /search `cabin`): economy / premium_economy
        // / business / first (lowercase).
        $cabinMap = [
            'economy' => 'economy', 'premium_economy' => 'premium_economy',
            'premiumeconomy' => 'premium_economy', 'premium' => 'premium_economy',
            'business' => 'business', 'first' => 'first',
        ];
        $rawClass = strtolower(trim((string) ($_POST['class'] ?? 'economy')));
        $cabin = $cabinMap[$rawClass] ?? 'economy';

        $adults   = max(1, (int) ($_POST['adults'] ?? 1));
        $children = max(0, (int) ($_POST['childrens'] ?? 0));
        $infants  = max(0, (int) ($_POST['infants'] ?? 0));

        // ================= MULTI-CITY: POST /multi_city/search =================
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
            $destinations = [];
            foreach ($routes as $i => $r) {
                $from = strtoupper(trim((string) ($r['from'] ?? '')));
                $to   = strtoupper(trim((string) ($r['to'] ?? '')));
                $dRaw = trim((string) ($r['date'] ?? ''));
                $ts   = $dRaw !== '' ? strtotime($dRaw) : false;
                if ($from === '' || $to === '' || $ts === false || $from === $to) {
                    echo json_encode(['status' => false, 'message' => 'Multicity route ' . ($i + 1) . ' is missing a valid origin, destination or date.']);
                    exit;
                }
                $destinations[] = [
                    'origin'         => $from,
                    'destination'    => $to,
                    'departure_date' => date('Y-m-d', $ts),
                ];
            }
            if (count($destinations) < 2) {
                echo json_encode(['status' => false, 'message' => 'Multicity needs at least 2 valid segments.']);
                exit;
            }
            if (count($destinations) > 6) {
                echo json_encode(['status' => false, 'message' => 'Tiqwa multicity supports at most 6 routes.']);
                exit;
            }

            $body = [
                'destinations' => $destinations,
                'cabin'        => $cabin,
                'adults'       => $adults,
                'children'     => $children,
                'infants'      => $infants,
            ];
            $res = tiqwaApiRequest('POST', $base . '/multi_city/search', $body, $token, [], 60);
            tiqwaLog('search/multi_city', $body, $res['raw'], $res['http_code'], $res['curl_error']);
            $offers = is_array($res['data']) ? $res['data'] : [];
        } else {
            // ================= ONE-WAY / ROUND: GET /search =================
            foreach (['origin', 'destination', 'departure_date'] as $req) {
                if (!isset($_POST[$req]) || trim((string) $_POST[$req]) === '') {
                    echo json_encode(['status' => false, 'message' => $req . ' - param or value missing']);
                    exit;
                }
            }
            $origin = strtoupper(trim((string) $_POST['origin']));
            $dest   = strtoupper(trim((string) $_POST['destination']));
            if ($origin === $dest) {
                echo json_encode(['status' => false, 'message' => 'Origin and destination cannot be the same.']);
                exit;
            }
            if ($type !== 'oneway' && (!isset($_POST['return_date']) || trim((string) $_POST['return_date']) === '')) {
                echo json_encode(['status' => false, 'message' => 'return_date - param or value missing for round trip']);
                exit;
            }

            // ---- DATE guards (gaps 46 past-date, 45 return<departure) ---------
            // Day-granularity compare so "today" is allowed.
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

            $q = [
                'origin'         => $origin,
                'destination'    => $dest,
                'departure_date' => date('Y-m-d', strtotime((string) $_POST['departure_date'])),
                'cabin'          => $cabin,
                'adults'         => $adults,
            ];
            if ($children > 0) $q['children'] = $children;
            if ($infants > 0)  $q['infants']  = $infants;
            if ($type !== 'oneway') {
                $q['return_date'] = date('Y-m-d', strtotime((string) $_POST['return_date']));
            }
            $url = $base . '/search?' . http_build_query($q);
            $res = tiqwaApiRequest('GET', $url, null, $token, [], 60);
            tiqwaLog('search', $q, $res['raw'], $res['http_code'], $res['curl_error']);
            // Tiqwa search returns an array of offers (or {data:[...]}); tolerate both.
            $offers = is_array($res['data'])
                ? (isset($res['data'][0]) ? $res['data'] : ($res['data']['data'] ?? []))
                : [];
        }

        if (!$res['success']) {
            echo json_encode(['status' => false, 'message' => 'Tiqwa search failed: ' . tiqwaExtractError($res), 'response' => []]);
            exit;
        }
        if (empty($offers) || !is_array($offers)) {
            echo json_encode([]); // no results — clean empty array (same as other providers)
            exit;
        }

        // ---- Normalise each offer into the canonical platform shape ------------
        // $priceMarked/$priceActual = the WHOLE-TRIP marked-up / net total (what the
        // booking page uses as the charged subtotal). $paxPrices carries the honest
        // per-type marked-up + net fares (adult/child/infant) for display.
        $buildLeg = function (array $seg, $priceMarked, $priceActual, $currency, $rawClass, array $paxPrices = []) {
            $airline = is_array($seg['airline_details'] ?? null) ? $seg['airline_details'] : [];
            $code = (string) ($airline['code'] ?? $seg['marketing_airline'] ?? $seg['operating_airline'] ?? '');
            $depIso = (string) ($seg['departure_time'] ?? '');
            $arrIso = (string) ($seg['arrival_time'] ?? '');
            return (object) [
                'img'               => $code,
                'flight_no'         => (string) ($seg['flight_number'] ?? ''),
                'airline'           => (string) ($airline['name'] ?? $code),
                'class'             => (string) ($seg['cabin_type'] ?? $rawClass),
                'baggage'           => (string) ($seg['baggage'] ?? 'As per airline policy'),
                'cabin_baggage'     => 'As per airline policy',
                'departure_airport' => (string) ($seg['airport_from'] ?? ''),
                'departure_time'    => tiqwa_fmt_time($depIso),
                'arrival_airport'   => (string) ($seg['airport_to'] ?? ''),
                'arrival_time'      => tiqwa_fmt_time($arrIso),
                'departure_date'    => tiqwa_fmt_date($depIso),
                'arrival_date'      => tiqwa_fmt_date($arrIso),
                'departure_iso'     => $depIso,
                'arrival_iso'       => $arrIso,
                'departure_code'    => (string) ($seg['airport_from'] ?? ''),
                'arrival_code'      => (string) ($seg['airport_to'] ?? ''),
                'currency'          => $currency,
                'price'             => $priceMarked,
                'actual_price'      => $priceActual,
                'duration_time'     => tiqwa_dur_display($seg['duration'] ?? 0),
                'total_duration'    => tiqwa_dur_display($seg['duration'] ?? 0),
                'stops'             => 0,
                'adult_price'       => $paxPrices['adult_marked']  ?? $priceMarked,
                'child_price'       => $paxPrices['child_marked']  ?? '0.00',
                'infant_price'      => $paxPrices['infant_marked'] ?? '0.00',
                'actual_adult_price'  => $paxPrices['adult_actual']  ?? $priceActual,
                'actual_child_price'  => $paxPrices['child_actual']  ?? '0.00',
                'actual_infant_price' => $paxPrices['infant_actual'] ?? '0.00',
                'options'           => '',
                'logo'              => (string) ($airline['logo'] ?? ''),
            ];
        };

        $final = [];
        foreach ($offers as $offer) {
            if (!is_array($offer)) continue;
            $flightId = (string) ($offer['id'] ?? '');
            if ($flightId === '') continue;

            $baseCurrency = strtoupper((string) ($offer['currency'] ?? $currency));

            // ---- PER-PASSENGER net fares from Tiqwa travelers_price[] -------------
            // Tiqwa returns travelers_price as an array of single-key maps, e.g.
            //   [{"adult":110000.0},{"infant":22000.0}]  (verified live).
            // Capture EACH type's own fare — previously only `adult` was read and that
            // single per-adult number was then (wrongly) used as the whole price AND
            // copied onto child_price/infant_price. For a 1 adult + 1 infant booking
            // the infant's ₦22,000 was never charged, so issue-time reconciliation saw
            // the supplier's real `amount` (₦138,500) tower ~22% over the paid adult
            // fare and refunded+cancelled the ticket. (See FARE-TIMER report.)
            $adultNet = 0.0; $childNet = 0.0; $infantNet = 0.0;
            if (!empty($offer['travelers_price']) && is_array($offer['travelers_price'])) {
                foreach ($offer['travelers_price'] as $tp) {
                    if (!is_array($tp)) continue;
                    if (isset($tp['adult']))  $adultNet  = (float) $tp['adult'];
                    if (isset($tp['child']))  $childNet  = (float) $tp['child'];
                    if (isset($tp['infant'])) $infantNet = (float) $tp['infant'];
                }
            }

            // ---- WHOLE-TRIP net total (what the customer is actually charged) -----
            // Prefer the offer's `amount` — Tiqwa's authoritative all-in total for ALL
            // passengers (it may exceed the bare sum of travelers_price because it also
            // carries taxes/fees), and it is EXACTLY what Tiqwa bills at issue, so
            // charging it keeps paid == issue amount (no reconciliation refund). Fall
            // back to the per-type sum, then to adult×pax, so a sparse response still
            // charges for every seat rather than one.
            $paxCount = max(1, $adults + $children + $infants);
            $tripNet  = (float) ($offer['amount'] ?? 0);
            if ($tripNet <= 0) {
                $tripNet = ($adultNet * max(1, $adults)) + ($childNet * $children) + ($infantNet * $infants);
            }
            if ($tripNet <= 0 && $adultNet > 0) {
                $tripNet = $adultNet * $paxCount;
            }
            // Per-adult fallback for the per-pax display fields when the split is absent.
            if ($adultNet <= 0) $adultNet = $tripNet / $paxCount;
            if ($tripNet <= 0 || $adultNet <= 0) continue;

            // MARKUP() is our single source of truth (Tiqwa-side markup zeroed). Apply
            // it to the WHOLE-TRIP net — that marked-up trip total becomes the offer
            // `price`/`actual_price` the booking page treats as the charged subtotal.
            $convertedTrip = CURRENCY_CONVERT($tripNet, $db, $baseCurrency, $currency);
            $markedUpTrip  = MARKUP($tripNet, $module, $db, $baseCurrency, $currency);
            if (!is_array($convertedTrip) || !isset($convertedTrip['price'])) $convertedTrip = ['price' => $tripNet];
            if (!is_array($markedUpTrip)  || !isset($markedUpTrip['price']))  $markedUpTrip  = ['price' => $tripNet];
            $priceMarked = number_format((float) $markedUpTrip['price'], 2, '.', '');   // WHOLE-TRIP marked-up total (charged)
            $priceActual = number_format((float) $convertedTrip['price'], 2, '.', '');  // WHOLE-TRIP net total

            // Per-passenger marked-up fares (honest per-type display on the booking page).
            $mkPax = function ($net) use ($db, $module, $baseCurrency, $currency) {
                if ($net <= 0) return '0.00';
                $m = MARKUP($net, $module, $db, $baseCurrency, $currency);
                return number_format((float) (is_array($m) && isset($m['price']) ? $m['price'] : $net), 2, '.', '');
            };
            $cvPax = function ($net) use ($db, $baseCurrency, $currency) {
                if ($net <= 0) return '0.00';
                $c = CURRENCY_CONVERT($net, $db, $baseCurrency, $currency);
                return number_format((float) (is_array($c) && isset($c['price']) ? $c['price'] : $net), 2, '.', '');
            };
            $paxPrices = [
                'adult_marked'  => $mkPax($adultNet),  'adult_actual'  => $cvPax($adultNet),
                'child_marked'  => $mkPax($childNet),  'child_actual'  => $cvPax($childNet),
                'infant_marked' => $mkPax($infantNet), 'infant_actual' => $cvPax($infantNet),
            ];

            $bookingData = [
                'flight_id'     => $flightId,     // Tiqwa opaque offer id (used in confirm/book URL)
                'booking_token' => $flightId,
                'offer_id'      => $flightId,
                'supplier'      => 'tiqwa',
                'currency'      => $currency,
                'base_currency' => $baseCurrency,
                'amount'        => (float) $markedUp['price'],
                'actual_amount' => (float) $converted['price'],
                'adult_net'     => $adultNet,
                // Fare-hold timer anchor (mirrors adivaha/search.php): the moment
                // this search ran. The booking page starts the per-module fare
                // countdown from here so a stale Tiqwa fare forces a re-search
                // BEFORE its known pay-time drift can reach payment. Unix seconds.
                'trace_started_at' => $traceStartedAt,
            ];

            // Build leg-groups: outbound[] (segments[0]) and inbound[] (segments[1]).
            $segments = [];
            $outbound = is_array($offer['outbound'] ?? null) ? $offer['outbound'] : [];
            $obGroup = [];
            foreach ($outbound as $seg) {
                if (!is_array($seg)) continue;
                $fl = $buildLeg($seg, $priceMarked, $priceActual, $currency, $rawClass, $paxPrices);
                $fl->booking_data   = $bookingData;
                $fl->redirect_url   = '';
                $fl->refundable     = !empty($offer['document_required']) ? '' : (string) ($offer['refundable'] ?? '');
                $fl->supplier       = 'tiqwa';
                $fl->type           = $type;
                $fl->has_ancillaries = false;
                $fl->fare_name      = (string) ($offer['fare_basis'] ?? '');
                $fl->stops          = (int) ($offer['outbound_stops'] ?? 0);
                $obGroup[] = $fl;
            }
            if (!empty($obGroup)) $segments[] = $obGroup;

            $inbound = is_array($offer['inbound'] ?? null) ? $offer['inbound'] : [];
            if (!empty($inbound)) {
                $ibGroup = [];
                foreach ($inbound as $seg) {
                    if (!is_array($seg)) continue;
                    $fl = $buildLeg($seg, $priceMarked, $priceActual, $currency, $rawClass, $paxPrices);
                    $fl->booking_data    = $bookingData;
                    $fl->redirect_url    = '';
                    $fl->refundable      = (string) ($offer['refundable'] ?? '');
                    $fl->supplier        = 'tiqwa';
                    $fl->type            = $type;
                    $fl->has_ancillaries = false;
                    $fl->stops           = (int) ($offer['inbound_stops'] ?? 0);
                    $ibGroup[] = $fl;
                }
                if (!empty($ibGroup)) $segments[] = $ibGroup;
            }

            if (!empty($segments)) {
                // OFFER-LEVEL PRICE (round-trip fix): Tiqwa's offer.amount/travelers_price
                // is the WHOLE-offer total per pax (outbound+inbound for a round trip) —
                // $priceMarked already holds it. Previously we pushed only 'segments', so
                // the listing (flights.php) fell back to a single leg's price and a round
                // trip showed a one-way-looking figure. Surface the real offer total at
                // the top level so the card shows the correct round-trip price. Do NOT sum
                // legs — each leg already carries the whole-trip total (package offer).
                $final[] = [
                    'segments'     => $segments,
                    'price'        => (float) $priceMarked,
                    'actual_price' => (float) $priceActual,
                    'currency'     => $currency,
                ];
            }
        }

        echo json_encode($final);
        exit;

    } catch (Throwable $e) {
        error_log('TIQWA SEARCH ERROR: ' . $e->getMessage());
        if (!headers_sent()) header('Content-Type: application/json');
        echo json_encode(['status' => false, 'message' => 'Tiqwa search failed. Please try again.', 'response' => []]);
        exit;
    }
});
