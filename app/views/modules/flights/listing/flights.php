<?php
// ============================================================================
// FLIGHTS SEARCH MODULE - MAIN VIEW (LISTING PAGE)
// ============================================================================
// PURPOSE: Frontend interface for searching flights with real-time filtering and sorting
//
// ARCHITECTURE:
// - Uses Alpine.js for reactivity and state management
// - noUiSlider for price range filtering
// - Multi-supplier parallel search with progressive results display
// - Fixed progress bar overlay (like stays module)
//
// KEY FEATURES:
// - Parallel API calls to multiple flight suppliers
// - Progressive results (flights appear as each supplier responds)
// - Real-time filtering (stops, price, time slots, airlines)
// - Pagination with customizable items per page
// - Responsive design (mobile and desktop layouts)
// - Round-trip and one-way flight support
//
// FILE STRUCTURE:
// - flights.php (this file) - Main search interface and results
// - flights-filters.php - Filter sidebar with collapsible sections
// - flights-pagination.php - Pagination controls
//
// INCLUDES:
// - flights-search.php - Search form component
// - flights-filters.php - Filter sidebar
// - flights-pagination.php - Pagination component
//
// DATA FLOW:
// 1. User submits search from flights-search.php or via URL parameters
// 2. init() loads search params from URL and triggers searchFlights()
// 3. searchFlights() fires parallel API calls to all enabled suppliers
// 4. As each supplier responds, mergeResults() updates UI immediately
// 5. Filters and sorting applied client-side in real-time
// 6. Pagination controls display and page navigation
//
// PROGRESS BAR:
// - Fixed position over header (z-index: 50)
// - Shows percentage and supplier count
// - Fades out 2 seconds after search completes
// - Matches stays module styling for consistency
//
// @author Development Team
// @version 3.0 - Organized Structure with Fixed Progress Bar
// @since December 30, 2025
// ============================================================================
@$SECURE or die('Access Denied!');

$userRole = 'guest';
$isAgent = false;
$userId = null;

if (isset($_SESSION['user_role'])) {
    $userRole = $_SESSION['user_role'];
    $isAgent = $userRole === 'agent';
} elseif (isset($_SESSION['user_id'])) {
    $userId = $_SESSION['user_id'];
    $dbUserRole = $db->get('users', 'role', ['user_id' => $userId]);
    if ($dbUserRole) {
        $userRole = $dbUserRole;
        $isAgent = $dbUserRole === 'agent';
    }
}

// AS-5 (search-parity audit): also treat active agency STAFF (session role
// 'customer') as an agent for the in-search B2B signal — they inherit the
// owner's B2B rate via MARKUP(), so the card SHOULD flag the wholesale rate.
// agent_acting_context() is the same staff-aware source the pricing fixes use.
if (!$isAgent && function_exists('agent_acting_context')) {
    $__fctx = agent_acting_context($db);
    if (is_array($__fctx) && empty($__fctx['is_admin']) && !empty($__fctx['owner'])) {
        $isAgent = true;
    }
}

// Get markup settings from modules table for flights
$moduleSettings = $db->get('modules', ['markup_b2b', 'markup_b2c', 'markup_type_b2b', 'markup_type_b2c'], [
    'type' => 'flights',
    'status' => '1'
]);

// Determine which markup to apply based on user role
$markupPercentage = 0;
$markupType = 'percentage';

if ($moduleSettings) {
    if ($isAgent) {
        // B2B Agent - use agent markup
        $markupPercentage = floatval($moduleSettings['markup_b2b'] ?? 0);
        $markupType = $moduleSettings['markup_type_b2b'] ?? 'percentage';
    } else {
        // B2C Customer - use customer markup
        $markupPercentage = floatval($moduleSettings['markup_b2c'] ?? 0);
        $markupType = $moduleSettings['markup_type_b2c'] ?? 'percentage';
    }
}

// ============================================================================
// CURRENCY CONVERSION SETTINGS - FOR BOOKING (BASE CURRENCY)
// ============================================================================
// Get Base Currency (for payments) and Display Currency (for user interface)
$baseCurrencyData = $db->get('currencies', ['name', 'rate'], ['default' => 1]);
$baseCurrencyCode = $baseCurrencyData['name'] ?? 'USD';
$baseCurrencyRate = $baseCurrencyData['rate'] ?? 1;

// Get Display Currency (Session)
$sessionCurrency = $_SESSION['app_currency'] ?? $baseCurrencyCode;
$displayCurrencyData = $db->get('currencies', ['name', 'rate'], ['name' => $sessionCurrency]);
$displayCurrencyCode = $displayCurrencyData['name'] ?? $baseCurrencyCode;
$displayCurrencyRate = $displayCurrencyData['rate'] ?? 1;

// Calculate Conversion Factor (Display -> Base)
// Rate to convert Display -> Base = BaseRate / DisplayRate
$conversionFactor = 1;
if ($displayCurrencyRate > 0) {
    $conversionFactor = $baseCurrencyRate / $displayCurrencyRate;
}

// ============================================================================
// FARE-HOLD COUNTDOWN (results page)
// ----------------------------------------------------------------------------
// A soft urgency hint — "fares held for mm:ss" — shown on the results list,
// mirroring what the confirm-booking page already does. It reuses the SAME
// admin switch as the booking timer (modules.fare_timer_enabled per flights
// supplier), so flipping that one toggle turns on BOTH the results and the
// booking countdowns. Default length is 15 minutes. It is NOT an authoritative
// hold — the true expiry is the supplier re-quote at booking time — it only
// nudges the customer to proceed. Enabled when ANY active flights module has
// the toggle on; we use the smallest configured minutes to stay conservative.
// ============================================================================
// REAL fare-validity countdown — supplier-aware (honest, not a fake "hold").
// Only suppliers whose SEARCH fares genuinely expire get a hard countdown:
//   • Adivaha: async search trace is valid ~15 min (supplier-documented in
//     openapi-flight.yaml) → strict countdown; server revalidate fails closed when
//     it lapses. We use the real TTL (admin fare_timer_minutes, default 15, but
//     never above Adivaha's 15-min ceiling since the trace truly dies then).
//   • Tiqwa: synchronous search carries NO trace / no search-level expiry, and it
//     supports book-on-hold → NO hard countdown (soft). Showing a strict timer for
//     Tiqwa would be a false deadline.
// So the countdown is enabled only when an Adivaha flight module is active + toggled.
$resultsFareTimerEnabled = false;
$resultsFareTimerMinutes = 15;
$resultsFareTimerBufferSec = 180;
try {
    $ftRows = $db->select('modules', ['name', 'fare_timer_enabled', 'fare_timer_minutes', 'fare_timer_buffer_sec'], [
        'type' => 'flights', 'status' => '1',
    ]);
    $minMinutes = null;
    $maxBuffer  = null;
    foreach (($ftRows ?: []) as $ftRow) {
        // ANY supplier with fare_timer_enabled drives the strict results countdown —
        // each on its OWN configured window (tiqwa 7 min, adivaha 15 min). When more
        // than one such supplier is in the results we take the SHORTEST window (the
        // first fare to go stale governs the whole page — most conservative), and the
        // LARGEST buffer (most runway for the pay round-trip). This replaced an
        // adivaha-only hardcode that left tiqwa-only result sets with NO visible timer
        // even though tiqwa fares drift at pay-time (see FARE-TIMER-OVERHAUL-SPEC.md).
        if (((string) ($ftRow['fare_timer_enabled'] ?? '0')) === '1') {
            $resultsFareTimerEnabled = true;
            $m = (int) ($ftRow['fare_timer_minutes'] ?? 15);
            if ($m < 1)  $m = 1;
            if ($m > 30) $m = 30; // sane ceiling; a supplier trace rarely outlives this
            if ($minMinutes === null || $m < $minMinutes) $minMinutes = $m;
            $b = (int) ($ftRow['fare_timer_buffer_sec'] ?? 180);
            if ($b < 0)   $b = 0;
            if ($b > 600) $b = 600;
            if ($maxBuffer === null || $b > $maxBuffer) $maxBuffer = $b;
        }
    }
    if ($resultsFareTimerEnabled && $minMinutes !== null) {
        $resultsFareTimerMinutes = $minMinutes;
    }
    if ($resultsFareTimerEnabled && $maxBuffer !== null) {
        $resultsFareTimerBufferSec = $maxBuffer;
    }
} catch (\Throwable $e) {
    // fare_timer_* columns may not exist yet on an un-migrated DB — stay off.
    $resultsFareTimerEnabled = false;
}

// ============================================================================
// PAY-OPTIONS ON THE CARD (Pay-Small-Small / Pay-Later)
// ----------------------------------------------------------------------------
// Surface the real installment / pay-later options on each result card, like
// Wakanow — but ONLY when they are genuinely enabled for this service+provider
// (scope SERVICE -> MODULE -> GLOBAL, resolved by the real engine in
// app/lib/paysmallsmall.php + paylater.php). We NEVER invent a down-payment:
// the "pay a slice now" figure comes straight from pay_small_small_summary_for()
// as a PERCENT (first_percent), which the client applies to each fare's own
// price. If a service has no enabled rule, the chips simply don't render.
// Suppliers appear as the active flights modules (we pick the broadest = the
// 'flights' core module type, since the results page mixes providers).
// ============================================================================
$payPssEnabled   = false;
$payLaterEnabled = false;
$payPssFirstPct  = 0.0;   // e.g. 50 => "pay 50% now"
$payPssParts     = 0;     // total number of payments
try {
    if (function_exists('pay_small_small_is_enabled_for')
        && pay_small_small_is_enabled_for($db, 'flights', '')) {
        $payPssEnabled = true;
        // Derive the first-slice percent from a nominal total; the client scales
        // it per fare. summary returns {first_amount, remaining, parts, label}.
        $pssSample = pay_small_small_summary_for($db, 'flights', '', 100.0);
        if (is_array($pssSample)) {
            $payPssFirstPct = round((float) ($pssSample['first_amount'] ?? 0), 4); // of 100 => percent
            $payPssParts    = (int) ($pssSample['parts'] ?? 0);
        }
    }
    if (function_exists('pay_later_is_enabled_for')
        && pay_later_is_enabled_for($db, 'flights', '')) {
        $payLaterEnabled = true;
    }
} catch (\Throwable $e) {
    $payPssEnabled = false;
    $payLaterEnabled = false;
}
?>

<script src="<?= root ?>assets/js/noui.js"></script>

<style>
    .noUi-target,
    .noUi-target * {
        -webkit-touch-callout: none;
        -webkit-tap-highlight-color: transparent;
        -webkit-user-select: none;
        -ms-touch-action: none;
        touch-action: none;
        -ms-user-select: none;
        -moz-user-select: none;
        user-select: none;
        -moz-box-sizing: border-box;
        box-sizing: border-box
    }

    .noUi-target {
        position: relative
    }

    .noUi-base,
    .noUi-connects {
        width: 100%;
        height: 100%;
        position: relative;
        z-index: 1
    }

    .noUi-connects {
        overflow: hidden;
        z-index: 0
    }

    .noUi-connect,
    .noUi-origin {
        will-change: transform;
        position: absolute;
        z-index: 1;
        top: 0;
        right: 0;
        height: 100%;
        width: 100%;
        -ms-transform-origin: 0 0;
        -webkit-transform-origin: 0 0;
        -webkit-transform-style: preserve-3d;
        transform-origin: 0 0;
        transform-style: flat
    }

    .noUi-txt-dir-rtl.noUi-horizontal .noUi-origin {
        left: 0;
        right: auto
    }

    .noUi-vertical .noUi-origin {
        top: -100%;
        width: 0
    }

    .noUi-horizontal .noUi-origin {
        height: 0
    }

    .noUi-handle {
        -webkit-backface-visibility: hidden;
        backface-visibility: hidden;
        position: absolute
    }

    .noUi-touch-area {
        height: 100%;
        width: 100%
    }

    .noUi-state-tap .noUi-connect,
    .noUi-state-tap .noUi-origin {
        -webkit-transition: transform .3s;
        transition: transform .3s
    }

    .noUi-state-drag * {
        cursor: inherit !important
    }

    .noUi-horizontal {
        height: 18px
    }

    .noUi-horizontal .noUi-handle {
        width: 34px;
        height: 28px;
        right: -17px;
        top: -6px
    }

    .noUi-vertical {
        width: 18px
    }

    .noUi-vertical .noUi-handle {
        width: 28px;
        height: 34px;
        right: -6px;
        bottom: -17px
    }

    .noUi-txt-dir-rtl.noUi-horizontal .noUi-handle {
        left: -17px;
        right: auto
    }

    .noUi-target {
        background: #FAFAFA;
        border-radius: 4px;
        border: 1px solid #D3D3D3;
        box-shadow: inset 0 1px 1px #F0F0F0, 0 3px 6px -5px #BBB
    }

    .noUi-connects {
        border-radius: 3px
    }

    .noUi-connect {
        background: #3FB8AF
    }

    .noUi-draggable {
        cursor: ew-resize
    }

    .noUi-vertical .noUi-draggable {
        cursor: ns-resize
    }

    .noUi-handle {
        border: 1px solid #D9D9D9;
        border-radius: 3px;
        background: #FFF;
        cursor: default;
        box-shadow: inset 0 0 1px #FFF, inset 0 1px 7px #EBEBEB, 0 3px 6px -3px #BBB
    }

    .noUi-active {
        box-shadow: inset 0 0 1px #FFF, inset 0 1px 7px #DDD, 0 3px 6px -3px #BBB
    }

    .noUi-handle:after,
    .noUi-handle:before {
        content: "";
        display: block;
        position: absolute;
        height: 14px;
        width: 1px;
        background: #E8E7E6;
        left: 14px;
        top: 6px
    }

    .noUi-handle:after {
        left: 17px
    }

    .noUi-vertical .noUi-handle:after,
    .noUi-vertical .noUi-handle:before {
        width: 14px;
        height: 1px;
        left: 6px;
        top: 14px
    }

    .noUi-vertical .noUi-handle:after {
        top: 17px
    }

    [disabled] .noUi-connect {
        background: #B8B8B8
    }

    [disabled] .noUi-handle,
    [disabled].noUi-handle,
    [disabled].noUi-target {
        cursor: not-allowed
    }

    .noUi-pips,
    .noUi-pips * {
        -moz-box-sizing: border-box;
        box-sizing: border-box
    }

    .noUi-pips {
        position: absolute;
        color: #999
    }

    .noUi-value {
        position: absolute;
        white-space: nowrap;
        text-align: center
    }

    .noUi-value-sub {
        color: #ccc;
        font-size: 10px
    }

    .noUi-marker {
        position: absolute;
        background: #CCC
    }

    .noUi-marker-sub {
        background: #AAA
    }

    .noUi-marker-large {
        background: #AAA
    }

    .noUi-pips-horizontal {
        padding: 10px 0;
        height: 80px;
        top: 100%;
        left: 0;
        width: 100%
    }

    .noUi-value-horizontal {
        -webkit-transform: translate(-50%, 50%);
        transform: translate(-50%, 50%)
    }

    .noUi-rtl .noUi-value-horizontal {
        -webkit-transform: translate(50%, 50%);
        transform: translate(50%, 50%)
    }

    .noUi-marker-horizontal.noUi-marker {
        margin-left: -1px;
        width: 2px;
        height: 5px
    }

    .noUi-marker-horizontal.noUi-marker-sub {
        height: 10px
    }

    .noUi-marker-horizontal.noUi-marker-large {
        height: 15px
    }

    .noUi-pips-vertical {
        padding: 0 10px;
        height: 100%;
        top: 0;
        left: 100%
    }

    .noUi-value-vertical {
        -webkit-transform: translate(0, -50%);
        transform: translate(0, -50%);
        padding-left: 25px
    }

    .noUi-rtl .noUi-value-vertical {
        -webkit-transform: translate(0, 50%);
        transform: translate(0, 50%)
    }

    .noUi-marker-vertical.noUi-marker {
        width: 5px;
        height: 2px;
        margin-top: -1px
    }

    .noUi-marker-vertical.noUi-marker-sub {
        width: 10px
    }

    .noUi-marker-vertical.noUi-marker-large {
        width: 15px
    }

    .noUi-tooltip {
        display: block;
        position: absolute;
        border: 1px solid #D9D9D9;
        border-radius: 3px;
        background: #fff;
        color: #000;
        padding: 5px;
        text-align: center;
        white-space: nowrap
    }

    .noUi-horizontal .noUi-tooltip {
        -webkit-transform: translate(-50%, 0);
        transform: translate(-50%, 0);
        left: 50%;
        bottom: 120%
    }

    .noUi-vertical .noUi-tooltip {
        -webkit-transform: translate(0, -50%);
        transform: translate(0, -50%);
        top: 50%;
        right: 120%
    }

    .noUi-horizontal .noUi-origin>.noUi-tooltip {
        -webkit-transform: translate(50%, 0);
        transform: translate(50%, 0);
        left: auto;
        bottom: 10px
    }

    .noUi-vertical .noUi-origin>.noUi-tooltip {
        -webkit-transform: translate(0, -18px);
        transform: translate(0, -18px);
        top: auto;
        right: 28px
    }

    /* noUiSlider Custom Styling */
    .noUi-connect {
        background: linear-gradient(to right, #3b82f6, #6366f1, #8b5cf6);
    }

    .noUi-handle {
        border: 3px solid #3b82f6;
        border-radius: 50%;
        background: white;
        box-shadow: 0 2px 4px rgba(0, 0, 0, 0.2);
        cursor: pointer;
        width: 18px;
        height: 18px;
    }

    .noUi-handle:before,
    .noUi-handle:after {
        display: none;
    }

    .noUi-horizontal {
        height: 6px;
    }

    .noUi-horizontal .noUi-handle {
        width: 18px;
        height: 18px;
        right: -9px;
        top: -7px;
    }

    .noUi-target {
        background: #e5e7eb;
        border-radius: 4px;
        border: none;
        box-shadow: none;
    }

    .dark .noUi-target {
        background: #374151;
    }

    .dark .noUi-handle {
        background: #1f2937;
        border-color: #60a5fa;
    }

    /* Progress bar positioning based on sidebar state */
    @media (min-width: 1024px) {
        body.sidebar-open .progress-bar-fixed {
            left: 240px;
        }

        body.sidebar-closed .progress-bar-fixed {
            left: 64px;
        }
    }

    /* Toast notification animation */
    @keyframes slide-in {
        from {
            transform: translateX(400px);
            opacity: 0;
        }
        to {
            transform: translateX(0);
            opacity: 1;
        }
    }

    .animate-slide-in {
        animation: slide-in 0.3s ease-out;
    }

    [x-cloak] {
        display: none !important;
    }
</style>

<div x-data="flightSearch()" class="h-full w-full">
    <?php // Page H1 (SEO/a11y). Results pages are UI-heavy, so this is visually
          // hidden but present in the DOM for crawlers and screen readers. ?>
    <h1 class="sr-only">Flight search results<?php
        $__f = strtoupper(trim((string) ($_SESSION['from_airport'] ?? '')));
        $__t = strtoupper(trim((string) ($_SESSION['to_airport'] ?? '')));
        if ($__f !== '' && $__t !== '') { echo ': ' . htmlspecialchars($__f) . ' to ' . htmlspecialchars($__t); }
    ?></h1>
    <div class="w-full h-full bg-gray-100 dark:bg-gray-900">
        <div class="flex flex-col gap-4">

            <!-- Search Form — collapsed to a compact "Modify" summary on results;
                 expands to the full form. Homepage include (index.php) is unaffected. -->
            <div class="container py-5 pb-2" x-data="{ expanded: false }">
                <!-- Collapsed summary bar — bold navy route header -->
                <div x-show="!expanded"
                    class="rounded-2xl px-4 sm:px-5 py-3.5 flex items-center justify-between gap-3 cursor-pointer transition-shadow hover:shadow-lg"
                    style="background:linear-gradient(100deg,#172554,#1e3a8a);box-shadow:0 8px 24px -14px rgba(23,37,84,.55)"
                    @click="expanded = true">
                    <div class="flex items-center gap-3 min-w-0">
                        <span class="shrink-0 w-9 h-9 rounded-xl grid place-items-center" style="background:rgba(255,255,255,.14)">
                            <span class="material-symbols-outlined text-white" style="font-size: 20px;">flight_takeoff</span>
                        </span>
                        <div class="min-w-0">
                            <div class="font-extrabold text-white text-[15px] sm:text-base truncate tracking-tight" x-text="(searchParams.origin || '') + ' → ' + (searchParams.destination || '')"></div>
                            <div class="text-[12px] sm:text-[12.5px] truncate" style="color:#c7d2fe"
                                x-text="searchParams.departure_date + (searchParams.return_date ? ' – ' + searchParams.return_date : '') + ' · ' + ((+searchParams.adults||0)+(+searchParams.childrens||0)+(+searchParams.infants||0)) + ' pax · ' + (searchParams.class || 'economy')"></div>
                        </div>
                    </div>
                    <button type="button" class="shrink-0 inline-flex items-center gap-1.5 text-sm font-bold bg-white rounded-xl px-3.5 py-2 transition-transform hover:-translate-y-px" style="color:#1e3a8a" @click.stop="expanded = true">
                        <span class="material-symbols-outlined" style="font-size: 18px;">tune</span>
                        <span><?= T::modify ?></span>
                    </button>
                </div>
                <!-- Expanded full form -->
                <div x-show="expanded" x-collapse class="card overflow-visible bg-white border border-gray-200 rounded-2xl p-5 relative">
                    <div class="flex justify-end -mt-1 -mr-1 mb-1">
                        <button type="button" class="text-gray-400 hover:text-gray-700 inline-flex items-center gap-1 text-xs" @click="expanded = false">
                            <span class="material-symbols-outlined" style="font-size: 18px;">expand_less</span>
                            Close
                        </button>
                    </div>
                    <?php include views . "modules/flights/flights-search.php"; ?>
                </div>
            </div>

<?php if ($resultsFareTimerEnabled): ?>
            <!-- REAL fare-validity countdown. HONEST: this is NOT a price "hold" — it is
                 the supplier's genuine search-fare validity window. For Adivaha the search
                 trace is valid ~15 min (supplier-documented), after which the fare must be
                 re-quoted; the server fails closed at booking if it lapsed. We therefore
                 say "Prices update in …" (true) rather than "fares held / lock the price"
                 (false). The countdown is anchored to the search moment (fareTimerDeadline
                 is set from the real trace start, below). -->
            <div class="container" x-show="fareTimerEnabled && searchComplete && filteredFlights.length > 0 && !fareTimerExpired" x-cloak>
                <div class="rounded-xl border border-amber-300 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-700 px-4 py-2.5 flex items-center gap-3">
                    <span class="material-symbols-outlined text-amber-600 dark:text-amber-400 shrink-0" style="font-size: 22px;">timer</span>
                    <div class="text-sm leading-tight">
                        <span class="font-semibold text-amber-800 dark:text-amber-200">
                            Prices refresh in
                            <span class="tabular-nums font-bold" x-text="fareTimerLabel"></span>
                        </span>
                        <span class="text-amber-700 dark:text-amber-300 hidden sm:inline">·
                            fares are live and can change — book soon</span>
                    </div>
                </div>
            </div>
            <!-- Expired state: the fare window lapsed; a fresh search is genuinely required. -->
            <div id="fare-timer-expired-banner" class="container" x-show="fareTimerEnabled && fareTimerExpired" x-cloak>
                <div class="rounded-xl border border-gray-300 bg-gray-50 dark:bg-gray-800 dark:border-gray-600 px-4 py-2.5 flex items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <span class="material-symbols-outlined text-gray-500 shrink-0" style="font-size: 22px;">update</span>
                        <div class="text-sm text-gray-700 dark:text-gray-300">
                            These prices have refreshed. Please search again for the latest fares.
                        </div>
                    </div>
                    <button type="button" @click="window.location.reload()" class="btn btn-sm whitespace-nowrap">Search again</button>
                </div>
            </div>
<?php endif; ?>

            <!-- Progress Bar - Fixed Over Header (Like Stays) -->
            <div x-show="showProgressBar" x-transition:leave="transition-opacity ease-in-out duration-1000"
                x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                class="progress-bar-fixed fixed top-0 left-0 right-0 z-50 py-3 bg-white/95 dark:bg-gray-900/95 backdrop-blur-sm border-b border-gray-200 dark:border-gray-700 shadow-lg transition-all duration-300">
                <div class="container mx-auto px-4">
                    <div class="flex items-center justify-between mb-2">
                        <div class="flex items-center gap-2">
                            <span x-show="!searchComplete" class="material-symbols-outlined text-blue-500 animate-spin"
                                style="font-size: 18px;">progress_activity</span>
                            <span x-show="searchComplete" class="material-symbols-outlined text-green-500"
                                style="font-size: 18px;">check_circle</span>
                            <span class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                                <span x-show="!searchComplete">
                                    <span x-show="filteredFlights.length === 0"><?= T::searching_flights_from ?> <span
                                            x-text="totalSuppliers"></span> <?= T::suppliers ?>...</span>
                                    <span x-show="filteredFlights.length > 0 && completedSuppliers < totalSuppliers">
                                        <?= T::showing ?> <span x-text="filteredFlights.length"></span>
                                        <?= T::flights ?> •
                                        <?= T::loading_from ?> <span
                                            x-text="totalSuppliers - completedSuppliers"></span>
                                        <?= T::more_supplier ?><span
                                            x-show="(totalSuppliers - completedSuppliers) > 1">s</span>...
                                    </span>
                                </span>
                                <span x-show="searchComplete" class="text-green-600 dark:text-green-400">
                                    <?= T::search_complete ?>! <?= T::found ?> <span
                                        x-text="filteredFlights.length"></span>
                                    <?= T::flights ?>
                                </span>
                            </span>
                        </div>
                        <span class="text-sm font-bold"
                            :class="searchComplete ? 'text-green-600 dark:text-green-400' : 'text-blue-600 dark:text-blue-400'"
                            x-text="progress + '%'"></span>
                    </div>
                    <div class="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-2.5 overflow-hidden">
                        <div class="h-2.5 rounded-full transition-all duration-300 ease-out"
                            :style="'width: ' + progress + '%'"
                            :class="searchComplete ? 'bg-green-500' : 'bg-gradient-to-r from-blue-500 via-indigo-500 to-purple-500'">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Results Section -->
            <div class="container">
                <div class="grid grid-cols-12 gap-4 md:gap-6 overflow-hidden">

                    <!-- Filters Sidebar -->
                    <?php include views . "modules/flights/listing/flights-filters.php"; ?>

                    <!-- Main Results -->
                    <main class="md:col-span-9 col-span-12 mb-4">
                        <!-- Header & Sort -->
                        <div class="mb-4">

                            <div class="flex items-center justify-between gap-3 flex-wrap sm:flex-nowrap">

                                <div class="text-sm">
                                    <strong x-show="loading || !searchComplete"><?= T::searching_flights ?>...</strong>
                                    <strong x-show="searchComplete && !loading"
                                        x-text="filteredFlights.length + ' <?= T::flight ?>' + (filteredFlights.length !== 1 ? 's' : '')"></strong>
                                    <p class="text-xs sm:text-sm text-gray-600 dark:text-gray-400"
                                        x-text="(loading || !searchComplete) ? '<?= T::searching_multiple_suppliers ?>...' : '<?= T::found_from ?> ' + availableSuppliers.length + ' <?= T::supplier ?>(s)'">
                                    </p>
                                </div>

                                <div x-show="!loading && filteredFlights.length > 0"
                                    class="flex items-center gap-2 w-full sm:w-auto">
                                    <!-- Prominent one-click "Direct only" toggle. Mirrors the stops
                                         filter (filters.stops = [0]) so it stays in sync with the
                                         sidebar; direct-flight availability is reflected in the label. -->
                                    <button type="button" @click="directOnly = !directOnly"
                                        :aria-pressed="directOnly ? 'true' : 'false'"
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border text-xs sm:text-sm font-medium whitespace-nowrap transition-colors"
                                        :class="directOnly ? 'bg-primary text-white border-primary' : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-300 dark:border-gray-600 hover:border-primary'">
                                        <span class="material-symbols-outlined text-[16px]" x-text="directOnly ? 'check_circle' : 'flight'"></span>
                                        <?= T::direct ?? 'Direct' ?> <?= T::only ?? 'only' ?>
                                    </button>
                                    <span
                                        class="text-xs sm:text-sm text-gray-600 dark:text-gray-400 whitespace-nowrap"><?= T::sort ?>:</span>
                                    <select x-model="sortBy" @change="sortAndFilterResults()" class="select">
                                        <option value="price_low"><?= T::price_low_high ?></option>
                                        <option value="price_high"><?= T::price_high_low ?></option>
                                        <option value="duration"><?= T::duration ?></option>
                                        <option value="departure"><?= T::departure_time ?></option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- Results Container with crossfade -->
                        <div class="relative">
                            <!-- Loading Skeletons -->
                            <div x-show="loading" x-transition:leave="transition-opacity ease-out duration-350"
                                x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                                class="space-y-4"
                                :class="filteredFlights.length > 0 ? 'absolute inset-0 pointer-events-none z-10' : ''">
                                <!-- Skeleton MIRRORS the real flight card (logo · route timeline ·
                                     price · book) so the fill-in reads as loading, not a jolt. -->
                                <template x-for="i in 12">
                                    <div
                                        class="bg-white dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700 p-4 animate-pulse">
                                        <div class="flex flex-col sm:flex-row sm:items-center gap-4">
                                            <!-- Airline col -->
                                            <div class="flex items-center gap-3 sm:w-40 shrink-0">
                                                <div class="w-10 h-10 bg-gray-200 dark:bg-gray-700 rounded-lg"></div>
                                                <div class="space-y-1.5">
                                                    <div class="h-3.5 bg-gray-200 dark:bg-gray-700 rounded w-20"></div>
                                                    <div class="h-2.5 bg-gray-200 dark:bg-gray-700 rounded w-12"></div>
                                                </div>
                                            </div>
                                            <!-- Route timeline col -->
                                            <div class="flex-1 flex items-center gap-3">
                                                <div class="space-y-1.5">
                                                    <div class="h-4 bg-gray-200 dark:bg-gray-700 rounded w-12"></div>
                                                    <div class="h-2.5 bg-gray-200 dark:bg-gray-700 rounded w-8"></div>
                                                </div>
                                                <div class="flex-1 flex items-center gap-1">
                                                    <div class="w-1.5 h-1.5 rounded-full bg-gray-200 dark:bg-gray-700"></div>
                                                    <div class="flex-1 h-px bg-gray-200 dark:bg-gray-700"></div>
                                                    <div class="h-2.5 bg-gray-200 dark:bg-gray-700 rounded w-10"></div>
                                                    <div class="flex-1 h-px bg-gray-200 dark:bg-gray-700"></div>
                                                    <div class="w-1.5 h-1.5 rounded-full bg-gray-200 dark:bg-gray-700"></div>
                                                </div>
                                                <div class="space-y-1.5">
                                                    <div class="h-4 bg-gray-200 dark:bg-gray-700 rounded w-12"></div>
                                                    <div class="h-2.5 bg-gray-200 dark:bg-gray-700 rounded w-8"></div>
                                                </div>
                                            </div>
                                            <!-- Price + book col -->
                                            <div class="sm:w-36 shrink-0 space-y-2 sm:text-right">
                                                <div class="h-5 bg-gray-200 dark:bg-gray-700 rounded w-24 sm:ml-auto"></div>
                                                <div class="h-8 bg-gray-200 dark:bg-gray-700 rounded-lg w-full"></div>
                                            </div>
                                        </div>
                                        <!-- meta footer -->
                                        <div class="flex items-center gap-3 mt-3 pt-3 border-t border-gray-100 dark:border-gray-700/60">
                                            <div class="h-2.5 bg-gray-200 dark:bg-gray-700 rounded w-16"></div>
                                            <div class="h-2.5 bg-gray-200 dark:bg-gray-700 rounded w-14"></div>
                                            <div class="h-2.5 bg-gray-200 dark:bg-gray-700 rounded w-20"></div>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <!-- FLEXIBLE DATES — one-tap nearby departure dates (no per-day
                                 prices; each chip re-runs the real search for that date).
                                 Spreads the 7 days EVENLY across the full width (grid) on
                                 sm+ screens; falls back to a horizontal scroll on very
                                 small screens where 7 columns won't fit. -->
                            <div x-show="searchParams.type !== 'multicity' && searchParams.departure_date"
                                x-cloak class="mb-4 grid grid-cols-7 gap-1.5 sm:gap-2">
                                <template x-for="d in flexDates()" :key="d.dmy">
                                    <button type="button"
                                        @click="d.valid && !d.isCurrent ? goToFlexDate(d.dmy) : null"
                                        :disabled="!d.valid || d.isCurrent"
                                        class="w-full min-w-0 rounded-xl border px-1 sm:px-2 py-2 text-center transition-colors"
                                        :class="d.isCurrent
                                            ? 'border-blue-600 bg-blue-600 text-white cursor-default'
                                            : (d.valid ? 'border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 hover:border-blue-400 hover:bg-blue-50 dark:hover:bg-blue-900/20'
                                                       : 'border-gray-100 dark:border-gray-800 bg-gray-50 dark:bg-gray-900 text-gray-300 dark:text-gray-600 cursor-not-allowed')">
                                        <div class="text-[10px] sm:text-[11px] uppercase tracking-wide truncate" x-text="d.isCurrent ? '<?= T::selected ?? 'Selected' ?>' : d.dow"></div>
                                        <div class="text-xs sm:text-sm font-semibold leading-tight truncate"><span x-text="d.day"></span> <span x-text="d.mon"></span></div>
                                    </button>
                                </template>
                            </div>

                            <!-- PER-AIRLINE × STOPS PRICE MATRIX (cheapest fare per cell).
                                 Shown once there are enough results; click a cell to filter. -->
                            <div id="flResultsTop"
                                x-show="!loading && searchParams.type !== 'multicity' && flights.length >= 2 && priceMatrix().hasMatrix"
                                x-cloak class="mb-4 card bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-2xl overflow-hidden">
                                <button type="button" @click="pmOpen = !pmOpen"
                                    class="w-full flex items-center justify-between gap-2 px-4 py-3 text-left">
                                    <span class="inline-flex items-center gap-2 text-sm font-semibold text-gray-900 dark:text-gray-100">
                                        <span class="material-symbols-outlined text-blue-600" style="font-size: 20px;">grid_view</span>
                                        Best fares by airline
                                    </span>
                                    <span class="material-symbols-outlined text-gray-400 transition-transform" :class="pmOpen ? 'rotate-180' : ''" style="font-size: 20px;">expand_more</span>
                                </button>
                                <div x-show="pmOpen" x-collapse class="overflow-x-auto border-t border-gray-100 dark:border-gray-700">
                                    <table class="w-full text-sm min-w-[520px]">
                                        <thead>
                                            <tr class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                                <th class="text-left font-medium px-4 py-2"><?= T::airline ?? 'Airline' ?></th>
                                                <th class="text-center font-medium px-3 py-2"><?= T::direct ?? 'Direct' ?></th>
                                                <th class="text-center font-medium px-3 py-2">1 <?= T::stop ?? 'stop' ?></th>
                                                <th class="text-center font-medium px-3 py-2">2+ <?= T::stop ?? 'stop' ?>s</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-50 dark:divide-gray-700/50">
                                            <template x-for="row in priceMatrix().airlines" :key="row.code || row.name">
                                                <tr class="hover:bg-gray-50 dark:hover:bg-gray-700/30">
                                                    <td class="px-4 py-2.5">
                                                        <div class="flex items-center gap-2 min-w-0">
                                                            <img :src="airlineLogoSrc(row.code)" :alt="row.name" class="w-11 h-11 object-contain shrink-0 rounded-md border border-gray-200 dark:border-gray-600 bg-white p-1" onerror="this.style.display='none'">
                                                            <span class="truncate text-gray-800 dark:text-gray-200" x-text="row.name"></span>
                                                        </div>
                                                    </td>
                                                    <template x-for="bucket in ['direct','one','two']" :key="bucket">
                                                        <td class="px-3 py-2.5 text-center">
                                                            <button type="button" x-show="row[bucket] !== null"
                                                                @click="pickMatrixCell(row, bucket)"
                                                                class="inline-block w-full rounded-lg px-2 py-1.5 font-semibold tabular-nums transition-colors"
                                                                :class="matrixCellActive(row, bucket) ? 'bg-blue-600 text-white' : 'text-blue-700 dark:text-blue-300 hover:bg-blue-50 dark:hover:bg-blue-900/30'"
                                                                x-text="matrixPriceLabel(row[bucket])"></button>
                                                            <span x-show="row[bucket] === null" class="text-gray-300 dark:text-gray-600">—</span>
                                                        </td>
                                                    </template>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- Summary strip: Cheapest / Fastest / Earliest -->
                            <div x-show="filteredFlights.length > 0" x-cloak
                                class="grid grid-cols-3 gap-2.5 sm:gap-3 mb-4">
                                <template x-for="s in fareSummary()" :key="s.key">
                                    <button type="button"
                                        @click="setSort(s.sort)"
                                        :aria-pressed="s.best ? 'true' : 'false'"
                                        :aria-label="'Sort by ' + s.label.toLowerCase()"
                                        class="text-left rounded-xl border px-3 py-2.5 flex flex-col gap-0.5 cursor-pointer transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-1 hover:border-blue-300 dark:hover:border-blue-600"
                                        :class="s.best ? 'bg-blue-50 dark:bg-blue-900/20 border-blue-300 dark:border-blue-600 ring-1 ring-blue-200 dark:ring-blue-700' : 'bg-white dark:bg-gray-800 border-gray-200 dark:border-gray-700'">
                                        <span class="text-[9.5px] sm:text-[10px] uppercase tracking-wider font-bold" x-text="s.label"
                                            :class="s.best ? 'text-blue-500 dark:text-blue-300' : 'text-gray-400 dark:text-gray-500'"></span>
                                        <span class="text-sm sm:text-[17px] font-extrabold tabular-nums leading-tight"
                                            :class="s.best ? 'text-blue-700 dark:text-blue-300' : 'text-gray-900 dark:text-gray-100'" x-text="s.value"></span>
                                        <span class="text-[10px] sm:text-[11px] text-gray-500 dark:text-gray-400 truncate" x-text="s.sub"></span>
                                    </button>
                                </template>
                            </div>

                            <!-- Flight Cards -->
                            <div x-show="filteredFlights.length > 0"
                                x-transition:enter="transition-opacity ease-out duration-350"
                                x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                                class="space-y-4 relative z-0">
                                <template x-for="(flight, index) in paginatedFlights()" :key="index">
                                    <div x-html="renderFlightCard(flight, index)"></div>
                                </template>
                            </div>
                        </div>

                        <!-- Pagination -->
                        <?php include views . "modules/flights/listing/flights-pagination.php"; ?>

                        <!--
                            NOTE: the raw "Supplier Debug" panel was removed. It must
                            NEVER render on the customer/agent-facing search — it leaked
                            the supplier identity, HTTP codes, timeouts
                            and raw JSON, which breaks the supplier-hiding mandate and
                            looks broken to travellers. It showed even for an admin,
                            because an admin using the public search is still a
                            customer-facing context. Admins who need the raw exchange have
                            the "Supplier log (raw)" panel in the Booking Manager
                            (supplier_api_log). Customer-appropriate, honest messaging for
                            a live-fare outage is handled by the No-Results block below.
                        -->

                        <!-- No Results (only after search finishes — never on first paint).
                             Two honest, supplier-agnostic cases:
                               (a) live suppliers errored & nothing came back  → outage copy
                                   ("couldn't load live fares, please try again") — NOT a lie,
                                   and NOT the misleading "adjust your filters".
                               (b) suppliers responded but nothing matched       → no-match copy. -->
                        <div x-show="searchComplete && !loading && filteredFlights.length === 0" x-cloak
                            class="flex flex-col items-center justify-center p-8 bg-white dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700">
                            <template x-if="apiErrors.length > 0">
                                <div class="flex flex-col items-center text-center">
                                    <span class="material-symbols-outlined text-amber-400 dark:text-amber-500 mb-3" style="font-size: 50px;">cloud_off</span>
                                    <h3 class="text-lg font-semibold text-gray-700 dark:text-gray-200"><?= T::live_fares_unavailable ?></h3>
                                    <p class="text-sm text-gray-500 dark:text-gray-400 mt-1 max-w-md"><?= T::live_fares_unavailable_hint ?></p>
                                    <button type="button" @click="apiErrors = []; searchFlights();"
                                        class="mt-4 inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium">
                                        <span class="material-symbols-outlined text-base">refresh</span><?= T::try_again ?>
                                    </button>
                                </div>
                            </template>
                            <template x-if="apiErrors.length === 0">
                                <div class="flex flex-col items-center text-center">
                                    <span class="material-symbols-outlined text-blue-400 dark:text-gray-500 mb-3" style="font-size: 50px;">flight_takeoff</span>
                                    <h3 class="text-lg font-semibold text-gray-700 dark:text-gray-200"><?= T::no_flights_found ?></h3>
                                    <p class="text-sm text-gray-500 dark:text-gray-400 mt-1"><?= T::try_adjusting_filters ?></p>
                                </div>
                            </template>
                        </div>
                    </main>
                </div>
            </div>
    <!-- Floating Filter Button (Mobile Only) -->
    <button @click="toggleMobileFilters()"
            x-show="!showMobileFilters"
            x-transition:enter="transition ease-out duration-300"
            x-transition:enter-start="opacity-0 scale-75"
            x-transition:enter-end="opacity-100 scale-100"
            x-transition:leave="transition ease-in duration-200"
            x-transition:leave-start="opacity-100 scale-100"
            x-transition:leave-end="opacity-0 scale-75"
            class="mobile-filter-btn md:hidden fixed bottom-6 right-6 w-12 h-12 z-30 bg-blue-600 hover:bg-blue-700 text-white rounded-full shadow-2xl flex items-center justify-center transition-all duration-200 hover:scale-105 active:scale-95"
            aria-label="Filters">
        <span class="material-symbols-outlined text-xl">tune</span>
        <span x-show="filters.stops.length > 0 || filters.airlines.length > 0 || filters.suppliers.length > 0 || filters.flightNumber !== ''"
              class="absolute -top-1 -right-1 bg-red-500 text-white text-xs font-bold rounded-full w-5 h-5 flex items-center justify-center"
              x-text="filters.stops.length + filters.airlines.length + filters.suppliers.length + (filters.flightNumber !== '' ? 1 : 0)"></span>
    </button>
</div>

<script>
    function flightSearch() {
        return {
            // Core state
            flights: [],
            filteredFlights: [],
            loading: true,
            progress: 0,
            completedSuppliers: 0,
            totalSuppliers: 0,
            searchComplete: false,
            showProgressBar: true,
            bookingFlightIndex: null,
            initialized: false,
            apiErrors: [],
            showMobileFilters: false,
            pmOpen: false,  // "Best fares by airline" collapsed by default; user clicks to expand

            // Fare-hold countdown (admin-enabled per provider). Same method shape and
            // mm:ss formatting as the confirm-booking timer (booking/index.php), but the
            // deadline is anchored client-side to when results finish loading, since the
            // results page has no server-side booking draft to anchor to.
            fareTimerEnabled: <?= $resultsFareTimerEnabled ? 'true' : 'false' ?>,
            fareTimerMinutes: <?= (int) $resultsFareTimerMinutes ?>,
            fareTimerBufferSec: <?= (int) $resultsFareTimerBufferSec ?>,
            fareTimerDeadline: 0,      // UNIX seconds; set when results complete
            fareTimerLabel: '',        // "mm:ss"
            fareTimerExpired: false,
            _fareTimerInt: null,

            // Airline-logo overrides. The avs.io CDN is keyed on IATA code, so codes
            // that have been REASSIGNED show the wrong carrier's logo (e.g. VK = LEVEL
            // globally but ValueJet in Nigeria; UN = United Nigeria; QI = Ibom Air).
            // For these we serve a locally-stored correct logo and only fall back to
            // the CDN for everything else.
            logoOverrides: { VK: 1, UN: 1, QI: 1 },
            logoOverrideBase: '<?= root ?>assets/img/airlines/',
            cdnLogo(code) { return `https://pics.avs.io/200/200/${code}@2x.png`; },
            airlineLogoSrc(code) {
                const c = (code || '').toString().trim().toUpperCase();
                return this.logoOverrides[c] ? (this.logoOverrideBase + c + '.png') : this.cdnLogo(c);
            },

            // Pagination state
            currentPage: 1,
            itemsPerPage: 50,

            // Airline name cache
            airlineNamesCache: {},
            airlineNamesFetchInProgress: false,
            pendingAirlineCodes: new Set(),

            // ── Itinerary-intelligence config (Phase 2) ──────────────────────────
            // Transit COUNTRIES we caution travellers about (never a definitive
            // ruling — keyed on the connecting country). Researched priority list:
            // US / Canada / UK / Schengen (+ Nigeria is on the Schengen airport-
            // transit-visa list, relevant for NG travellers via Europe).
            transitVisaCountries: [
                'United States', 'Canada', 'United Kingdom',
                'France', 'Germany', 'Netherlands', 'Belgium', 'Spain', 'Italy',
                'Switzerland', 'Austria', 'Portugal', 'Greece', 'Sweden', 'Denmark',
                'Norway', 'Finland', 'Poland', 'Czech Republic', 'Hungary', 'Ireland'
            ],
            // "Tight below" minutes per connection class (IATA/OAG + consumer buffer).
            mctBands: { DD: 45, DI: 75, ID: 105, II: 90 },

            // ============================================================================
            // MARKUP SETTINGS - PASSED FROM PHP
            // ============================================================================
            // These values determine price markup based on user role (B2C customer or B2B agent)
            userRole: '<?= $userRole ?>',              // 'customer' or 'agent'
            isAgent: <?= $isAgent ? 'true' : 'false' ?>,  // Boolean flag
            // AS-3 (search-parity audit): a small "B2B / Agent rate" badge so an agent
            // KNOWS the price shown is their net wholesale rate, not retail. Empty for
            // customers/guests. Returns an HTML string injected into each price block.
            b2bBadge() {
                if (!this.isAgent) return '';
                return `<span class="inline-flex items-center gap-1 px-1.5 py-0.5 mt-0.5 bg-emerald-100 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300 text-[10px] font-bold rounded uppercase tracking-wide" title="This is your agent net (wholesale) rate"><span class="material-symbols-outlined" style="font-size:12px;">sell</span>B2B rate</span>`;
            },
            markupPercentage: <?= $markupPercentage ?>,   // Markup % (e.g., 10 for B2C, 15 for B2B)
            markupType: '<?= $markupType ?>',          // 'percentage' or 'fixed'

            // ============================================================================
            // CURRENCY CONVERSION SETTINGS - PASSED FROM PHP
            // ============================================================================
            // Base currency is used for payment processing (default currency)
            // Display currency is shown to user (can be different)
            baseCurrency: '<?= $baseCurrencyCode ?>',      // Base currency code (e.g., 'USD')
            conversionFactor: <?= $conversionFactor ?>,   // Factor to convert display -> base
            sessionCurrency: '<?= $sessionCurrency ?>',   // Current app currency

            // Pay-options on the card (real engine; only shown when enabled per scope)
            payPssEnabled: <?= $payPssEnabled ? 'true' : 'false' ?>,
            payLaterEnabled: <?= $payLaterEnabled ? 'true' : 'false' ?>,
            payPssFirstPct: <?= (float) $payPssFirstPct ?>,   // % of fare paid now
            payPssParts: <?= (int) $payPssParts ?>,
            // first-slice amount for a given display price, formatted with currency
            payPssFirst(price) {
                const p = Number(price) || 0;
                return (p * (this.payPssFirstPct / 100));
            },

            <?php
            $modules = $db->select('modules', '*', ['type' => 'flights', 'status' => 1]);
            $uniqueSuppliers = array_values(array_unique(array_column($modules, 'name')));
            // SUPPLIER HIDING: emit OPAQUE TOKENS, never the raw wholesaler names, so
            // View Source / the client JS state reveals no supplier identity. The fetch
            // loop iterates these tokens; the /modules gateway decodes each token back
            // to the real supplier server-side. Each result's f.supplier then becomes
            // the token too (normalizeFlights stores the passed param), and booking
            // decodes it. Admins additionally get a token→name label map (behind the
            // server-side admin gate) so the admin-only supplier filter still reads.
            $__supTokens = [];
            $__supLabels = [];
            $__isAdminViewer = (($_SESSION['user_role'] ?? '') === 'admin') || !empty($_SESSION['admin_logged_in']);
            foreach ($uniqueSuppliers as $__s) {
                $__t = function_exists('supplier_url_token') ? supplier_url_token(strtolower($__s)) : $__s;
                $__supTokens[] = $__t;
                if ($__isAdminViewer) { $__supLabels[$__t] = $__s; }
            }
            ?>

        // Config
        suppliers: <?php echo json_encode($__supTokens); ?>,
            // Admin-only token→name map (empty for customers) so the supplier filter
            // behind the admin gate shows real names, not tokens.
            supplierLabels: <?php echo json_encode($__supLabels ?: (object)[]); ?>,
            searchParams: {},
            sortBy: 'price_low',

            filters: {
                stops: [],
                returnStops: [],
                priceRange: [0, 10000],
                timeSlots: [],
                returnTimeSlots: [],
                airlines: [],
                suppliers: [],
                flightNumber: ''
            },

            filtersOpen: { stops: true, returnStops: true, price: true, time: true, returnTime: true, airlines: true, suppliers: true, flightNumber: true },

            priceRange: { min: 0, max: 10000 },
            timeSlots: [
                { id: 'early', label: '<?= T::early_morning ?>', range: '<?= T::early_morning_range ?>', icon: 'brightness_2', color: 'text-orange-500', start: 0, end: 6 },
                { id: 'morning', label: '<?= T::morning ?>', range: '<?= T::morning_range ?>', icon: 'wb_sunny', color: 'text-yellow-500', start: 6, end: 12 },
                { id: 'afternoon', label: '<?= T::afternoon ?>', range: '<?= T::afternoon_range ?>', icon: 'wb_twilight', color: 'text-blue-500', start: 12, end: 18 },
                { id: 'evening', label: '<?= T::evening ?>', range: '<?= T::evening_range ?>', icon: 'nights_stay', color: 'text-purple-500', start: 18, end: 24 }
            ],
            availableAirlines: [],
            availableSuppliers: [],

            toggleMobileFilters() {
                this.showMobileFilters = !this.showMobileFilters;
                if (this.showMobileFilters) {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                    document.body.style.overflow = 'hidden';
                } else {
                    document.body.style.overflow = '';
                }
            },

            init() {
                window.flightSearchInitialized = true;

                this.loadSearchParams();
                // Restore filters a customer applied before modifying the search — but
                // ONLY for the SAME route+dates (a different search resets them, since
                // airline/stop filters are meaningless on a new route).
                this.restoreFilters();
                // Persist filters whenever they change (deep watch) so the restore above
                // has something to read after a search-modify reload. Fires only on real
                // filter changes, never during result streaming.
                this.$watch('filters', () => this.saveFilters());
                this.preloadCommonAirlines();
                this.searchFlights();
            },

            // --- Filter persistence across a search-modify reload -------------------
            _filterKey() {
                return 'fl_filters:' + (window.location.pathname || '');
            },
            saveFilters() {
                try {
                    // Never persist the supplier filter (admin-only; keeps supplier
                    // identity out of sessionStorage for customers).
                    const { suppliers, ...persist } = this.filters;
                    sessionStorage.setItem(this._filterKey(), JSON.stringify(persist));
                } catch (e) {}
            },
            restoreFilters() {
                try {
                    const raw = sessionStorage.getItem(this._filterKey());
                    if (!raw) return;
                    const saved = JSON.parse(raw);
                    if (saved && typeof saved === 'object') {
                        // Merge onto defaults so a schema change can't break it.
                        this.filters = Object.assign({}, this.filters, saved);
                        if (Array.isArray(saved.priceRange)) { this.priceRange = { min: saved.priceRange[0], max: saved.priceRange[1] }; }
                    }
                } catch (e) {}
            },

            // Pre-load most common airlines to avoid API calls during search
            async preloadCommonAirlines() {
                const commonAirlines = ['EK', 'QR', 'TK', 'EY', 'BA', 'AF', 'LH', 'KL', 'AA', 'DL',
                    'UA', 'PK', 'AI', '6E', 'SG', 'G8', 'FZ', 'WY', 'SV', 'MS'];

                // Fetch common airlines in background (non-blocking)
                this.batchFetchAirlineNames(commonAirlines);
            },

            loadSearchParams() {
                const path = window.location.pathname.split('/').filter(p => p);
                const idx = path.indexOf('flights');

                const urlParams = new URLSearchParams(window.location.search);
                const childAges = urlParams.get('child_ages') || urlParams.get('child_age') || '';
                const infantAges = urlParams.get('infant_ages') || urlParams.get('infant_age') || '';

                if (idx !== -1 && path.length > idx + 1) {
                    if (path[idx + 1] === 'multicity') {
                        // Multicity URL structure: /flights/multicity/{class}/{routes...}/{adults}/{children}/{infants}
                        const flightClass = path[idx + 2] || 'economy';
                        const rest = path.slice(idx + 3);

                        const infants = rest.pop() || '0';
                        const childrens = rest.pop() || '0';
                        const adults = rest.pop() || '1';

                        const routes = [];
                        rest.forEach(r => {
                            const rParts = r.split('-');
                            if (rParts.length >= 3) {
                                const from = rParts[0].toUpperCase();
                                const to = rParts[1].toUpperCase();
                                const date = rParts.slice(2).join('-');
                                routes.push({ from, to, date });
                            }
                        });

                        this.searchParams = {
                            type: 'multicity',
                            class: flightClass,
                            adults: adults,
                            childrens: childrens,
                            infants: infants,
                            currency: this.sessionCurrency || 'USD',
                            routes: routes,
                            // Fallback properties for compatibility
                            origin: routes[0]?.from || '',
                            destination: routes[0]?.to || '',
                            departure_date: routes[0]?.date || '',
                            return_date: ''
                        };
                    } else {
                        // Extract basic parameters
                        const origin = (path[idx + 1] || 'LHE').toUpperCase();
                        const destination = (path[idx + 2] || 'DXB').toUpperCase();
                        const rawType = path[idx + 3] || 'oneway';
                        const type = rawType === 'roundtrip' ? 'return' : rawType;
                        const flightClass = path[idx + 4] || 'economy';

                        // Initialize params object
                        const params = {
                            origin: origin,
                            destination: destination,
                            type: type,
                            class: flightClass,
                            currency: this.sessionCurrency || 'USD',
                        };

                        // Handle different URL structures based on flight type
                        if (type === 'oneway') {
                            // One-way format: /flights/lhe/dxb/oneway/economy/13-11-2025/1/0/0
                            params.departure_date = path[idx + 5] || '10-11-2025';
                            params.adults = path[idx + 6] || '1';
                            params.childrens = path[idx + 7] || '0';
                            params.infants = path[idx + 8] || '0';
                            params.return_date = '';
                        } else {
                            params.departure_date = path[idx + 5] || '10-11-2025';
                            params.return_date = path[idx + 6] || '12-11-2025';
                            params.adults = path[idx + 7] || '1';
                            params.childrens = path[idx + 8] || '0';
                            params.infants = path[idx + 9] || '0';
                        }

                        this.searchParams = params;
                    }
                } else {
                    // Handle query parameters
                    const params = new URLSearchParams(window.location.search);
                    this.searchParams = {
                        origin: (params.get('origin') || params.get('from') || 'LHE').toUpperCase(),
                        destination: (params.get('destination') || params.get('to') || 'DXB').toUpperCase(),
                        departure_date: params.get('departure_date') || params.get('date') || '10-11-2025',
                        adults: params.get('adults') || '1',
                        childrens: params.get('childrens') || params.get('children') || '0',
                        infants: params.get('infants') || '0',
                        type: params.get('type') || 'oneway',
                        class: params.get('class') || 'economy',
                        currency: this.sessionCurrency || 'USD',
                        return_date: params.get('return_date') || ''
                    };
                }

                if (childAges) this.searchParams.child_ages = childAges;
                if (infantAges) this.searchParams.infant_ages = infantAges;

                // console.log('Loaded search params:', this.searchParams);
            },

            async searchFlights() {
                // Reset all states
                this.loading = true;
                this.progress = 0;
                this.flights = [];
                this.filteredFlights = [];
                this.apiErrors = [];
                this.completedSuppliers = 0;
                this.totalSuppliers = this.suppliers.length;
                this.searchComplete = false;
                this.showProgressBar = true;

                // console.log(`🚀 Starting parallel search with ${this.totalSuppliers} suppliers:`, this.suppliers);

                // Track all promises to ensure they complete
                let allPromises = [];

                // Fire all API calls simultaneously
                for (const supplier of this.suppliers) {
                    const promise = this.fetchSupplier(supplier)
                        .then(response => {
                            const flights = Array.isArray(response?.flights) ? response.flights : [];

                            if (response?.error) {
                                this.pushApiError({
                                    supplier,
                                    stage: response.stage || 'search',
                                    message: response.error,
                                    details: response.details || '',
                                    httpStatus: response.httpStatus || null,
                                });
                            }

                            // IMMEDIATE MERGE: Process and display as soon as data arrives
                            if (flights?.length) {
                                this.mergeResults(flights);

                                // Hide skeletons as soon as we have ANY results
                                if (this.filteredFlights.length > 0 && this.loading) {
                                    // console.log(`🎯 First results received - hiding skeletons`);
                                    this.loading = false;
                                }
                            } else {
                                // console.log(`⚠️ ${supplier}: No flights found`);
                            }
                            return { supplier, success: !response?.error, count: flights?.length || 0, error: response?.error || null };
                        })
                        .catch(err => {
                            this.pushApiError({
                                supplier,
                                stage: 'search',
                                message: err.message || 'Unexpected supplier error',
                                details: '',
                                httpStatus: null,
                            });
                            return { supplier, success: false, error: err.message };
                        })
                        .finally(() => {
                            // Update progress immediately for each completed supplier
                            this.completedSuppliers++;
                            this.progress = Math.round((this.completedSuppliers / this.totalSuppliers) * 100);
                            // console.log(`📊 Progress: ${this.progress}% (${this.completedSuppliers}/${this.totalSuppliers} suppliers completed)`);
                        });

                    allPromises.push(promise);
                }

                // Wait for ALL suppliers to complete (but results show immediately in .then() above)
                // console.log(`⏳ Waiting for all ${allPromises.length} suppliers to complete...`);
                await Promise.allSettled(allPromises);

                // console.log(`🎉 All suppliers completed! Total flights in pool: ${this.flights.length}`);

                // Now handle completion
                this.handleSearchComplete();
            },

            async handleSearchComplete() {
                // Mark search as complete
                this.searchComplete = true;
                this.progress = 100;

                // Start the fare-hold countdown now that fares are on screen.
                this.startFareTimer();

                // console.log(`✨ Search complete! Displaying ${this.filteredFlights.length} flights`);

                // Wait 2 seconds showing "Complete" message
                await new Promise(resolve => setTimeout(resolve, 2000));

                // Hide progress bar with fade
                this.showProgressBar = false;
                // console.log(`👋 Hiding progress bar...`);

                // Wait for progress bar fade to complete (1s)
                await new Promise(resolve => setTimeout(resolve, 1000));

                // Skeletons already hidden when first results arrived
                // Just ensure loading is false for any edge cases
                this.loading = false;
                // console.log(`✅ Complete! UI cleaned up.`);
            },

            // Find the REAL trace start (epoch secs) — the moment Adivaha minted the
            // search trace, stamped server-side onto each offer's booking_data as
            // trace_started_at. We anchor the countdown to THIS, not page-load:
            // Adivaha's search is ASYNC (poll loop can take 20-60s), so by the time
            // results render the trace is already partly spent. Anchoring to page-load
            // would overstate the remaining time and let the customer sail past the
            // point where the booking page + server payment-deadline gate (both
            // anchored to the real trace_started_at) will cut them off. Using the same
            // anchor on all three surfaces makes the timer genuinely END-TO-END.
            resolveTraceAnchor() {
                // Scan the loaded results for the earliest real trace_started_at. A
                // normalized flight spreads its first segment, so booking_data lives at
                // flight.booking_data (=== segments[0].booking_data); check both to be
                // robust. Only Adivaha offers carry trace_started_at (other suppliers
                // don't drive this timer), so a missing value simply means "not Adivaha".
                let earliest = 0;
                (this.filteredFlights || []).forEach(f => {
                    const bd = (f && f.booking_data) ? f.booking_data
                             : (f && f.segments && f.segments[0] && f.segments[0].booking_data) ? f.segments[0].booking_data
                             : null;
                    const ts = bd ? parseInt(bd.trace_started_at, 10) : NaN;
                    if (!isNaN(ts) && ts > 0 && (earliest === 0 || ts < earliest)) { earliest = ts; }
                });
                return earliest; // 0 if none found (falls back to now)
            },

            // REAL fare-validity countdown (Adivaha), anchored to the trace's actual
            // birth (trace_started_at) so the results page, booking page and server
            // payment-deadline gate all count down ONE shared window. The BUFFER
            // (default 3 min) is held back so we never show more time than the ~15-min
            // trace guarantees and there is runway for the payment round-trip.
            startFareTimer() {
                if (!this.fareTimerEnabled || this.fareTimerMinutes < 1) { return; }
                if (this._fareTimerInt) { clearInterval(this._fareTimerInt); this._fareTimerInt = null; }
                this.fareTimerExpired = false;
                let bufferSec = parseInt(this.fareTimerBufferSec, 10);
                if (isNaN(bufferSec) || bufferSec < 0) { bufferSec = 180; }
                // Anchor to the real trace start; fall back to now only if absent.
                const traceAnchor = this.resolveTraceAnchor();
                const anchor = traceAnchor > 0 ? traceAnchor : Math.floor(Date.now() / 1000);
                this.fareTimerDeadline = anchor + (this.fareTimerMinutes * 60) - bufferSec;
                const tick = () => {
                    const remaining = this.fareTimerDeadline - Math.floor(Date.now() / 1000);
                    if (remaining <= 0) {
                        this.fareTimerLabel = '00:00';
                        this.fareTimerExpired = true;
                        if (this._fareTimerInt) { clearInterval(this._fareTimerInt); this._fareTimerInt = null; }
                        return;
                    }
                    const m = Math.floor(remaining / 60);
                    const s = remaining % 60;
                    this.fareTimerLabel = String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
                };
                tick();
                this._fareTimerInt = setInterval(tick, 1000);
            },

            async fetchSupplier(supplier) {
                // console.log(`🌐 Fetching from ${supplier}...`);

                const form = new FormData();
                Object.entries(this.searchParams).forEach(([k, v]) => {
                    if (k === 'routes') {
                        form.append(k, JSON.stringify(v));
                    } else {
                        form.append(k, v);
                    }
                });

                // PER-SUPPLIER TIMEOUT (reliability fix): a supplier whose /search hangs
                // server-side would otherwise leave this fetch awaiting forever — so its
                // promise never settles, Promise.allSettled() never resolves, and
                // searchComplete never becomes true (the search spins indefinitely at
                // "N/total suppliers", results stuck partial). Cap each supplier with an
                // AbortController; on timeout the fetch throws -> the existing .catch()
                // records the supplier as failed and .finally() bumps completedSuppliers,
                // so the search finalises with whatever the other suppliers returned.
                const __ctrl = new AbortController();
                const __to = setTimeout(() => __ctrl.abort(), 30000); // 30s per supplier
                let res;
                try {
                    res = await fetch(`<?= root ?>modules/flights/${supplier}/search`, {
                        method: 'POST',
                        body: form,
                        signal: __ctrl.signal
                    });
                } catch (e) {
                    clearTimeout(__to);
                    if (e.name === 'AbortError') {
                        throw new Error('Supplier timed out');
                    }
                    throw e;
                }
                clearTimeout(__to);

                const text = await res.text();
                // console.log(`📥 ${supplier}: Received ${text.length} characters`);

                // console.log(`📥 ${supplier}: Received data ${text}`);

                // Parse full payload first
                let parsed = null;
                try {
                    parsed = JSON.parse(text);
                } catch (e) {
                    // Fallback for responses that include extra logs around JSON array
                    const start = text.indexOf('['), end = text.lastIndexOf(']');
                    if (start !== -1 && end !== -1 && end > start) {
                        const jsonStr = text.substring(start, end + 1);
                        parsed = JSON.parse(jsonStr);
                    }
                }

                if (!res.ok) {
                    return {
                        flights: [],
                        error: `HTTP ${res.status}`,
                        details: parsed && typeof parsed === 'object' ? this.stringifySafe(parsed) : this.safeTrim(text, 1200),
                        stage: 'http',
                        httpStatus: res.status,
                    };
                }

                if (Array.isArray(parsed)) {
                    const normalized = this.normalizeFlights(parsed, supplier);
                    this.logFlightPriceAudit(supplier, parsed, normalized);
                    return { flights: normalized, error: null, details: '', stage: 'search', httpStatus: res.status };
                }

                if (parsed && typeof parsed === 'object') {
                    const noResultSignals = [
                        'no_result', 'no results', 'no flights found', 'no_flights_found',
                        'no flights', 'not found', 'no outbound results'
                    ];
                    const normalizedMsg = String(parsed.msg || parsed.message || '').toLowerCase();
                    const looksLikeNoResult = noResultSignals.some(signal => normalizedMsg.includes(signal));

                    if (looksLikeNoResult) {
                        return {
                            flights: [],
                            error: null,
                            details: '',
                            stage: 'search',
                            httpStatus: res.status,
                        };
                    }

                    if (parsed.status === 'error' || parsed.status === false || parsed.msg || parsed.message || parsed.error || parsed.errors) {
                        const msg = parsed.error_description || parsed.message || parsed.msg || (typeof parsed.error === 'string' ? parsed.error : 'API returned an error');
                        return {
                            flights: [],
                            error: msg,
                            details: this.stringifySafe(parsed),
                            stage: 'api',
                            httpStatus: res.status,
                        };
                    }

                    if (Array.isArray(parsed.data)) {
                        const normalized = this.normalizeFlights(parsed.data, supplier);
                        this.logFlightPriceAudit(supplier, parsed.data, normalized);
                        return { flights: normalized, error: null, details: '', stage: 'search', httpStatus: res.status };
                    }

                    return {
                        flights: [],
                        error: 'Unexpected response format',
                        details: this.stringifySafe(parsed),
                        stage: 'parse',
                        httpStatus: res.status,
                    };
                }

                return {
                    flights: [],
                    error: 'Invalid supplier response (not JSON)',
                    details: this.safeTrim(text, 1200),
                    stage: 'parse',
                    httpStatus: res.status,
                };
            },

            logFlightPriceAudit(supplier, rawRows, normalizedRows) {
                if (new URLSearchParams(window.location.search).get('price_audit') !== '1') return;
                const raw = Array.isArray(rawRows) ? rawRows : [];
                const normalized = Array.isArray(normalizedRows) ? normalizedRows : [];
                console.groupCollapsed(`[Flight Price Audit][normal] ${supplier}: ${normalized.length} offers`);
                console.info('search_params', JSON.parse(JSON.stringify(this.searchParams || {})));
                console.table(normalized.map((flight, index) => ({
                    supplier,
                    airline: flight.airline || '',
                    flight_no: flight.flight_no || '',
                    route: `${flight.departure_code || ''}-${flight.arrival_code || ''}`,
                    departure: `${flight.departure_date || ''} ${flight.departure_time || ''}`.trim(),
                    raw_outer_price: raw[index]?.price ?? null,
                    raw_segment_price: raw[index]?.segments?.[0]?.[0]?.price ?? null,
                    normalized_price: flight.price ?? null,
                    currency: flight.currency || raw[index]?.currency || '',
                })));
                console.groupEnd();
            },

            safeTrim(value, max = 1200) {
                const text = String(value || '');
                if (text.length <= max) return text;
                return text.substring(0, max) + '... [truncated]';
            },

            stringifySafe(payload) {
                try {
                    return this.safeTrim(JSON.stringify(payload, null, 2), 2400);
                } catch (e) {
                    return '[unserializable payload]';
                }
            },

            pushApiError(errorObj) {
                const msg = String(errorObj.message || '').toLowerCase();
                const noResultSignals = ['no_result', 'no results', 'no flights found', 'no_flights_found', 'no flights', 'not found'];
                if (noResultSignals.some(signal => msg.includes(signal))) {
                    return;
                }

                const exists = this.apiErrors.some(err =>
                    err.supplier === errorObj.supplier &&
                    err.stage === errorObj.stage &&
                    err.message === errorObj.message
                );

                if (exists) return;

                this.apiErrors.push({
                    supplier: errorObj.supplier || 'unknown',
                    stage: errorObj.stage || 'search',
                    message: errorObj.message || 'Unknown supplier error',
                    details: errorObj.details || '',
                    httpStatus: errorObj.httpStatus || null,
                    timestamp: new Date().toISOString(),
                });
            },

            normalizeFlights(data, supplier) {
                if (!Array.isArray(data)) return [];

                return data.map(f => {
                    if (!f.segments?.[0]?.[0]) return null;

                    if (this.searchParams.type === 'multicity') {
                        const slices = f.segments;
                        const firstSlice = slices[0];
                        const lastSlice = slices[slices.length - 1];

                        const firstSegment = firstSlice[0];
                        const lastSegment = lastSlice[lastSlice.length - 1];

                        const rawPrice = parseFloat(f.price || firstSegment.price || 0);
                        const finalPrice = Math.round(rawPrice * 100) / 100;

                        return {
                            ...firstSegment,
                            supplier,
                            type: 'multicity',
                            isMultiCity: true,
                            price: finalPrice,
                            segments: slices, // keep the 2D array under segments
                            stops: slices.reduce((acc, slice) => acc + (slice.length - 1), 0),
                            arrival_code: lastSegment.arrival_code,
                            arrival_time: lastSegment.arrival_time,
                            arrival_airport: lastSegment.arrival_airport,
                            arrival_date: lastSegment.arrival_date,
                            refundable: firstSegment.refundable || false
                        };
                    }

                    const outboundSegs = f.segments[0];
                    const returnSegs = f.segments[1] || [];

                    const firstOutbound = outboundSegs[0];
                    const lastOutbound = outboundSegs[outboundSegs.length - 1];

                    let returnFlight = null;
                    let returnStops = 0;
                    let returnDuration = '';

                    if (returnSegs.length > 0) {
                        const firstReturn = returnSegs[0];
                        const lastReturn = returnSegs[returnSegs.length - 1];
                        returnFlight = {
                            airline: firstReturn.airline,
                            flight_no: firstReturn.flight_no,
                            departure_code: firstReturn.departure_code,
                            departure_airport: firstReturn.departure_airport,
                            departure_time: firstReturn.departure_time,
                            departure_date: firstReturn.departure_date,
                            arrival_code: lastReturn.arrival_code,
                            arrival_airport: lastReturn.arrival_airport,
                            arrival_time: lastReturn.arrival_time,
                            arrival_date: lastReturn.arrival_date,
                            duration_time: firstReturn.duration_time,
                            class: firstReturn.class,
                            baggage: firstReturn.baggage,
                            cabin_baggage: firstReturn.cabin_baggage
                        };
                        returnStops = returnSegs.length - 1;
                        returnDuration = firstReturn.duration_time;
                    }

                    // ROUND-TRIP PRICE: prefer the OFFER-LEVEL total (f.price). Every
                    // adapter now sets it to the whole-trip total (tiqwa/adivaha are
                    // single-token "package" offers where ONE price covers both sectors;
                    // own-inventory 'flights' sums outbound+return; duffel uses total_amount).
                    // The firstOutbound.price fallback is for legacy/edge offers only and
                    // is used AS-IS — it must NOT be summed across legs, because for package
                    // offers each leg already carries the whole-trip total (summing would
                    // double it). A missing f.price previously surfaced a single leg's
                    // figure, which read as a one-way price on a round trip (now fixed at
                    // the adapter level).
                    const rawPrice = parseFloat(f.price || firstOutbound.price || 0);

                    const finalPrice = Math.round(rawPrice * 100) / 100;

                    // MULTI-CARRIER facts for the whole journey (outbound + return).
                    // An itinerary can span several airlines (e.g. Air Peace -> Egyptair
                    // -> Air Cairo). We collect the DISTINCT operating-carrier codes (the
                    // same code the logo + name resolve from) across every segment, in
                    // first-seen order, so the card can show all of them instead of just
                    // the first. marketingCodes is the union used for the "Multiple
                    // airlines" label (the resolver already prefers the true operating
                    // carrier per segment, so seg.img is the right code here).
                    const airlineCodes = [];
                    const airlineNameByCode = {};
                    [...outboundSegs, ...returnSegs].forEach(s => {
                        const c = (s && (s.img || s.airline_code || s.airline) || '').toString().trim().toUpperCase();
                        if (c && !airlineCodes.includes(c)) {
                            airlineCodes.push(c);
                            airlineNameByCode[c] = s.airlineName || s.airline || c;
                        }
                    });
                    const multiAirline = airlineCodes.length > 1;

                    return {
                        ...firstOutbound,
                        supplier,
                        stops: outboundSegs.length - 1,
                        segments: outboundSegs,

                        returnSegments: returnSegs,
                        returnFlight: returnFlight,
                        isRoundTrip: returnSegs.length > 0,
                        returnStops: returnStops,
                        returnDuration: returnDuration,

                        // Multi-carrier display facts (see above).
                        airlineCodes: airlineCodes,
                        airlineNameByCode: airlineNameByCode,
                        multiAirline: multiAirline,

                        // Ticket protection for the self-transfer flag. A single priced
                        // supplier offer that carries all its own segments is one ticket
                        // = protected (through-bags, airline reprotects). Providers that
                        // expose a marriage group / split-ticket signal override this via
                        // f.protected; we default to true so we never cry "self-transfer"
                        // on a genuinely through-ticketed itinerary. (Airport-change still
                        // forces the self-transfer caution in the flag engine.)
                        isProtected: (typeof f.protected === 'boolean') ? f.protected
                                   : (typeof f.is_self_transfer === 'boolean' ? !f.is_self_transfer : true),

                        arrival_code: lastOutbound.arrival_code,
                        arrival_time: lastOutbound.arrival_time,
                        arrival_airport: lastOutbound.arrival_airport,
                        arrival_date: lastOutbound.arrival_date,

                        price: finalPrice
                    };
                }).filter(Boolean);
            },

            // ── Itinerary-intelligence engine (Phase 2) ──────────────────────
            // Pure, provider-agnostic. Given one leg's normalized segments +
            // config, returns passenger-facing flags (multi-carrier, operated-by,
            // airport/terminal change, tight/short/long/overnight/night layover,
            // self-transfer, transit-visa, baggage re-check, red-eye). Phases 3-5
            // render what this returns. Unit-tested (50 cases) against real +
            // synthetic data before embedding.
            deriveItineraryFlags(segments, opts) {
              opts = opts || {};
              const MCT = opts.mct || { DD: 45, DI: 75, ID: 105, II: 90 };          // researched defaults
              const SHORT = { dom: 30, intl: 60 };                                  // Google "short" floor
              const LONG  = { dom: 120, intl: 240 };                               // Google "long" floor
              const transitCountries = (opts.transitVisaCountries || []).map(c => c.toLowerCase());
              const segs = Array.isArray(segments) ? segments.filter(Boolean) : [];
              const out = { multiAirline: false, airlineCodes: [], segments: [], layovers: [], flags: [] };
              if (!segs.length) { return out; }

              const up = v => (v == null ? '' : String(v)).trim().toUpperCase();
              const code = s => up(s.img || s.airline_code || s.airline);
              const opCode = s => up(s.operating_code || '');          // only when provider distinguishes

              // ---- carriers ----
              const codes = [];
              segs.forEach(s => { const c = code(s); if (c && !codes.includes(c)) codes.push(c); });
              out.airlineCodes = codes;
              out.multiAirline = codes.length > 1;

              // ---- parse an instant from a segment endpoint ----
              // Prefer the ISO datetime (carries the real local wall time). Returns a Date-like
              // {ms, y, mo, d, hh, mi} in the airport's LOCAL wall-clock (we read the ISO's own
              // fields, NOT converting to the viewer's tz — overnight/red-eye are about local time).
              function parseLocal(iso) {
                if (!iso) return null;
                // ISO "2026-11-24T21:20:00" (no offset) → treat the written time as local wall time.
                const m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/);
                if (!m) return null;
                const y = +m[1], mo = +m[2], d = +m[3], hh = +m[4], mi = +m[5];
                // Use UTC math purely as a stable clock for differences (same offset both ends).
                const ms = Date.UTC(y, mo - 1, d, hh, mi);
                return { ms, y, mo, d, hh, mi };
              }
              function minutesBetween(aIso, bIso) {
                const a = parseLocal(aIso), b = parseLocal(bIso);
                if (!a || !b) return null;
                return Math.round((b.ms - a.ms) / 60000);
              }

              // ---- per-segment facts + operated-by ----
              segs.forEach(s => {
                const mk = code(s), op = opCode(s);
                out.segments.push({
                  departure_code: up(s.departure_code), arrival_code: up(s.arrival_code),
                  marketing_code: mk, operating_code: op,
                  operatedBy: (op && op !== mk) ? (s.operating_name || op) : '',   // '' = no codeshare note
                  aircraft: (s.aircraft || '').toString().trim(),
                  redEye: isRedEye(s),
                });
              });

              // ---- red-eye (single segment): local dep late night, arrives next local morning ----
              function isRedEye(s) {
                const dep = parseLocal(s.departure_iso), arr = parseLocal(s.arrival_iso);
                if (!dep || !arr) return false;
                const crossesMidnight = (arr.y !== dep.y || arr.mo !== dep.mo || arr.d !== dep.d);
                const depLate = dep.hh >= 21 || dep.hh <= 1;          // 21:00–01:00
                const arrEarly = arr.hh <= 8;                          // before ~08:00 local
                return crossesMidnight && depLate && arrEarly;
              }

              // ---- connection class DD/DI/ID/II from countries ----
              function connClass(prev, next) {
                const c1 = (prev.to_country || '').trim().toLowerCase();
                const c2 = (next.from_country || '').trim().toLowerCase();
                if (!c1 || !c2) return null;                           // unknown → no MCT classification
                const prevDom = c1 === (prev.from_country || '').trim().toLowerCase();
                const nextDom = c2 === (next.to_country || '').trim().toLowerCase();
                // Simplified, standard: the LEG into the connection + the LEG out.
                const inIntl = !prevDom, outIntl = !nextDom;
                if (!inIntl && !outIntl) return 'DD';
                if (!inIntl && outIntl) return 'DI';
                if (inIntl && !outIntl) return 'ID';
                return 'II';
              }

              // ---- layovers between consecutive segments ----
              for (let i = 0; i < segs.length - 1; i++) {
                const prev = segs[i], next = segs[i + 1];
                const atCode = up(prev.arrival_code);
                const nextDep = up(next.departure_code);
                const mins = minutesBetween(prev.arrival_iso, next.departure_iso);
                const airportChange = atCode && nextDep && atCode !== nextDep;
                const cls = connClass(prev, next);
                const tz = (prev.to_tz || '').trim();

                // overnight vs night-connection (both need the real local wall time).
                //  - overnight       = crosses the local date AND long enough to need a hotel (≥5h)
                //  - nightConnection = crosses the local date (or sits deep in the small hours) but
                //                      is SHORTER than the hotel threshold — a red-eye-style stop
                //                      the passenger should still know about, without us falsely
                //                      calling it an "overnight".
                const arr = parseLocal(prev.arrival_iso), dep = parseLocal(next.departure_iso);
                let overnight = false, nightConnection = false;
                if (arr && dep && mins != null) {
                  const crossesDate = (dep.y !== arr.y || dep.mo !== arr.mo || dep.d !== arr.d);
                  const touchesNight = (arr.hh >= 22 || arr.hh < 6) || (dep.hh >= 0 && dep.hh < 6);
                  if (crossesDate && mins >= 300) { overnight = true; }
                  else if ((crossesDate || touchesNight) && mins >= 60) { nightConnection = true; }
                }

                // terminal change (same airport, both terminals present, differ)
                const tFrom = (prev.terminal_to || '').trim();          // arrival terminal at the hub
                const tTo = (next.terminal_from || '').trim();          // departure terminal at the hub
                const terminalChange = !airportChange && tFrom && tTo && tFrom.toUpperCase() !== tTo.toUpperCase();

                // tight / short / long classification
                let timing = null;
                if (mins != null && cls) {
                  const isIntl = (cls !== 'DD');
                  const shortFloor = isIntl ? SHORT.intl : SHORT.dom;
                  const tightFloor = MCT[cls] || (isIntl ? 90 : 45);
                  const longFloor = isIntl ? LONG.intl : LONG.dom;
                  if (mins < shortFloor) timing = 'short';
                  else if (mins < tightFloor) timing = 'tight';
                  else if (mins > longFloor) timing = 'long';
                  else timing = 'ok';
                } else if (mins != null) {
                  // No country data: still flag very short/long on generic thresholds.
                  if (mins < 45) timing = 'short';
                  else if (mins > 240) timing = 'long';
                  else timing = 'ok';
                }

                out.layovers.push({
                  airport: atCode, city: (prev.to_city || '').trim(),
                  minutes: mins, durationText: mins != null ? fmtDur(mins) : '',
                  connClass: cls, timing, airportChange, nextDepartureAirport: nextDep,
                  terminalChange, terminalFrom: tFrom, terminalTo: tTo,
                  overnight, nightConnection, tz,
                  departsLocal: dep ? (String(dep.hh).padStart(2,'0') + ':' + String(dep.mi).padStart(2,'0')) : '',
                });
              }

              function fmtDur(min) {
                if (min == null || min < 0) return '';
                const h = Math.floor(min / 60), m = min % 60;
                return ((h > 0 ? h + 'h ' : '') + (m > 0 ? m + 'm' : (h > 0 ? '' : '0m'))).trim();
              }

              // ========================= build the flag list =========================
              const push = (type, severity, text, extra) => out.flags.push(Object.assign({ type, severity, text }, extra || {}));

              if (out.multiAirline) {
                push('multi_airline', 'info', 'Multiple airlines (' + codes.length + ')', { codes });
              }
              out.segments.forEach((s, i) => {
                if (s.operatedBy) push('operated_by', 'info', 'Operated by ' + s.operatedBy, { segmentIndex: i });
                if (s.redEye) push('red_eye', 'info', 'Red-eye flight', { segmentIndex: i });
              });

              out.layovers.forEach((L, i) => {
                const where = L.city || L.airport;
                if (L.airportChange) {
                  push('airport_change', 'warning',
                    'Airport change — you arrive at ' + L.airport + ' but depart from ' + L.nextDepartureAirport + '. Allow time to travel between airports.',
                    { layoverIndex: i });
                }
                if (L.terminalChange) {
                  push('terminal_change', 'warning',
                    'Terminal change at ' + L.airport + ' (' + L.terminalFrom + ' → ' + L.terminalTo + ').', { layoverIndex: i });
                }
                if (L.timing === 'short') {
                  push('short_connection', 'warning',
                    'Short connection — ' + L.durationText + ' in ' + where + '. A delay on your first flight could make you miss this one.',
                    { layoverIndex: i });
                } else if (L.timing === 'tight') {
                  push('tight_connection', 'warning',
                    'Tight connection — ' + L.durationText + ' in ' + where + '. Little buffer if your first flight is late.',
                    { layoverIndex: i });
                }
                if (L.overnight) {
                  push('overnight_layover', 'warning',
                    'Overnight layover — ' + L.durationText + ' in ' + where + ', crossing into the next day.', { layoverIndex: i });
                } else if (L.nightConnection) {
                  push('night_connection', 'info',
                    'Late-night connection — ' + L.durationText + ' in ' + where + (L.departsLocal ? ', departing around ' + L.departsLocal + ' local time.' : '.'),
                    { layoverIndex: i });
                } else if (L.timing === 'long') {
                  push('long_layover', 'info', 'Long layover — ' + L.durationText + ' in ' + where + '.', { layoverIndex: i });
                }
              });

              // self-transfer (ticket structure) — only when the provider tells us, OR an airport change forces it
              const anyAirportChange = out.layovers.some(L => L.airportChange);
              if (opts.protected === false || (anyAirportChange && opts.protected !== true)) {
                push('self_transfer', 'critical',
                  'Self-transfer — these flights are on separate tickets. You collect and re-check your bags, clear immigration and check in again yourself. If you misconnect, the airline won’t rebook you for free.');
              }

              // baggage re-check — self-transfer OR airport change OR an international connection
              const intlConnection = out.layovers.some(L => L.connClass && L.connClass !== 'DD');
              const selfT = out.flags.some(f => f.type === 'self_transfer');
              if (segs.length > 1 && (selfT || anyAirportChange || intlConnection)) {
                push('baggage_recheck', 'info', 'You may need to collect and re-check your bags at the connection.');
              }

              // transit visa — intermediate connecting countries on the priority list
              const seenTransit = {};
              for (let i = 0; i < out.layovers.length; i++) {
                const country = (segs[i].to_country || '').trim();
                if (!country) continue;
                const key = country.toLowerCase();
                if (seenTransit[key]) continue;
                if (transitCountries.includes(key)) {
                  seenTransit[key] = true;
                  push('transit_visa', 'critical',
                    'You connect through ' + country + ' (' + segs[i].arrival_code + '). Depending on your nationality and the visas you hold, you may need a transit visa to connect here — even without leaving the airport. Check ' + country + '’s official requirements or the IATA Travel Centre before booking.',
                    { country, airport: segs[i].arrival_code });
                }
              }

              return out;
            },

            // OPTIMIZED: Batch fetch airline names - ONE API CALL for all airlines
            async batchFetchAirlineNames(codes) {
                if (!codes || codes.length === 0) return Promise.resolve();

                // Filter out already cached codes
                const uncachedCodes = codes.filter(code => !this.airlineNamesCache[code]);

                if (uncachedCodes.length === 0) return Promise.resolve();

                // Add to pending queue
                uncachedCodes.forEach(code => this.pendingAirlineCodes.add(code));

                // If already fetching, wait for it to complete
                if (this.airlineNamesFetchInProgress) {
                    // Wait for current fetch to complete
                    return new Promise((resolve) => {
                        const checkInterval = setInterval(() => {
                            if (!this.airlineNamesFetchInProgress) {
                                clearInterval(checkInterval);
                                resolve();
                            }
                        }, 50);
                    });
                }

                this.airlineNamesFetchInProgress = true;

                try {
                    // Get all pending codes
                    const codesToFetch = Array.from(this.pendingAirlineCodes);
                    this.pendingAirlineCodes.clear();

                    // BATCH API CALL - fetch ALL airlines in ONE request
                    const form = new FormData();
                    codesToFetch.forEach(code => form.append('codes[]', code));

                    const res = await fetch('<?= root ?>flights-airlines', {
                        method: 'POST',
                        body: form
                    });

                    if (res.ok) {
                        const result = await res.json();

                        // Cache all results (result is object: { code: name, ... })
                        if (typeof result === 'object' && result !== null) {
                            Object.entries(result).forEach(([code, name]) => {
                                this.airlineNamesCache[code] = name || code;
                            });
                        }

                        // For codes not in result, cache as code itself
                        codesToFetch.forEach(code => {
                            if (!this.airlineNamesCache[code]) {
                                this.airlineNamesCache[code] = code;
                            }
                        });
                    } else {
                        // API failed, cache all codes as themselves
                        codesToFetch.forEach(code => {
                            this.airlineNamesCache[code] = code;
                        });
                    }

                } catch (error) {
                    console.error('Batch fetch failed:', error);
                    // Fallback: cache codes as themselves
                    const codesToFetch = Array.from(this.pendingAirlineCodes);
                    codesToFetch.forEach(code => {
                        this.airlineNamesCache[code] = code;
                    });
                } finally {
                    this.airlineNamesFetchInProgress = false;
                }

                return Promise.resolve();
            },

            // OPTIMIZED: Non-blocking merge - display flights immediately, enrich async
            async mergeResults(newFlights) {
                if (!newFlights || newFlights.length === 0) {
                    console.warn('â   ï¸   mergeResults called with no flights');
                    return;
                }
                const beforeCount = this.flights.length;
                const beforeDisplayCount = this.filteredFlights.length;
                // console.log(`ð     BEFORE MERGE - Pool: ${beforeCount} flights, Display: ${beforeDisplayCount} flights`);

                // STEP 1: Create a Map to store unique flights by their key
                // We'll use a composite key based on flight details to identify duplicates
                const uniqueFlightsMap = new Map();

                // Helper function to generate a unique key for a flight
                const getFlightKey = (flight) => {
                    // Key is based on airline, flight number, departure/arrival codes and times
                    // This ensures we treat flights with the same schedule as duplicates
                    return `${flight.airline}-${flight.flight_no}-${flight.departure_code}-${flight.arrival_code}-${flight.departure_time}-${flight.arrival_time}`;
                };

                // First, process all existing flights and add them to the map
                this.flights.forEach(flight => {
                    const key = getFlightKey(flight);
                    // If this key doesn't exist in the map, or if it exists but the new flight has lower price,
                    // then update the map with the current flight
                    if (!uniqueFlightsMap.has(key) || flight.price < uniqueFlightsMap.get(key).price) {
                        uniqueFlightsMap.set(key, flight);
                    }
                });

                // Now, process the new flights
                const uniqueCodes = new Set(); // To track unique airline codes for batch fetching

                newFlights.forEach(flight => {
                    // Prefer IATA carrier code (img / airline_code) so filters don't split "FB" vs "Bulgaria Air"
                    const airlineCode = (flight.img || flight.airline_code || flight.airline || '').toString().trim();
                    if (airlineCode) uniqueCodes.add(airlineCode);

                    const key = getFlightKey(flight);
                    // Check if we already have a flight with this key
                    if (!uniqueFlightsMap.has(key)) {
                        uniqueFlightsMap.set(key, flight);
                    } else {
                        const existingFlight = uniqueFlightsMap.get(key);
                        if (flight.price < existingFlight.price) {
                            uniqueFlightsMap.set(key, flight);
                        }
                    }
                });

                // Convert the Map back to an array
                const mergedFlights = Array.from(uniqueFlightsMap.values());

                // STEP 2: Update state with merged flights
                this.flights = mergedFlights;

                // STEP 3: Store current page before update
                const currentPageBeforeMerge = this.currentPage;

                // Update filters and display IMMEDIATELY (non-blocking)
                this.updatePriceRange();
                this.extractFilters();
                this.sortAndFilterResults(true); // Pass flag to keep current page

                // STEP 4: Restore page position if still valid
                const maxPage = Math.ceil(this.filteredFlights.length / this.itemsPerPage) || 1;
                if (currentPageBeforeMerge <= maxPage) {
                    this.currentPage = currentPageBeforeMerge;
                }

                // STEP 5: Fetch airline names in background and enrich existing flights
                this.batchFetchAirlineNames([...uniqueCodes]).then(() => {
                    // After fetch completes, update flights with airline names keyed by carrier code
                    this.flights.forEach(f => {
                        const code = (f.img || f.airline_code || '').toString().trim();
                        if (code && this.airlineNamesCache[code]) {
                            f.airlineName = this.airlineNamesCache[code];
                        } else if (this.airlineNamesCache[f.airline]) {
                            f.airlineName = this.airlineNamesCache[f.airline];
                        } else if (!f.airlineName && f.airline) {
                            f.airlineName = f.airline;
                        }
                    });
                    // Rebuild the airline filter list now that names are resolved, so it
                    // shows the correct carrier (e.g. "United Nigeria Airlines") instead of
                    // the supplier's raw/stale name (e.g. "Transaero") captured pre-resolve.
                    this.extractFilters();
                    // Trigger reactive update but keep current page
                    const pageBeforeUpdate = this.currentPage;
                    this.sortAndFilterResults(true);
                    const maxPageAfterUpdate = Math.ceil(this.filteredFlights.length / this.itemsPerPage) || 1;
                    if (pageBeforeUpdate <= maxPageAfterUpdate) {
                        this.currentPage = pageBeforeUpdate;
                    }
                });

                // console.log(`â    AFTER MERGE - Pool: ${this.flights.length}, Display: ${this.filteredFlights.length} (sorted by ${this.sortBy})`);
                // console.log(`ð   ° Price range: ${this.priceRange.min} - ${this.priceRange.max}`);
                // console.log(`ð   ·ï¸   Suppliers in pool:`, [...new Set(this.flights.map(f => f.supplier))]);
            },

            updatePriceRange() {
                if (!this.flights.length) return;

                const prices = this.flights.map(f => f.price).filter(p => p > 0);
                if (!prices.length) return;

                const newMin = Math.floor(Math.min(...prices));
                const newMax = Math.ceil(Math.max(...prices));

                const rangeChanged = (this.priceRange.min !== newMin || this.priceRange.max !== newMax);

                // Expand range dynamically as new data arrives
                if (this.priceRange.min === 0 || newMin < this.priceRange.min) {
                    this.priceRange.min = newMin;
                    this.filters.priceRange[0] = newMin;
                }
                if (newMax > this.priceRange.max) {
                    this.priceRange.max = newMax;
                    this.filters.priceRange[1] = newMax;
                }

                // Initialize or update slider when range changes
                if (rangeChanged) {
                    this.initPriceSlider();
                }
            },

            initPriceSlider() {
                setTimeout(() => {
                    const slider = document.getElementById('priceSlider');
                    if (!slider || this.priceRange.min === undefined || this.priceRange.max === undefined) {
                        return;
                    }

                    // Check if noUiSlider is loaded
                    if (typeof noUiSlider === 'undefined') {
                        console.warn('⚠️ noUiSlider not loaded yet, retrying...');
                        setTimeout(() => this.initPriceSlider(), 500);
                        return;
                    }

                    // Destroy existing slider if present
                    if (slider.noUiSlider) {
                        slider.noUiSlider.destroy();
                    }

                    // Create new slider
                    noUiSlider.create(slider, {
                        start: [this.filters.priceRange[0], this.filters.priceRange[1]],
                        connect: true,
                        range: {
                            min: this.priceRange.min,
                            max: this.priceRange.max
                        },
                        format: {
                            to: (value) => Math.round(value),
                            from: (value) => Number(value)
                        },
                        step: 1
                    });

                    // Update filters when slider changes
                    slider.noUiSlider.on('update', (values) => {
                        this.filters.priceRange[0] = parseInt(values[0]);
                        this.filters.priceRange[1] = parseInt(values[1]);
                        this.sortAndFilterResults();
                    });

                    // console.log('🎚️ PRICE SLIDER INITIALIZED:', this.priceRange.min, '-', this.priceRange.max);
                }, 300);
            },

            extractFilters() {
                // Deduplicate airline filter labels (avoid "FB" + "Bulgaria Air" for same carrier when names resolve)
                const airlineLabels = this.flights.map(f => f.airlineName || f.airline).filter(Boolean);
                const seen = new Map();
                airlineLabels.forEach(label => {
                    const key = String(label).trim().toLowerCase();
                    if (!seen.has(key)) seen.set(key, String(label).trim());
                });
                this.availableAirlines = [...seen.values()].sort((a, b) => a.localeCompare(b));
                this.availableSuppliers = [...new Set(this.flights.map(f => f.supplier).filter(Boolean))].sort();
            },

            sortAndFilterResults(keepCurrentPage = false) {
                let result = this.flights.filter(f => {
                    if (this.filters.stops.length && !this.filters.stops.some(s =>
                        s === 2 ? f.stops >= 2 : f.stops === s
                    )) return false;

                    if (f.isRoundTrip && this.filters.returnStops.length &&
                        !this.filters.returnStops.some(s =>
                            s === 2 ? f.returnStops >= 2 : f.returnStops === s
                        )) return false;

                    if (f.price < this.filters.priceRange[0] || f.price > this.filters.priceRange[1]) {
                        return false;
                    }

                    if (this.filters.timeSlots.length) {
                        const hour = this.getHour(f.departure_time);
                        if (!this.filters.timeSlots.some(id => {
                            const slot = this.timeSlots.find(s => s.id === id);
                            return hour >= slot.start && hour < slot.end;
                        })) return false;
                    }

                    if (f.isRoundTrip && this.filters.returnTimeSlots.length && f.returnFlight) {
                        const returnHour = this.getHour(f.returnFlight.departure_time);
                        if (!this.filters.returnTimeSlots.some(id => {
                            const slot = this.timeSlots.find(s => s.id === id);
                            return returnHour >= slot.start && returnHour < slot.end;
                        })) return false;
                    }

                    if (this.filters.airlines.length && !this.filters.airlines.includes(f.airlineName || f.airline)) {
                        return false;
                    }

                    if (this.filters.suppliers.length && !this.filters.suppliers.includes(f.supplier)) {
                        return false;
                    }

                    if (this.filters.flightNumber && this.filters.flightNumber.trim() !== '') {
                        const searchTerm = this.filters.flightNumber.trim().toUpperCase();
                        if (!f.flight_no.toUpperCase().includes(searchTerm)) {
                            return false;
                        }
                    }

                    return true;
                });

                result.sort((a, b) => {
                    switch (this.sortBy) {
                        case 'price_high':
                            return b.price - a.price;
                        case 'duration':
                            // durationToMinutes handles BOTH "1h 20m" (what some
                            // suppliers send) and "H:MM"; getDurationMinutes only did
                            // split(':') so "1h 20m" collapsed to the hour and dropped
                            // the minutes — fastest-sort was wrong. Use the robust one.
                            return this.durationToMinutes(a.duration_time) - this.durationToMinutes(b.duration_time);
                        case 'departure':
                            // Minute-accurate so 08:05 sorts before 08:55 (getHour is
                            // hour-only — correct for filter buckets, wrong for sort).
                            return this.getMinutesOfDay(a.departure_time) - this.getMinutesOfDay(b.departure_time);
                        case 'price_low':
                        default:
                            return a.price - b.price;
                    }
                });

                this.filteredFlights = result;

                // Only reset to page 1 if NOT keeping current page (i.e., user changed filters/sort)
                if (!keepCurrentPage) {
                    this.currentPage = 1;
                } else {
                    // Ensure current page is within valid range when keeping page
                    const maxPage = Math.ceil(result.length / this.itemsPerPage) || 1;
                    if (this.currentPage > maxPage) {
                        this.currentPage = maxPage;
                    }
                }
            },

            // Pagination computed properties (as properties, not getters)
            totalPages() {
                if (!this.filteredFlights || this.filteredFlights.length === 0) {
                    return 1;
                }
                const total = Math.ceil(this.filteredFlights.length / this.itemsPerPage);
                return Math.max(1, total);
            },

            startIndex() {
                const validPage = Math.min(this.currentPage, this.totalPages());
                return (validPage - 1) * this.itemsPerPage;
            },

            endIndex() {
                return Math.min(this.startIndex() + this.itemsPerPage, this.filteredFlights.length);
            },

            paginatedFlights() {
                return this.filteredFlights.slice(this.startIndex(), this.endIndex());
            },

            visiblePages() {
                const total = this.totalPages();
                const current = this.currentPage;
                const pages = [];

                // Ensure current page is valid
                if (current > total) {
                    this.currentPage = total;
                    return [total];
                }

                if (total <= 7) {
                    // Show all pages if 7 or fewer
                    for (let i = 1; i <= total; i++) {
                        pages.push(i);
                    }
                    return pages;
                }

                // More than 7 pages - use smart pagination
                const delta = 2; // Number of pages to show on each side of current
                const range = [];
                const rangeWithDots = [];
                let l;

                // Create range array [left boundary ... middle ... right boundary]
                for (let i = 1; i <= total; i++) {
                    if (i === 1 || i === total || (i >= current - delta && i <= current + delta)) {
                        range.push(i);
                    }
                }

                // Add dots where there are gaps
                for (let i of range) {
                    if (l) {
                        if (i - l === 2) {
                            rangeWithDots.push(l + 1);
                        } else if (i - l !== 1) {
                            rangeWithDots.push('...');
                        }
                    }
                    rangeWithDots.push(i);
                    l = i;
                }

                return rangeWithDots;
            },

            // Pagination methods
            goToPage(page) {
                if (page !== '...' && page >= 1 && page <= this.totalPages()) {
                    this.currentPage = page;
                    // Scroll to top of results
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                }
            },

            nextPage() {
                if (this.currentPage < this.totalPages()) {
                    this.currentPage++;
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                }
            },

            previousPage() {
                if (this.currentPage > 1) {
                    this.currentPage--;
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                }
            },

            resetToFirstPage() {
                this.currentPage = 1;
            },

            applyFilters() {
                this.sortAndFilterResults();
            },

            // --- PER-AIRLINE × STOPS PRICE MATRIX ----------------------------------
            // Google-Flights / Kayak-style grid pinned above the results: one row per
            // airline, columns = Direct / 1 stop / 2+ stops, each cell the cheapest
            // fare for that airline+stop-count. Built from the full result pool
            // (this.flights), so it reflects everything found, not the current filter.
            // Cheapest / Fastest / Earliest tiles for the summary strip. Computed from
            // the CURRENTLY FILTERED results so it tracks whatever the customer filtered
            // to. Uses the same durationToMinutes/getHour helpers the sort now uses.
            // Robust duration -> minutes. Real data is "1h 20m"; some paths use "H:MM".
            durationToMinutes(s) {
                if (!s) return 0;
                const str = String(s);
                const hm = str.match(/(\d+)\s*h(?:\D+(\d+)\s*m)?/i);   // "1h 20m" / "1h"
                if (hm) return parseInt(hm[1]) * 60 + (hm[2] ? parseInt(hm[2]) : 0);
                const c = str.match(/^(\d+):(\d+)/);                   // "1:20"
                if (c) return parseInt(c[1]) * 60 + parseInt(c[2]);
                return 0;
            },
            fareSummary() {
                const pool = (this.filteredFlights || []).filter(f => f && typeof f.price === 'number' && f.price > 0);
                if (pool.length === 0) return [];
                let cheapest = pool[0], fastest = pool[0], earliest = pool[0];
                let fastestMin = this.durationToMinutes(fastest.duration_time);
                let earliestMin = this.getMinutesOfDay(earliest.departure_time);
                for (const f of pool) {
                    if (f.price < cheapest.price) cheapest = f;
                    const d = this.durationToMinutes(f.duration_time);
                    if (d > 0 && (fastestMin <= 0 || d < fastestMin)) { fastest = f; fastestMin = d; }
                    // Minute-accurate, and include 00:xx (midnight) — the old `h > 0`
                    // guard dropped midnight departures from the "earliest" pick.
                    const mod = this.getMinutesOfDay(f.departure_time);
                    if (mod < earliestMin) { earliest = f; earliestMin = mod; }
                }
                const nm = f => (f.airlineName || f.airline || '');
                const dur = f => f.duration_time || (fastestMin > 0 ? Math.floor(fastestMin/60)+'h '+(fastestMin%60)+'m' : '');
                // Each tile is a real sort control: `sort` is the sortBy value it sets,
                // `best` is true when that sort is the ACTIVE one (so the active tile
                // highlights and stays in sync with the sort dropdown).
                return [
                    { key: 'cheapest', sort: 'price_low', best: this.sortBy === 'price_low', label: 'Cheapest', value: this.money(cheapest.price, cheapest.currency), sub: nm(cheapest) + (cheapest.stops === 0 ? ' · Direct' : '') },
                    { key: 'fastest',  sort: 'duration',  best: this.sortBy === 'duration',  label: 'Fastest',  value: dur(fastest), sub: nm(fastest) + (fastest.stops === 0 ? ' · Direct' : '') },
                    { key: 'earliest', sort: 'departure', best: this.sortBy === 'departure', label: 'Earliest', value: (earliest.departure_time || '').toUpperCase(), sub: nm(earliest) + ' · ' + (earliest.departure_code || '') },
                ];
            },

            // Clicking a summary tile sorts by it (Cheapest/Fastest/Earliest) and keeps
            // the sort dropdown in sync. Mouse + keyboard (the tiles are real buttons).
            setSort(sortValue) {
                if (!sortValue || this.sortBy === sortValue) return;
                this.sortBy = sortValue;
                this.sortAndFilterResults();
            },

            priceMatrix() {
                const pool = this.flights.filter(f => f && !f.isMultiCity && typeof f.price === 'number' && f.price > 0);
                if (pool.length < 2) return { airlines: [], hasMatrix: false };
                const byAirline = {};
                for (const f of pool) {
                    const code = (f.img || f.airline || '').toString().trim();
                    const name = (f.airlineName || this.airlineNamesCache?.[f.airline] || f.airline || code || 'Airline').toString();
                    const key = code || name;
                    if (!key) continue;
                    const bucket = f.stops <= 0 ? 'direct' : (f.stops === 1 ? 'one' : 'two');
                    if (!byAirline[key]) byAirline[key] = { code, name, direct: null, one: null, two: null, min: Infinity };
                    const row = byAirline[key];
                    if (row[bucket] === null || f.price < row[bucket]) row[bucket] = f.price;
                    if (f.price < row.min) row.min = f.price;
                }
                // sort airlines by their cheapest overall fare, cap to a sensible number
                const airlines = Object.values(byAirline).sort((a, b) => a.min - b.min).slice(0, 12);
                return { airlines, hasMatrix: airlines.length >= 2 };
            },
            matrixCurrency() {
                const f = this.flights.find(x => x && x.currency);
                return f ? f.currency : (this.searchParams.currency || '');
            },
            matrixPriceLabel(v) {
                if (v === null || v === undefined) return '—';
                return this.matrixCurrency() + ' ' + Math.round(v).toLocaleString();
            },
            // Click a matrix cell → filter results to that airline + stop bucket and
            // scroll to the list. Reuses the normal filter path (so it persists too).
            pickMatrixCell(airlineRow, bucket) {
                const stopVal = bucket === 'direct' ? 0 : (bucket === 'one' ? 1 : 2);
                // airlines filter matches on airlineName || airline (see sortAndFilterResults)
                this.filters.airlines = [airlineRow.name || airlineRow.code];
                this.filters.stops = [stopVal];
                this.sortAndFilterResults();
                this.$nextTick(() => {
                    document.getElementById('flResultsTop')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            },
            matrixCellActive(airlineRow, bucket) {
                const stopVal = bucket === 'direct' ? 0 : (bucket === 'one' ? 1 : 2);
                return this.filters.airlines.includes(airlineRow.name || airlineRow.code) && this.filters.stops.includes(stopVal);
            },

            // --- FLEXIBLE DATES (± day shortcuts) ---------------------------------
            // No supplier returns a price calendar, so we DON'T show prices per day
            // (that would need a search per date / fake numbers). Instead we offer a
            // one-tap strip of nearby departure dates that RE-RUN the real search.
            _parseDMY(s) {
                // searchParams.departure_date is DD-MM-YYYY
                const m = (s || '').match(/^(\d{1,2})-(\d{1,2})-(\d{4})$/);
                if (!m) return null;
                return new Date(+m[3], +m[2] - 1, +m[1]);
            },
            _toDMY(d) {
                const p = n => String(n).padStart(2, '0');
                return `${p(d.getDate())}-${p(d.getMonth() + 1)}-${d.getFullYear()}`;
            },
            _dayStart(d) { const x = new Date(d); x.setHours(0, 0, 0, 0); return x; },
            // The strip: current departure ±3 days, each with its offset + validity.
            flexDates() {
                const base = this._parseDMY(this.searchParams.departure_date);
                if (!base || this.searchParams.type === 'multicity') return [];
                const today = this._dayStart(new Date());
                const ret = this.searchParams.return_date ? this._parseDMY(this.searchParams.return_date) : null;
                const out = [];
                for (let off = -3; off <= 3; off++) {
                    const d = new Date(base); d.setDate(d.getDate() + off);
                    const ds = this._dayStart(d);
                    // a departure can't be in the past, nor on/after the return date
                    const valid = ds >= today && (!ret || ds < this._dayStart(ret));
                    out.push({
                        off,
                        isCurrent: off === 0,
                        valid,
                        dmy: this._toDMY(d),
                        dow: d.toLocaleDateString(undefined, { weekday: 'short' }),
                        day: d.getDate(),
                        mon: d.toLocaleDateString(undefined, { month: 'short' }),
                    });
                }
                return out;
            },
            goToFlexDate(dmy) {
                if (!dmy || dmy === this.searchParams.departure_date) return;
                const sp = this.searchParams;
                // The URL parser stores a round trip as type 'return' (see parse below),
                // but the flights route only accepts oneway|roundtrip|multicity — so we
                // must map it back to 'roundtrip' for the URL, and a round trip is any
                // non-oneway/non-multicity search WITH a return date. Emitting the raw
                // 'return' produced a 404 (regex mismatch) and dropped the return date.
                const isRound = sp.type !== 'oneway' && sp.type !== 'multicity' && !!sp.return_date;
                const urlType = isRound ? 'roundtrip' : 'oneway';
                const base = `<?= root ?>flights/${sp.origin}/${sp.destination}/${urlType}/${sp.class}/`;
                const pax = `${sp.adults || 1}/${sp.childrens || 0}/${sp.infants || 0}`;
                const url = isRound
                    ? `${base}${dmy}/${sp.return_date}/${pax}`
                    : `${base}${dmy}/${pax}`;
                window.location.href = url;
            },

            getHour(timeStr) {
                const m = timeStr.match(/(\d+):(\d+)\s*(am|pm)/i);
                if (!m) return 0;
                let h = parseInt(m[1]);
                const p = m[3].toLowerCase();
                if (p === 'pm' && h !== 12) h += 12;
                if (p === 'am' && h === 12) h = 0;
                return h;
            },

            // Minutes-of-day (0..1439) from "08:20 am". getHour() above is hour-only on
            // purpose (it feeds the morning/afternoon/evening time-slot FILTER buckets),
            // but the "Earliest" SORT must be minute-accurate or 08:05 and 08:55 tie.
            getMinutesOfDay(timeStr) {
                const m = (timeStr || '').match(/(\d+):(\d+)\s*(am|pm)/i);
                if (!m) return 0;
                let h = parseInt(m[1]);
                const min = parseInt(m[2] || 0);
                const p = m[3].toLowerCase();
                if (p === 'pm' && h !== 12) h += 12;
                if (p === 'am' && h === 12) h = 0;
                return h * 60 + min;
            },

            // refundable arrives as a STRING from the supplier ("Refundable" /
            // "Non-Refundable" / "" ), set in the supplier search layer.
            // A bare `f.refundable ? …` is ALWAYS truthy for a non-empty string, so a
            // Non-Refundable fare was being shown as Refundable. Returns true/false, or
            // null when unknown (empty/unrecognised) so the UI can say "Check fare rules"
            // instead of falsely asserting either way.
            isRefundable(v) {
                if (v === true) return true;
                if (v === false) return false;
                if (typeof v !== 'string') return null;
                const s = v.trim().toLowerCase();
                if (s === '') return null;
                if (s.startsWith('non') || s.includes('not refund')) return false;
                if (s.includes('refund')) return true;
                return null;
            },

            // Layover between two consecutive segments, computed from the REAL
            // arrival/departure times (the supplier sends no layover field). Returns ''
            // when it can't be computed, so nothing fake is shown. Only used for
            // connecting itineraries (segments >= 2); NG domestic is direct today.
            layoverLabel(prevSeg, nextSeg) {
                if (!prevSeg || !nextSeg || !prevSeg.arrival_time || !nextSeg.departure_time) return '';
                const arr = this.getMinutesOfDay(prevSeg.arrival_time);
                const dep = this.getMinutesOfDay(nextSeg.departure_time);
                let diff = dep - arr;
                if (diff < 0) diff += 24 * 60; // crosses midnight
                if (diff <= 0 || diff > 24 * 60) return '';
                const h = Math.floor(diff / 60), m = diff % 60;
                const dur = ((h > 0 ? h + 'h ' : '') + (m > 0 ? m + 'm' : (h > 0 ? '' : '0m'))).trim();
                return dur + (nextSeg.departure_code ? ' in ' + nextSeg.departure_code : '');
            },

            getDurationMinutes(duration) {
                const parts = duration.split(':');
                return parseInt(parts[0]) * 60 + parseInt(parts[1] || 0);
            },

            toggleStop(stop) { this.toggleFilter('stops', stop); },
            toggleReturnStop(stop) { this.toggleFilter('returnStops', stop); },
            // One-click "Direct only": a view over the stops filter so it stays in
            // sync with the sidebar. On = only non-stop (filters.stops [0]); turning it
            // off clears the stops filter (shows all). Any manual stops selection that
            // isn't exactly [0] reads as "not direct only".
            get directOnly() {
                return this.filters.stops.length === 1 && this.filters.stops[0] === 0;
            },
            set directOnly(v) {
                this.filters.stops = v ? [0] : [];
                this.sortAndFilterResults();
            },
            toggleTimeSlot(id) { this.toggleFilter('timeSlots', id); },
            toggleReturnTimeSlot(id) { this.toggleFilter('returnTimeSlots', id); },
            toggleAirline(airline) { this.toggleFilter('airlines', airline); },
            toggleSupplier(supplier) { this.toggleFilter('suppliers', supplier); },

            toggleFilter(type, value) {
                const idx = this.filters[type].indexOf(value);
                idx > -1 ? this.filters[type].splice(idx, 1) : this.filters[type].push(value);
                this.sortAndFilterResults();
            },

            resetFilters() {
                this.filters = {
                    stops: [],
                    returnStops: [],
                    priceRange: [this.priceRange.min, this.priceRange.max],
                    timeSlots: [],
                    returnTimeSlots: [],
                    airlines: [],
                    suppliers: []
                ,
                    flightNumber: ''
                };
                this.sortBy = 'price_low';

                const slider = document.getElementById('priceSlider');
                if (slider?.noUiSlider) {
                    slider.noUiSlider.set([this.priceRange.min, this.priceRange.max]);
                }

                this.sortAndFilterResults();
            },

            getReturnStopCount(stop) {
                return this.flights.filter(f => f.isRoundTrip && (stop === 2 ? f.returnStops >= 2 : f.returnStops === stop)).length;
            },
            toggleReturnStop(stop) { this.toggleFilter('returnStops', stop); },
            toggleReturnTimeSlot(id) { this.toggleFilter('returnTimeSlots', id); },


            getStopCount(stop) { return this.flights.filter(f => stop === 2 ? f.stops >= 2 : f.stops === stop).length; },
            getReturnStopCount(stop) { return this.flights.filter(f => f.isRoundTrip && (stop === 2 ? f.returnStops >= 2 : f.returnStops === stop)).length; },
            getAirlineCount(airline) { return this.flights.filter(f => (f.airlineName || f.airline) === airline).length; },
            getSupplierCount(supplier) { return this.filteredFlights.filter(f => f.supplier === supplier).length; },
            // Supplier values are opaque TOKENS now. For the ADMIN-only supplier filter,
            // map a token back to the real name via the server-injected admin label map
            // (empty for customers, so a customer could never resolve a token even if
            // they reached this code). Falls back to the token itself.
            supplierLabel(supplierToken) { return (this.supplierLabels && this.supplierLabels[supplierToken]) || supplierToken; },

            // ============================================
            // BOOK NOW - Save to logs_bookings and redirect to checkout
            // ============================================
            async bookNow(flight, index) {

                // HARD BLOCK on an expired fare hold. The countdown banner already
                // tells the user to search again; this stops a stale fare from ever
                // entering the booking flow (the fare would be re-priced/rejected at
                // pay-time anyway, but we cut it off here so they re-search up front —
                // owner decision: "force user to search again"). See
                // FARE-TIMER-OVERHAUL-SPEC.md.
                if (this.fareTimerEnabled && this.fareTimerExpired) {
                    try { document.getElementById('fare-timer-expired-banner')?.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) {}
                    alert('This fare hold has expired. Please search again for current prices.');
                    return;
                }

                if (flight.curl_enabled && flight.curl_enabled === 1 && flight.redirect_url) {

                    // Open blank tab NOW while still in the click handler (avoids popup blocker)
                    const win = window.open('', '_blank');

                    const form = new FormData();
                    form.append('redirect_link', flight.redirect_url);

                    try {
                        const res = await fetch(`<?= root ?>modules/flights/travelpayouts/handle-click`, {
                            method: 'POST',
                            body: form
                        });

                        const data = await res.json();

                        if (data.status && data.url) {
                            win.location.href = data.url;   // navigate the already-open tab
                        } else {
                            win.location.href = flight.redirect_link;  // fallback
                        }

                    } catch (e) {
                        // Fetch or JSON parse failed — still navigate the open tab
                        win.location.href = flight.redirect_link;
                    }
                    console.log('Book Now clicked for Travelpayouts flight:', flight);

                    return;
                }

                // If redirect_url exists and is not empty, open in new tab
                if (flight.redirect_url && flight.redirect_url.trim() !== '') {
                    window.open(flight.redirect_url, '_blank');
                    return;
                }

                if (this.bookingFlightIndex !== null) return;

                this.bookingFlightIndex = index;

                try {
                    // Get display currency from flight object
                    const displayCurrency = flight.currency || 'USD';
                    const baseCurrency = this.baseCurrency || 'USD';
                    const conversionFactor = this.conversionFactor || 1;

                    // Create a copy of flight data to modify
                    const flightDataCopy = JSON.parse(JSON.stringify(flight));

                    // Convert all monetary fields to Base Currency
                    // List of price fields that need conversion
                    const priceFields = [
                        'price',
                        'actual_price',
                        'adult_price',
                        'child_price',
                        'infant_price',
                        'actual_adult_price',
                        'actual_child_price',
                        'actual_infant_price'
                    ];

                    // Convert each price field to base currency
                    priceFields.forEach(key => {
                        if (flightDataCopy[key] !== undefined && flightDataCopy[key] !== null) {
                            const displayValue = parseFloat(flightDataCopy[key]);
                            if (!isNaN(displayValue)) {
                                flightDataCopy[key] = (displayValue * conversionFactor).toFixed(2);
                            }
                        }
                    });

                    // Also convert nested price fields in segments if they exist
                    if (flightDataCopy.segments && Array.isArray(flightDataCopy.segments)) {
                        flightDataCopy.segments.forEach(segment => {
                            if (Array.isArray(segment)) {
                                segment.forEach(subseg => {
                                    priceFields.forEach(key => {
                                        if (subseg[key] !== undefined && subseg[key] !== null) {
                                            const displayValue = parseFloat(subseg[key]);
                                            if (!isNaN(displayValue)) {
                                                subseg[key] = (displayValue * conversionFactor).toFixed(2);
                                            }
                                        }
                                    });
                                });
                            } else {
                                priceFields.forEach(key => {
                                    if (segment[key] !== undefined && segment[key] !== null) {
                                        const displayValue = parseFloat(segment[key]);
                                        if (!isNaN(displayValue)) {
                                            segment[key] = (displayValue * conversionFactor).toFixed(2);
                                        }
                                    }
                                });
                            }
                        });
                    }

                    // Update currency to base currency
                    flightDataCopy.currency = baseCurrency;

                    // Keep display currency info for reference
                    flightDataCopy.display_currency = displayCurrency;

                    // Prepare booking data
                    const bookingData = {
                        flight_data: flightDataCopy, // Now contains base currency and converted prices
                        search_params: this.searchParams,
                        type: 'flight',
                        created_at: new Date().toISOString()
                    };

                    // Save booking draft to database
                    const response = await fetch('<?= root ?>api/flight/booking/save-draft', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                        },
                        body: JSON.stringify(bookingData)
                    });

                    const data = await response.json();

                    if (data.success && data.hash) {
                        // Redirect to module-specific booking page
                        window.location.href = `<?= root ?>flights/booking/${data.hash}`;
                    } else {
                        this.bookingFlightIndex = null;
                        this.showBookingError(data.message);
                    }
                } catch (error) {
                    this.bookingFlightIndex = null;
                    console.error('Error:', error);
                    this.showBookingError();
                }
            },

            // ============================================
            // SHOW BOOKING ERROR - Use site vt toast
            // ============================================
            showBookingError(message) {
                const unavailableMsg = '<?= addslashes(T::flight_unavailable_book_another ?? "This flight is unavailable at the moment, please book another.") ?>';
                const raw = (message || '').toString().trim();
                const isTechnical = !raw || /invalid booking data|missing required|invalid flight data|failed to (create|save) booking|an error occurred/i.test(raw);
                const text = isTechnical ? unavailableMsg : raw;
                if (typeof vt !== 'undefined' && typeof vt.error === 'function') {
                    vt.error(text);
                } else {
                    console.error(text);
                }
            },

            // ============================================
            // SHOW SUCCESS TOAST - Visual feedback for cart actions
            // ============================================
            showSuccessToast(message) {
                // Create toast element
                const toast = document.createElement('div');
                toast.className = 'fixed top-20 right-4 bg-green-600 text-white px-6 py-3 rounded-lg shadow-lg z-[9999] flex items-center gap-2 animate-slide-in';
                toast.innerHTML = `
                    <span class="material-symbols-outlined">check_circle</span>
                    <span>${message}</span>
                `;

                document.body.appendChild(toast);

                // Remove after 3 seconds
                setTimeout(() => {
                    toast.style.opacity = '0';
                    toast.style.transform = 'translateX(400px)';
                    toast.style.transition = 'all 0.3s ease';
                    setTimeout(() => toast.remove(), 300);
                }, 3000);
            },

            // ============================================
            // BOOK FLIGHT (DIRECT CHECKOUT) - For immediate booking without cart
            // ============================================
            async bookFlight(flight, index) {
                if (this.bookingFlightIndex !== null) return;

                this.bookingFlightIndex = index;

                try {
                    // Prepare booking data
                    const bookingData = {
                        flight_data: flight,
                        search_params: this.searchParams,
                        type: 'flight',
                        created_at: new Date().toISOString()
                    };

                    // Save booking draft to database
                    const response = await fetch('<?= root ?>api/flight/booking/save-draft', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                        },
                        body: JSON.stringify(bookingData)
                    });

                    const data = await response.json();

                    if (data.success) {
                        // Redirect to booking page with hash
                        window.location.href = `<?= root ?>flights/booking/${data.hash}`;
                    } else {
                        this.bookingFlightIndex = null;
                        this.showBookingError(data.message);
                    }
                } catch (error) {
                    this.bookingFlightIndex = null;
                    console.error('Error:', error);
                    this.showBookingError();
                }
            },

            renderMulticityFlightCard(f, idx) {
                // Slices list HTML for desktop
                const desktopSlicesHtml = f.segments.map((slice, sIdx) => {
                    const firstSeg = slice[0];
                    const lastSeg = slice[slice.length - 1];
                    const stops = slice.length - 1;
                    const stopText = stops === 0 ? '<?= T::direct ?>' : `${stops} <?= T::stop ?>${stops > 1 ? 's' : ''}`;
                    const duration = firstSeg.total_duration || firstSeg.duration_time;

                    return `
                        <div class="flex items-center justify-between gap-4 py-3 ${sIdx > 0 ? 'border-t border-gray-100 dark:border-gray-700/50' : ''}">
                            <!-- Airline Logo & Info -->
                            <div class="flex items-center gap-3 w-1/4 min-w-[150px]">
                                <div class="w-12 h-12 bg-white dark:bg-gray-700 rounded-lg flex items-center justify-center border border-gray-200 dark:border-gray-600 p-1 flex-shrink-0">
                                    <img src="${this.airlineLogoSrc(firstSeg.img)}" alt="${firstSeg.airline}" class="w-full h-full object-contain" onerror="this.style.display='none'" />
                                </div>
                                <div class="text-start">
                                    <p class="font-semibold text-xs text-gray-900 dark:text-gray-100 leading-tight">${firstSeg.airlineName || firstSeg.airline}</p>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">${firstSeg.flight_no}</p>
                                </div>
                            </div>

                            <!-- Route Slices -->
                            <div class="flex-1 flex items-center justify-between gap-4">
                                <!-- Departure -->
                                <div class="text-center w-1/3">
                                    <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">${firstSeg.departure_time}</p>
                                    <p class="text-xs font-bold text-gray-700 dark:text-gray-300 mt-1">${firstSeg.departure_code}</p>
                                    <p class="text-[10px] text-gray-500 dark:text-gray-400 mt-0.5">${firstSeg.departure_date}</p>
                                </div>

                                <!-- Progress Line -->
                                <div class="flex-1 flex flex-col items-center max-w-[150px]">
                                    <p class="text-[10px] text-gray-500 dark:text-gray-400 mb-1">${duration}</p>
                                    <div class="w-full relative flex items-center">
                                        <span class="material-symbols-outlined text-gray-400 flex-shrink-0" style="font-size: 14px;">flight_takeoff</span>
                                        ${stops === 0
                                            ? '<div class="flex-1 h-[1px] bg-gray-300 dark:bg-gray-600 mx-1"></div>'
                                            : `
                                                <div class="flex-1 h-[1px] bg-gray-300 dark:bg-gray-600 mx-1"></div>
                                                <div class="absolute left-1/2 -translate-x-1/2 w-4 h-4 bg-blue-500 rounded-full flex items-center justify-center">
                                                    <span class="material-symbols-outlined text-white" style="font-size: 10px;">flight</span>
                                                </div>
                                                <div class="flex-1 h-[1px] bg-gray-300 dark:bg-gray-600 mx-1"></div>
                                            `
                                        }
                                        <span class="material-symbols-outlined text-gray-400 flex-shrink-0" style="font-size: 14px;">flight_land</span>
                                    </div>
                                    <p class="text-[10px] ${stops === 0 ? 'text-green-600' : 'text-orange-600'} font-medium mt-1">${stopText}</p>
                                </div>

                                <!-- Arrival -->
                                <div class="text-center w-1/3">
                                    <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">${lastSeg.arrival_time}</p>
                                    <p class="text-xs font-bold text-gray-700 dark:text-gray-300 mt-1">${lastSeg.arrival_code}</p>
                                    <p class="text-[10px] text-gray-500 dark:text-gray-400 mt-0.5">${lastSeg.arrival_date}</p>
                                </div>
                            </div>
                        </div>
                    `;
                }).join('');

                // Slices list HTML for mobile
                const mobileSlicesHtml = f.segments.map((slice, sIdx) => {
                    const firstSeg = slice[0];
                    const lastSeg = slice[slice.length - 1];
                    const stops = slice.length - 1;
                    const stopText = stops === 0 ? '<?= T::direct ?>' : `${stops} <?= T::stop ?>${stops > 1 ? 's' : ''}`;
                    const duration = firstSeg.total_duration || firstSeg.duration_time;

                    return `
                        <div class="py-3 ${sIdx > 0 ? 'border-t border-gray-200 dark:border-gray-700' : ''}">
                            <div class="flex items-center justify-between mb-2">
                                <div class="flex items-center gap-2">
                                    <div class="w-11 h-11 bg-white dark:bg-gray-700 rounded-lg flex items-center justify-center border border-gray-200 dark:border-gray-600 p-1">
                                        <img src="${this.airlineLogoSrc(firstSeg.img)}" alt="${firstSeg.airline}" class="w-full h-full object-contain" onerror="this.style.display='none'" />
                                    </div>
                                    <div>
                                        <p class="font-semibold text-xs text-gray-900 dark:text-gray-100">${firstSeg.airlineName || firstSeg.airline}</p>
                                        <p class="text-[10px] text-gray-500 dark:text-gray-400">${firstSeg.flight_no}</p>
                                    </div>
                                </div>
                                <span class="px-2 py-0.5 bg-blue-50 dark:bg-blue-900/30 text-blue-700 dark:text-blue-300 rounded text-[10px] font-medium">Leg ${sIdx + 1}</span>
                            </div>

                            <div class="flex items-center justify-between gap-2 mt-2">
                                <div class="text-center flex-1">
                                    <p class="text-lg font-light text-gray-900 dark:text-gray-100">${firstSeg.departure_time}</p>
                                    <p class="text-xs font-bold text-gray-700 dark:text-gray-300 mt-1">${firstSeg.departure_code}</p>
                                    <p class="text-[10px] text-gray-500 dark:text-gray-400 mt-0.5">${firstSeg.departure_date}</p>
                                </div>
                                <div class="flex flex-col items-center flex-1">
                                    <p class="text-[10px] text-gray-500 dark:text-gray-400 mb-1">${duration}</p>
                                    <div class="w-full relative flex items-center">
                                        <span class="material-symbols-outlined text-gray-400" style="font-size: 14px;">flight_takeoff</span>
                                        ${stops === 0
                                            ? '<div class="flex-1 h-[1px] bg-gray-300 dark:bg-gray-600 mx-1"></div>'
                                            : `
                                                <div class="flex-1 h-[1px] bg-gray-300 dark:bg-gray-600 mx-1"></div>
                                                <div class="absolute left-1/2 -translate-x-1/2 w-4 h-4 bg-blue-500 rounded-full flex items-center justify-center">
                                                    <span class="material-symbols-outlined text-white" style="font-size: 10px;">flight</span>
                                                </div>
                                                <div class="flex-1 h-[1px] bg-gray-300 dark:bg-gray-600 mx-1"></div>
                                            `
                                        }
                                        <span class="material-symbols-outlined text-gray-400" style="font-size: 14px;">flight_land</span>
                                    </div>
                                    <p class="text-[10px] ${stops === 0 ? 'text-green-600' : 'text-orange-600'} font-medium mt-1 text-center">${stopText}</p>
                                </div>
                                <div class="text-center flex-1">
                                    <p class="text-lg font-light text-gray-900 dark:text-gray-100">${lastSeg.arrival_time}</p>
                                    <p class="text-xs font-bold text-gray-700 dark:text-gray-300 mt-1">${lastSeg.arrival_code}</p>
                                    <p class="text-[10px] text-gray-500 dark:text-gray-400 mt-0.5">${lastSeg.arrival_date}</p>
                                </div>
                            </div>
                        </div>
                    `;
                }).join('');

                // Render detail tabs content for multicity
                const detailTabsSlicesHtml = f.segments.map((slice, sIdx) => {
                    const firstSeg = slice[0];
                    const lastSeg = slice[slice.length - 1];
                    const stops = slice.length - 1;
                    const stopsDesc = stops === 0 ? '<?= T::direct_flight ?>' : stops === 1 ? '1 <?= T::stop ?>' : stops + ' <?= T::stops ?>';
                    const duration = firstSeg.total_duration || firstSeg.duration_time;

                    return `
                        <div class="bg-gradient-to-r from-blue-50 to-indigo-50 dark:from-blue-900/20 dark:to-indigo-900/20 rounded-lg p-4 border border-blue-100 dark:border-blue-800 ${sIdx > 0 ? 'mt-6' : ''}">
                            <div class="flex items-center justify-between flex-wrap gap-3">
                                <div class="flex items-center gap-3">
                                    <span class="material-symbols-outlined text-blue-600 dark:text-blue-400" style="font-size: 28px;">flight_takeoff</span>
                                    <div>
                                        <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">Flight ${sIdx + 1}: ${firstSeg.departure_code} → ${lastSeg.arrival_code}</p>
                                        <p class="text-xs text-gray-600 dark:text-gray-400">${stopsDesc}</p>
                                    </div>
                                </div>
                                <div class="flex items-center gap-4 text-sm">
                                    <div class="text-center">
                                        <p class="text-xs text-gray-500 dark:text-gray-400"><?= T::duration ?></p>
                                        <p class="font-bold text-gray-900 dark:text-gray-100">${duration}</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                        ${slice.map((seg, i) => this.renderFlightSegment(seg, i, 'outbound')).join('')}
                    `;
                }).join('');

                return `
                <div x-data="{ expanded: false, activeTab: 'details' }" class="bg-white dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700 shadow-sm hover:shadow-md transition-all">
                    <div class="p-3 sm:p-4">
                        <!-- Mobile Layout -->
                        <div class="block lg:hidden">
                            <div class="flex items-start justify-between gap-3 mb-3 border-b border-gray-200 dark:border-gray-700 pb-3">
                                <div>
                                    <span class="inline-block px-2 py-0.5 bg-purple-100 text-purple-700 text-[10px] font-bold rounded uppercase">Multi-City</span>
                                </div>
                                <div class="text-right">
                                    <p class="text-xs text-gray-500 dark:text-gray-400"><?= T::total ?></p>
                                    <p class="text-lg font-bold text-gray-900 dark:text-gray-100">${f.currency} ${f.price}</p>
                                    ${this.b2bBadge()}
                                </div>
                            </div>

                            <!-- Mobile Slices List -->
                            <div class="space-y-1 mb-3">
                                ${mobileSlicesHtml}
                            </div>

                            <!-- Book Now Button Mobile -->
                            <button @click="bookNow(paginatedFlights()[${idx}], ${idx})"
                                    :disabled="bookingFlightIndex === ${idx}"
                                    :class="bookingFlightIndex === ${idx} ? 'opacity-70 cursor-not-allowed' : ''"
                                    class="w-full btn py-2.5 text-sm font-semibold rounded-lg flex items-center justify-center gap-2 mb-3">
                                <span x-show="bookingFlightIndex !== ${idx}" class="flex items-center justify-center gap-2">
                                    <span class="material-symbols-outlined" style="font-size: 18px;">flight_takeoff</span>
                                    <span><?= T::reserve_flight ?? 'Book Now' ?></span>
                                </span>
                                <span x-show="bookingFlightIndex === ${idx}" class="flex items-center justify-center gap-2">
                                    <svg class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                    <span>Processing...</span>
                                </span>
                            </button>

                            <!-- Bottom Info Mobile -->
                            <div class="flex items-center justify-between gap-3 border-t border-gray-200 dark:border-gray-700 pt-3">
                                ${this.renderCardMetaFooter(f)}
                                <button @click="expanded = !expanded" class="inline-flex items-center gap-1 text-blue-600 hover:text-blue-700 font-semibold text-sm shrink-0">
                                    <span x-text="expanded ? '<?= T::hide ?>' : '<?= T::details ?>'"></span>
                                    <span class="material-symbols-outlined transition-transform" :class="expanded && 'rotate-180'" style="font-size: 16px;">expand_more</span>
                                </button>
                            </div>
                        </div>

                        <!-- Desktop Layout -->
                        <div class="hidden lg:block">
                            <div class="flex items-center justify-between gap-6">
                                <!-- Slices Rows -->
                                <div class="flex-1 flex flex-col gap-1 min-w-0">
                                    <div class="mb-1">
                                        <span class="inline-block px-2 py-0.5 bg-purple-100 dark:bg-purple-900/30 text-purple-700 dark:text-purple-300 text-[10px] font-bold rounded uppercase">Multi-City Route</span>
                                    </div>
                                    ${desktopSlicesHtml}
                                </div>

                                <!-- Right Side Column: Price & Book Button -->
                                <div class="w-1/4 border-l border-gray-200 dark:border-gray-700 pl-6 flex flex-col justify-center items-end flex-shrink-0 text-right">
                                    <div class="mb-4">
                                        <p class="text-xs text-gray-500 dark:text-gray-400"><?= T::total ?></p>
                                        <p class="text-2xl font-bold text-gray-900 dark:text-gray-100">${f.currency} ${f.price}</p>
                                        ${this.b2bBadge()}
                                    </div>
                                    <button @click="bookNow(paginatedFlights()[${idx}], ${idx})"
                                            :disabled="bookingFlightIndex === ${idx}"
                                            :class="bookingFlightIndex === ${idx} ? 'opacity-70 cursor-not-allowed' : ''"
                                            class="w-full btn py-2.5 px-4 text-sm font-semibold rounded-lg flex items-center justify-center gap-2">
                                        <span x-show="bookingFlightIndex !== ${idx}" class="flex items-center justify-center gap-2">
                                            <span class="material-symbols-outlined" style="font-size: 18px;">flight_takeoff</span>
                                            <span><?= T::reserve_flight ?? 'Book Now' ?></span>
                                        </span>
                                        <span x-show="bookingFlightIndex === ${idx}" class="flex items-center justify-center gap-2">
                                            <svg class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                            </svg>
                                            <span>Processing...</span>
                                        </span>
                                    </button>
                                </div>
                            </div>

                            <!-- Bottom Info Desktop -->
                            <div class="flex items-center justify-between mt-3 pt-3 border-t border-gray-200 dark:border-gray-700 gap-3">
                                ${this.renderCardMetaFooter(f)}
                                <button @click="expanded = !expanded" class="flex items-center gap-1 text-sm font-semibold text-blue-600 hover:text-blue-700 shrink-0">
                                    <span x-text="expanded ? '<?= T::hide ?>' : '<?= T::details ?>'"><?= T::details ?></span>
                                    <span class="material-symbols-outlined transition-transform" :class="expanded && 'rotate-180'" style="font-size: 18px;">expand_more</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Expandable Details -->
                    <div x-show="expanded" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0 transform scale-95" x-transition:enter-end="opacity-100 transform scale-100" x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100 transform scale-100" x-transition:leave-end="opacity-0 transform scale-95" class="border-t border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900 p-4">
                        <!-- Tabs -->
                        <div class="flex gap-2 mb-4 border-b border-gray-200 dark:border-gray-700 overflow-x-auto whitespace-nowrap" style="scrollbar-width: none; -ms-overflow-style: none;">
                            ${['details', 'baggage', 'fare'].map(tab => `
                                <button @click="activeTab = '${tab}'" :class="activeTab === '${tab}' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-500'" class="px-3 sm:px-4 py-2 border-b-2 font-semibold text-sm capitalize whitespace-nowrap">
                                    ${tab === 'details' ? '<?= T::flight_details ?>' : tab === 'baggage' ? '<?= T::baggage ?>' : '<?= T::fare_rules ?>'}
                                </button>
                            `).join('')}
                        </div>

                        <!-- Tab Content -->
                        <div class="bg-white dark:bg-gray-800 rounded-lg p-4">
                            <!-- Flight Details Tab -->
                            <div x-show="activeTab === 'details'" class="space-y-6">
                                ${detailTabsSlicesHtml}
                            </div>

                            <!-- Baggage Tab -->
                            <div x-show="activeTab === 'baggage'" class="space-y-3">
                                <div class="flex items-start gap-3">
                                    <span class="material-symbols-outlined text-blue-600" style="font-size: 24px;">luggage</span>
                                    <div>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::checked_baggage ?></h5>
                                        <p class="text-sm text-gray-600 dark:text-gray-400">${f.baggage || '0'}</p>
                                    </div>
                                </div>
                                <div class="flex items-start gap-3">
                                    <span class="material-symbols-outlined text-green-600" style="font-size: 24px;">work</span>
                                    <div>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::cabin_baggage ?></h5>
                                        <p class="text-sm text-gray-600 dark:text-gray-400">${f.cabin_baggage || '0'}</p>
                                    </div>
                                </div>
                            </div>

                            <!-- Fare Rules Tab -->
                            <div x-show="activeTab === 'fare'" class="space-y-3">
                                ${f.fare_name ? `
                                <div>
                                    <div class="flex items-center gap-2 mb-2">
                                        <span class="material-symbols-outlined text-blue-600" style="font-size: 20px;">sell</span>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100">Fare type</h5>
                                    </div>
                                    <p class="text-sm text-gray-600 dark:text-gray-400 ml-8">${f.fare_name}</p>
                                </div>` : ''}
                                <div>
                                    <div class="flex items-center gap-2 mb-2">
                                        <span class="material-symbols-outlined text-red-600" style="font-size: 20px;">cancel</span>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::cancellation ?></h5>
                                    </div>
                                    <p class="text-sm ml-8">${(() => { const r = this.isRefundable(f.refundable);
                                        if (r === true) return '<span class="text-green-700 dark:text-green-400 font-medium"><?= T::refundable_with_fee ?></span>';
                                        if (r === false) return '<span class="text-amber-700 dark:text-amber-400 font-medium"><?= T::non_refundable ?></span>';
                                        return '<span class="text-gray-500">Check fare rules</span>'; })()}</p>
                                </div>
                                <div>
                                    <div class="flex items-center gap-2 mb-2">
                                        <span class="material-symbols-outlined text-yellow-600" style="font-size: 20px;">sync</span>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::changes ?></h5>
                                    </div>
                                    <p class="text-sm text-gray-600 dark:text-gray-400 ml-8"><?= T::date_changes_subject_to_fees ?></p>
                                </div>
                                ${(Number(f.seats_remaining) > 0 && Number(f.seats_remaining) <= 9) ? `
                                <div>
                                    <div class="flex items-center gap-2 mb-2">
                                        <span class="material-symbols-outlined ${Number(f.seats_remaining) <= 5 ? 'text-orange-600' : 'text-gray-500'}" style="font-size: 20px;">event_seat</span>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::availability ?></h5>
                                    </div>
                                    <p class="text-sm ml-8 ${Number(f.seats_remaining) <= 5 ? 'text-orange-600 font-semibold' : 'text-gray-600 dark:text-gray-400'}">${Number(f.seats_remaining) <= 5 ? 'Only ' : ''}${Number(f.seats_remaining)} seat${Number(f.seats_remaining) === 1 ? '' : 's'} left at this price</p>
                                </div>` : ''}
                            </div>
                        </div>
                    </div>
                </div>
            `;
            },

            formatCabinClass(c) {
                if (!c) return 'Economy Class';
                let s = String(c).replace(/_/g, ' ').trim();
                if (!s) return 'Economy Class';
                s = s.replace(/\b\w/g, (ch) => ch.toUpperCase());
                if (!/\bclass\b/i.test(s)) s += ' Class';
                return s;
            },

            formatBaggageLabel(v) {
                if (v === null || v === undefined || v === '' || v === '0' || v === 0) return '—';
                return String(v);
            },

            renderRouteTimeline(depTime, depCode, depDate, arrTime, arrCode, arrDate, duration, stops, stopLabel) {
                const hasStops = Number(stops) > 0;
                return `
                    <div class="flex items-center gap-3 w-full min-w-0">
                        <div class="text-left shrink-0 w-[72px] sm:w-[88px]">
                            <p class="text-base sm:text-lg font-semibold text-gray-900 dark:text-gray-100 leading-none">${depTime || ''}</p>
                            <p class="text-xs font-semibold text-gray-700 dark:text-gray-300 mt-1">${depCode || ''}</p>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">${depDate || ''}</p>
                        </div>
                        <div class="flex-1 flex flex-col items-center px-1 min-w-0">
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 mb-1">${duration || ''}</p>
                            <div class="w-full relative flex items-center">
                                <div class="flex-1 h-px bg-gray-300 dark:bg-gray-600"></div>
                                <div class="mx-1 w-6 h-6 rounded-full ${hasStops ? 'bg-blue-600' : 'bg-gray-200 dark:bg-gray-600'} flex items-center justify-center shrink-0">
                                    <span class="material-symbols-outlined ${hasStops ? 'text-white' : 'text-gray-500'}" style="font-size: 14px;">flight</span>
                                </div>
                                <div class="flex-1 h-px bg-gray-300 dark:bg-gray-600"></div>
                            </div>
                            <p class="text-[11px] font-medium mt-1 ${hasStops ? 'text-orange-600' : 'text-green-600'}">${stopLabel || ''}</p>
                        </div>
                        <div class="text-right shrink-0 w-[72px] sm:w-[88px]">
                            <p class="text-base sm:text-lg font-semibold text-gray-900 dark:text-gray-100 leading-none">${arrTime || ''}</p>
                            <p class="text-xs font-semibold text-gray-700 dark:text-gray-300 mt-1">${arrCode || ''}</p>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">${arrDate || ''}</p>
                        </div>
                    </div>
                `;
            },

            // Prominent itinerary-level CAUTION boxes for the details panel (Phase 5):
            // self-transfer + transit-visa (critical, bordered) and baggage re-check
            // (info). Uses the full explanatory text the engine already produced in
            // flags[].text — deduped across outbound + return (a flag can appear on
            // both legs; the transit-visa flag already carries its country, so we dedupe
            // by text). Returns '' when none apply. Rendered at the TOP of the details
            // tab so a traveller sees the safety cautions immediately on expand.
            renderItineraryCautions(obFlags, rtFlags) {
                const all = [].concat(obFlags && obFlags.flags || [], rtFlags && rtFlags.flags || []);
                const want = { self_transfer: 1, transit_visa: 1, baggage_recheck: 1 };
                // Dedupe by type+text (transit_visa differs per country, so keep each).
                const seen = {};
                const picked = [];
                all.forEach(fl => {
                    if (!want[fl.type]) { return; }
                    const key = fl.type + '|' + (fl.text || '');
                    if (seen[key]) { return; }
                    seen[key] = 1;
                    picked.push(fl);
                });
                if (!picked.length) { return ''; }
                // Order: critical cautions first, baggage note last.
                const rank = { self_transfer: 0, transit_visa: 1, baggage_recheck: 2 };
                picked.sort((a, b) => (rank[a.type] - rank[b.type]));
                const box = fl => {
                    const crit = fl.severity === 'critical';
                    const cls = crit
                        ? 'bg-red-50 dark:bg-red-900/15 border-red-300 dark:border-red-800 text-red-900 dark:text-red-200'
                        : 'bg-slate-50 dark:bg-gray-900 border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-300';
                    const icon = fl.type === 'self_transfer' ? 'swap_horiz'
                              : fl.type === 'transit_visa' ? 'passport'
                              : 'luggage';
                    const iconCls = crit ? 'text-red-600 dark:text-red-400' : 'text-gray-500';
                    const title = fl.type === 'self_transfer' ? 'Self-transfer'
                               : fl.type === 'transit_visa' ? 'Transit visa may be required'
                               : 'Baggage re-check';
                    return `
                        <div class="rounded-xl border ${cls} p-4 flex items-start gap-3">
                            <span class="material-symbols-outlined ${iconCls} shrink-0" style="font-size:22px;">${icon}</span>
                            <div class="min-w-0">
                                <p class="text-sm font-bold mb-0.5">${title}</p>
                                <p class="text-[13px] leading-relaxed">${fl.text || ''}</p>
                            </div>
                        </div>`;
                };
                return `<div class="space-y-3">${picked.map(box).join('')}</div>`;
            },

            // At-a-glance connection warnings for the COLLAPSED card (Phase 4), so a
            // traveller sees a risky connection without expanding. Shows only the
            // high-signal RISK flags (short/tight connection, overnight, airport change,
            // self-transfer, transit-visa) — deduped across outbound + return by type.
            // The purely informational notes (operated-by, aircraft, red-eye, long
            // layover) stay in the details panel to keep the card uncluttered. Returns
            // '' for a clean direct/comfortable itinerary.
            renderCardFlagStrip(obFlags, rtFlags) {
                const CARD = {
                    short_connection:  { sev: 'crit', icon: 'error',      label: 'Short connection' },
                    tight_connection:  { sev: 'warn', icon: 'schedule',   label: 'Tight connection' },
                    airport_change:    { sev: 'warn', icon: 'transfer_within_a_station', label: 'Airport change' },
                    overnight_layover: { sev: 'warn', icon: 'dark_mode',  label: 'Overnight layover' },
                    self_transfer:     { sev: 'crit', icon: 'swap_horiz', label: 'Self-transfer' },
                    transit_visa:      { sev: 'crit', icon: 'passport',   label: 'Transit visa may be needed' },
                };
                const order = ['self_transfer', 'transit_visa', 'short_connection', 'airport_change', 'overnight_layover', 'tight_connection'];
                const all = [].concat(obFlags && obFlags.flags || [], rtFlags && rtFlags.flags || []);
                const present = {};
                all.forEach(fl => { if (CARD[fl.type]) { present[fl.type] = true; } });
                const types = order.filter(t => present[t]);
                if (!types.length) { return ''; }
                const chip = t => {
                    const c = CARD[t];
                    const cls = c.sev === 'crit'
                        ? 'bg-red-50 text-red-700 border-red-200 dark:bg-red-900/20 dark:text-red-300 dark:border-red-800/50'
                        : 'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-800/50';
                    return `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md border text-[11px] font-semibold ${cls}"><span class="material-symbols-outlined" style="font-size:13px;">${c.icon}</span>${c.label}</span>`;
                };
                return `<div class="flex flex-wrap items-center gap-1.5 mt-2.5">${types.map(chip).join('')}</div>`;
            },

            renderCardMetaFooter(f) {
                const cabin = this.formatBaggageLabel(f.cabin_baggage);
                const checked = this.formatBaggageLabel(f.baggage);
                const cabinClass = this.formatCabinClass(f.class);
                return `
                    <div class="flex items-center gap-3 sm:gap-4 text-xs text-gray-600 dark:text-gray-400 flex-wrap">
                        <div class="inline-flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-gray-500" style="font-size: 16px;">airline_seat_recline_normal</span>
                            <span class="font-medium text-gray-700 dark:text-gray-300">${cabinClass}</span>
                        </div>
                        <div class="inline-flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-gray-500" style="font-size: 16px;">work</span>
                            <span class="font-medium">${cabin}</span>
                        </div>
                        <div class="inline-flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-gray-500" style="font-size: 16px;">luggage</span>
                            <span class="font-medium">${checked}</span>
                        </div>
                        ${(() => { const r = this.isRefundable(f.refundable);
                            if (r === true) return '<span class="text-green-600 inline-flex items-center gap-1"><span class="material-symbols-outlined" style="font-size: 14px;">check_circle</span><?= T::refundable ?></span>';
                            if (r === false) return '<span class="text-amber-600 inline-flex items-center gap-1"><span class="material-symbols-outlined" style="font-size: 14px;">cancel</span><?= T::non_refundable ?></span>';
                            return ''; })()}
                        ${(Number(f.seats_remaining) > 0 && Number(f.seats_remaining) <= 5) ? `<span class="text-orange-600 inline-flex items-center gap-1 font-semibold"><span class="material-symbols-outlined" style="font-size: 14px;">local_fire_department</span>Only ${Number(f.seats_remaining)} left</span>` : ''}
                    </div>
                `;
            },

            // Format a price with its currency code + thousands separators.
            money(price, currency) {
                const n = Number(price) || 0;
                const ccy = currency || this.sessionCurrency || '';
                return ccy + ' ' + n.toLocaleString(undefined, { maximumFractionDigits: 0 });
            },

            // Pay-options chips — only render when the real engine has them enabled
            // for this service (see payPssEnabled / payLaterEnabled from PHP). The
            // Pay-Small-Small "pay now" figure is the real first slice of THIS fare.
            renderPayOptions(f) {
                if (!this.payPssEnabled && !this.payLaterEnabled) return '';
                let chips = '';
                if (this.payPssEnabled && this.payPssFirstPct > 0) {
                    const firstNow = this.payPssFirst(f.price);
                    chips += `
                        <div class="flex-1 rounded-lg border border-amber-200 dark:border-amber-700/50 bg-amber-50 dark:bg-amber-900/20 px-2 py-1.5">
                            <div class="text-[9px] uppercase tracking-wide font-bold text-amber-700 dark:text-amber-400 leading-none">Pay small small</div>
                            <div class="text-[13px] font-extrabold text-amber-700 dark:text-amber-300 tabular-nums mt-0.5 leading-none">${this.money(firstNow, f.currency)}</div>
                            <div class="text-[9.5px] text-amber-600/80 dark:text-amber-400/80 mt-0.5 leading-none">now · rest later</div>
                        </div>`;
                }
                if (this.payLaterEnabled) {
                    chips += `
                        <div class="flex-1 rounded-lg border border-blue-200 dark:border-blue-700/50 bg-blue-50 dark:bg-blue-900/20 px-2 py-1.5">
                            <div class="text-[9px] uppercase tracking-wide font-bold text-blue-700 dark:text-blue-400 leading-none">Pay later</div>
                            <div class="text-[13px] font-extrabold text-blue-700 dark:text-blue-300 mt-0.5 leading-none">Reserve now</div>
                            <div class="text-[9.5px] text-blue-600/80 dark:text-blue-400/80 mt-0.5 leading-none">pay before deadline</div>
                        </div>`;
                }
                return `<div class="flex gap-1.5 my-2.5">${chips}</div>`;
            },

            // Render the card's airline identity block (logo[s] + name). A single-
            // carrier itinerary shows that one logo + name, exactly as before. A
            // MULTI-carrier itinerary (f.multiAirline) shows up to three overlapping
            // carrier logos (+N for the rest) and the label "Multiple airlines (N)",
            // the established pattern (Skyscanner/Expedia wording). `size` = logo box
            // px; `stack` true = compact overlap for the desktop rail.
            renderCardAirline(f, size) {
                const px = size || 56;
                const flt = f.flight_no ? `<?= T::flight ?? 'Flight' ?> ${f.flight_no}` : '';
                // Single carrier (or codes not resolved) — original treatment.
                if (!f.multiAirline || !Array.isArray(f.airlineCodes) || f.airlineCodes.length < 2) {
                    return `
                        <div class="bg-white dark:bg-gray-700 rounded-lg flex items-center justify-center border border-gray-200 dark:border-gray-600 p-1 shrink-0" style="width:${px}px;height:${px}px">
                            <img src="${this.airlineLogoSrc(f.img)}" alt="${f.airline || ''}" class="w-full h-full object-contain" onerror="this.style.display='none'" />
                        </div>
                        <div class="min-w-0">
                            <p class="font-bold text-sm text-gray-900 dark:text-gray-100 truncate">${f.airlineName || f.airline || ''}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">${flt}</p>
                        </div>`;
                }
                // Multi-carrier: overlapping mini-logos (max 3) + "+N", then label.
                const codes = f.airlineCodes;
                const shown = codes.slice(0, 3);
                const extra = codes.length - shown.length;
                const mini = Math.round(px * 0.72);
                let logos = '';
                shown.forEach((c, i) => {
                    logos += `<div class="bg-white dark:bg-gray-700 rounded-lg flex items-center justify-center border border-gray-200 dark:border-gray-600 p-0.5" style="width:${mini}px;height:${mini}px;margin-left:${i === 0 ? 0 : -Math.round(mini * 0.35)}px;z-index:${10 - i}">
                        <img src="${this.airlineLogoSrc(c)}" alt="${c}" class="w-full h-full object-contain" onerror="this.style.display='none'" />
                    </div>`;
                });
                if (extra > 0) {
                    logos += `<div class="rounded-lg flex items-center justify-center bg-gray-100 dark:bg-gray-600 border border-gray-200 dark:border-gray-600 text-[10px] font-bold text-gray-600 dark:text-gray-200" style="width:${mini}px;height:${mini}px;margin-left:${-Math.round(mini * 0.35)}px">+${extra}</div>`;
                }
                return `
                    <div class="flex items-center shrink-0">${logos}</div>
                    <div class="min-w-0">
                        <p class="font-bold text-sm text-gray-900 dark:text-gray-100 truncate">Multiple airlines (${codes.length})</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">${codes.join(' · ')}</p>
                    </div>`;
            },

            // Vertical variant for the desktop airline rail (logo[s] stacked above the
            // name, centred in a ~96px column). Single carrier = original; multi =
            // overlapping logos + "Multiple airlines (N)".
            renderCardAirlineVertical(f) {
                if (!f.multiAirline || !Array.isArray(f.airlineCodes) || f.airlineCodes.length < 2) {
                    return `
                        <div class="w-16 h-16 bg-white dark:bg-gray-700 rounded-xl flex items-center justify-center border border-gray-200 dark:border-gray-600 p-1">
                            <img src="${this.airlineLogoSrc(f.img)}" alt="${f.airline || ''}" class="w-full h-full object-contain" onerror="this.style.display='none'" />
                        </div>
                        <p class="text-xs font-bold text-gray-800 dark:text-gray-200 text-center leading-tight">${f.airlineName || f.airline || ''}</p>
                        <p class="text-[11px] text-gray-500 dark:text-gray-400 text-center"><?= T::flight ?? 'Flight' ?> ${f.flight_no || ''}</p>`;
                }
                const codes = f.airlineCodes;
                const shown = codes.slice(0, 3);
                const extra = codes.length - shown.length;
                let logos = '';
                shown.forEach((c, i) => {
                    logos += `<div class="w-9 h-9 bg-white dark:bg-gray-700 rounded-lg flex items-center justify-center border border-gray-200 dark:border-gray-600 p-0.5" style="margin-left:${i === 0 ? 0 : -12}px;z-index:${10 - i}">
                        <img src="${this.airlineLogoSrc(c)}" alt="${c}" class="w-full h-full object-contain" onerror="this.style.display='none'" />
                    </div>`;
                });
                if (extra > 0) {
                    logos += `<div class="w-9 h-9 rounded-lg flex items-center justify-center bg-gray-100 dark:bg-gray-600 border border-gray-200 dark:border-gray-600 text-[10px] font-bold text-gray-600 dark:text-gray-200" style="margin-left:-12px">+${extra}</div>`;
                }
                return `
                    <div class="flex items-center justify-center">${logos}</div>
                    <p class="text-xs font-bold text-gray-800 dark:text-gray-200 text-center leading-tight">Multiple airlines (${codes.length})</p>
                    <p class="text-[11px] text-gray-500 dark:text-gray-400 text-center">${codes.join(' · ')}</p>`;
            },

            renderFlightCard(f, idx) {
                if (f.isMultiCity) {
                    return this.renderMulticityFlightCard(f, idx);
                }
                // Itinerary-intelligence flags (Phase 3 render). Compute once per leg;
                // the details panel reads obFlags.layovers[i] / rtFlags.layovers[i].
                const engOpts = { protected: f.isProtected, transitVisaCountries: this.transitVisaCountries, mct: this.mctBands };
                const obFlags = this.deriveItineraryFlags(f.segments || [], engOpts);
                const rtFlags = this.deriveItineraryFlags(f.returnSegments || [], engOpts);
                const stopText = f.stops === 0 ? '<?= T::direct ?>' : `${f.stops} <?= T::stop ?>${f.stops > 1 ? 's' : ''}`;
                // Layover summary for the OUTBOUND leg. For a single stop, compute the
                // real layover (duration + airport) from the two segments; for multi-
                // stop, keep the card clean (the Details panel lists each layover). The
                // old code read a `.layover.duration` object that no longer exists after
                // segments were expanded, so it silently showed nothing.
                let layover = '';
                if (f.stops === 1 && Array.isArray(f.segments) && f.segments.length >= 2) {
                    const lay = this.layoverLabel(f.segments[0], f.segments[1]);
                    if (lay) { layover = ` • ${lay}`; }
                }

                const isRoundTrip = f.isRoundTrip;
                const returnStopText = f.returnFlight ? (f.returnSegments.length - 1 === 0 ? '<?= T::direct ?>' : `${f.returnSegments.length - 1} <?= T::stop ?>${f.returnSegments.length - 1 > 1 ? 's' : ''}`) : '';
                const outboundTimeline = this.renderRouteTimeline(
                    f.departure_time, f.departure_code, f.departure_date,
                    f.arrival_time, f.arrival_code, f.arrival_date,
                    f.duration_time, f.stops, stopText + layover
                );
                const returnTimeline = (isRoundTrip && f.returnFlight)
                    ? this.renderRouteTimeline(
                        f.returnFlight.departure_time, f.returnFlight.departure_code, f.returnFlight.departure_date,
                        f.returnFlight.arrival_time, f.returnFlight.arrival_code, f.returnFlight.arrival_date,
                        f.returnFlight.duration_time, f.returnSegments.length - 1, returnStopText
                    )
                    : '';
                const metaFooter = this.renderCardMetaFooter(f);
                const flagStrip = this.renderCardFlagStrip(obFlags, rtFlags);

                return `
                <div x-data="{ expanded: false, activeTab: 'details' }" class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 shadow-sm hover:shadow-md transition-all overflow-hidden">
                    <div class="p-3 sm:p-4">
                        <!-- Mobile Layout -->
                        <div class="block lg:hidden">
                            <div class="flex items-start justify-between gap-3 mb-3">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    ${this.renderCardAirline(f, 56)}
                                </div>
                                <div class="text-right shrink-0">
                                    <p class="text-[10px] text-gray-500 dark:text-gray-400">Price per adult</p>
                                    <p class="text-lg font-extrabold text-gray-900 dark:text-gray-100 tabular-nums leading-tight">${this.money(f.price, f.currency)}</p>
                                    ${this.b2bBadge()}
                                    <p class="text-[10px] text-green-600 dark:text-green-400 font-medium">✓ Taxes included</p>
                                </div>
                            </div>

                            <div class="space-y-3 mb-3">
                                ${outboundTimeline}
                                ${isRoundTrip && f.returnFlight ? `<div class="pt-3 border-t border-gray-100 dark:border-gray-700">${returnTimeline}</div>` : ''}
                            </div>

                            ${flagStrip}

                            ${this.renderPayOptions(f)}

                            <button @click="bookNow(paginatedFlights()[${idx}], ${idx})"
                                    :disabled="bookingFlightIndex === ${idx}"
                                    :class="bookingFlightIndex === ${idx} ? 'opacity-70 cursor-not-allowed' : ''"
                                    class="w-full btn py-2.5 text-sm font-semibold rounded-lg flex items-center justify-center gap-2 mb-3">
                                <span x-show="bookingFlightIndex !== ${idx}" class="flex items-center justify-center gap-2">
                                    <span class="material-symbols-outlined" style="font-size: 18px;">flight_takeoff</span>
                                    <span><?= T::reserve_flight ?? 'Book Now' ?></span>
                                </span>
                                <span x-show="bookingFlightIndex === ${idx}" class="flex items-center justify-center gap-2">
                                    <svg class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                    <span>Processing...</span>
                                </span>
                            </button>

                            <div class="flex items-center justify-between gap-3 border-t border-gray-200 dark:border-gray-700 pt-3">
                                ${metaFooter}
                                <button @click="expanded = !expanded" class="inline-flex items-center gap-1 text-blue-600 hover:text-blue-700 font-semibold text-sm shrink-0">
                                    <span x-text="expanded ? '<?= T::hide ?>' : '<?= T::details ?>'"></span>
                                    <span class="material-symbols-outlined transition-transform" :class="expanded && 'rotate-180'" style="font-size: 16px;">expand_more</span>
                                </button>
                            </div>
                        </div>

                        <!-- Desktop Layout -->
                        <div class="hidden lg:block">
                            <div class="flex items-stretch gap-5">
                                <!-- Airline -->
                                <div class="flex flex-col items-center justify-center gap-1.5 shrink-0 w-[96px]">
                                    ${this.renderCardAirlineVertical(f)}
                                </div>

                                <!-- Routes (stacked for round-trip like design) -->
                                <div class="flex-1 flex flex-col justify-center gap-4 min-w-0 py-1">
                                    ${outboundTimeline}
                                    ${isRoundTrip && f.returnFlight ? `<div class="border-t border-dashed border-gray-200 dark:border-gray-700 pt-4">${returnTimeline}</div>` : ''}
                                    ${flagStrip}
                                </div>

                                <!-- Price & Book -->
                                <div class="w-[188px] xl:w-[208px] border-l border-gray-200 dark:border-gray-700 pl-5 flex flex-col justify-center items-stretch shrink-0">
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400 mb-0.5">Price per adult</p>
                                    <p class="text-2xl font-extrabold text-gray-900 dark:text-gray-100 leading-none tabular-nums tracking-tight">${this.money(f.price, f.currency)}</p>
                                    ${this.b2bBadge()}
                                    <p class="text-[11px] text-green-600 dark:text-green-400 font-medium mt-1 flex items-center gap-1">
                                        <span class="material-symbols-outlined" style="font-size:13px;">check_circle</span>
                                        Includes all taxes &amp; fees
                                    </p>
                                    ${this.renderPayOptions(f)}
                                    <button @click="bookNow(paginatedFlights()[${idx}], ${idx})"
                                            :disabled="bookingFlightIndex === ${idx}"
                                            :class="bookingFlightIndex === ${idx} ? 'opacity-70 cursor-not-allowed' : ''"
                                            class="btn w-full py-2.5 text-sm font-semibold rounded-lg flex items-center justify-center gap-2">
                                        <span x-show="bookingFlightIndex !== ${idx}" class="flex items-center justify-center gap-2">
                                            <span class="material-symbols-outlined" style="font-size: 16px;">flight_takeoff</span>
                                            <span><?= T::reserve_flight ?? 'Book Now' ?></span>
                                        </span>
                                        <span x-show="bookingFlightIndex === ${idx}" class="flex items-center justify-center gap-2">
                                            <svg class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                            </svg>
                                            <span>Processing...</span>
                                        </span>
                                    </button>
                                </div>
                            </div>

                            <!-- Bottom meta: class, bags, details — no supplier -->
                            <div class="flex items-center justify-between mt-3 pt-3 border-t border-gray-200 dark:border-gray-700 gap-3">
                                ${metaFooter}
                                <button @click="expanded = !expanded" class="flex items-center gap-1 text-sm font-semibold text-blue-600 hover:text-blue-700 shrink-0">
                                    <span x-text="expanded ? '<?= T::hide ?>' : '<?= T::details ?>'"><?= T::details ?></span>
                                    <span class="material-symbols-outlined transition-transform" :class="expanded && 'rotate-180'" style="font-size: 18px;">expand_more</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Expandable Details -->
                    <div x-show="expanded" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0 transform scale-95" x-transition:enter-end="opacity-100 transform scale-100" x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100 transform scale-100" x-transition:leave-end="opacity-0 transform scale-95" class="border-t border-gray-200 dark:border-gray-700 bg-slate-50 dark:bg-gray-900 p-4">
                        <!-- Tabs -->
                        <div class="flex gap-1 mb-4 border-b border-gray-200 dark:border-gray-700 overflow-x-auto whitespace-nowrap" style="scrollbar-width: none; -ms-overflow-style: none;">
                            ${['details', 'baggage', 'fare'].map(tab => `
                                <button @click="activeTab = '${tab}'" :class="activeTab === '${tab}' ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-500'" class="px-3 sm:px-4 py-2.5 border-b-2 font-semibold text-sm capitalize whitespace-nowrap">
                                    ${tab === 'details' ? '<?= T::flight_details ?>' : tab === 'baggage' ? '<?= T::baggage ?>' : '<?= T::fare_rules ?>'}
                                </button>
                            `).join('')}
                        </div>

                        <!-- Tab Content -->
                        <div class="bg-white dark:bg-gray-800 rounded-xl p-4 border border-gray-100 dark:border-gray-700">
                            <!-- Flight Details Tab -->
                            <div x-show="activeTab === 'details'" class="space-y-6">
                                <!-- Safety cautions (self-transfer / transit-visa / baggage re-check) -->
                                ${this.renderItineraryCautions(obFlags, rtFlags)}
                                <!-- Outbound Flight Details -->
                                <div class="bg-blue-50/80 dark:bg-blue-900/20 rounded-xl p-4 border border-blue-100 dark:border-blue-800">
                                    <div class="flex items-center justify-between flex-wrap gap-3">
                                        <div class="flex items-center gap-3">
                                            <span class="material-symbols-outlined text-blue-600 dark:text-blue-400" style="font-size: 26px;">flight_takeoff</span>
                                            <div>
                                                <p class="text-sm font-semibold text-gray-900 dark:text-gray-100"><?= T::outbound ?>: ${f.departure_code} → ${f.arrival_code}</p>
                                                <p class="text-xs text-gray-600 dark:text-gray-400">${f.stops === 0 ? '<?= T::direct_flight ?>' : f.stops === 1 ? '1 <?= T::stop ?>' : f.stops + ' <?= T::stops ?>'}</p>
                                            </div>
                                        </div>
                                        <div class="text-sm">
                                            <p class="text-xs text-gray-500 dark:text-gray-400"><?= T::duration ?></p>
                                            <p class="font-bold text-gray-900 dark:text-gray-100">${f.duration_time}</p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Outbound Flight Segments -->
                                ${f.segments.map((seg, i) => {
                                    const body = this.renderFlightSegment(seg, i, 'outbound');
                                    const fallback = (i < f.segments.length - 1) ? this.layoverLabel(seg, f.segments[i + 1]) : '';
                                    const L = (i < f.segments.length - 1) ? (obFlags.layovers[i] || null) : null;
                                    return body + ((L || fallback) ? this.renderLayoverBlock(L, fallback) : '');
                                }).join('')}

                                <!-- Return Flight Details (if roundtrip) -->
                                ${isRoundTrip && f.returnFlight ? `
                                    <div class="bg-emerald-50/80 dark:bg-green-900/20 rounded-xl p-4 border border-emerald-100 dark:border-green-800 mt-6">
                                        <div class="flex items-center justify-between flex-wrap gap-3">
                                            <div class="flex items-center gap-3">
                                                <span class="material-symbols-outlined text-emerald-600 dark:text-green-400" style="font-size: 26px;">flight_land</span>
                                                <div>
                                                    <p class="text-sm font-semibold text-gray-900 dark:text-gray-100"><?= T::return ?>: ${f.returnFlight.departure_code} → ${f.returnFlight.arrival_code}</p>
                                                    <p class="text-xs text-gray-600 dark:text-gray-400">${f.returnSegments.length - 1 === 0 ? '<?= T::direct_flight ?>' : f.returnSegments.length - 1 === 1 ? '1 <?= T::stop ?>' : f.returnSegments.length - 1 + ' <?= T::stops ?>'}</p>
                                                </div>
                                            </div>
                                            <div class="text-sm">
                                                <p class="text-xs text-gray-500 dark:text-gray-400"><?= T::duration ?></p>
                                                <p class="font-bold text-gray-900 dark:text-gray-100">${f.returnFlight.duration_time}</p>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Return Flight Segments -->
                                    ${f.returnSegments.map((seg, i) => {
                                        const body = this.renderFlightSegment(seg, i, 'return');
                                        const fallback = (i < f.returnSegments.length - 1) ? this.layoverLabel(seg, f.returnSegments[i + 1]) : '';
                                        const L = (i < f.returnSegments.length - 1) ? (rtFlags.layovers[i] || null) : null;
                                        return body + ((L || fallback) ? this.renderLayoverBlock(L, fallback) : '');
                                    }).join('')}
                                ` : ''}
                            </div>

                            <!-- Baggage Tab -->
                            <div x-show="activeTab === 'baggage'" class="space-y-4">
                                <div class="flex items-start gap-3 p-3 rounded-lg bg-slate-50 dark:bg-gray-900 border border-gray-100 dark:border-gray-700">
                                    <span class="material-symbols-outlined text-blue-600" style="font-size: 24px;">luggage</span>
                                    <div>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::checked_baggage ?></h5>
                                        <p class="text-sm text-gray-600 dark:text-gray-400 mt-0.5">${this.formatBaggageLabel(f.baggage)}</p>
                                    </div>
                                </div>
                                <div class="flex items-start gap-3 p-3 rounded-lg bg-slate-50 dark:bg-gray-900 border border-gray-100 dark:border-gray-700">
                                    <span class="material-symbols-outlined text-green-600" style="font-size: 24px;">work</span>
                                    <div>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::cabin_baggage ?></h5>
                                        <p class="text-sm text-gray-600 dark:text-gray-400 mt-0.5">${this.formatBaggageLabel(f.cabin_baggage)}</p>
                                    </div>
                                </div>
                            </div>

                            <!-- Fare Rules Tab -->
                            <div x-show="activeTab === 'fare'" class="space-y-3">
                                ${f.fare_name ? `
                                <div>
                                    <div class="flex items-center gap-2 mb-2">
                                        <span class="material-symbols-outlined text-blue-600" style="font-size: 20px;">sell</span>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100">Fare type</h5>
                                    </div>
                                    <p class="text-sm text-gray-600 dark:text-gray-400 ml-8">${f.fare_name}</p>
                                </div>` : ''}
                                <div>
                                    <div class="flex items-center gap-2 mb-2">
                                        <span class="material-symbols-outlined text-red-600" style="font-size: 20px;">cancel</span>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::cancellation ?></h5>
                                    </div>
                                    <p class="text-sm ml-8">${(() => { const r = this.isRefundable(f.refundable);
                                        if (r === true) return '<span class="text-green-700 dark:text-green-400 font-medium"><?= T::refundable_with_fee ?></span>';
                                        if (r === false) return '<span class="text-amber-700 dark:text-amber-400 font-medium"><?= T::non_refundable ?></span>';
                                        return '<span class="text-gray-500">Check fare rules</span>'; })()}</p>
                                </div>
                                <div>
                                    <div class="flex items-center gap-2 mb-2">
                                        <span class="material-symbols-outlined text-yellow-600" style="font-size: 20px;">sync</span>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::changes ?></h5>
                                    </div>
                                    <p class="text-sm text-gray-600 dark:text-gray-400 ml-8"><?= T::date_changes_subject_to_fees ?></p>
                                </div>
                                ${(Number(f.seats_remaining) > 0 && Number(f.seats_remaining) <= 9) ? `
                                <div>
                                    <div class="flex items-center gap-2 mb-2">
                                        <span class="material-symbols-outlined ${Number(f.seats_remaining) <= 5 ? 'text-orange-600' : 'text-gray-500'}" style="font-size: 20px;">event_seat</span>
                                        <h5 class="font-semibold text-gray-900 dark:text-gray-100"><?= T::availability ?></h5>
                                    </div>
                                    <p class="text-sm ml-8 ${Number(f.seats_remaining) <= 5 ? 'text-orange-600 font-semibold' : 'text-gray-600 dark:text-gray-400'}">${Number(f.seats_remaining) <= 5 ? 'Only ' : ''}${Number(f.seats_remaining)} seat${Number(f.seats_remaining) === 1 ? '' : 's'} left at this price</p>
                                </div>` : ''}
                            </div>
                        </div>
                    </div>
                </div>
            `;
            },

            // Helper function to render flight segments
            // Render the connection block shown BETWEEN two segments, from one engine
            // layover object (L). Shows the layover duration + airport, plus any Phase-3
            // flags: airport change, terminal change, overnight / late-night, long
            // layover. Severity-coloured (warning=amber, info=slate). Degrades to the
            // plain duration when L is absent.
            renderLayoverBlock(L, fallbackLabel) {
                if (!L) {
                    return fallbackLabel
                        ? `<div class="flex items-center gap-2 my-2 ml-2"><span class="material-symbols-outlined text-amber-600" style="font-size:16px;">hourglass_empty</span><span class="text-xs font-medium text-amber-700 dark:text-amber-400"><?= T::layover ?>: ${fallbackLabel}</span></div>`
                        : '';
                }
                const where = L.city || L.airport || '';
                const warn = (L.timing === 'short' || L.timing === 'tight' || L.overnight || L.airportChange || L.terminalChange);
                const tone = warn
                    ? 'bg-amber-50 dark:bg-amber-900/15 border-amber-200 dark:border-amber-800/50'
                    : 'bg-slate-50 dark:bg-gray-900 border-gray-200 dark:border-gray-700';
                const icon = warn ? 'warning' : 'hourglass_empty';
                const iconColor = warn ? 'text-amber-600' : 'text-gray-400';
                const notes = [];
                if (L.timing === 'short') { notes.push(['error', 'Short connection — a delay could make you miss it.']); }
                else if (L.timing === 'tight') { notes.push(['schedule', 'Tight connection — little buffer if the first flight is late.']); }
                if (L.airportChange) { notes.push(['transfer_within_a_station', 'Airport change — arrive ' + L.airport + ', depart ' + L.nextDepartureAirport + '. Allow travel time.']); }
                if (L.terminalChange) { notes.push(['meeting_room', 'Terminal change (' + L.terminalFrom + ' → ' + L.terminalTo + ').']); }
                if (L.overnight) { notes.push(['dark_mode', 'Overnight layover — crosses into the next day.']); }
                else if (L.nightConnection) { notes.push(['bedtime', 'Late-night connection' + (L.departsLocal ? ' — departs around ' + L.departsLocal + ' local.' : '.')]); }
                else if (L.timing === 'long') { notes.push(['schedule', 'Long layover.']); }
                const noteHtml = notes.map(n => `<div class="flex items-center gap-1.5 text-[11px] text-amber-700 dark:text-amber-300 mt-1"><span class="material-symbols-outlined" style="font-size:13px;">${n[0]}</span><span>${n[1]}</span></div>`).join('');
                return `
                    <div class="my-2 ml-2 rounded-lg border ${tone} px-3 py-2">
                        <div class="flex items-center gap-2">
                            <span class="material-symbols-outlined ${iconColor}" style="font-size:16px;">${icon}</span>
                            <span class="text-xs font-semibold text-gray-700 dark:text-gray-200"><?= T::layover ?>: ${L.durationText || ''}${where ? ' in ' + where : ''}</span>
                        </div>
                        ${noteHtml}
                    </div>`;
            },

            // "Operated by X" when this segment's OPERATING carrier differs from its
            // marketing/display carrier (a codeshare). '' otherwise. Prefers a resolved
            // name from the airline cache, else the raw operating code.
            segOperatedByName(seg) {
                const op = (seg.operating_code || '').toString().trim().toUpperCase();
                const mk = (seg.img || seg.airline_code || '').toString().trim().toUpperCase();
                if (!op || op === mk) { return ''; }
                return this.airlineNamesCache[op] || seg.operating_name || op;
            },
            // Red-eye: departs late (≥21:00 or ≤01:00 local) AND arrives next local
            // morning (crosses midnight, before ~08:00). Uses the ISO local wall time;
            // returns false when ISO datetimes are absent (never guesses).
            segIsRedEye(seg) {
                const p = iso => { const m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/); return m ? { d: +m[1] * 10000 + +m[2] * 100 + +m[3], hh: +m[4] } : null; };
                const dep = p(seg.departure_iso), arr = p(seg.arrival_iso);
                if (!dep || !arr) { return false; }
                return (arr.d !== dep.d) && (dep.hh >= 21 || dep.hh <= 1) && (arr.hh <= 8);
            },

            renderFlightSegment(seg, index, type) {
                const cabinClass = this.formatCabinClass(seg.class);
                const cabinBag = this.formatBaggageLabel(seg.cabin_baggage);
                const checkedBag = this.formatBaggageLabel(seg.baggage);
                const operatedBy = this.segOperatedByName(seg);
                const aircraft = (seg.aircraft || '').toString().trim();
                const redEye = this.segIsRedEye(seg);
                return `
                <div class="relative">
                    <!-- Segment Header -->
                    <div class="flex items-center gap-2 mb-3">
                        <div class="px-3 py-1 ${type === 'outbound' ? 'bg-blue-600' : 'bg-emerald-600'} text-white text-xs font-bold rounded-full">
                            ${type === 'outbound' ? '<?= T::outbound ?> ' : '<?= T::return ?> '}<?= T::flight ?> ${index + 1}
                        </div>
                        ${redEye ? `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300 text-[11px] font-semibold"><span class="material-symbols-outlined" style="font-size:13px;">dark_mode</span>Red-eye</span>` : ''}
                        <div class="flex-1 h-px bg-gray-200 dark:bg-gray-700"></div>
                    </div>

                    <!-- Segment Card -->
                    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4">
                        <div class="flex gap-4">
                            <!-- Timeline -->
                            <div class="flex flex-col items-center pt-1">
                                <div class="w-3.5 h-3.5 ${type === 'outbound' ? 'bg-blue-600' : 'bg-emerald-600'} rounded-full border-2 border-white dark:border-gray-800 shadow"></div>
                                <div class="flex-1 w-0.5 ${type === 'outbound' ? 'bg-blue-500' : 'bg-emerald-500'} my-2 min-h-[120px]"></div>
                                <div class="w-3.5 h-3.5 ${type === 'outbound' ? 'bg-blue-400' : 'bg-emerald-400'} rounded-full border-2 border-white dark:border-gray-800 shadow"></div>
                            </div>

                            <!-- Flight Info -->
                            <div class="flex-1 space-y-3 min-w-0">
                                <!-- Departure -->
                                <div class="rounded-lg p-3 bg-slate-50 dark:bg-gray-900 border border-gray-100 dark:border-gray-700">
                                    <div class="flex flex-col sm:flex-row items-start justify-between gap-3">
                                        <div class="flex-1 min-w-0">
                                            <div class="flex items-center gap-2 mb-1">
                                                <span class="material-symbols-outlined ${type === 'outbound' ? 'text-blue-600' : 'text-emerald-600'}" style="font-size: 18px;">flight_takeoff</span>
                                                <span class="text-[11px] font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide"><?= T::departure ?></span>
                                            </div>
                                            <p class="text-2xl font-bold text-gray-900 dark:text-gray-100 mb-1">${seg.departure_time}</p>
                                            <p class="text-sm font-medium text-gray-700 dark:text-gray-300 truncate">${seg.departure_airport}</p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">${seg.departure_code} • ${seg.departure_date}</p>
                                        </div>
                                        <div class="inline-flex items-center gap-1 px-2 py-1 ${type === 'outbound' ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700'} rounded-md text-xs font-medium shrink-0">
                                            <span class="material-symbols-outlined" style="font-size: 14px;">event</span>
                                            <span>${(seg.departure_date || '').split(',')[0]}</span>
                                        </div>
                                    </div>
                                </div>

                                <!-- Mid: flight number, class, bags -->
                                <div class="rounded-lg p-3 border border-dashed border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800">
                                    <div class="flex items-center gap-3 mb-3">
                                        <img src="${this.airlineLogoSrc(seg.img)}" class="w-11 h-11 rounded-lg border border-gray-200 dark:border-gray-700 bg-white p-1" onerror="this.style.display='none'" />
                                        <div class="min-w-0">
                                            <p class="text-sm font-bold text-gray-900 dark:text-gray-100">${seg.airlineName || seg.airline || ''}</p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">${seg.airline || ''} · <?= T::flight ?> ${seg.flight_no || ''}</p>
                                            ${operatedBy ? `<p class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5 flex items-center gap-1"><span class="material-symbols-outlined" style="font-size:12px;">info</span>Operated by ${operatedBy}</p>` : ''}
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                        <div class="flex items-center gap-2">
                                            <span class="material-symbols-outlined text-gray-400" style="font-size: 18px;">schedule</span>
                                            <div>
                                                <p class="text-[10px] uppercase tracking-wide text-gray-400"><?= T::duration ?></p>
                                                <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">${seg.duration_time || '—'}</p>
                                            </div>
                                        </div>
                                        <div class="flex items-center gap-2">
                                            <span class="material-symbols-outlined text-gray-400" style="font-size: 18px;">airline_seat_recline_normal</span>
                                            <div>
                                                <p class="text-[10px] uppercase tracking-wide text-gray-400"><?= T::classes ?? 'Class' ?></p>
                                                <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">${cabinClass}</p>
                                            </div>
                                        </div>
                                        <div class="flex items-center gap-2">
                                            <span class="material-symbols-outlined text-gray-400" style="font-size: 18px;">work</span>
                                            <div>
                                                <p class="text-[10px] uppercase tracking-wide text-gray-400"><?= T::cabin_bag ?? 'Cabin Bag' ?></p>
                                                <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">${cabinBag}</p>
                                            </div>
                                        </div>
                                        <div class="flex items-center gap-2">
                                            <span class="material-symbols-outlined text-gray-400" style="font-size: 18px;">luggage</span>
                                            <div>
                                                <p class="text-[10px] uppercase tracking-wide text-gray-400"><?= T::checked_baggage ?? 'Checked Baggage' ?></p>
                                                <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">${checkedBag}</p>
                                            </div>
                                        </div>
                                    </div>
                                    ${aircraft ? `<div class="flex items-center gap-1.5 mt-2.5 pt-2.5 border-t border-dashed border-gray-200 dark:border-gray-700 text-[11px] text-gray-500 dark:text-gray-400"><span class="material-symbols-outlined" style="font-size:14px;">flight</span><span>Aircraft: ${aircraft}</span></div>` : ''}
                                </div>

                                <!-- Arrival -->
                                <div class="rounded-lg p-3 bg-slate-50 dark:bg-gray-900 border border-gray-100 dark:border-gray-700">
                                    <div class="flex flex-col sm:flex-row items-start justify-between gap-3">
                                        <div class="flex-1 min-w-0">
                                            <div class="flex items-center gap-2 mb-1">
                                                <span class="material-symbols-outlined ${type === 'outbound' ? 'text-blue-400' : 'text-emerald-400'}" style="font-size: 18px;">flight_land</span>
                                                <span class="text-[11px] font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide"><?= T::arrival ?></span>
                                            </div>
                                            <p class="text-2xl font-bold text-gray-900 dark:text-gray-100 mb-1">${seg.arrival_time}</p>
                                            <p class="text-sm font-medium text-gray-700 dark:text-gray-300 truncate">${seg.arrival_airport}</p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">${seg.arrival_code} • ${seg.arrival_date}</p>
                                        </div>
                                        <div class="inline-flex items-center gap-1 px-2 py-1 ${type === 'outbound' ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700'} rounded-md text-xs font-medium shrink-0">
                                            <span class="material-symbols-outlined" style="font-size: 14px;">event</span>
                                            <span>${(seg.arrival_date || '').split(',')[0]}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            }
        }
    }
</script>
