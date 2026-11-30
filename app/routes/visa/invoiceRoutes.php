<?php
// ============================================================================
// FILE: app/routes/visa/invoiceRoutes.php
// ============================================================================

// INVOICE PAGE ROUTE
$router->get('/invoice/visa/([a-zA-Z0-9]+)', function ($invoiceId) use ($SECURE, $db) {

    // GET BOOKING DETAILS FROM DATABASE
    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);

    if (!$booking) {
        $_SESSION['message'] = [
            'type' => 'error',
            'text' => 'Invoice not found'
        ];
        header('Location: ' . root . 'visa');
        exit;
    }

    // SECURITY (IDOR): restrict to owner / admin / creating session.
    enforceInvoiceAccess($db, $booking, root . 'visa');

    // ============================================================================
    // WEBHOOK: Invoice Viewed
    // ============================================================================
    $bookingData = json_decode($booking['booking_data'] ?? '[]', true);
    triggerWebhook('visa/invoice', 'visa.invoice.viewed', [
        'invoice_id' => $invoiceId,
        'booking_id' => $booking['id'] ?? null,
        'user_id' => $booking['user_id'] ?? null,
        'payment_status' => $booking['payment_status'] ?? 'unpaid',
        'total_amount' => $booking['price_markup'] ?? 0,
        'currency' => $booking['currency_markup'] ?? 'USD',
        'customer_email' => $booking['email'] ?? '',
        'timestamp' => date('Y-m-d H:i:s'),
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? ''
    ]);

    // DECODE JSON FIELDS
    $bookingData = json_decode($booking['booking_data'] ?? '[]', true);
    $travellersData = json_decode($booking['travellers'] ?? '[]', true);
    $childAges = json_decode($booking['child_ages'], true);
    applyInvoiceSessionCurrency($db, $_GET['currency'] ?? '', is_array($bookingData) ? $bookingData : []);

    // RENDER INVOICE PAGE
    $title = 'Visa Invoice #' . $invoiceId . ' - ' . $GLOBALS['app']['home_title'];
    $description = "Visa inquiry invoice for " . $booking['first_name'] . ' ' . $booking['last_name'];

    require_once views."includes/header.php";
    require_once views."modules/visa/invoice/index.php";
    require_once views."includes/footer.php";
});

// ============================================================================
// GET: Download the ISSUED visa document (delivery)
// GET /api/visa/booking/visa-document/{invoiceId}
// The admin attaches the e-visa/sticker scan on approval; the customer downloads
// it here. Access-guarded (owner/admin/creating-session/token) exactly like the
// invoice PDF — the document is sensitive PII. Path is validated to live inside
// uploads/visa/issued/ (no traversal) before it is served.
// ============================================================================
$router->get('/api/visa/booking/visa-document/([a-zA-Z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
    if (!$booking) { http_response_code(404); die('Not found'); }

    // Same IDOR guard as the invoice/PDF; exits on denial.
    if (function_exists('enforceInvoiceAccess')) {
        enforceInvoiceAccess($db, $booking, root . 'visa');
    }

    $bd = json_decode((string) ($booking['booking_data'] ?? ''), true);
    $rel = is_array($bd) ? trim((string) ($bd['visa_document'] ?? '')) : '';
    // Hard-constrain to the issued-docs directory — reject anything else (traversal/other).
    // NOTE: `root` is the web URL; the filesystem path is the `uploads` constant
    // (= app dir /uploads/). Build the FS path from `uploads`, not `root`.
    $rel = str_replace('\\', '/', ltrim($rel, '/'));
    if ($rel === '' || strpos($rel, 'uploads/visa/issued/') !== 0 || strpos($rel, '..') !== false) {
        http_response_code(404); die('No document available');
    }
    // $rel starts with "uploads/"; map it under the uploads constant by stripping that prefix.
    $relUnderUploads = substr($rel, strlen('uploads/')); // -> visa/issued/<file>
    $full = rtrim((string) uploads, '/') . '/' . $relUnderUploads;
    $real = realpath($full);
    $base = realpath(rtrim((string) uploads, '/') . '/visa/issued');
    if ($real === false || $base === false || strpos($real, $base) !== 0 || !is_file($real)) {
        http_response_code(404); die('No document available');
    }

    $ext  = strtolower((string) pathinfo($real, PATHINFO_EXTENSION));
    $mime = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="visa_' . $invoiceId . '.' . $ext . '"');
    header('Content-Length: ' . filesize($real));
    header('Cache-Control: private, max-age=0, must-revalidate');
    readfile($real);
    exit;
});

// ============================================================================
// POST: Customer re-uploads a requested document against an EXISTING booking.
// POST /api/visa/booking/reupload-document/{invoiceId}
// Only allowed while booking_data.documents_requested is set (staff asked for it).
// Access-guarded (owner/admin/creating-session). Validates via secureUploadCheck,
// stores under uploads/visa/, replaces the path in bookings.travellers[idx][field],
// records a re-upload log, and clears the request flag. CSRF-protected.
// ============================================================================
$router->post('/api/visa/booking/reupload-document/([a-zA-Z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
    header('Content-Type: application/json');

    try {
        // CSRF: accept the token from the X-CSRF-TOKEN header or the csrf_token body field.
        if (!class_exists('CSRF') || !CSRF::validateToken(CSRF::tokenFromRequest())) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Invalid security token. Please refresh and try again.']);
            exit;
        }

        $booking = $db->get('bookings', '*', ['AND' => ['invoice_id' => $invoiceId, 'module' => 'visa']]);
        if (!$booking) { http_response_code(404); echo json_encode(['success' => false, 'message' => 'Booking not found']); exit; }

        // Owner/admin/creating-session only (JSON path → enforceInvoiceAccess emits 403 + exits on denial).
        if (function_exists('enforceInvoiceAccess')) { enforceInvoiceAccess($db, $booking); }

        $bd = json_decode((string) ($booking['booking_data'] ?? ''), true);
        if (!is_array($bd)) { $bd = []; }

        // Gate: only accept a re-upload while staff have an OPEN request. This prevents a
        // customer silently swapping documents after submission at any time.
        if (empty($bd['documents_requested']) || !is_array($bd['documents_requested'])) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'There is no open document request for this application.']);
            exit;
        }

        $fieldType = (string) ($_POST['field_type'] ?? '');
        $travelerIndex = (int) ($_POST['traveler_index'] ?? -1);
        $allowedFields = ['passport_copy', 'national_id_front_copy', 'national_id_back_copy'];
        if (!in_array($fieldType, $allowedFields, true)) {
            http_response_code(400); echo json_encode(['success' => false, 'message' => 'Invalid document field.']); exit;
        }

        // Travelers live in the `travellers` column (JSON). Support both {travelers:[...]} and [...].
        $travellersRaw = json_decode((string) ($booking['travellers'] ?? ''), true);
        $wrap = (is_array($travellersRaw) && isset($travellersRaw['travelers']) && is_array($travellersRaw['travelers']));
        $travelers = $wrap ? $travellersRaw['travelers'] : (is_array($travellersRaw) ? $travellersRaw : []);
        if ($travelerIndex < 0 || !isset($travelers[$travelerIndex]) || !is_array($travelers[$travelerIndex])) {
            http_response_code(400); echo json_encode(['success' => false, 'message' => 'Invalid traveler.']); exit;
        }

        if (!isset($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            http_response_code(400); echo json_encode(['success' => false, 'message' => 'No file uploaded.']); exit;
        }
        $chk = secureUploadCheck($_FILES['file'], ['pdf', 'png', 'jpg', 'jpeg', 'webp'], 5 * 1024 * 1024);
        if (empty($chk['ok'])) {
            http_response_code(400); echo json_encode(['success' => false, 'message' => $chk['error'] ?? 'Invalid file.']); exit;
        }

        $uploadDir = uploads . 'visa/';
        if (!is_dir($uploadDir)) { @mkdir($uploadDir, 0755, true); }
        $filename = 'visa_' . $fieldType . '_reupload_' . bin2hex(random_bytes(8)) . '.' . $chk['ext'];
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $uploadDir . $filename)) {
            http_response_code(500); echo json_encode(['success' => false, 'message' => 'Failed to save file.']); exit;
        }
        @chmod($uploadDir . $filename, 0644);
        $newPath = 'uploads/visa/' . $filename;

        // Replace the document path on the traveler, keep an audit trail, clear the request.
        $travelers[$travelerIndex][$fieldType] = $newPath;
        if ($wrap) { $travellersRaw['travelers'] = $travelers; } else { $travellersRaw = $travelers; }

        $bd['reupload_log'] = is_array($bd['reupload_log'] ?? null) ? $bd['reupload_log'] : [];
        $bd['reupload_log'][] = ['traveler_index' => $travelerIndex, 'field' => $fieldType, 'path' => $newPath, 'at' => date('Y-m-d H:i:s')];
        unset($bd['documents_requested']); // resolved — staff can re-open if still wrong

        $db->update('bookings', [
            'travellers'   => json_encode($travellersRaw),
            'booking_data' => json_encode($bd),
            'updated_at'   => date('Y-m-d H:i:s'),
        ], ['AND' => ['invoice_id' => $invoiceId, 'module' => 'visa']]);

        echo json_encode(['success' => true, 'message' => 'Document uploaded. Our team will review it shortly.']);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Upload failed. Please try again.']);
    }
    exit;
});

// ============================================================================
// GET: Download invoice PDF
// GET /api/visa/booking/download-invoice/{invoiceId}
// ============================================================================
$router->get('/api/visa/booking/download-invoice/([a-zA-Z0-9]+)', function ($invoiceId) use ($SECURE, $db) {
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
