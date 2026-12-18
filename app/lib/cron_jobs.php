<?php
/**
 * app/lib/cron_jobs.php
 *
 * Reusable sweep functions extracted verbatim from the inline cron-route handlers
 * so the central dispatcher (app/lib/cron_registry.php) can call them directly AND
 * the original /cron/* endpoints keep working (each route now just calls its fn and
 * echoes the returned summary). Pure move: business logic, thresholds, grace
 * windows, claim guards and TOCTOU re-reads are UNCHANGED.
 *
 * Every function takes ($db) and returns an array summary. Dependency require_once
 * calls that lived in the route are performed INSIDE each function (guarded) so the
 * function is self-contained when driven from the dispatcher.
 *
 * Path note: the routes used dirname(__DIR__, 3) (app/routes/crons → repo root).
 * From app/lib/ the repo root is dirname(__DIR__, 2); template/view paths that were
 * __DIR__.'/../../views' in the route are __DIR__.'/../views' here.
 */

if (!class_exists('CronNoopRouter')) {
    /**
     * Some supplier module files (modules/flights/adivaha/creds.php,
     * modules/flights/tiqwa/utilities.php) are NOT pure libraries — they both define
     * helper functions AND register routes via `$router->get/post(...)` at include
     * time. The inline cron routes got away with require_once-ing them only because
     * `$router` happened to be in scope during route dispatch. When the CENTRAL
     * dispatcher requires them (from /cron/run or the post-response heartbeat, where
     * `$router` may be absent) those registration lines fatal on a null `$router`.
     *
     * This no-op stand-in swallows every router call so the module's helper functions
     * still get defined while its route registrations harmlessly do nothing. Use via
     * `_cron_require_module($path)` which injects it as a local `$router`.
     */
    class CronNoopRouter
    {
        public function __call($name, $args) { return $this; }
        public static function __callStatic($name, $args) { return null; }
    }
}

if (!function_exists('_cron_require_module')) {
    /**
     * require_once a module file that may register routes, with a safe local $router
     * so include-time `$router->get/post(...)` calls no-op instead of fataling.
     * Returns true if the file was required (or already loaded).
     */
    function _cron_require_module(string $path): bool
    {
        if (!is_file($path)) { return false; }
        // These module files do `global $router;` before registering routes, so a
        // LOCAL $router shim is ignored — we must provide it as a GLOBAL. Only inject
        // the no-op when there is no real router in scope (dispatcher/heartbeat path);
        // never clobber a genuine AppRouter\Router (the /cron/run endpoint path).
        $hadRouter = array_key_exists('router', $GLOBALS);
        $saved = $hadRouter ? $GLOBALS['router'] : null;
        if (!$hadRouter || !is_object($GLOBALS['router'])) {
            $GLOBALS['router'] = new CronNoopRouter();
        }
        // The module's route closures capture $db via `use ($db)` at registration
        // time; with the no-op router they never run, but PHP still warns on the
        // undefined var. Provide the request $db so the include is warning-clean.
        $db = $GLOBALS['db'] ?? null;
        try {
            require_once $path;
        } finally {
            // Restore the prior global state exactly.
            if ($hadRouter) { $GLOBALS['router'] = $saved; }
            else { unset($GLOBALS['router']); }
        }
        return true;
    }
}

if (!function_exists('refund_retry_sweep')) {
    function refund_retry_sweep($db): array
    {
        $MAX_ATTEMPTS = 5;                 // hard-stop: never retry a booking more than this
        $HARD_STOP_TAG = ' [refund-retry: GAVE UP after ' . $MAX_ATTEMPTS . ' attempts — admin must refund manually]';

        $out = ['status' => true, 'scanned' => 0, 'refunded' => 0, 'still_failing' => 0, 'gave_up' => 0, 'skipped' => 0, 'ran_at' => date('Y-m-d H:i:s')];

        if (!function_exists('refund_gateway_payment')) {
            return array_merge($out, ['status' => false, 'error' => 'refund_gateway_payment unavailable']);
        }

        // Candidates: money collected, auto-refund flagged-not-completed, not already a
        // terminal refund state, and not already hard-stopped.
        $candidates = $db->select('bookings', ['id', 'invoice_id', 'booking_payment_issue', 'payment_status', 'booking_status'], [
            'booking_payment_issue[~]' => 'AUTO-REFUND NOT completed',
            'payment_status' => 'paid',
            'LIMIT' => 200,
        ]);

        foreach ((array) $candidates as $b) {
            $out['scanned']++;
            $invoiceId = (string) ($b['invoice_id'] ?? '');
            $flag      = (string) ($b['booking_payment_issue'] ?? '');
            if ($invoiceId === '') { $out['skipped']++; continue; }

            // Already given up / already terminal -> skip.
            if (strpos($flag, 'refund-retry: GAVE UP') !== false) { $out['skipped']++; continue; }
            $bs = strtolower((string) ($b['booking_status'] ?? ''));
            if (in_array($bs, ['refunded', 'cancelled', 'voided'], true) && strtolower((string) ($b['payment_status'] ?? '')) === 'refunded') {
                $out['skipped']++; continue;
            }

            // Parse the current attempt count embedded in the flag ("[refund-retry: attempt N]").
            $attempts = 0;
            if (preg_match('/\[refund-retry: attempt (\d+)\]/', $flag, $m)) { $attempts = (int) $m[1]; }

            // Re-fetch the full booking for the refund call.
            $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
            if (!$booking) { $out['skipped']++; continue; }

            try {
                $res = refund_gateway_payment($db, $booking, null, 'Auto-refund retry (paid-but-unissued)');
            } catch (\Throwable $e) {
                error_log('refund_retry exception invoice=' . $invoiceId . ' : ' . $e->getMessage());
                $res = ['status' => 'failed', 'message' => $e->getMessage()];
            }

            $st = strtolower((string) ($res['status'] ?? 'failed'));

            if ($st === 'refunded') {
                // refund_gateway_payment already set payment_status='refunded' on success;
                // clear the stale flag so it drops out of future sweeps.
                $db->update('bookings', ['booking_payment_issue' => null], ['invoice_id' => $invoiceId]);
                $out['refunded']++;
                continue;
            }

            if ($st === 'in_progress') {
                // A claim is active (another worker / within the 10-min window). Benign —
                // leave untouched, don't burn an attempt.
                $out['skipped']++;
                continue;
            }

            // 'failed' or 'unsupported' -> a real non-recoverable-right-now outcome.
            $attempts++;
            if ($attempts >= $MAX_ATTEMPTS) {
                // Hard-stop: strip any prior attempt tag, append the GAVE-UP marker so it is
                // excluded from future sweeps and visible to admin.
                $base = preg_replace('/ \[refund-retry: attempt \d+\]/', '', $flag);
                $db->update('bookings', ['booking_payment_issue' => $base . $HARD_STOP_TAG], ['invoice_id' => $invoiceId]);
                error_log('refund_retry GAVE UP invoice=' . $invoiceId . ' after ' . $attempts . ' attempts status=' . $st . ' msg=' . ($res['message'] ?? ''));
                $out['gave_up']++;
            } else {
                $base = preg_replace('/ \[refund-retry: attempt \d+\]/', '', $flag);
                $db->update('bookings', ['booking_payment_issue' => $base . ' [refund-retry: attempt ' . $attempts . ']'], ['invoice_id' => $invoiceId]);
                $out['still_failing']++;
            }
        }

        return $out;
    }
}

if (!function_exists('bm_stranded_issue_sweep')) {
    function bm_stranded_issue_sweep($db): array
    {
        // Bounded (was set_time_limit(0) = unlimited when this was a dedicated endpoint).
        // Under the shared dispatcher an unlimited job can wedge the whole tick. We only
        // RAISE a too-low limit to 110s here; we deliberately DON'T lower an already-
        // higher ceiling (e.g. /cron/run sets 120s) — that larger bound is the request's
        // intentional hard cap and this job is allowed to use it. So the effective limit
        // is max(110, whatever the caller set): 110 via a legacy endpoint, 120 via
        // /cron/run. Never unlimited.
        $cur = (int) ini_get('max_execution_time');
        if ($cur !== 0 && $cur < 110) { @set_time_limit(110); }

        require_once dirname(__DIR__, 2) . '/app/lib/booking_manager.php';

        if (!function_exists('bm_settle_booking_payment')) {
            return [
                'success' => false,
                'run_at'  => date('Y-m-d H:i:s'),
                'message' => 'Booking Manager settle function unavailable.',
            ];
        }

        // Stranded = PAID live booking that never got a PNR. Cap the batch; the next
        // run picks up any remainder. Skip rows whose issue is actively in flight
        // (issue_claimed_at within the last 10 min) so we never race a live attempt.
        $cols = ['invoice_id', 'module', 'module_type', 'price_markup', 'currency_markup', 'issue_claimed_at'];
        $stranded = $db->select('bookings', $cols, [
            'payment_status'     => 'paid',
            'booking_status[!]'  => 'confirmed',
            'booking_channel[~]' => 'admin_live',
            'ORDER'              => ['id' => 'ASC'],
            'LIMIT'              => 50,
        ]) ?: [];

        $attempted = 0; $recovered = 0; $skipped = 0; $stillStranded = 0;

        foreach ($stranded as $b) {
            $inv = (string) ($b['invoice_id'] ?? '');
            if ($inv === '') { continue; }

            // Skip if an issue is actively in flight (claimed < 10 min ago).
            $claimedAt = (string) ($b['issue_claimed_at'] ?? '');
            if ($claimedAt !== '' && strtotime($claimedAt) !== false && strtotime($claimedAt) > (time() - 600)) {
                $skipped++;
                continue;
            }

            $attempted++;
            try {
                // method is cosmetic on the recovery path; bm_settle takes the
                // issue-only branch (no re-charge) for a paid live booking with no PNR.
                $res = bm_settle_booking_payment($db, $inv, 'manual_verified', [
                    'amount'   => (float) ($b['price_markup'] ?? 0),
                    'currency' => (string) ($b['currency_markup'] ?? 'NGN'),
                ]);
                $ok = !empty($res['ok']) && !empty($res['issued']);
                if ($ok) { $recovered++; } else { $stillStranded++; }
            } catch (\Throwable $e) {
                $stillStranded++;
                error_log('bm-stranded-issue ' . $inv . ': ' . $e->getMessage());
            }
        }

        // ------------------------------------------------------------------
        // SECOND SWEEP: un-notified SETTLED bookings (deferred-notify backstop).
        // The interactive /pay + /verify paths defer bm_notify_paid to AFTER the
        // response flushes. If the worker dies in that post-response window (deploy
        // kill, mPDF OOM, time-limit) the customer never gets their ticket/voucher —
        // and the stranded sweep above does NOT catch it (it only looks at
        // non-confirmed admin_live rows, so a CONFIRMED or manual booking is
        // invisible). bm_notify_paid's crash-release guard clears its claim on such a
        // failure, leaving notified_paid_at NULL — so here we re-drive bm_notify_paid.
        //
        // CRITICAL scope: only booking_status='confirmed' rows. A deferred notify is
        // ONLY ever issued for a booking bm_settle already CONFIRMED (it returns
        // notify_due solely on the confirmed/manual path). An on-hold / not-yet-
        // ticketed LIVE flight is left 'pending' WITHOUT an issue-error field, so it
        // would slip past bm_notify_paid's fulfilment guard (which only blocks
        // pending+error) and get a PREMATURE 'ticket issued' email. Requiring
        // 'confirmed' here is the real fulfilment signal and keeps those pending rows
        // out entirely — which also means stuck-pending bookings can't starve the
        // id-ASC/LIMIT window. Idempotent (atomic notified_paid_at claim).
        $renotified = 0; $renotifyFound = 0;
        try {
            // EXACT-match the channels — NOT Medoo [~] LIKE: the '_' in
            // 'admin_live'/'admin_manual' defeats Medoo's %..% auto-wrap (known trap), so a
            // LIKE 'admin_%' would silently match nothing. An IN on the exact values is
            // unambiguous. 'agent' is included for parity even though agent settles notify
            // inline today — a harmless, guard-protected backstop if that ever changes.
            $unnotified = $db->select('bookings', ['invoice_id'], [
                'payment_status'   => 'paid',
                'booking_status'   => 'confirmed',     // real fulfilment signal — never a pending/on-hold flight
                'notified_paid_at'  => null,
                'booking_channel'  => ['admin_live', 'admin_manual', 'agent'],
                'ORDER'            => ['id' => 'ASC'],
                'LIMIT'            => 50,
            ]) ?: [];
            $renotifyFound = count($unnotified);
            foreach ($unnotified as $u) {
                $uinv = (string) ($u['invoice_id'] ?? '');
                if ($uinv === '') { continue; }
                try {
                    if (function_exists('bm_notify_paid')) { bm_notify_paid($db, $uinv); $renotified++; }
                } catch (\Throwable $e) {
                    error_log('bm-renotify ' . $uinv . ': ' . $e->getMessage());
                }
            }
        } catch (\Throwable $e) { error_log('bm-renotify sweep: ' . $e->getMessage()); }

        return [
            'success'        => true,
            'run_at'         => date('Y-m-d H:i:s'),
            'found'          => count($stranded),
            'attempted'      => $attempted,
            'recovered'      => $recovered,
            'in_flight_skip' => $skipped,
            'still_stranded' => $stillStranded,
            'renotify_found' => $renotifyFound,
            'renotified'     => $renotified,
            // NOTE: the per-invoice $results[] (invoice_ids + messages) is deliberately
            // NOT returned — both this legacy endpoint and /cron/run echo the return as
            // PUBLIC unauthenticated JSON, and invoice_ids are customer/business data.
            // Counts above are the safe summary; per-record detail is in error_log.
            'message'        => sprintf('BM stranded-issue sweep: %d found, %d recovered, %d still stranded, %d in-flight skipped; renotify: %d found, %d sent.',
                count($stranded), $recovered, $stillStranded, $skipped, $renotifyFound, $renotified),
        ];
    }
}

if (!function_exists('adivaha_reconcile_sweep')) {
    function adivaha_reconcile_sweep($db): array
    {
        // Load the Adivaha API helpers (creds + request).
        if (!function_exists('adivahaApiRequest') || !function_exists('getAdivahaCredentials') || !function_exists('adivahaBearer')) {
            // creds.php also registers routes at include time — load it with a no-op
            // $router shim so those registrations don't fatal when $router is absent.
            _cron_require_module(dirname(__DIR__, 2) . '/modules/flights/adivaha/creds.php');
        }
        if (!function_exists('adivahaApiRequest') || !function_exists('adivahaBearer')) {
            return ['status' => false, 'message' => 'Adivaha API helpers unavailable'];
        }

        $graceMinutes = 5;   // let the inline read-back + any on_hold settle first
        $maxAgeHours  = 72;  // stop sweeping very old rows

        // Held Adivaha bookings: paid + pending + no local PNR yet, past the grace window.
        $candidates = $db->select('bookings',
            ['id', 'invoice_id', 'booking_data', 'pnr', 'currency_markup', 'price_markup'],
            [
                'module'         => 'adivaha',
                'payment_status' => 'paid',
                'booking_status' => 'pending',
                'created_at[>]'  => Medoo\Medoo::raw("(NOW() - INTERVAL {$maxAgeHours} HOUR)"),
                'created_at[<]'  => Medoo\Medoo::raw("(NOW() - INTERVAL {$graceMinutes} MINUTE)"),
                'ORDER'          => ['id' => 'ASC'],
                'LIMIT'          => 50,
            ]
        );

        $creds  = function_exists('getAdivahaCredentials') ? getAdivahaCredentials($db) : null;
        $bearer = $creds ? adivahaBearer($db, $creds) : null;
        $base   = $creds['base_url'] ?? ($creds['flight_base'] ?? $creds['base'] ?? '');
        if (!$bearer || $base === '') {
            return ['status' => false, 'message' => 'Adivaha not configured'];
        }

        $checked = 0; $confirmed = 0; $stillPending = 0; $flaggedRefund = 0; $skipped = 0; $errors = 0;
        foreach (($candidates ?: []) as $b) {
            if (trim((string) ($b['pnr'] ?? '')) !== '') { $skipped++; continue; }
            $bd  = json_decode((string) ($b['booking_data'] ?? ''), true);
            $ref = trim((string) ($bd['supplier_ref'] ?? $bd['order_id'] ?? ''));
            $inv = (string) $b['invoice_id'];

            // No reference to read back: a 502/503 that never returned a booking id.
            // Flag for refund so a charged-but-unbooked customer is not stranded.
            if ($ref === '') {
                $bd['review_state'] = 'adivaha_unbooked_no_reference';
                $db->update('bookings', [
                    'booking_data'          => json_encode($bd),
                    'booking_payment_issue' => 'Adivaha returned no booking reference after payment (5xx) — AUTO-REFUND NOT completed; admin must refund manually.',
                ], ['invoice_id' => $inv]);
                $flaggedRefund++; continue;
            }

            $checked++;
            try {
                $res = adivahaApiRequest('GET', $base . '/flights/booking-details?reference=' . urlencode($ref), null, $bearer, [], 30);
                adivahaLog('cron/reconcile-booking-details', ['reference' => $ref], $res['raw'], $res['http_code'], $res['curl_error'], $inv);
                $data = is_array($res['data'] ?? null) ? ($res['data']['data'] ?? $res['data']) : null;
                $pnr  = is_array($data) ? trim((string) ($data['pnr'] ?? '')) : '';
                $stat = is_array($data) ? strtolower((string) ($data['status'] ?? '')) : '';

                if (!empty($res['success']) && $pnr !== '') {
                    // Real PNR landed → confirm.
                    $bd['supplier'] = 'adivaha';
                    $db->update('bookings', [
                        'pnr'                   => $pnr,
                        'booking_status'        => 'confirmed',
                        'booking_data'          => json_encode($bd),
                        'booking_payment_issue' => null,
                    ], ['invoice_id' => $inv]);
                    $confirmed++;
                    if (function_exists('bm_notify_paid')) { try { bm_notify_paid($db, $inv); } catch (\Throwable $e) {} }
                } elseif (!empty($res['success']) && ($stat === 'on_hold' || $stat === 'pending' || $stat === 'processing')) {
                    // Real booking exists, airline not yet confirmed → wait for next sweep.
                    $stillPending++;
                } elseif ($res['http_code'] === 404 || (isset($res['data']['error']) && stripos((string) $res['data']['error'], 'not found') !== false)) {
                    // Adivaha has NO such booking → the 5xx did NOT book. Charged-but-unbooked
                    // → flag for refund so the customer is made whole.
                    $bd['review_state'] = 'adivaha_unbooked_confirmed';
                    $db->update('bookings', [
                        'booking_data'          => json_encode($bd),
                        'booking_payment_issue' => 'Adivaha has no booking for this reference — not booked; AUTO-REFUND NOT completed; admin must refund manually.',
                    ], ['invoice_id' => $inv]);
                    $flaggedRefund++;
                } else {
                    // Ambiguous (supplier error on read-back) → leave for next sweep.
                    $stillPending++;
                }
            } catch (\Throwable $e) {
                $errors++;
                error_log('ADIVAHA RECONCILE SWEEP | ' . $inv . ' ref=' . $ref . ' error: ' . $e->getMessage());
            }
        }

        return [
            'status'         => true,
            'candidates'     => count($candidates ?: []),
            'checked'        => $checked,
            'confirmed'      => $confirmed,
            'still_pending'  => $stillPending,
            'flagged_refund' => $flaggedRefund,
            'skipped'        => $skipped,
            'errors'         => $errors,
        ];
    }
}

if (!function_exists('tiqwa_complete_sweep')) {
    function tiqwa_complete_sweep($db): array
    {
        // Load the completion helper (lives in the Tiqwa module).
        if (!function_exists('tiqwa_complete_from_booking_details')) {
            // Both files register routes at include time — load with a no-op $router
            // shim so those registrations don't fatal when $router is absent.
            _cron_require_module(dirname(__DIR__, 2) . '/modules/flights/tiqwa/creds.php');      // getTiqwaCredentials + tiqwaApiRequest
            _cron_require_module(dirname(__DIR__, 2) . '/modules/flights/tiqwa/utilities.php');  // tiqwa_complete_from_booking_details
        }
        if (!function_exists('tiqwa_complete_from_booking_details')) {
            return ['status' => false, 'message' => 'Tiqwa completion helper unavailable'];
        }

        // Stranded = a Tiqwa booking that is PAID, still PENDING, has no PNR yet, and is
        // old enough that the webhook has had a fair chance (grace window). module is set
        // to 'tiqwa' by the issue path; module_type stays 'flights'.
        $graceMinutes = 3;   // give the webhook a few minutes before the sweep steps in
        $maxAgeHours  = 72;  // stop re-polling very old rows (Tiqwa reservations auto-expire)

        // Compute the time bounds IN SQL (NOW() - INTERVAL) rather than from PHP date()/
        // strtotime(): PHP and MySQL can run on different clocks (verified ~1h skew on this
        // host), so PHP-computed datetime bounds silently excluded genuinely-stranded rows.
        // Using Medoo raw against the DB's own NOW() removes any PHP<->MySQL clock dependency.
        $candidates = $db->select('bookings',
            ['id', 'invoice_id', 'booking_data', 'pnr', 'booking_status', 'payment_status', 'created_at'],
            [
                'module'         => 'tiqwa',
                'payment_status' => 'paid',
                'booking_status' => 'pending',
                'created_at[>]'  => Medoo\Medoo::raw("(NOW() - INTERVAL {$maxAgeHours} HOUR)"),   // not too old
                'created_at[<]'  => Medoo\Medoo::raw("(NOW() - INTERVAL {$graceMinutes} MINUTE)"), // past the webhook grace
                'ORDER'          => ['id' => 'ASC'],
                'LIMIT'          => 50,
            ]
        );

        $checked = 0; $completed = 0; $stillPending = 0; $errors = 0; $skipped = 0;
        foreach (($candidates ?: []) as $b) {
            // Skip if a PNR already landed (race with the webhook).
            if (trim((string) ($b['pnr'] ?? '')) !== '') { $skipped++; continue; }

            $bd = json_decode((string) ($b['booking_data'] ?? ''), true);
            $reference = trim((string) ($bd['supplier_ref'] ?? $bd['tiqwa_reference'] ?? ''));
            if ($reference === '') { $skipped++; continue; }  // no reference → nothing to poll

            $checked++;
            try {
                $r = tiqwa_complete_from_booking_details($db, $reference, (string) $b['invoice_id']);
                // The helper writes pnr + confirms + notifies when status===issued.
                if (!empty($r['status']) && (!empty($r['pnr']) || ($r['confirmed'] ?? false) || stripos((string) ($r['message'] ?? ''), 'issued') !== false)) {
                    $completed++;
                } else {
                    $stillPending++;
                }
            } catch (\Throwable $e) {
                $errors++;
                error_log('TIQWA COMPLETE SWEEP | ' . $b['invoice_id'] . ' ref=' . $reference . ' error: ' . $e->getMessage());
            }
        }

        return [
            'status'       => true,
            'candidates'   => count($candidates ?: []),
            'checked'      => $checked,
            'completed'    => $completed,
            'still_pending'=> $stillPending,
            'skipped'      => $skipped,
            'errors'       => $errors,
        ];
    }
}

if (!function_exists('abandoned_booking_sweep')) {
    function abandoned_booking_sweep($db): array
    {
        // Grace window (minutes) before an unpaid/pending booking is considered abandoned.
        // DB-overridable via settings.abandoned_booking_grace_minutes; clamped 60..10080.
        $grace = 180;
        try {
            $cfg = $db->get('settings', 'abandoned_booking_grace_minutes', ['id' => 1]);
            if ($cfg !== null && $cfg !== '' && is_numeric($cfg)) { $grace = (int) $cfg; }
        } catch (\Throwable $e) { /* column variance -> default */ }
        $grace = max(60, min(10080, $grace)); // never below 1h, never above 7d
        $cutoff = date('Y-m-d H:i:s', time() - ($grace * 60));

        // AG-G2 — FUNDING-AWARE AGENT GRACE. Agents pay from their wallet, funded by a
        // bank transfer into their DVA (NUBAN) — which can take minutes to hours to
        // land. The generic grace (default 3h) would auto-cancel an agent's booking out
        // from under them while they're waiting on the transfer. Give agent-channel
        // bookings a longer window (default 48h) so a transfer can settle, while STILL
        // releasing inventory eventually (no indefinite hold). DB-overridable via
        // settings.abandoned_agent_grace_minutes; clamped grace..20160 (1h..14d).
        $agentGrace = 2880; // 48h
        try {
            $acfg = $db->get('settings', 'abandoned_agent_grace_minutes', ['id' => 1]);
            if ($acfg !== null && $acfg !== '' && is_numeric($acfg)) { $agentGrace = (int) $acfg; }
        } catch (\Throwable $e) { /* column variance -> default */ }
        $agentGrace = max($grace, min(20160, $agentGrace)); // never shorter than the generic grace
        $agentCutoff = date('Y-m-d H:i:s', time() - ($agentGrace * 60));

        $out = ['status' => true, 'grace_minutes' => $grace, 'agent_grace_minutes' => $agentGrace, 'scanned' => 0, 'cancelled' => 0, 'holds_released' => 0, 'skipped' => 0, 'agent_held' => 0, 'ran_at' => date('Y-m-d H:i:s')];

        // Widen the SELECT to the MORE LENIENT (agent) cutoff and pull the fields needed
        // to identify an agent booking, then apply the correct per-channel cutoff below.
        $rows = $db->select('bookings', [
            'invoice_id', 'module_type', 'payment_status', 'booking_status', 'payment_due_at', 'created_at',
            'booking_channel', 'user_id', 'agency_id',
        ], [
            'payment_status'    => 'unpaid',
            'booking_status'    => 'pending',
            'payment_due_at'    => null,                 // excludes Pay-Later (it sets a due date)
            'module_type[!]'    => ['umrah', 'ai_trip'], // excludes Umrah + GIA (own sweeps)
            'created_at[<]'     => $agentCutoff,         // candidates at the widest window
            'LIMIT'             => 300,
        ]) ?: [];

        // AG-G2 re-audit FIX: booking_channel='agent' is only stamped at SETTLE (in the
        // agent pay handler) — an UNPAID agent booking (the state this grace protects)
        // still carries the 'web' default, so keying on booking_channel alone made the
        // longer grace never fire for its actual use case. Detect an agent booking
        // ROBUSTLY: channel='agent' OR the owning user_id/agency_id is a role='agent'
        // user (user_id is the agent at creation time). Cache the role lookup per uid.
        $roleCache = [];
        $isAgentUser = function ($uid) use ($db, &$roleCache) {
            $uid = (string) $uid;
            if ($uid === '') { return false; }
            if (array_key_exists($uid, $roleCache)) { return $roleCache[$uid]; }
            $r = false;
            try { $r = strtolower((string) ($db->get('users', 'role', ['user_id' => $uid]) ?: '')) === 'agent'; }
            catch (\Throwable $e) { $r = false; }
            return $roleCache[$uid] = $r;
        };

        foreach ($rows as $b) {
            $out['scanned']++;
            $invoiceId = (string) ($b['invoice_id'] ?? '');
            if ($invoiceId === '') { $out['skipped']++; continue; }

            // AG-G2: an AGENT booking is only abandoned past the LONGER agent grace;
            // inside that window (but past the generic cutoff) it is held, not cancelled,
            // so a pending bank transfer can still settle it. Agent = channel 'agent' OR
            // an agency_id OR a role='agent' owner (robust against the late channel stamp).
            $isAgent = strtolower((string) ($b['booking_channel'] ?? 'web')) === 'agent'
                || (string) ($b['agency_id'] ?? '') !== ''
                || $isAgentUser($b['user_id'] ?? '');
            $rowCutoff = $isAgent ? $agentCutoff : $cutoff;
            if ((string) ($b['created_at'] ?? '') >= $rowCutoff) {
                if ($isAgent) { $out['agent_held']++; } else { $out['skipped']++; }
                continue;
            }

            // Belt-and-braces: never cancel a booking on an active installment / PaySmallSmall
            // plan (those legitimately sit unpaid/pending and are driven by their own ledger).
            if (function_exists('installments_active_for') && installments_active_for($db, $invoiceId)) {
                $out['skipped']++;
                continue;
            }

            try {
                // Re-read live state so a booking that JUST got paid between the SELECT and
                // now is never cancelled (TOCTOU guard).
                $live = $db->get('bookings', ['payment_status', 'booking_status'], ['invoice_id' => $invoiceId]);
                if (!$live
                    || strtolower((string) ($live['payment_status'] ?? '')) !== 'unpaid'
                    || strtolower((string) ($live['booking_status'] ?? '')) !== 'pending') {
                    $out['skipped']++;
                    continue;
                }

                // Release any own-inventory stays hold so the night is resellable.
                $mt = strtolower((string) ($b['module_type'] ?? ''));
                if (in_array($mt, ['stays', 'hotels'], true) && function_exists('stays_hold_release')) {
                    try {
                        if (stays_hold_release($db, $invoiceId)) { $out['holds_released']++; }
                    } catch (\Throwable $e) { error_log('abandoned_sweep hold-release ' . $invoiceId . ': ' . $e->getMessage()); }
                }

                $appliedGrace = $isAgent ? $agentGrace : $grace;
                $db->update('bookings', [
                    'booking_status'        => 'cancelled',
                    'cancellation_status'   => 1,
                    'cancellation_response' => 'Auto-cancelled: payment not completed within ' . $appliedGrace . ' minutes of booking (abandoned-booking sweep'
                        . ($isAgent ? ', agent grace' : '') . ').',
                ], ['invoice_id' => $invoiceId]);
                $out['cancelled']++;
            } catch (\Throwable $e) {
                error_log('abandoned_booking_sweep ' . $invoiceId . ': ' . $e->getMessage());
                $out['skipped']++;
            }
        }

        // ── FRONT-DESK BOOK-ON-HOLD EXPIRY ──────────────────────────────────────────
        // A front-desk "held" booking blocks its room with a DEADLINE (hold_expires_at, the
        // property's hold window). This is NOT the grace-window pending case above — it's a
        // hard deadline. When it lapses unpaid, release the room (stays_on_cancelled — the same
        // hook the web/admin cancel uses), cancel the booking, and notify. Idempotent + TOCTOU-
        // guarded. A hold that got CONFIRMED (held→confirmed) is no longer 'held', so it's never
        // swept. NGN/own-inventory only — these are supplier stays walk-ins/phone holds.
        $out['holds_expired'] = 0;
        $nowTs = date('Y-m-d H:i:s');
        $heldRows = $db->select('bookings',
            ['invoice_id', 'module_type', 'email', 'phone', 'phone_country_code', 'first_name', 'last_name', 'price_markup', 'currency_markup'], [
            'booking_status'   => 'held',
            'hold_expires_at[<]'=> $nowTs,
            'LIMIT'            => 300,
        ]) ?: [];
        foreach ($heldRows as $hb) {
            $out['scanned']++;
            $invoiceId = (string) ($hb['invoice_id'] ?? '');
            if ($invoiceId === '') { $out['skipped']++; continue; }
            try {
                // TOCTOU: re-read live — a hold that was JUST confirmed (held→confirmed) between
                // the SELECT and now must NEVER be cancelled.
                $live = $db->get('bookings', ['booking_status', 'hold_expires_at'], ['invoice_id' => $invoiceId]);
                if (!$live || strtolower((string) ($live['booking_status'] ?? '')) !== 'held'
                    || empty($live['hold_expires_at']) || strtotime((string) $live['hold_expires_at']) > time()) {
                    $out['skipped']++;
                    continue;
                }
                // Release the room (consume→... no: it's still 'held', so release frees the night).
                // stays_on_cancelled runs the canonical release (hold → released) + any earning
                // reversal; fall back to stays_hold_release if the hook isn't loaded.
                $mt = strtolower((string) ($hb['module_type'] ?? ''));
                if (in_array($mt, ['stays', 'hotels'], true)) {
                    try {
                        if (function_exists('stays_on_cancelled')) { stays_on_cancelled($db, $invoiceId); }
                        elseif (function_exists('stays_hold_release')) { stays_hold_release($db, $invoiceId); }
                        $out['holds_released']++;
                    } catch (\Throwable $e) { error_log('held_sweep release ' . $invoiceId . ': ' . $e->getMessage()); }
                }
                // Cancel the booking (state-guarded: only flip a row still 'held').
                $db->update('bookings', [
                    'booking_status'        => 'cancelled',
                    'cancellation_status'   => 1,
                    'cancellation_response' => 'Auto-released: hold expired without confirmation (front-desk book-on-hold sweep).',
                    'hold_expires_at'       => null,
                    'updated_at'            => $nowTs,
                ], ['invoice_id' => $invoiceId, 'booking_status' => 'held']);
                $out['cancelled']++;
                $out['holds_expired']++;
                // Notify the guest the hold lapsed (best-effort, never blocks the sweep). Same
                // NOTIFY::cancellation($module, $customerData, $bookingData) signature the web
                // stays-cancel path uses (app/routes/stays/bookingRoutes.php).
                try {
                    if (class_exists('NOTIFY') && method_exists('NOTIFY', 'cancellation')) {
                        NOTIFY::cancellation('stays', [
                            'email'        => $hb['email'] ?? '',
                            'phone'        => $hb['phone'] ?? '',
                            'first_name'   => $hb['first_name'] ?? '',
                            'last_name'    => $hb['last_name'] ?? '',
                            'country_code' => $hb['phone_country_code'] ?? '',
                        ], [
                            'invoice_id'  => $invoiceId,
                            'amount'      => $hb['price_markup'] ?? 0,
                            'currency'    => $hb['currency_markup'] ?? 'USD',
                            'module_type' => 'Stay',
                        ]);
                    }
                } catch (\Throwable $e) { error_log('held_sweep notify ' . $invoiceId . ': ' . $e->getMessage()); }
            } catch (\Throwable $e) {
                error_log('held_booking_sweep ' . $invoiceId . ': ' . $e->getMessage());
                $out['skipped']++;
            }
        }

        // ── STALE BOOKING-DRAFT PURGE ───────────────────────────────────────────────
        // Booking drafts (logs_bookings) are short-lived checkout scratch rows keyed by
        // a 16-char hash. The flights deferred-payment path intentionally KEEPS its
        // draft at payment-intent (so a retry's /revalidate still finds it — see
        // flight_deferred_booking.php), which means the draft is no longer deleted at
        // intent. Purge drafts older than the grace window here so they do not
        // accumulate: by that age any real checkout has long since paid or been
        // abandoned (its booking row is cancelled by the sweep above), so the draft is
        // dead weight. Tiny JSON rows; best-effort (never block the sweep on failure).
        $out['drafts_purged'] = 0;
        try {
            $del = $db->delete('logs_bookings', ['created_at[<]' => $cutoff]);
            $out['drafts_purged'] = (is_object($del) && method_exists($del, 'rowCount')) ? (int) $del->rowCount() : 0;
        } catch (\Throwable $e) {
            error_log('abandoned_booking_sweep draft-purge: ' . $e->getMessage());
        }

        return $out;
    }
}

if (!function_exists('credits_reminders_sweep')) {
    function credits_reminders_sweep($db): array
    {
        $results        = [];
        $emails_sent    = 0;
        $skipped        = 0;

        $today          = new DateTime();

        $currency = $db->get('currencies', 'name', ['default' => 1]) ?? 'USD';
        $settings = $db->get('settings', '*') ?? [];
        $companyName = getBrandName($settings);

        // Active agents — filter usage/due in PHP (usage can fire before due date)
        $agents = $db->select('users',
            [
                'user_id',
                'first_name',
                'last_name',
                'email',
                'credit_limits',
                'credit_payment_days',
                'first_credit_usage_date',
                'credit_usage_reminder_percent',
            ],
            [
                'role'   => 'agent',
                'status' => 'active',
            ]
        );

        if (empty($agents)) {
            return [
                'success'     => true,
                'message'     => 'No eligible agents found.',
                'emails_sent' => 0,
            ];
        }

        $overdue_agents = [];
        $today_ts = $today->getTimestamp();

        foreach ($agents as $agent) {

            $user_id      = $agent['user_id'];
            $payment_days = intval($agent['credit_payment_days'] ?? 0);
            $first_usage  = $agent['first_credit_usage_date'] ?? null;
            $usage_pct    = max(0, min(100, intval($agent['credit_usage_reminder_percent'] ?? 0)));

            // AG-F2: floatval+round (was intval, which truncated sub-unit credit
            // amounts — inconsistent with the admin credits page's floatval fix).
            $used_credits = round((float) ($db->sum('credits', 'credits', [
                'user_id' => $user_id,
                'type'    => 'debit',
            ]) ?: 0), 2);

            if ($used_credits <= 0) {
                $skipped++;
                continue;
            }

            $total_added = round((float) ($db->sum('credits', 'credits', [
                'user_id' => $user_id,
                'type'    => 'credit',
            ]) ?: 0), 2);

            $threshold = 0.0;
            if ($usage_pct > 0 && $total_added > 0) {
                $threshold = round($total_added * $usage_pct / 100, 2);
            }
            $usage_hit = ($usage_pct > 0 && $threshold > 0 && $used_credits >= $threshold);

            $due_date = null;
            $days_overdue = null;
            $days_used = null;
            $payment_due = false;

            if (!empty($first_usage) && $payment_days > 0) {
                try {
                    $usage_date = new DateTime($first_usage);
                    $due_date   = clone $usage_date;
                    $due_date->modify("+{$payment_days} days");
                    $due_ts = $due_date->getTimestamp();
                    $payment_due = ($today_ts >= $due_ts);
                    $days_overdue = intval(floor(($today_ts - $due_ts) / 86400));
                    $days_used = intval($today->diff($usage_date)->days);
                } catch (Throwable $e) {
                    $payment_due = false;
                }
            }

            if (!$usage_hit && !$payment_due) {
                $skipped++;
                continue;
            }

            $trigger = $usage_hit && $payment_due ? 'usage_and_due'
                : ($usage_hit ? 'usage_threshold' : 'payment_due');

            $overdue_agents[] = [
                'user_id'           => $user_id,
                'receiverName'      => trim($agent['first_name'] . ' ' . $agent['last_name']),
                'email'             => $agent['email'],
                'credit_limit'      => $total_added,
                'used_credits'      => $used_credits,
                'amount_due'        => $used_credits,
                'currency'          => $currency,
                'payment_days'      => $payment_days,
                'usage_percent'     => $usage_pct,
                'usage_threshold'   => $threshold,
                'first_usage_date'  => $first_usage,
                'due_date'          => $due_date ? $due_date->format('Y-m-d') : null,
                'days_overdue'      => $days_overdue !== null ? max(0, $days_overdue) : 0,
                'days_used'         => $days_used ?? 0,
                'trigger'           => $trigger,
            ];
        }

        $template_file = __DIR__ . '/../views/notifications/emails/credits/payment_reminder.php';

        foreach ($overdue_agents as $agent) {

            if (empty($agent['email'])) continue;

            ob_start();
            $SECURE           = true;
            $receiverName     = $agent['receiverName'];
            $amount_due       = $agent['amount_due'];
            $currency         = $agent['currency'];
            $days_used        = $agent['days_used'];
            $payment_days     = $agent['payment_days'];
            $days_overdue     = $agent['days_overdue'];
            $credit_limit     = $agent['credit_limit'];
            $used_credits     = $agent['used_credits'];
            $first_usage_date = $agent['first_usage_date'] ?: date('Y-m-d');
            $due_date         = $agent['due_date'] ?: date('Y-m-d');
            $invoiceId        = null;
            $companyName      = $companyName;
            $settings         = $settings;

            include __DIR__ . '/../views/notifications/emails/header.php';
            include $template_file;
            include __DIR__ . '/../views/notifications/emails/footer.php';
            $emailBody = ob_get_clean();

            $subject = "⚠️ Credit Payment Reminder – {$currency} " . number_format($agent['amount_due'], 2) . " Due";

            $sent = SENDEMAIL($agent['email'], $agent['receiverName'], $subject, $emailBody);

            if ($sent) {
                $emails_sent++;
                $results[] = [
                    'user_id'     => $agent['user_id'],
                    'name'        => $agent['receiverName'],
                    'email'       => $agent['email'],
                    'amount_due'  => $agent['amount_due'],
                    'trigger'     => $agent['trigger'],
                    'days_overdue'=> $agent['days_overdue'],
                    'status'      => 'email_sent',
                ];
            } else {
                $results[] = [
                    'user_id' => $agent['user_id'],
                    'email'   => $agent['email'],
                    'status'  => 'email_failed',
                ];
            }
        }

        if (!empty($overdue_agents)) {
            $admins = $db->select('users', ['email', 'first_name', 'last_name'], [
                'role'   => ['admin', 'superadmin'],
                'status' => 'active',
            ]);

            if (!empty($admins)) {
                $admin_subject = "[ADMIN] " . count($overdue_agents) . " Agent(s) Need Credit Payment Attention";

                $admin_rows = '';
                foreach ($overdue_agents as $a) {
                    $dueLabel = $a['due_date']
                        ? (date('d M Y', strtotime($a['due_date'])) . " ({$a['days_overdue']}d)")
                        : '—';
                    $admin_rows .= "
                    <tr>
                        <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:13px;'>" . htmlspecialchars($a['receiverName']) . "</td>
                        <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:13px;'>" . htmlspecialchars($a['email']) . "</td>
                        <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:13px;'>{$a['used_credits']}</td>
                        <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:13px;'>{$a['currency']} {$a['amount_due']}</td>
                        <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:13px;'>{$a['trigger']}</td>
                        <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:13px;color:#dc2626;font-weight:600;'>{$dueLabel}</td>
                    </tr>";
                }

                $admin_body = "
                <!DOCTYPE html><html><body style='font-family:sans-serif;background:#f8fafc;padding:20px;'>
                <div style='max-width:780px;margin:0 auto;background:#fff;border-radius:8px;overflow:hidden;border:1px solid #e2e8f0;'>
                    <div style='background:#dc2626;padding:16px 24px;'>
                        <h2 style='color:#fff;font-size:16px;margin:0;'>⚠️ Credit Payment Reminder Summary</h2>
                        <p style='color:#fecaca;font-size:12px;margin:4px 0 0;'>Generated: " . date('d M Y, h:i A') . "</p>
                    </div>
                    <div style='padding:24px;'>
                        <p style='font-size:14px;color:#4a5568;margin-bottom:16px;'>The following " . count($overdue_agents) . " agent(s) hit a usage threshold and/or payment due date. Reminder emails have been sent.</p>
                        <table style='width:100%;border-collapse:collapse;font-family:sans-serif;'>
                            <thead>
                                <tr style='background:#f8fafc;'>
                                    <th style='padding:10px 12px;text-align:left;font-size:12px;color:#64748b;border-bottom:2px solid #e2e8f0;'>Agent</th>
                                    <th style='padding:10px 12px;text-align:left;font-size:12px;color:#64748b;border-bottom:2px solid #e2e8f0;'>Email</th>
                                    <th style='padding:10px 12px;text-align:left;font-size:12px;color:#64748b;border-bottom:2px solid #e2e8f0;'>Used</th>
                                    <th style='padding:10px 12px;text-align:left;font-size:12px;color:#64748b;border-bottom:2px solid #e2e8f0;'>Amount Due</th>
                                    <th style='padding:10px 12px;text-align:left;font-size:12px;color:#64748b;border-bottom:2px solid #e2e8f0;'>Trigger</th>
                                    <th style='padding:10px 12px;text-align:left;font-size:12px;color:#64748b;border-bottom:2px solid #e2e8f0;'>Due Date</th>
                                </tr>
                            </thead>
                            <tbody>$admin_rows</tbody>
                        </table>
                    </div>
                    <div style='background:#f8fafc;padding:12px 24px;border-top:1px solid #e2e8f0;text-align:center;'>
                        <a href='" . root . "admin/finance/credits' style='display:inline-block;background:#1e40af;color:#fff;padding:10px 24px;border-radius:6px;text-decoration:none;font-size:13px;font-weight:600;'>View Credits Section</a>
                    </div>
                </div>
                </body></html>";

                foreach ($admins as $admin) {
                    if (empty($admin['email'])) continue;
                    SENDEMAIL($admin['email'], $admin['first_name'] . ' ' . $admin['last_name'], $admin_subject, $admin_body);
                }
            }
        }

        // AG-F1: COUNTS ONLY — never return per-agent rows (name/email/amount-due).
        // The cron caller needs a run summary, not a PII dump; the detail is in the
        // emails + agent_audit, not in this HTTP response.
        return [
            'success'         => true,
            'run_at'          => date('Y-m-d H:i:s'),
            'total_agents'    => count($agents),
            'overdue_agents'  => count($overdue_agents),
            'skipped'         => $skipped,
            'emails_sent'     => $emails_sent,
        ];
    }
}
