<?php

// app/routes/insurance/invoiceRoutes.php
// Flight-compensation-claim confirmation / status page.
@$SECURE or die('Access Denied!');

$router->get('/insurance/claim/([A-Z0-9]{8})', function ($invoiceId) use ($SECURE, $db) {
    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId, 'module_type' => 'insurance']);

    if (!$booking) {
        http_response_code(404);
        $title = 'Claim not found';
        $description = '';
        require_once views . "includes/header.php";
        require_once views . "404.php";
        require_once views . "includes/footer.php";
        return;
    }
    // (view path set below after ownership check)

    // Ownership check (avoid the invoice-IDOR pattern flagged in the security
    // audit C3): a logged-in non-admin may only view their own claim. Guests can
    // view via the exact 8-char invoice id they were given (no PII beyond what
    // they submitted). Admins see everything.
    $isAdmin  = (($_SESSION['user_role'] ?? '') === 'admin');
    $ownerId  = $booking['user_id'] ?? null;
    $sessUser = $_SESSION['user_id'] ?? null;
    if (!$isAdmin && $ownerId && $sessUser && (string) $ownerId !== (string) $sessUser) {
        http_response_code(403);
        echo 'Access denied.';
        return;
    }

    $claimData = json_decode((string) ($booking['booking_data'] ?? ''), true) ?: [];

    $title = 'Flight Compensation Claim ' . $invoiceId;
    $description = '';
    require_once views . "includes/header.php";
    require_once views . "modules/insurance/claim.php";
    require_once views . "includes/footer.php";
});

// ---------------------------------------------------------------------------
// GET /invoice/insurance/{id} — PAID travel-insurance POLICY invoice (scaffolding).
// The standard paid-booking invoice (distinct from the free /insurance/claim/{id}
// page). Mirrors the eSIM invoice route: fetch booking, enforce ownership, handle
// the post-payment gateway callback, then render a policy invoice via the shared
// invoice summary include. Reached by the payment-gateway callback URL
// (invoice/insurance/, wired in globalRoutes) and by a paid-insurance booking.
// ---------------------------------------------------------------------------
$router->get('/invoice/insurance/([a-zA-Z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    $booking = $db->get('bookings', '*', [
        'OR' => ['id' => $invoiceId, 'invoice_id' => $invoiceId],
        'module_type' => 'insurance',
    ]);
    if (!$booking) {
        http_response_code(404);
        $title = 'Invoice Not Found'; $description = '';
        require_once views . "includes/header.php";
        require_once views . "404.php";
        require_once views . "includes/footer.php";
        return;
    }
    $invoiceId = $booking['invoice_id'];

    // IDOR: owner / admin / creating session only (same guard as every invoice).
    if (function_exists('enforceInvoiceAccess')) {
        enforceInvoiceAccess($db, $booking, root . 'bookings');
    }

    // Post-payment gateway callback (success/cancel/failure) — mirrors eSIM.
    $paymentStatus = $_GET['payment_status'] ?? null;
    if ($paymentStatus) {
        require_once 'app/lib/payment-gateway.php';
        $token = $_GET['token'] ?? '';
        if ($token !== '') {
            $action = in_array($paymentStatus, ['success', 'cancel', 'failure'], true) ? $paymentStatus : 'failure';
            $result = handle_payment_callback($token, $action, [
                'gateway'        => $booking['payment_method'] ?? 'unknown',
                'transaction_id' => $_GET['transaction_id'] ?? $_GET['session_id'] ?? null,
                'module_type'    => 'insurance',
                'module'         => $booking['module'] ?? 'travelsure',
            ]);
            if (!empty($result['pending'])) {
                $_SESSION['success'] = $result['message'] ?? 'Your payment is being confirmed.';
            } elseif ($action === 'success') {
                $_SESSION[($result['success'] ?? false) ? 'success' : 'error'] =
                    ($result['success'] ?? false) ? 'Payment successful! Your policy is being issued.'
                    : ('Payment successful but issuance is pending: ' . ($result['message'] ?? ''));
            } elseif ($action === 'cancel') {
                $_SESSION['error'] = 'Payment was cancelled.';
            } else {
                $_SESSION['error'] = 'Payment failed. Please try again.';
            }
            header('Location: ' . root . 'invoice/insurance/' . $invoiceId);
            exit;
        }
    }

    $bookingData = json_decode((string) ($booking['booking_data'] ?? ''), true) ?: [];
    $title = 'Travel Insurance ' . $invoiceId;
    $description = '';
    require_once views . "includes/header.php";
    require_once views . "includes/invoice/summary.php";
    // Insurance has no dedicated invoice VIEW (it renders summary.php directly),
    // so summary.php's download button calls a downloadInvoice() that would be
    // undefined here. Define it to hit the priced-invoice PDF route below —
    // matching every other module. (The no-price VOUCHER button already works
    // via the universal /api/booking/download-ticket route.)
    ?>
    <script>
    function downloadInvoice() {
        window.location.href = '<?= root ?>api/insurance/booking/download-invoice/' + encodeURIComponent(<?= json_encode((string) $invoiceId) ?>);
    }
    </script>
    <?php
    require_once views . "includes/footer.php";
});

// ---------------------------------------------------------------- DOWNLOAD INVOICE PDF
// Serve the priced insurance invoice PDF (mirrors the eSIM/other-module routes).
// The no-price voucher download already works via /api/booking/download-ticket.
$router->get('/api/insurance/booking/download-invoice/([A-Za-z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    try {
        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId, 'module_type' => 'insurance']);
        if (!$booking) { http_response_code(404); die('Booking not found'); }

        // IDOR GUARD (PII + pricing): admin / owner / creating session / payment
        // token only — same gate as the invoice page and every other download.
        // FAIL-CLOSED when the helper is unavailable.
        if (!function_exists('enforceInvoiceAccess')) {
            http_response_code(500);
            die('Access control unavailable.');
        }
        enforceInvoiceAccess($db, $booking);

        $pdfPath = function_exists('GENERATE_BOOKING_PDF') ? GENERATE_BOOKING_PDF($invoiceId) : null;
        if ($pdfPath && file_exists($pdfPath)) {
            while (ob_get_level()) { ob_end_clean(); } // drop buffered output (e.g. BOM) that would corrupt the PDF
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="insurance_invoice_' . $invoiceId . '.pdf"');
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
