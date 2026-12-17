<?php

// ==================================================
// EARLY ERROR HANDLING
// ==================================================
// Set up error logging FIRST before anything else
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    // Respect @-suppression and error_reporting() — suppressed warnings must
    // not be displayed or logged as if they were real failures.
    if (!(error_reporting() & $errno)) {
        return true;
    }

    $error_msg = date('Y-m-d H:i:s') . " | ERROR ($errno): $errstr in $errfile:$errline";
    error_log($error_msg);
    
    // SECURITY (M7): only echo error details to genuinely local requests
    // (loopback REMOTE_ADDR — not spoofable remotely). Never on a live host.
    if (in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
        echo "<pre style='color:red;font-family:monospace;'>ERROR: $errstr in $errfile:$errline</pre>";
    }
    return true;
});

set_exception_handler(function($exception) {
    $error_msg = date('Y-m-d H:i:s') . " | EXCEPTION: " . $exception->getMessage() . " in " . $exception->getFile() . ":" . $exception->getLine();
    error_log($error_msg);
    
    // SECURITY (M7): only to genuinely local requests (see above).
    if (in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
        echo "<pre style='color:red;font-family:monospace;'>EXCEPTION: " . htmlspecialchars($exception->getMessage()) . "\nFile: " . $exception->getFile() . "\nLine: " . $exception->getLine() . "</pre>";
    }
});

// ==================================================
// APPLICATION CONFIGURATION
// ==================================================
// This file initializes core application settings,
// database connections, security headers, and
// internationalization for the PHPTRAVELS platform.
// ==================================================

// ==================================================
// NAMESPACE IMPORTS
// ==================================================

use Medoo\Medoo;

// ==================================================
// APPLICATION ROOT URL
// ==================================================

$root = (isset($_SERVER['HTTPS']) ? "https://" : "http://") . $_SERVER['HTTP_HOST'];
$root .= str_replace(basename($_SERVER['SCRIPT_NAME']), '', $_SERVER['SCRIPT_NAME']);

// Define the `root` constant HERE, before any library is required. Some supplier
// libs do `@defined('root') or define('root','/')` as a fallback; if they load
// before `root` is defined they pin it to '/', which (a) makes the later
// define('root', $root) throw "Constant root already defined" (fatal under Whoops
// in dev) and (b) corrupts parse_ini_file('.env') — an unquoted DB_USERNAME=root
// gets substituted with the constant value '/', breaking DB login and bouncing the
// whole app to /install. Defining it first makes those fallbacks harmless no-ops.
if (!defined('root')) {
    define('root', $root);
}

// ==================================================
// AUTOLOADER & CORE LIBRARIES
// ==================================================

require_once 'vendor/autoload.php';
require_once 'modules/router.php'; // AppRouter\Router — the main app (index.php) instantiates it; it is NOT in composer autoload, so load it explicitly here in the bootstrap (the modules gateway requires it separately).
require_once 'app/lib/csrf.php';
require_once 'app/lib/html_sanitizer.php'; // allowlist HTML sanitizer for published CMS content (admin-CMS audit C-01)
require_once 'app/lib/crud.php';
require_once 'app/lib/notify.php';
require_once 'app/lib/functions.php';
require_once 'app/lib/otp.php'; // purpose-scoped OTP engine (phone verify / passwordless login) + WhatsApp delivery
require_once 'app/lib/login_session.php'; // shared login finaliser (password + phone-OTP paths)
require_once 'app/lib/admin_rbac.php'; // Employee RBAC consolidation (S1) — enforce the existing users_roles grid
require_once 'app/lib/agent_portal.php'; // Agent ERP portal — AGENT_OR_STAFF_AUTH + agent_can + schema (P0 wiring was missing)
require_once 'app/lib/wallet.php';
require_once 'app/lib/paylater.php';
// Supplier-agnostic Book-on-Hold layer (Tiqwa adapter). Guarded: if the file is
// missing (e.g. a deploy that didn't carry it), the site must NOT white-out — the
// feature's callers are all function_exists-guarded, so it degrades gracefully.
if (is_file(__DIR__ . '/app/lib/flight_hold.php')) {
    require_once 'app/lib/flight_hold.php';
}
require_once 'app/lib/paysmallsmall.php';
require_once 'app/lib/installments.php';
require_once 'app/lib/referrals.php';
require_once 'app/lib/cards.php';
require_once 'app/lib/notifications_centre.php'; // in-app customer notification bell store
require_once 'app/lib/stays_inventory.php';
require_once 'app/lib/supplier_rates.php'; // MODULE 06 yield rules/restrictions/promo (used by stays_recompute_net)
require_once 'app/lib/stays_rate_plans.php';
require_once 'app/lib/supplier_hierarchy.php';
require_once 'app/lib/supplier_parties.php';
require_once 'app/lib/supplier_events.php';
require_once 'app/lib/supplier_activity_log.php'; // staff-action auto-logger (owner oversight)
require_once 'app/lib/supplier_earnings.php';
require_once 'app/lib/supplier_payouts.php';
require_once 'app/lib/supplier_ledger.php';
require_once 'app/lib/supplier_folio.php';
require_once 'app/lib/supplier_reservation_ops.php';
require_once 'app/lib/supplier_facilities.php';
require_once 'app/lib/supplier_guestservice.php';
require_once 'app/lib/supplier_hr.php';
require_once 'app/lib/supplier_lease.php';
require_once 'app/lib/supplier_corporate.php';
require_once 'app/lib/supplier_ancillary.php';
require_once 'app/lib/supplier_safety.php';
require_once 'app/lib/supplier_growth.php';
require_once 'app/lib/supplier_property.php';
require_once 'app/lib/supplier_chain.php';
require_once 'app/lib/supplier_marketplace.php';
require_once 'app/lib/supplier_channel.php';
require_once 'app/lib/supplier_site_templates.php'; // white-label template registry + design tokens
require_once 'app/lib/supplier_sitebuilder.php';
require_once 'app/lib/supplier_sitepages.php'; // white-label supplier-authored custom pages
require_once 'app/lib/supplier_site_render.php'; // white-label branded-site render helpers (P2b)
require_once 'app/lib/supplier_site_host.php'; // white-label host serving + DNS verification
require_once 'app/lib/supplier_image.php';     // GD resize + thumbnail for hotel uploads
require_once 'app/lib/supplier_rms.php';
require_once 'app/lib/supplier_comms_templates.php';
// === BATCH-1 DEEPEN libs (modules 16-33) ===
require_once 'app/lib/supplier_mice_ext.php';
require_once 'app/lib/supplier_packages_ext.php';
require_once 'app/lib/supplier_guestcrm_ext.php';
require_once 'app/lib/supplier_comms_ext.php';
require_once 'app/lib/supplier_journey_ext.php';
require_once 'app/lib/supplier_service_ext.php';
require_once 'app/lib/supplier_loyalty_ext.php';
require_once 'app/lib/supplier_reviews_ext.php';
require_once 'app/lib/supplier_hk_ext.php';
require_once 'app/lib/supplier_laundry_ext.php';
require_once 'app/lib/supplier_minibar_ext.php';
require_once 'app/lib/supplier_maint_ext.php';
require_once 'app/lib/supplier_assets_ext.php';
require_once 'app/lib/supplier_lostfound_ext.php';
require_once 'app/lib/supplier_pos_ext.php';
require_once 'app/lib/supplier_kitchen_ext.php';
require_once 'app/lib/supplier_spa_ext.php';
require_once 'app/lib/supplier_resources_ext.php';
// === BATCH-2 DEEPEN libs (modules 34-61) ===
require_once 'app/lib/supplier_ai_ext.php';
require_once 'app/lib/supplier_ap_ext.php';
require_once 'app/lib/supplier_apartment_ext.php';
require_once 'app/lib/supplier_api_ext.php';
require_once 'app/lib/supplier_ar_ext.php';
require_once 'app/lib/supplier_bi_ext.php';
require_once 'app/lib/supplier_docs_ext.php';
require_once 'app/lib/supplier_gl_ext.php';
require_once 'app/lib/supplier_hr_ext.php';
require_once 'app/lib/supplier_iot_ext.php';
require_once 'app/lib/supplier_lease_ext.php';
require_once 'app/lib/supplier_locks_ext.php';
require_once 'app/lib/supplier_migration_ext.php';
require_once 'app/lib/supplier_notify_ext.php';
require_once 'app/lib/supplier_owners_ext.php';
require_once 'app/lib/supplier_payments_ext.php';
require_once 'app/lib/supplier_platformops_ext.php';
require_once 'app/lib/supplier_procurement_ext.php';
require_once 'app/lib/supplier_rbac_ext.php';
require_once 'app/lib/supplier_safety_ext.php';
require_once 'app/lib/supplier_settlement_ext.php';
require_once 'app/lib/supplier_payouts_ext.php'; // wallet surface + multi-account banking + payout rules
require_once 'app/lib/supplier_stores_ext.php';
require_once 'app/lib/supplier_tax_ext.php';
require_once 'app/lib/supplier_markup_ext.php'; // per-property own-inventory platform markup (Report 12.1 #1)
require_once 'app/lib/supplier_treasury_ext.php';
require_once 'app/lib/supplier_trust_ext.php';
require_once 'app/lib/supplier_utilities_ext.php';
require_once 'app/lib/supplier_vendors_ext.php';
require_once 'app/lib/supplier_workflow_ext.php';
require_once 'app/lib/supplier_frontdesk.php';
require_once 'app/lib/supplier_housekeeping.php';
require_once 'app/lib/supplier_maintenance.php';
require_once 'app/lib/supplier_pos.php';
require_once 'app/lib/supplier_night_audit.php';
require_once 'app/lib/supplier_nightaudit_ext.php'; // MODULE 10: daily revenue + reconciliation + reopen
require_once 'app/lib/supplier_owners.php';
require_once 'app/lib/supplier_referees.php'; // referee commissions (owner feature 2026-12-12)
require_once 'app/lib/supplier_direct_booking.php';
require_once 'app/lib/supplier_bi.php';
require_once 'app/lib/supplier_guests.php';
require_once 'app/lib/supplier_contacts.php'; // Front-desk overhaul Phase 1: Customer Book (depends on corporate+guests+guestcrm libs above)
require_once 'app/lib/supplier_directbill.php'; // Front-desk overhaul Phase 3: direct-bill a folio to a contact's city-ledger account (depends on ar_ext + corporate + contacts above)
require_once 'app/lib/supplier_contact_wallet.php'; // Front-desk overhaul Phase 4b: hotel-scoped customer deposit wallet (stays_contact_wallet)
require_once 'app/lib/supplier_loyalty.php';
require_once 'app/lib/supplier_reviews.php';
require_once 'app/lib/supplier_procurement.php';
require_once 'app/lib/supplier_mice.php';
require_once 'app/lib/supplier_requests.php';
require_once 'app/lib/supplier_groups.php';
require_once 'app/lib/stays_calendar.php';
require_once 'app/lib/i18n.php';
// NC-10: app/lib/mailer.php (EmailService / sendForgotPasswordEmail / mailer())
// is DEAD — zero live callers (the real reset flow uses passwordResetRoutes.php's
// reset-token + password_hash, not this class). It was still loaded every request
// and carried stale "Training Platform" branding + a plaintext-temporary-password
// email (a foot-gun a future dev could wire up). No longer loaded. The file is kept
// on disk for history but is not bootstrapped; delete it when convenient.
// require_once 'app/lib/mailer.php';
require_once 'app/lib/captcha.php';
require_once 'app/lib/webhooks.php';
require_once 'app/lib/umrah/services.php';
require_once 'app/lib/umrah/operations.php';
require_once 'app/lib/umrah/groups.php';
require_once 'app/lib/umrah/admin_crud.php';
require_once 'app/lib/booking_manager.php'; // admin Booking Manager foundations
require_once 'app/lib/esim_delivery.php';   // eSIM activation-QR: bare-QR image + phone/WhatsApp (GIA) delivery
require_once 'app/lib/notify_heartbeat.php'; // fallback scheduler: runs due notification sweeps even with no server crontab
// Customer Support RBAC was consolidated onto the company-wide users_roles layer
// (app/lib/admin_rbac.php, required above). The old app/lib/support/rbac.php
// (support_roles/support_staff) was removed in the Employee RBAC consolidation (S3).
require_once 'app/lib/support/livedesk.php'; // Customer Support — Phase 2 Live Chat Desk engine (channel-aware staff reply/takeover)
require_once 'app/lib/crm/cases.php';        // Care CRM — Phase B case engine (Case IDs + staff-involvement/resolution tracking)
require_once 'app/lib/crm/queue.php';        // Care CRM — unified inbox queue (tickets + emails + chat hand-offs → one Case ID each)
require_once 'app/lib/crm/mailbox.php';      // Care CRM — Phase C shared-mailbox engine (IMAP receive + threading)
require_once 'app/lib/crm/reports.php';      // Care CRM — reporting/analytics (read-only over cases/participants/tickets)
require_once 'app/lib/crm/csat.php';         // Care CRM — CSAT satisfaction survey (token-scoped public rating)
require_once 'app/lib/crm/macros.php';       // Care CRM — macros (one-click action sets) + bulk actions
require_once 'app/lib/crm/views.php';        // Care CRM — per-agent saved inbox views
require_once 'app/lib/crm/kb.php';           // Care CRM — knowledge base / help-center articles
require_once 'app/lib/crm/contacts.php';     // Care CRM — contact 360 depth (LTV/rollups) + merge
require_once 'app/lib/support/attendance.php'; // Customer Support — Phase 3 attendance/presence/shift engine (clock-in/out + heartbeat + nudge data)
require_once 'app/lib/support/shifts.php';     // Customer Support — Phase 3 shift roster + nudge-due helpers (schema owned by attendance.php)
require_once 'app/lib/support/campaigns.php';  // Customer Support — Phase 4 ad campaign registry + GIA attribution (schema owned here)
require_once 'app/lib/support/targets.php';     // Customer Support — Phase 5 agent/GIA/team targets + leaderboard
require_once 'app/lib/support/tickets_ext.php'; // Customer Support — Phase 6 ticket extensions (booking link + SLA + internal notes)

// Load demo warning helper with error handling
try {
    if (file_exists('app/lib/demo-warning-helper.php')) {
        require_once 'app/lib/demo-warning-helper.php';
    } else {
        error_log("WARNING: demo-warning-helper.php not found");
    }
} catch (\Exception $e) {
    error_log("ERROR loading demo-warning-helper.php: " . $e->getMessage());
    // Define fallback function to prevent fatal errors
    if (!function_exists('shouldShowDemoWarning')) {
        function shouldShowDemoWarning() {
            return false;
        }
    }
}

// ==================================================
// SESSION INITIALIZATION
// ==================================================

// SECURITY (M1): harden session cookies before the session starts —
// HttpOnly (no JS access → limits XSS session theft), Secure over HTTPS,
// SameSite=Lax (CSRF mitigation). Must run before session_start().
if (session_status() === PHP_SESSION_NONE) {
    $__isHttps = (
        (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
    );
    // .env is not parsed into $env until later in this file, but the session must
    // be hardened BEFORE session_start(). Read the two values we need directly
    // (cheap, cached by the OS; .env is tiny). Failure is non-fatal — we fall back
    // to inferred-HTTPS + the default timeout.
    $__sessEnv = [];
    if (is_readable(__DIR__ . '/.env')) {
        $__sessEnv = @parse_ini_file(__DIR__ . '/.env') ?: [];
    }
    // auth fresh-audit LOW: in production the session cookie must ALWAYS be
    // Secure, even if HTTPS detection fails behind a proxy that doesn't forward
    // X-Forwarded-Proto. Pin Secure=true when APP_ENV=production; keep it
    // inferred in dev so plain-HTTP localhost still works.
    $__appEnv  = strtolower((string) ($__sessEnv['APP_ENV'] ?? getenv('APP_ENV') ?: ''));
    $__secureCookie = $__isHttps || ($__appEnv === 'production');
    // auth fresh-audit LOW: reject attacker-chosen (uninitialised) session ids so
    // a fixated id can never be adopted — defence-in-depth atop regenerate-on-login.
    @ini_set('session.use_strict_mode', '1');
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'secure'   => $__secureCookie,
            'samesite' => 'Lax',
        ]);
    } else {
        session_set_cookie_params(0, '/; samesite=Lax', '', $__secureCookie, true);
    }
    session_start();

    // auth fresh-audit MEDIUM: enforce idle + absolute session timeout. login_time
    // was written on every login but NEVER read, so a stolen/abandoned session
    // stayed valid forever and .env SESSION_TIMEOUT was dead config. Enforce it
    // centrally, once, right after the session starts: for any logged-in session,
    // expire after SESSION_TIMEOUT seconds of INACTIVITY, and after a hard
    // absolute cap regardless of activity. On expiry, destroy the session so the
    // per-route $_SESSION['user_id'] presence gates see a logged-out user.
    if (!empty($_SESSION['user_id'])) {
        $__idleMax = (int) ($__sessEnv['SESSION_TIMEOUT'] ?? 0);
        if ($__idleMax <= 0) { $__idleMax = 3600; }              // default 1h idle
        $__absMax  = max($__idleMax, 12 * 3600);                 // hard 12h absolute cap
        $__now     = time();
        $__last    = (int) ($_SESSION['last_activity'] ?? ($_SESSION['login_time'] ?? $__now));
        $__started = (int) ($_SESSION['login_time'] ?? $__now);
        if (($__now - $__last) > $__idleMax || ($__now - $__started) > $__absMax) {
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
                @session_regenerate_id(true);
            }
            $_SESSION = [];
            $_SESSION['login_error'] = 'session_expired';
        } else {
            $_SESSION['last_activity'] = $__now;                 // sliding idle window
        }
    }
}

if (!defined('SUPPLIER_CONNECT_TIMEOUT')) {
    define('SUPPLIER_CONNECT_TIMEOUT', 10);
}

if (!defined('SUPPLIER_REQUEST_TIMEOUT')) {
    define('SUPPLIER_REQUEST_TIMEOUT', 30);
}

// ==================================================
// DEVELOPMENT ENVIRONMENT CONFIGURATION
// ==================================================

// SECURITY (M7): the debug UI (Whoops + display_errors) leaks stack traces,
// SQL and paths, so it must NEVER be enabled by an attacker. The old check
// trusted HTTP_HOST alone, which is client-controllable (Host-header spoofing)
// and included a public domain. Now debug turns on ONLY when the request is
// genuinely local (loopback REMOTE_ADDR — not spoofable remotely) OR the
// operator explicitly set APP_DEBUG=true in .env. In all other cases errors
// are logged, never displayed.
$__remoteAddr  = $_SERVER['REMOTE_ADDR'] ?? '';
$__isLocalReq  = in_array($__remoteAddr, ['127.0.0.1', '::1'], true);
$__envDebug    = false;
if (is_file(__DIR__ . '/.env')) {
    $__envEarly = @parse_ini_file(__DIR__ . '/.env');
    $__envDebug = is_array($__envEarly)
        && in_array(strtolower(trim((string)($__envEarly['APP_DEBUG'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
}
if ($__isLocalReq || $__envDebug) {
    ini_set('display_errors', 1);
    ini_set('log_errors', 1);
    ini_set('error_log', __DIR__ . '/_error.log');
    error_reporting(E_ALL);

    // Initialize Whoops error handler for development
    $whoops = new \Whoops\Run;
    $whoops->pushHandler(new \Whoops\Handler\PrettyPageHandler);
    $whoops->register();
    
    // Catch fatal errors that exit silently. error_get_last() also returns
    // non-fatal (even @-suppressed) warnings, so only genuinely fatal types
    // may be reported here — otherwise a missing image prints a fake
    // "FATAL ERROR" box on every page.
    register_shutdown_function(function() {
        $error = error_get_last();
        $fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_CORE_WARNING | E_COMPILE_ERROR | E_COMPILE_WARNING;
        if ($error !== null && ($error['type'] & $fatalTypes)) {
            $error_msg = date('Y-m-d H:i:s') . " | FATAL ERROR (" . $error['type'] . "): " . $error['message'] . " in " . $error['file'] . ":" . $error['line'];
            error_log($error_msg);
            echo "<pre style='color:darkred;font-family:monospace;background:#fff0f0;padding:15px;border:1px solid red;'>";
            echo "FATAL ERROR (" . $error['type'] . ")\n\n";
            echo htmlspecialchars($error['message']) . "\n\n";
            echo "File: " . htmlspecialchars($error['file']) . "\n";
            echo "Line: " . $error['line'];
            echo "</pre>";
        }
    });
}

// ==================================================
// SECURITY HEADERS
// ==================================================

header('X-Content-Type-Options: nosniff');
// SAMEORIGIN (not DENY): still blocks EXTERNAL sites from framing us (clickjacking
// protection intact), but allows our own pages to load inside our own UI — e.g. the
// GIA assistant's in-chat side drawer that previews a result/listing page.
header('X-Frame-Options: SAMEORIGIN');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Permitted-Cross-Domain-Policies: none');

// SECURITY (M8): HSTS on HTTPS only (never send over plain HTTP).
$__reqHttps = (
    (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
    || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
);
if ($__reqHttps) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// SECURITY (M8): Content-Security-Policy. The app relies on inline scripts /
// handlers and several CDNs (Tailwind Play, jQuery, Alpine, Pusher, Google
// Fonts, Stripe/PayPal widgets), so 'unsafe-inline'/'unsafe-eval' are permitted
// for scripts to avoid breaking the live UI — but the policy still constrains
// object/base/frame-ancestors and limits allowed hosts. Tighten over time by
// removing the CDNs after a build step is added.
if (!headers_sent()) {
    header(
        "Content-Security-Policy: " .
        "default-src 'self'; " .
        "script-src 'self' 'unsafe-inline' 'unsafe-eval' https: data:; " .
        "style-src 'self' 'unsafe-inline' https: data:; " .
        "img-src 'self' data: blob: https:; " .
        "font-src 'self' data: https:; " .
        "connect-src 'self' https: wss:; " .
        "frame-src 'self' https:; " .
        "object-src 'none'; " .
        "base-uri 'self'; " .
        // 'self' (not 'none'): same-origin framing only — our own pages may frame our
        // own pages (GIA side drawer); external clickjacking is still blocked.
        "frame-ancestors 'self'"
    );
}

// ==================================================
// HTTP METHOD VALIDATION
// ==================================================

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST', 'PUT', 'DELETE'])) {
    http_response_code(405);
    exit('Method Not Allowed');
}

// ==================================================
// FILE SECURITY FLAG
// ==================================================

$SECURE = true;

// ==================================================
// INSTALLATION CHECK
// ==================================================

if (!file_exists('.env')) {
    $install_url = $root . 'install/';
    if (!headers_sent()) {
        header('Location: ' . $install_url);
        exit;
    }
    echo '<script>window.location.href="' . $install_url . '";</script>';
    exit('Application not configured. Redirecting to installer...');
}

// ==================================================
// ENVIRONMENT VARIABLES
// ==================================================

$env = parse_ini_file('.env');

// DB cache toggle: OFF by default so DB changes are reflected immediately.
$dbCacheFlag = strtolower(trim((string)($env['APP_DB_CACHE_ENABLED'] ?? '0')));
$GLOBALS['APP_DB_CACHE_ENABLED'] = in_array($dbCacheFlag, ['1', 'true', 'yes', 'on'], true);

// ==================================================
// TIMEZONE ALIGNMENT (PHP <-> MySQL)
// --------------------------------------------------
// PHP defaults to UTC (php.ini date.timezone) but MySQL's session time_zone is
// usually 'SYSTEM' = the OS local zone, so NOW()/CURDATE()/CURRENT_TIMESTAMP can
// differ from PHP date()/time() by the host's UTC offset. That skew silently
// corrupts every DB-time-vs-PHP-time comparison (lockouts, OTP/token expiry,
// "created in the last N minutes", cron windows). Fix it at the source:
//   1. Honour the .env TIMEZONE for PHP (it was previously never applied).
//   2. Pin the MySQL SESSION time_zone to the SAME numeric offset at connect,
//      via Medoo's 'command' option, so both sides agree. A numeric offset
//      (e.g. +00:00) always works even when named zones aren't loaded in MySQL.
$appTimezone = trim((string)($env['TIMEZONE'] ?? '')) ?: 'UTC';
if (in_array($appTimezone, timezone_identifiers_list(), true)) {
    date_default_timezone_set($appTimezone);
}
// Current offset of the app timezone as +HH:MM / -HH:MM for MySQL SET time_zone.
$__tzOffsetSecs = (new DateTimeZone(date_default_timezone_get()))->getOffset(new DateTime('now'));
$__tzSign = $__tzOffsetSecs < 0 ? '-' : '+';
$__tzAbs  = abs($__tzOffsetSecs);
$dbTimezoneOffset = sprintf('%s%02d:%02d', $__tzSign, intdiv($__tzAbs, 3600), intdiv($__tzAbs % 3600, 60));

// ==================================================
// DATABASE CONNECTION
// ==================================================

$install_url = $root . 'install/';

try {
    $db = new Medoo([
        'type'     => $env['DB_TYPE'] ?? 'mysql',
        'host'     => $env['DB_HOST'] ?? 'localhost',
        'database' => $env['DB_DATABASE'],
        'username' => $env['DB_USERNAME'],
        'password' => $env['DB_PASSWORD'],
        'charset'   => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        // Align the MySQL session clock with PHP (see TIMEZONE ALIGNMENT above).
        'command'   => ["SET time_zone = '{$dbTimezoneOffset}'"],
    ]);

    // Expose the Medoo handle globally so no-argument library helpers (e.g. the
    // SEO landing-page registry in app/lib/seo_registry.php) can read DB-managed
    // content without every caller threading $db through. Route closures still
    // use the local $db via `use ($db)` — this is an additive convenience only.
    $GLOBALS['db'] = $db;

    // Test connection by checking if settings table exists
    $pdo = $db->pdo;
    $stmt = $pdo->query("SHOW TABLES LIKE 'settings'");
    if ($stmt->rowCount() === 0) {
        // Database connected but tables not found - redirect to install
        if (!headers_sent()) {
            header('Location: ' . $install_url);
            exit;
        }
        echo '<script>window.location.href="' . $install_url . '";</script>';
        exit('Database tables not found. Redirecting to installer...');
    }

    // PERFORMANCE GATE: the self-healing ensure*() block below fires ~120
    // SHOW COLUMNS/SHOW TABLES probes. Skip it entirely once this install's schema
    // matches the code (settings.schema_ensure_version). BUMP the version below
    // whenever you ADD or CHANGE an ensure* so existing installs re-run the block
    // once and pick up the new migration/seed. The version is stamped only AFTER
    // the whole block completes (see appSchemaEnsureMark at the end), so a failed
    // run retries next request. Fail-safe: if the gate can't be read it runs anyway.
    if (!defined('APP_SCHEMA_ENSURE_VERSION')) {
        // Bump when a code update ships new ensure*Schema() columns/tables so the
        // gated self-heal block re-runs once on every install. v2: Agent API
        // console — agent_api_services.lifecycle + agent_api_webhooks(+deliveries).
        // v3: ensureAdivahaExcursionModule (tours supplier row) + ensureFlightShellCarriers
        //     (DB-driven per-supplier/per-country shell-carrier correction rules).
        // v4: supplier_api_log (raw supplier request/response per invoice, admin-viewable).
        // v5: settings.company_* clean billing address (sent to suppliers so a junk
        //     'N/A' address no longer gets the issue rejected as "Address is invalid").
        // v6: supplier_webhook_ensure_unique_key — adds the (endpoint_id,event_key)
        //     UNIQUE key the delivery table was missing (enables the delivery worker).
        // v7: stays_contacts (Front-Desk Overhaul Phase 1 — the Customer Book): the
        //     unified individual/company/ngo/agent contact spine with phone/type search.
        // v8: stays_contact_wallet + _ledger (Front-Desk Overhaul Phase 4b): a hotel-
        //     scoped customer deposit wallet (separate from the platform wallet spine).
        // v9: Front-desk CONSOLIDATION C1 — bookings.customer_id (booking→payer link) +
        //     'ngo' added to the stays_corporate_accounts type enum.
        // v10: stays_contacts UNIQUE(org_id,guest_email_key) + UNIQUE(org_id,corp_account_id)
        //      (Customer-Book dedupe at the DB level; existing dups folded first).
        // v11: stays_guests (the GUEST as a first-class record — phone-primary identity,
        //      email secondary) + bookings.guest_id. The stayer is now always stored.
        // v12: stays_contact_wallet_ledger idempotency UNIQUE widened (org_id,ref) ->
        //      (org_id,contact_id,ref) so a ref reused across two contacts can't fail.
        // v13: stays_folio_items.ref + UNIQUE(ref) — folio-posting idempotency so a
        //      double-submit cannot post the same payment/charge line twice (fixes the
        //      folio double-submit money bugs: double-credited bill, double-fed drawer).
        // v14: users.otp_attempts — the OTP engine's OWN miss-counter, decoupled from
        //      users.login_attempts (the PASSWORD brute-force lockout counter). Fixes
        //      the auth HIGH where otp_issue() zeroing login_attempts cleared the
        //      password lockout, defeating the 5-attempt/30-min lock (ensureGiaAuthSchema).
        // v15: insurance_plans table + own-inventory 'goglobia' insurance module row —
        //      the paid travel-insurance customer flow (customer-flow audit #12),
        //      admin-defined plans sold as internal inventory (ensureInsurancePlansSchema).
        // v16: tiqwa FLIGHT supplier modules row (ensureTiqwaModule) — the new Tiqwa
        //      flight provider; seeded disabled so existing installs re-run + seed it.
        // v17: supplier_seed_default_roles backfill — seed the "Front Desk" starter role
        //      for every existing ACTIVE supplier (new approvals get it in the approve
        //      handler). Idempotent: skips owners who already have a role by that name.
        // v18: supplier_default_roles() expanded Front Desk → 7 starter roles (Manager,
        //      Housekeeping, Accountant, Procurement Officer, HR Officer, Reservations) so
        //      suppliers can delegate finance/procurement/HR out of the box (RBAC audit
        //      2026-11-15). Re-run the SAME idempotent seeder → existing owners get the 6
        //      new roles, their customised/renamed ones untouched. ALSO adds
        //      supplier_staff.updated_at (the re-invite + new role-reassign paths write it;
        //      older installs lacked the column, so those writes failed).
        // v19: REPAIR of a corrupted ensureSupplierStaysSchema() block (bad paste in commit
        //      0061844): truncated ALTERs (`received_qty decimal(14`, several ENUM adds) +
        //      leaked prose threw 1064 every request and aborted the whole try, so columns
        //      received_qty / stays_owners KYC / stays_leases escalation / stays_incidents
        //      escalation / stays_documents lifecycle NEVER got created, and later ensures
        //      (incl. ensureSupplierCommsTemplates) never ran. Block rebuilt as complete
        //      idempotent per-column guards; re-run once to apply the missing columns.
        // v20: users.payout_verified_name ensure-guard (it was in install/db.sql + written by
        //      supplier_settlement_ext on bank-account verify, but had no guard → existing
        //      installs 1054-failed the write). Re-run once to add the column.
        // v21: stays_group_members was missing ensure-guards for phone/customer_id/invoice_id
        //      (only physical_room_id was guarded) + the runtime CREATE omitted them, so
        //      "Add guest" to a group failed with 1054 Unknown column 'phone'. CREATE fixed +
        //      all four columns now guarded. Re-run once to add the missing columns.
        // v22: per-area permission backfill (redesign 2026-11-16) — supplier_roles_backfill_per_area
        //      expands every role holding an OLD broad module into the NEW per-area sub-keys at the
        //      same action level, BEFORE routes re-gate onto those keys, so no staff loses access.
        // v23: flight change/no-show — widen bookings.booking_status ENUM to add 'no_show'
        //      (ensureBookingHoldSchema now also ensures that member). Re-run once to apply.
        // v24: money-path hardening (2026-11-28) — add modules.pay_deadline_minutes (generic
        //      pre-payment deadline gate) + seed stays/hotelbeds fare_tolerance_pct=2.00
        //      (its own API honours ~2%; guarded "=0" so an admin value is never clobbered).
        //      Re-run once to add the column + apply the stays seed seamlessly on deploy.
        // v25: Care CRM Phase B — create crm_cases + crm_case_participants and add the
        //      case_ref link column to gia_conversations + tickets (crm_case_ensure_schema).
        //      Re-run once so the case engine's tables exist on deploy.
        // v26: Care CRM Phase C — create crm_mailboxes + crm_email_messages
        //      (crm_mailbox_ensure_schema) for the shared team email inbox.
        // v27: help-desk gaps — tickets gets assigned_to/_at, resolved_by/_at,
        //      status_changed_by/_at, sla_breached_at + 'resolved' status enum
        //      member (ensureSupportTicketExtSchema). Re-run once on deploy.
        // v28: Care CRM pages — crm_canned_replies table (crm_mailbox_ensure_schema)
        //      + settings.crm_sla_policy (lazy). Re-run once on deploy.
        // v29: widen crm_email_messages.direction VARCHAR(4)->(8) — (4) silently
        //      truncated 'draft' -> 'draf' in non-strict MySQL, breaking drafts.
        // v30: crm_cases get UNIQUE(conv_id)/UNIQUE(ticket_id) so a race cannot mint
        //      two cases for one interaction (D1); de-dupes existing rows first.
        // v31: security self-heal — zero the admin-area grid on any legacy NULL-slug
        //      non-admin role (the old 'Agent' user-type carried a near-admin grant).
        //      Runs once on deploy via ensureAdminRbacSchema.
        // v32: Care CRM tags — crm_case_tags table (crm_case_ensure_schema).
        // v33: Care CRM CSAT — crm_csat table (crm_csat_ensure_schema).
        // v34: Care CRM macros — crm_macros table (crm_macros_ensure_schema).
        // v35: Care CRM collision detection — crm_case_presence table (+ settings
        //      crm_business_hours lazy col) via crm_case_ensure_schema.
        // v36: Care CRM saved views — crm_saved_views table (crm_views_ensure_schema).
        // v37: Care CRM knowledge base — crm_kb_articles table (crm_kb_ensure_schema).
        // v38: Care CRM customer portal — crm_cases.portal_token (+backfill) via
        //      crm_case_ensure_schema.
        // v39: Care CRM contact merge — crm_contact_merges table (crm_contacts_ensure_schema).
        define('APP_SCHEMA_ENSURE_VERSION', 39);
    }
    $__runEnsures = !function_exists('appSchemaEnsureNeeded')
        || appSchemaEnsureNeeded($db, APP_SCHEMA_ENSURE_VERSION);
    if ($__runEnsures) {
    // Self-heal any columns a code update expects but this install's DB
    // doesn't have yet (no-op once they exist — see functions.php). Fixes
    // "No payment methods available" on sites updated without migrating.
    ensureCoreFixSchema($db);
    // Register the Adivaha flight supplier as a manageable module (idempotent).
    if (function_exists('ensureAdivahaModule')) {
        ensureAdivahaModule($db);
    }
    // Register the Tiqwa FLIGHT supplier (type='flights') as a manageable module
    // row (idempotent; seeded disabled). Lets it join the flight search fan-out
    // once the owner enables it + enters the Bearer token.
    if (function_exists('ensureTiqwaModule')) {
        ensureTiqwaModule($db);
    }
    // Register the Adivaha HOTEL supplier (type='stays') as well (idempotent).
    if (function_exists('ensureAdivahaHotelModule')) {
        ensureAdivahaHotelModule($db);
    }
    // Register the Adivaha EXCURSIONS supplier (type='tours') as well (idempotent).
    if (function_exists('ensureAdivahaExcursionModule')) {
        ensureAdivahaExcursionModule($db);
    }
    // Paystack Dedicated Virtual Accounts (NGN wallet NUBAN) — idempotent.
    if (function_exists('ensurePaystackDvaSchema')) {
        ensurePaystackDvaSchema($db);
    }
    // Popular flight routes (homepage strip, admin-managed) — idempotent; seeds
    // NG-hub starter routes once on a fresh table.
    if (function_exists('ensureFlightsPopularRoutesSchema')) {
        ensureFlightsPopularRoutesSchema($db);
    }
    // SEO landing pages (flight routes / hotel cities / umrah origins) — table +
    // seed from the hardcoded registry defaults on a fresh table (idempotent).
    if (function_exists('ensureSeoLandingSchema')) {
        ensureSeoLandingSchema($db);
    }
    // Correct airline names for reassigned IATA codes (e.g. UN was Transaero,
    // now United Nigeria). Idempotent; only touches verified codes.
    if (function_exists('ensureAirlineNameFixes')) {
        ensureAirlineNameFixes($db);
    }
    // DB-driven, per-supplier + per-country shell-carrier correction rules.
    if (function_exists('ensureFlightShellCarriers')) {
        ensureFlightShellCarriers($db);
    }
    // DB-driven authoritative airline name overrides (fixes stale flights_airlines
    // names, e.g. UN→United Nigeria not defunct "Transaero"). Self-heals; also
    // ensured lazily inside airline_name_override() so a dropped call here is safe.
    if (function_exists('ensureAirlineNameOverrides')) {
        ensureAirlineNameOverrides($db);
    }
    // Self-managed supplier tax: add tax_profiles.stay_id (per-property tax) idempotently.
    if (function_exists('tax_ext_ensure_schema')) {
        tax_ext_ensure_schema($db);
    }
    // Per-property own-inventory markup column (Report 12.1 #1).
    if (function_exists('stays_markup_ext_ensure_schema')) {
        stays_markup_ext_ensure_schema($db);
    }
    // Referee commissions: create the referee tables idempotently (owner feature).
    if (function_exists('referee_ensure_schema')) {
        referee_ensure_schema($db);
    }
    // Brand/legal content self-heal — replaces shipped PHPTRAVELS boilerplate in
    // the CMS legal pages with GoGlobia content (only while still tainted; never
    // clobbers admin edits). Idempotent.
    if (function_exists('ensureBrandContent')) {
        ensureBrandContent($db);
    }
    // Seed the curated Nigeria/Umrah blog library once (slug-guarded; never
    // duplicates or clobbers existing/admin posts). Idempotent.
    if (function_exists('ensureBlogContent')) {
        ensureBlogContent($db);
    }
    // Per-user promo redemption ledger (enforces per_user_limit) — idempotent.
    if (function_exists('ensurePromoUsageSchema')) {
        ensurePromoUsageSchema($db);
    }
    // Favourites/wishlist (adds module/item_id + unique so items can be saved) — idempotent.
    if (function_exists('ensureFavouritesSchema')) {
        ensureFavouritesSchema($db);
    }
    // Newsletter subscribers (double-opt-in capture) — idempotent.
    if (function_exists('ensureNewsletterSchema')) {
        ensureNewsletterSchema($db);
    }
    // Email campaigns (campaign manager) — idempotent.
    if (function_exists('ensureCampaignSchema')) {
        ensureCampaignSchema($db);
    }
    // Campaign template library (designer) — idempotent; seeds starters once.
    if (function_exists('ensureCampaignTemplateSchema')) {
        ensureCampaignTemplateSchema($db);
    }
    // Discount engine (automatic non-code discounts) — idempotent.
    require_once 'app/lib/discounts.php';
    if (function_exists('ensureDiscountSchema')) {
        ensureDiscountSchema($db);
    }
    // Customer referral program (app/lib/referrals.php) — idempotent self-heal.
    if (function_exists('ensureReferralSchema')) {
        ensureReferralSchema($db);
    }
    // Agent API (docs/AGENT-API.md) — idempotent, no-op once tables exist.
    if (function_exists('ensureAgentApiSchema')) {
        ensureAgentApiSchema($db);
    }
    // Supplier self-registration + approval — widens users.status for
    // 'pending'/'rejected', ensures users.supplier_rejected_reason (renaming the
    // legacy vendor_rejected_reason if present) and the existing
    // settings.supplier_registration toggle. Idempotent.
    if (function_exists('ensureSupplierSchema')) {
        ensureSupplierSchema($db);
    }
    // Supplier STAYS platform (docs/supplier/ Phase 1) — supplier_services/roles/staff,
    // stays listing-approval + inventory/holds + branded-site tables. Idempotent.
    if (function_exists('ensureSupplierStaysSchema')) {
        ensureSupplierStaysSchema($db);
    }
    // Supplier outbound-webhook idempotency: add the (endpoint_id,event_key) UNIQUE key
    // that the delivery table's second CREATE-IF-NOT-EXISTS block could not add on an
    // already-existing table. Makes a concurrent double-enqueue impossible at the DB.
    if (function_exists('supplier_webhook_ensure_unique_key')) {
        supplier_webhook_ensure_unique_key($db);
    }
    // Travel-Agent ERP portal (docs/agent/AGENT-ERP-SPEC.md) — agent_roles/staff/
    // clients/trip_plans/audit tables + agencies branding + bookings attribution +
    // users.agent_customer_markup + settings toggles. Idempotent self-heal. (The
    // P0 wiring was lost once already — the require AND this call must both exist.)
    if (function_exists('ensureAgentPortalSchema')) {
        ensureAgentPortalSchema($db);
    }
    // Mobile push: user_devices table + push_enabled/push_provider settings.
    // Idempotent self-heal; push stays OFF (push_enabled default '0') until an
    // admin configures a provider.
    if (function_exists('ensurePushDeviceSchema')) {
        ensurePushDeviceSchema($db);
    }
    // Employee RBAC consolidation (docs/support/EMPLOYEE_RBAC_CONSOLIDATION.md) —
    // the ONE company-wide RBAC layer: widens users_roles + users with governance
    // columns and seeds/repairs the default roles (Admin force-repaired to a full
    // grant every boot so a real admin is never locked out). This replaced the old
    // support_roles/support_staff RBAC (removed in S3). Idempotent.
    if (function_exists('ensureAdminRbacSchema')) {
        ensureAdminRbacSchema($db);
    }
    // Care CRM (Phase B) — case engine tables (crm_cases/crm_case_participants) +
    // case_ref link columns. Idempotent; runs once per request (request-static).
    if (function_exists('crm_case_ensure_schema')) {
        crm_case_ensure_schema($db);
    }
    // Care CRM (Phase C) — shared-mailbox tables (crm_mailboxes/crm_email_messages).
    if (function_exists('crm_mailbox_ensure_schema')) {
        crm_mailbox_ensure_schema($db);
    }
    // Employee activity log (S7) — one row per gated admin/employee request.
    if (function_exists('ensureAdminActivitySchema')) {
        ensureAdminActivitySchema($db);
    }
    // Customer Support P2 Live Chat Desk — adds assigned_staff_id/assigned_at +
    // gia_messages.staff_id. Idempotent.
    if (function_exists('ensureSupportDeskSchema')) {
        ensureSupportDeskSchema($db);
    }
    // Customer Support P3 Attendance/Shifts — creates support_attendance,
    // support_heartbeat, support_shifts (shifts.php has no own ensure fn; its
    // tables are owned here). Idempotent.
    if (function_exists('ensureSupportAttendanceSchema')) {
        ensureSupportAttendanceSchema($db);
    }
    // Customer Support P4 Ad Campaigns — creates the ad-campaign registry +
    // GIA campaign attribution columns. Idempotent.
    if (function_exists('ensureAdCampaignSchema')) {
        ensureAdCampaignSchema($db);
    }
    // Customer Support P5 Targets — support_targets (agent/GIA/team conversion
    // goals + leaderboard). Idempotent.
    if (function_exists('ensureSupportTargetSchema')) {
        ensureSupportTargetSchema($db);
    }
    // Customer Support P6 ticket extensions — tickets.related_invoice/sla_due_at/
    // is_internal (link a ticket to a booking + soft SLA + internal note). Idempotent.
    if (function_exists('ensureSupportTicketExtSchema')) {
        ensureSupportTicketExtSchema($db);
    }
    // Umrah redesign (docs/UMRAH-PHASE1-BUILD-PLAN.md) — schema + seeds, idempotent.
    if (function_exists('ensureUmrahSchema')) {
        ensureUmrahSchema($db);
        if (function_exists('seedUmrahPhase1')) {
            seedUmrahPhase1($db);
        }
    }
    // Backfill the starter roles (Front Desk, Manager, Housekeeping, Accountant,
    // Procurement Officer, HR Officer, Reservations) for EXISTING active suppliers
    // (audit #3 + RBAC audit 2026-11-15). New approvals get them in the approve handler;
    // this covers suppliers approved before the feature shipped. Idempotent per owner
    // (skips any role name the owner already has), so one run via this gated block is
    // enough and never clobbers a customised role. Fail-soft per owner.
    if (function_exists('supplier_seed_default_roles')) {
        try {
            $__activeSuppliers = $db->select('users', ['user_id'],
                ['role' => 'supplier', 'status' => 'active']) ?: [];
            foreach ($__activeSuppliers as $__sup) {
                supplier_seed_default_roles($db, (string) ($__sup['user_id'] ?? ''));
            }
        } catch (\Throwable $e) { error_log('supplier default-role backfill: ' . $e->getMessage()); }
    }

    // PER-AREA PERMISSION BACKFILL (redesign 2026-11-16): every existing supplier role that
    // holds an OLD broad module (rooms/reservations/finance/…) is auto-granted the NEW per-area
    // sub-keys it used to cover, at the same action level, BEFORE any route re-gates onto those
    // keys — so no existing staff loses access. Add-only + idempotent (safe to re-run).
    if (function_exists('supplier_roles_backfill_per_area')) {
        try { supplier_roles_backfill_per_area($db); }
        catch (\Throwable $e) { error_log('supplier per-area backfill: ' . $e->getMessage()); }
    }

        // All ensures completed this request → stamp the applied version so the
        // whole block is skipped on subsequent requests until the version is bumped.
        if (function_exists('appSchemaEnsureMark')) {
            appSchemaEnsureMark($db, APP_SCHEMA_ENSURE_VERSION);
        }
    } // end if ($__runEnsures)
} catch (PDOException $e) {
    // Database connection failed - redirect to install
    if (!headers_sent()) {
        header('Location: ' . $install_url);
        exit;
    }
    echo '<script>window.location.href="' . $install_url . '";</script>';
    exit('Database connection failed. Redirecting to installer...');
}

// ==================================================
// GLOBAL CONSTANTS
// ==================================================

if (!defined('root')) { define('root', $root); } // already defined earlier (see APPLICATION ROOT URL)
define('views', __DIR__ . '/app/views/');
define('uploads', __DIR__ . '/uploads/');
define('admin', 'admin');
define('API_LAYER_KEY', $env['API_LAYER_KEY'] ?? '');

// ==================================================
// INTERNATIONALIZATION (i18n) SETUP
// ==================================================

$i18n = new i18n(__DIR__ . '/app/lang/{LANGUAGE}.json', __DIR__ . '/app/cache/', 'en');

// Get default language from database
$settings = $db->get("settings", ["id"], ["id" => 1]);
$default_lang = 'en';

// ==================================================
// LANGUAGE SESSION MANAGEMENT
// ==================================================

if (isset($_SESSION['app_language'])) {
    $i18n->setForcedLang($_SESSION['app_language']);
} else {
    $_SESSION['app_language'] = $default_lang;
    $_SESSION['app_language_dir'] = 'ltr';
    $i18n->setForcedLang($default_lang);
}

// Initialize i18n system
$i18n->init();

// ==================================================
// NOTIFICATION HEARTBEAT (fallback scheduler)
// ==================================================
// Drive the due notification sweeps (flight reminders, service comms, GIA payment
// chase, pay-later, nurture, campaigns) on ordinary page loads, so they run even
// when no server crontab is installed (the proven "no reminders" cause). Runs
// AFTER the response is flushed (fastcgi_finish_request where available), is
// throttled to at most once/minute, and is skipped for CLI/cron/API/POST — so it
// never delays the page. Entirely best-effort; a failure here cannot break a page.
if (function_exists('notify_heartbeat_should_run') && notify_heartbeat_should_run()) {
    register_shutdown_function(function () use ($db) {
        try {
            // Flush the response to the browser first so the sweep never blocks it.
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            if (function_exists('notify_heartbeat_tick')) {
                notify_heartbeat_tick($db);
            }
        } catch (\Throwable $e) {
            error_log('notify heartbeat shutdown: ' . $e->getMessage());
        }
    });
}