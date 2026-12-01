<?php
// FILE: app/routes/users/supplierSignupRoutes.php
// Supplier self-registration — GET form + POST handler.
//
// A supplier registers to offer their own services. The account is created in a
// PENDING state (role='supplier', status='pending') and cannot log in until an
// admin approves it (see app/routes/admin/suppliersRoutes.php and the status
// gate in app/routes/users/loginRoutes.php). Mirrors the customer/agent signup
// flow (CSRF + CAPTCHA + dup-email + webhook) so it stays consistent with the
// rest of the codebase. The 'Supplier' role already ships in users_roles (id 2).

@$SECURE or die('Access Denied!');

// ====================================
// SUPPLIER SIGNUP — MARKETING LANDING  (/supplier-signup)
// A convincing, well-designed landing (hero + value props + how-it-works + services
// showcase) with a "Get Started" CTA that leads to the actual application form at
// /supplier-signup/apply. Gated on settings.supplier_registration like the form.
// ====================================
$router->get('/supplier-signup', function () use ($SECURE, $db) {
    // Already logged in → send to the right home.
    if (isset($_SESSION['user_id']) && !empty($_SESSION['user_id'])) {
        $dest = (($_SESSION['user_role'] ?? '') === 'supplier') ? 'supplier/dashboard' : 'dashboard';
        header('Location: ' . root . $dest);
        exit;
    }

    // Supplier signups are gated by settings.supplier_registration ("Allow suppliers to
    // register and list their services"). Ships DEFAULT '0' (closed) → open only at '1'.
    if (($GLOBALS['app']['supplier_registration'] ?? '0') !== '1') {
        $_SESSION['login_error'] = 'supplier_registration_disabled';
        header('Location: ' . root . 'login');
        exit;
    }

    // Services to showcase on the landing (icons + labels).
    $supplierServices = function_exists('supplier_all_services')
        ? supplier_all_services($db)
        : supplier_first_class_services($db);

    $title = 'Become a Supplier';
    $description = 'Partner with us — list your hotels, tours, cars, flights and more. Reach new customers with a full property-management + booking platform.';
    $header = true;
    $footer = true;
    require_once views . "includes/header.php";
    require_once views . "auth/supplier-landing.php";
    require_once views . "includes/footer.php";
});

// ====================================
// SUPPLIER SIGNUP — APPLICATION FORM  (/supplier-signup/apply)
// The full form: contact details + service selection with per-service counts.
// Posts to POST /supplier-signup (unchanged).
// ====================================
$router->get('/supplier-signup/apply', function () use ($SECURE, $db) {
    if (isset($_SESSION['user_id']) && !empty($_SESSION['user_id'])) {
        $dest = (($_SESSION['user_role'] ?? '') === 'supplier') ? 'supplier/dashboard' : 'dashboard';
        header('Location: ' . root . $dest);
        exit;
    }
    if (($GLOBALS['app']['supplier_registration'] ?? '0') !== '1') {
        $_SESSION['login_error'] = 'supplier_registration_disabled';
        header('Location: ' . root . 'login');
        exit;
    }

    // Fresh CAPTCHA (same mechanism as /signup).
    $captchaData = Captcha::generate();
    $_SESSION['captcha_data'] = $captchaData;

    // Full active service catalogue — checkbox + count field per service.
    $supplierServices = function_exists('supplier_all_services')
        ? supplier_all_services($db)
        : supplier_first_class_services($db);

    $title = 'Supplier application';
    $description = 'Register as a supplier and list your travel services.';
    $header = true;
    $footer = true;
    require_once views . "includes/header.php";
    require_once views . "auth/supplier-signup.php";
    require_once views . "includes/footer.php";
});

// ====================================
// SUPPLIER SIGNUP — SUBMIT
// ====================================
$router->post('/supplier-signup', function () use ($SECURE, $db) {
    $redirectUrl = root . 'supplier-signup';

    // Operator toggle (same gate as the GET route): open only when enabled.
    if (($GLOBALS['app']['supplier_registration'] ?? '0') !== '1') {
        $_SESSION['login_error'] = 'supplier_registration_disabled';
        header('Location: ' . root . 'login');
        exit;
    }

    // Collect + keep for repopulation on error.
    $first_name         = trim($_POST['first_name'] ?? '');
    $last_name          = trim($_POST['last_name'] ?? '');
    $company            = trim($_POST['company'] ?? '');
    $email              = trim($_POST['email'] ?? '');
    $password           = trim($_POST['password'] ?? '');
    $confirm_password   = trim($_POST['confirm_password'] ?? '');
    $phone              = trim($_POST['phone'] ?? '');
    $phone_country_code = trim($_POST['phone_country_code'] ?? '92');
    $terms              = isset($_POST['terms']);

    // Service selection + per-service counts. Validate against the full active system
    // catalogue (inc S37; never trust arbitrary client service keys), clamp counts to a
    // sane range. Stored as supplier_services rows after the user insert.
    $allowedServices   = function_exists('supplier_all_services')
        ? supplier_all_services($db)
        : supplier_first_class_services($db);
    $selectedServices  = [];
    $postedServices    = is_array($_POST['services'] ?? null) ? $_POST['services'] : [];
    $postedCounts      = is_array($_POST['service_count'] ?? null) ? $_POST['service_count'] : [];
    foreach ($postedServices as $svc) {
        $svc = strtolower(trim((string) $svc));
        if (!isset($allowedServices[$svc])) { continue; } // ignore unknown keys
        $count = (int) ($postedCounts[$svc] ?? 1);
        if ($count < 1) { $count = 1; }
        if ($count > 500) { $count = 500; } // sane ceiling; admin can adjust later
        $selectedServices[$svc] = $count;
    }

    $_SESSION['supplier_form_data'] = [
        'first_name' => $first_name,
        'last_name'  => $last_name,
        'company'    => $company,
        'email'      => $email,
        'phone'      => $phone,
        'phone_country_code' => $phone_country_code,
        'services'   => $selectedServices, // keep selection on validation errors
    ];

    // CSRF (same validator as /signup).
    if (!CSRF::validateToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['supplier_signup_error'] = 'csrf';
        header('Location: ' . $redirectUrl);
        exit;
    }

    // CAPTCHA.
    $captchaCheck = Captcha::validate(
        trim($_POST['captcha_answer'] ?? ''),
        $_POST['captcha_hash'] ?? '',
        $_POST['captcha_timestamp'] ?? 0
    );
    if (!$captchaCheck['valid']) {
        $_SESSION['supplier_signup_error'] = $captchaCheck['error'];
        header('Location: ' . $redirectUrl);
        exit;
    }

    // Field validation (mirrors /signup).
    if (empty($first_name) || empty($last_name) || empty($email) || empty($password) || empty($confirm_password)) {
        $_SESSION['supplier_signup_error'] = 'empty';
        header('Location: ' . $redirectUrl);
        exit;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['supplier_signup_error'] = 'invalid_email';
        header('Location: ' . $redirectUrl);
        exit;
    }
    if ($db->has('users', ['email' => $email])) {
        $_SESSION['supplier_signup_error'] = 'email_exists';
        header('Location: ' . $redirectUrl);
        exit;
    }
    if ($password !== $confirm_password) {
        $_SESSION['supplier_signup_error'] = 'password_mismatch';
        header('Location: ' . $redirectUrl);
        exit;
    }
    if (strlen($password) < 6) {
        $_SESSION['supplier_signup_error'] = 'password_weak';
        header('Location: ' . $redirectUrl);
        exit;
    }
    if (!$terms) {
        $_SESSION['supplier_signup_error'] = 'terms_required';
        header('Location: ' . $redirectUrl);
        exit;
    }
    // At least one service must be declared — a supplier with no service can do nothing.
    if (empty($selectedServices)) {
        $_SESSION['supplier_signup_error'] = 'no_service';
        header('Location: ' . $redirectUrl);
        exit;
    }

    // Unique user_id (same retry pattern as /signup).
    $custom_user_id = generateUserId();
    $retry = 0;
    while ($retry < 5) {
        if (!$db->has('users', ['user_id' => $custom_user_id])) {
            break;
        }
        $custom_user_id = generateUserId();
        $retry++;
    }
    if ($retry >= 5) {
        $_SESSION['supplier_signup_error'] = 'registration_failed';
        header('Location: ' . $redirectUrl);
        exit;
    }

    $default_curr  = $db->get('currencies', 'name', ['default' => 1]);
    $user_currency = $default_curr ?? 'USD';

    // A supplier starts PENDING + UNVERIFIED. Email verification is the FIRST gate
    // (confirms the address is real, like customers), then ADMIN APPROVAL is the second
    // gate (confirms the business). The verify-email route is role-aware: verifying a
    // supplier sets email_verified=1 but KEEPS status='pending' so approval is still
    // required (it never flips a pending supplier to 'active'). The company name is kept
    // in `title` (a free-text users column). A 24h single-use verification token.
    $verificationToken = bin2hex(random_bytes(32));
    $insert_data = [
        'user_id'            => $custom_user_id,
        'title'              => $company,
        'first_name'         => $first_name,
        'last_name'          => $last_name,
        'email'              => $email,
        'phone'              => $phone,
        'phone_country_code' => getPhoneCode($phone_country_code, $db),
        'currency'           => $user_currency,
        'password'           => password_hash($password, PASSWORD_DEFAULT),
        'role'               => 'supplier',
        'status'             => 'pending',
        'banned'             => 0,
        'email_verified'     => 0,
        'reset_token'        => $verificationToken,
        'reset_token_expires'=> date('Y-m-d H:i:s', time() + (24 * 3600)),
        'login_attempts'     => 0,
        'locked_until'       => null,
        'created_at'         => date('Y-m-d H:i:s'),
        'updated_at'         => date('Y-m-d H:i:s'),
    ];

    try {
        $result = $db->insert('users', $insert_data);
        $newId  = $db->id();

        if (!$result || !$newId) {
            error_log('Supplier signup failed - insert returned false for: ' . maskEmail($email));
            $_SESSION['supplier_signup_error'] = 'registration_failed';
            header('Location: ' . $redirectUrl);
            exit;
        }

        logUserActivity($db, $newId, 'signup', 'Supplier registered — pending approval');

        // Persist the declared services + counts (status 'requested'; admin sets the
        // approved quota at approval time). Keyed on the string users.user_id. Each
        // insert is defensive so a schema-lag install never blocks signup.
        foreach ($selectedServices as $svc => $count) {
            try {
                $db->insert('supplier_services', [
                    'user_id'         => $custom_user_id,
                    'service'         => $svc,
                    'requested_count' => (int) $count,
                    'status'          => 'requested',
                    'requested_at'    => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
                error_log('supplier signup: supplier_services insert (' . $svc . '): ' . $e->getMessage());
            }
        }

        // Party-model seam (inc S15): create the vendor party for this new supplier
        // going forward. Non-fatal; nothing in the live path depends on it yet.
        if (function_exists('party_ensure_for_user')) {
            try { party_ensure_for_user($db, $custom_user_id); }
            catch (\Throwable $e) { error_log('supplier signup: party_ensure: ' . $e->getMessage()); }
        }

        // Event bus (inc S17): record the registration on the audit trail + dispatch
        // to an 'account/registered' handler if one exists. Non-fatal.
        if (function_exists('emit_event')) {
            emit_event($db, 'supplier.registered',
                ['email' => $email, 'services' => array_keys($selectedServices)],
                'user', $custom_user_id);
        }

        if (function_exists('triggerWebhook')) {
            triggerWebhook('users/signup', 'signup.success', [
                'user_id'    => $custom_user_id,
                'email'      => $email,
                'first_name' => $first_name,
                'last_name'  => $last_name,
                'role'       => 'supplier',
                'status'     => 'pending',
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown',
                'timestamp'  => date('Y-m-d H:i:s'),
                'source'     => 'web',
            ]);
        }

        // Confirmation email to the supplier + alert to the site admin, via the platform
        // notification_templates engine (operator-editable in admin) — seeded by
        // ensureSupplierCommsTemplates(). sendNotification() auto-fills {$users.*} from the
        // user row and {$settings.*} from settings. Falls back to inline SENDEMAIL only if
        // the template path is unavailable, so an email always goes out.
        $supplierName = trim($first_name . ' ' . $last_name);
        $companyName  = $GLOBALS['app']['business_name'] ?? ($GLOBALS['app']['app_name'] ?? 'Our Platform');

        // 1) Applicant — "application received".
        $applicantSent = false;
        if (function_exists('sendNotification')) {
            try {
                $res = sendNotification($newId, 'supplier_application_received', []);
                $applicantSent = !empty($res['email']);
            } catch (\Throwable $e) { error_log('Supplier signup: applicant notify failed — ' . $e->getMessage()); }
        }
        if (!$applicantSent && function_exists('SENDEMAIL')) {
            try {
                SENDEMAIL($email, $supplierName, 'Your supplier application has been received',
                    '<p>Hi ' . htmlspecialchars($supplierName) . ',</p>'
                    . '<p>Thank you for applying to become a supplier on ' . htmlspecialchars($companyName) . '. '
                    . 'Your application is now <strong>pending review</strong>. You will receive an email once a decision is made.</p>'
                    . '<p>— ' . htmlspecialchars($companyName) . '</p>', null);
            } catch (\Throwable $e) { error_log('Supplier signup: applicant email fallback failed — ' . $e->getMessage()); }
        }

        // 2) Admin alert. The template targets a USER row, but the admin may not be the
        //    signing-up user — so resolve the admin recipient and render the template body
        //    for THIS applicant, sending directly. (Falls back to inline if no template.)
        try {
            $adminEmail = $GLOBALS['app']['contact_email'] ?? '';
            if (empty($adminEmail)) {
                $adminRow = $db->get('users', ['email'], ['role' => 'admin', 'ORDER' => ['id' => 'ASC']]);
                $adminEmail = $adminRow['email'] ?? '';
            }
            if (!empty($adminEmail) && function_exists('SENDEMAIL')) {
                $tplRow = function_exists('renderEmailTemplate')
                    ? $db->get('notification_templates', ['subject', 'body', 'name', 'type'], ['name' => 'supplier_pending_admin', 'type' => 'email', 'status' => 1])
                    : null;
                if ($tplRow) {
                    $rendered = renderEmailTemplate($tplRow, [
                        'first_name' => $first_name, 'last_name' => $last_name,
                        'title' => $company, 'email' => $email, 'phone' => $phone,
                    ]);
                    SENDEMAIL($adminEmail, 'Administrator', $rendered['subject'] ?? 'New supplier application', $rendered['body'] ?? '', null);
                } else {
                    SENDEMAIL($adminEmail, 'Administrator', 'New supplier application pending approval',
                        '<p>A new supplier has registered and is awaiting approval:</p><ul>'
                        . '<li><strong>Name:</strong> ' . htmlspecialchars($supplierName) . '</li>'
                        . '<li><strong>Company:</strong> ' . htmlspecialchars($company !== '' ? $company : '—') . '</li>'
                        . '<li><strong>Email:</strong> ' . htmlspecialchars($email) . '</li>'
                        . '<li><strong>Phone:</strong> ' . htmlspecialchars($phone) . '</li></ul>'
                        . '<p><a href="' . root . 'admin/suppliers">Review pending suppliers</a></p>', null);
                }
            }
        } catch (\Throwable $e) {
            error_log('Supplier signup: admin alert failed — ' . $e->getMessage());
        }

        unset($_SESSION['supplier_form_data']);
        $_SESSION['supplier_signup_success'] = 'pending';
        header('Location: ' . root . 'login');
        exit;
    } catch (\Throwable $e) {
        error_log('Supplier signup exception: ' . $e->getMessage() . ' | Email: ' . maskEmail($email));
        $_SESSION['supplier_signup_error'] = 'registration_failed';
        header('Location: ' . $redirectUrl);
        exit;
    }
});
