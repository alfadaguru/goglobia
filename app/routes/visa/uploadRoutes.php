<?php
// ============================================================================
// VISA DOCUMENT UPLOAD ROUTES
// Handles uploading of passport and national ID documents
// ============================================================================
@$SECURE or die('Access Denied!');

// ============================================================================
// POST: Upload visa document
// POST /api/visa/upload-document
// ============================================================================
$router->post('/api/visa/upload-document', function () use ($SECURE) {
    header('Content-Type: application/json');

    try {
        // CSRF: this is a state-changing, customer-facing upload (writes a file to disk
        // and records a session grant). Validate the token for parity with the peer
        // /api/visa/booking/save-draft endpoint and defense-in-depth. The token arrives
        // as a multipart field or the X-CSRF-TOKEN header.
        $csrfToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!CSRF::validateToken($csrfToken)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid security token']);
            exit;
        }

        // Check if file was uploaded
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception('No file uploaded or upload error occurred');
        }

        $file = $_FILES['file'];
        $fieldType = $_POST['field_type'] ?? '';
        $travelerIndex = $_POST['traveler_index'] ?? '';

        // Validate field type
        if (!in_array($fieldType, ['passport_copy', 'national_id_front_copy', 'national_id_back_copy'])) {
            throw new Exception('Invalid field type');
        }

        // SECURITY: validate via the canonical secureUploadCheck() — verifies
        // is_uploaded_file, size, that the real MIME matches the extension, and
        // rejects PHP polyglots. Crucially it does NOT allow SVG: an SVG can carry
        // <script> and, served inline from /uploads, becomes stored XSS in our
        // origin. This is a customer-facing endpoint, so SVG must never be accepted.
        $chk = secureUploadCheck($file, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], 5 * 1024 * 1024);
        if (!$chk['ok']) {
            throw new Exception($chk['error'] ?? 'Invalid file.');
        }
        $extension = $chk['ext'];

        // Create upload directory if it doesn't exist
        $uploadDir = uploads . 'visa/';
        if (!file_exists($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        // Generate unique filename (extension comes from the verified real MIME,
        // never from the client-supplied name).
        $filename = 'visa_' . $fieldType . '_' . bin2hex(random_bytes(8)) . '.' . $extension;
        $uploadPath = $uploadDir . $filename;

        // Move uploaded file
        if (!move_uploaded_file($file['tmp_name'], $uploadPath)) {
            throw new Exception('Failed to save file');
        }
        @chmod($uploadPath, 0644);

        // PRIVACY: the uploads/visa/ directory is now read-denied at the web
        // server (uploads/visa/.htaccess), so the file is NOT fetchable by URL.
        // Record it in a per-session grant list so the owner (this session) can
        // preview it back through the guarded serve route below BEFORE a booking
        // exists. The invoice-scoped serve path takes over once the booking saves.
        visa_doc_grant('uploads/visa/' . $filename);

        echo json_encode([
            'success' => true,
            'message' => 'File uploaded successfully',
            'file_path' => 'uploads/visa/' . $filename,
            'file_name' => $file['name']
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
// VISA DOCUMENT ACCESS CONTROL (privacy: uploads/visa/ is read-denied by Apache)
// ============================================================================
// Record a visa-doc web path as owned by the current session. Called by every
// endpoint that CREATES a visa file for the current user (direct upload above,
// photo-tool generate, vault copy-in) so it can later be served back to them
// before a booking/invoice exists. Capped so the list can't grow unbounded.
if (!function_exists('visa_doc_grant')) {
    function visa_doc_grant(string $rel): void
    {
        $rel = str_replace('\\', '/', ltrim(trim($rel), '/'));
        if ($rel === '' || strpos($rel, 'uploads/visa/') !== 0 || strpos($rel, '..') !== false) {
            return;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
        if (!isset($_SESSION['visa_doc_grants']) || !is_array($_SESSION['visa_doc_grants'])) {
            $_SESSION['visa_doc_grants'] = [];
        }
        if (!in_array($rel, $_SESSION['visa_doc_grants'], true)) {
            $_SESSION['visa_doc_grants'][] = $rel;
            // Keep only the most recent 200 grants (a long single session of a
            // large group booking still fits; older ones fall off harmlessly).
            if (count($_SESSION['visa_doc_grants']) > 200) {
                $_SESSION['visa_doc_grants'] = array_slice($_SESSION['visa_doc_grants'], -200);
            }
        }
    }
}

// Stream a visa file from the FS after the path has been validated to live
// inside uploads/visa/ (no traversal). Inline (image preview), private cache.
if (!function_exists('visa_doc_stream_or_404')) {
    function visa_doc_stream_or_404(string $rel): void
    {
        $rel = str_replace('\\', '/', ltrim(trim($rel), '/'));
        if ($rel === '' || strpos($rel, 'uploads/visa/') !== 0 || strpos($rel, '..') !== false) {
            http_response_code(404); die('No document available');
        }
        // $rel starts with "uploads/"; map under the uploads constant (FS path).
        $relUnderUploads = substr($rel, strlen('uploads/')); // -> visa/<file>
        $full = rtrim((string) uploads, '/') . '/' . $relUnderUploads;
        $real = realpath($full);
        $base = realpath(rtrim((string) uploads, '/') . '/visa');
        if ($real === false || $base === false || strpos($real, $base) !== 0 || !is_file($real)) {
            http_response_code(404); die('No document available');
        }
        $ext  = strtolower((string) pathinfo($real, PATHINFO_EXTENSION));
        $mime = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="' . basename($real) . '"');
        header('Content-Length: ' . filesize($real));
        header('Cache-Control: private, no-store, max-age=0, must-revalidate');
        readfile($real);
        exit;
    }
}

// ----------------------------------------------------------------------------
// GET /api/visa/applicant-file/{filename}
// Pre-booking preview: serve a visa file the CURRENT SESSION uploaded/created
// (membership in $_SESSION['visa_doc_grants']). This is how the booking form
// previews + the photo tool read a just-uploaded file back — no booking/invoice
// exists yet, so there is nothing else to authorize against. The filename is a
// 120-bit random token; we still require an explicit session grant so a leaked
// filename alone cannot be fetched from another session.
// ----------------------------------------------------------------------------
$router->get('/api/visa/applicant-file/([A-Za-z0-9._-]+)', function ($filename) use ($SECURE) {
    $filename = basename((string) $filename); // defence-in-depth: strip any path
    $rel = 'uploads/visa/' . $filename;
    $grants = (isset($_SESSION['visa_doc_grants']) && is_array($_SESSION['visa_doc_grants']))
        ? $_SESSION['visa_doc_grants'] : [];
    if (!in_array($rel, $grants, true)) {
        http_response_code(403); die('Not authorised');
    }
    visa_doc_stream_or_404($rel);
});

// ----------------------------------------------------------------------------
// GET /api/visa/booking/applicant-document/{invoiceId}/{travellerIndex}/{field}
// Post-booking: serve an applicant doc attached to a SAVED visa booking. Guarded
// by enforceInvoiceAccess (owner / admin / creating-session) exactly like the
// invoice + issued-doc routes. Used by the visa invoice view.
// ----------------------------------------------------------------------------
$router->get('/api/visa/booking/applicant-document/([a-zA-Z0-9]+)/([0-9]+)/(passport_copy|national_id_front_copy|national_id_back_copy|visa_photo)', function ($invoiceId, $idx, $field) use ($SECURE, $db) {
    // Not constrained to module=visa: an AI-trip booking can also carry visa
    // applicant docs. Access is still gated by enforceInvoiceAccess below.
    $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
    if (!$booking) { http_response_code(404); die('Not found'); }
    if (function_exists('enforceInvoiceAccess')) {
        enforceInvoiceAccess($db, $booking, root . 'visa');
    }
    // Applicant docs may live in the booking's `travellers` column OR in
    // booking_data.visa_travelers (AI-trip shape). Support {travelers:[...]} / [...].
    $travellers = json_decode((string) ($booking['travellers'] ?? '[]'), true);
    if (is_array($travellers) && isset($travellers['travelers']) && is_array($travellers['travelers'])) {
        $travellers = $travellers['travelers'];
    }
    if (!is_array($travellers) || $travellers === []) {
        $bd = json_decode((string) ($booking['booking_data'] ?? '[]'), true);
        if (is_array($bd) && is_array($bd['visa_travelers'] ?? null)) {
            $travellers = $bd['visa_travelers'];
        }
    }
    if (!is_array($travellers) || !isset($travellers[(int) $idx]) || !is_array($travellers[(int) $idx])) {
        http_response_code(404); die('No document available');
    }
    $rel = (string) ($travellers[(int) $idx][$field] ?? '');
    visa_doc_stream_or_404($rel);
});
