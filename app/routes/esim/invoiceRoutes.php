<?php
// FILE: app/routes/esim/invoiceRoutes.php
// eSIM booking invoice routes

@$SECURE or die('Access Denied!');

$router->get('/invoice/esim/([a-zA-Z0-9]+)', function ($invoiceId) use ($SECURE, $db) {

    $booking = $db->get('bookings', '*', [
        'OR' => [
            'id' => $invoiceId,
            'invoice_id' => $invoiceId,
        ],
        'module_type' => 'esim',
    ]);

    if (!$booking) {
        http_response_code(404);
        $title = 'Invoice Not Found';
        $description = 'The requested invoice could not be found';
        $header = true;
        $footer = true;
        require_once views . 'includes/header.php';
        require_once views . '404.php';
        require_once views . 'includes/footer.php';
        exit;
    }

    $invoiceId = $booking['invoice_id'];

    // SECURITY (IDOR): restrict to owner / admin / creating session (replaces the
    // partial check below which let guests / null-user bookings through).
    enforceInvoiceAccess($db, $booking, root . 'bookings');

    $paymentStatus = $_GET['payment_status'] ?? null;
    if ($paymentStatus) {
        require_once 'app/lib/payment-gateway.php';

        $token = $_GET['token'] ?? '';
        if (!$token) {
            $_SESSION['error'] = 'Missing payment token. Please try again.';
            header('Location: ' . root . 'invoice/esim/' . $invoiceId);
            exit;
        }

        $action = in_array($paymentStatus, ['success', 'cancel', 'failure'], true) ? $paymentStatus : 'failure';
        $extra = [
            'gateway' => $booking['payment_method'] ?? 'unknown',
            'transaction_id' => $_GET['transaction_id'] ?? $_GET['session_id'] ?? null,
            'session_id' => $_GET['session_id'] ?? null,
            'module_type' => 'esim',
            'module' => $booking['module'] ?? 'airalo',
        ];

        $result = handle_payment_callback($token, $action, $extra);

        if (!empty($result['pending'])) {
            $_SESSION['success'] = $result['message'] ?? 'Your payment is being confirmed. Your eSIM booking will be finalised once the payment is verified.';
        } elseif ($action === 'success') {
            if ($result['success'] ?? false) {
                $_SESSION['success'] = 'Payment successful! Your eSIM booking is confirmed.';
            } else {
                $_SESSION['error'] = 'Payment successful but booking confirmation failed: ' . ($result['message'] ?? 'Unknown error');
            }
        } elseif ($action === 'cancel') {
            $_SESSION['error'] = 'Payment was cancelled.';
        } else {
            $_SESSION['error'] = 'Payment failed. Please try again.';
        }

        header('Location: ' . root . 'invoice/esim/' . $invoiceId);
        exit;
    }

    // Recovery path: if payment is already marked paid but Airalo wasn't issued,
    // attempt issuance when opening invoice so customer can proceed to activation.
    $bookingData = json_decode($booking['booking_data'] ?? '{}', true);
    if (!is_array($bookingData)) {
        $bookingData = [];
    }

    $airaloProvision = (array) ($bookingData['airalo_provision'] ?? []);
    $hasProvision = !empty($airaloProvision['id'])
        || !empty($airaloProvision['order_id'])
        || !empty($airaloProvision['qrcode_url'])
        || !empty($airaloProvision['iccid']);

    if (strtolower((string) ($booking['payment_status'] ?? '')) === 'paid' && !$hasProvision) {
        try {
            $issueUrl = root . 'modules/esim/airalo/issue';
            // Include the signed internal token — the supplier-action guard 403s a
            // loopback with no admin session AND no token, so without this the
            // recovery call ALWAYS failed and a paid-but-unissued customer could
            // never self-heal their eSIM. Mirrors the gateway loopback.
            $__recoverToken = function_exists('supplier_internal_token') ? supplier_internal_token((string)$invoiceId) : '';
            $ch = curl_init($issueUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['invoice_id' => $invoiceId, '_internal_token' => $__recoverToken]),
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
                CURLOPT_TIMEOUT => 60,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);

            $raw = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                throw new Exception('Airalo recovery request failed: ' . $curlError);
            }

            if ($httpCode !== 200) {
                throw new Exception('Airalo recovery request returned HTTP ' . $httpCode . ': ' . substr((string) $raw, 0, 300));
            }

            $issueResult = json_decode((string) $raw, true);
            if (!is_array($issueResult) || empty($issueResult['status'])) {
                throw new Exception('Airalo recovery issue failed: ' . ($issueResult['response_error'] ?? $issueResult['message'] ?? 'Unknown error'));
            }

            // Reload booking with latest provisioning data after successful recovery issue.
            $booking = $db->get('bookings', '*', [
                'invoice_id' => $invoiceId,
                'module_type' => 'esim',
            ]);

            // customer-flow audit #18: the recovery path provisioned the eSIM but
            // never pushed the voucher to the customer — so a customer whose payment
            // hit the dev_mode-mismatch no-issue branch only ever saw the QR on-screen
            // if they re-opened the invoice, with no email/WhatsApp. Push it now that
            // it's provisioned. bm_notify_paid is idempotent (atomic notified_paid_at),
            // so if the normal path already notified this is a no-op.
            if (function_exists('bm_notify_paid')) {
                try { bm_notify_paid($db, (string) $invoiceId); }
                catch (Throwable $e) { error_log('ESIM recovery notify: ' . $e->getMessage()); }
            }
        } catch (Throwable $e) {
            error_log('ESIM INVOICE RECOVERY ISSUE ERROR | Invoice: ' . $invoiceId . ' | ' . $e->getMessage());
        }
    }

    $bookingData = json_decode($booking['booking_data'] ?? '{}', true);
    applyInvoiceSessionCurrency($db, $_GET['currency'] ?? '', is_array($bookingData) ? $bookingData : []);

    $title = 'eSIM Invoice #' . $invoiceId;
    $description = 'View your eSIM booking invoice';
    $header = true;
    $footer = true;

    require_once views . 'includes/header.php';
    require_once views . 'modules/esim/invoice/index.php';
    require_once views . 'includes/footer.php';
});

// ---------------------------------------------------------------- DOWNLOAD INVOICE PDF
// eSIM was the ONE non-flight service whose invoice "download" only did
// window.print() (no PDF) — every other service serves the real priced PDF via
// a per-module route. Mirror that pattern so the shared summary.php
// downloadInvoice() button produces the same mPDF invoice everywhere. The
// no-price VOUCHER download already works for esim via the universal
// /api/booking/download-ticket/{id} route — this adds only the priced invoice.
$router->get('/api/esim/booking/download-invoice/([A-Za-z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    try {
        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId, 'module_type' => 'esim']);
        if (!$booking) { http_response_code(404); die('Booking not found'); }

        // IDOR GUARD: the PDF carries customer PII + pricing. Restrict to
        // admin / owner / creating session / valid payment token (same gate the
        // esim invoice PAGE and every other module's download uses).
        // FAIL-CLOSED: deny when the guard helper is unavailable.
        if (!function_exists('enforceInvoiceAccess')) {
            http_response_code(500);
            die('Access control unavailable.');
        }
        enforceInvoiceAccess($db, $booking);

        $pdfPath = function_exists('GENERATE_BOOKING_PDF') ? GENERATE_BOOKING_PDF($invoiceId) : null;
        if ($pdfPath && file_exists($pdfPath)) {
            while (ob_get_level()) { ob_end_clean(); } // drop any buffered output (e.g. BOM) that would corrupt the PDF
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="esim_invoice_' . $invoiceId . '.pdf"');
            header('Content-Length: ' . filesize($pdfPath));
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');
            readfile($pdfPath);
            exit;
        }
        throw new Exception('Failed to generate or find invoice PDF');
    } catch (\Throwable $e) {
        http_response_code(500);
        die('Error downloading invoice');
    }
});
