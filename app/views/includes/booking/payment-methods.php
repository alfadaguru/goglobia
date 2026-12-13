<?php
// ============================================================================
// PAYMENT METHODS COMPONENT - REUSABLE PAYMENT GATEWAY SELECTOR
// ============================================================================
// DISPLAYS AVAILABLE PAYMENT GATEWAYS WITH RADIO SELECTION
// REQUIRES: $paymentGateways ARRAY TO BE DEFINED BEFORE INCLUSION
// ALPINE.JS: BINDS TO formData.selected_payment
// ============================================================================

@$SECURE or die('Access Denied!');

// Get all payment gateways with SQL alias for 'default' column (reserved keyword)
try {
    $paymentGateways = $db->query("
        SELECT `id`, `status`, `name`, `display_name`, `c1`, `c2`, `c3`, `c4`, `c5`, `dev_mode`,
               `currency`, `order`, `active`, `note`, `type`, `module`, `default` AS is_default
        FROM `payment_gateways`
        WHERE `status` = 1
        ORDER BY `default` DESC, `name` ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $paymentGateways = [];
}

// ENSURE PAYMENT GATEWAYS ARRAY EXISTS
if (!isset($paymentGateways) || !is_array($paymentGateways)) {
    $paymentGateways = [];
}

// PAYMENT RULE (docs/MONEY-WALLET-AUDIT.md §A.3) — one authoritative helper:
//   guest    -> external gateways only (no wallet)
//   customer -> wallet OR any enabled gateway
//   agent    -> wallet ONLY (agents fund the wallet by top-up, then spend it)
// Falls back to the old logged-out filter if the helper isn't loaded.
if (function_exists('payment_gateway_allowed_for_actor')) {
    $paymentGateways = array_values(array_filter($paymentGateways, function ($gateway) use ($db) {
        return payment_gateway_allowed_for_actor($db, $gateway);
    }));
} else {
    $isUserLoggedIn = isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
    if (!$isUserLoggedIn) {
        $paymentGateways = array_filter($paymentGateways, function ($gateway) {
            return !empty($gateway['type']) && $gateway['type'] !== 'internal_wallet';
        });
    }
}

// CURRENCY ROUTING (step 2): only show external gateways valid for the payment
// currency — NGN -> Paystack, every other currency -> Stripe. Wallet gateways
// are currency-agnostic and always pass. The payment currency is the currency
// the user is transacting in (the session display currency).
if (function_exists('payment_gateway_allowed_for_currency')) {
    $payCurrency = strtoupper(trim((string) ($_SESSION['app_currency'] ?? '')));
    if ($payCurrency !== '') {
        $paymentGateways = array_values(array_filter($paymentGateways, function ($gateway) use ($db, $payCurrency) {
            return payment_gateway_allowed_for_currency($db, $gateway, $payCurrency);
        }));
    }
}

// PER-MODULE / PER-SERVICE SCOPING (step 3): if an admin has restricted which
// gateways apply to this module (e.g. flights) or supplier (e.g. flights/duffel),
// honour it. Resolution is service -> module -> global; with no scope rows the
// helper returns "inherit" and nothing is filtered (so existing installs are
// unaffected). The including page may set $paymentScopeModuleType /
// $paymentScopeSupplier; otherwise we derive them from booking context in scope.
// Resolve the current scope (module + supplier) once — used by the scope-allow
// filter AND the installment-method rule filter below.
$scopeModuleType = '';
$scopeSupplier   = '';
if (isset($paymentScopeModuleType) && $paymentScopeModuleType !== '') {
    $scopeModuleType = (string) $paymentScopeModuleType;
    $scopeSupplier   = (string) ($paymentScopeSupplier ?? '');
} elseif (isset($booking) && is_array($booking)) {
    $scopeModuleType = (string) ($booking['module_type'] ?? '');
    $scopeSupplier   = (string) ($booking['module'] ?? '');
} elseif (isset($bookingData) && is_array($bookingData)) {
    $scopeModuleType = (string) ($bookingData['module_type'] ?? ($bookingData['type'] ?? ''));
    $scopeSupplier   = (string) ($bookingData['supplier'] ?? '');
}

if (function_exists('payment_gateway_allowed_for_scope') && $scopeModuleType !== '') {
    $paymentGateways = array_values(array_filter($paymentGateways, function ($gateway) use ($db, $scopeModuleType, $scopeSupplier) {
        return payment_gateway_allowed_for_scope($db, $gateway, $scopeModuleType, $scopeSupplier);
    }));
}

// INSTALLMENT-METHOD RULE FILTER (step 4): pay_later and pay_small_small are
// gateways with their OWN per-scope enablement rules. The scope-allow filter above
// only governs the gateway allow-list, not these rules — so without this a
// globally-enabled Pay-Later / PaySmallSmall gateway would show on EVERY scope even
// where its rule is disabled. Hide each unless its rule is enabled for this scope.
$paymentGateways = array_values(array_filter($paymentGateways, function ($gateway) use ($db, $scopeModuleType, $scopeSupplier) {
    $type = (string) ($gateway['type'] ?? '');
    if ($type === 'pay_small_small') {
        return $scopeModuleType !== '' && function_exists('pay_small_small_is_enabled_for')
            && pay_small_small_is_enabled_for($db, $scopeModuleType, $scopeSupplier);
    }
    if ($type === 'pay_later') {
        // Pay-Later has a rule too; hide it when disabled for the scope. If the
        // helper is unavailable, fall back to showing (legacy behaviour).
        if ($scopeModuleType !== '' && function_exists('pay_later_is_enabled_for')) {
            return pay_later_is_enabled_for($db, $scopeModuleType, $scopeSupplier);
        }
        return true;
    }
    return true; // all other gateways unaffected
}));

// FIND DEFAULT GATEWAY
$defaultGatewayId = '';
foreach ($paymentGateways as $gateway) {
    $isDefault = $gateway['is_default'] ?? 0;
    $isActive = ($gateway['active'] ?? 0) == 1;
    
    if ($isActive && $isDefault == 1) {
        $defaultGatewayId = (string)$gateway['id'];
        break;
    }
}
// FALLBACK TO FIRST GATEWAY IF NO DEFAULT SET
if (empty($defaultGatewayId) && !empty($paymentGateways)) {
    $firstGateway = reset($paymentGateways);
    $defaultGatewayId = (string)($firstGateway['id'] ?? '');
}

?>

<!-- ============================================================================ -->
<!-- PAYMENT METHODS CARD -->
<!-- ============================================================================ -->
<div class="card p-0 mb-5" x-data="{ paymentCollapsed: false }">
    <div class="card-header cursor-pointer" @click="paymentCollapsed = !paymentCollapsed">
        <div>
            <span class="card-header-icon text-[18px]">payment</span>
            <h3><?= T::payment_methods ?? 'Payment Methods' ?></h3>
        </div>
        <div class="flex items-center gap-2">
            <span class="material-symbols-outlined text-gray-600 text-[20px] transition-transform duration-300" :class="paymentCollapsed ? '' : 'rotate-180'">keyboard_arrow_down</span>
        </div>
    </div>
    <div class="card-body" x-show="!paymentCollapsed" x-collapse>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <?php foreach ($paymentGateways as $index => $gateway):
                    if ($gateway['active'] != 1) continue;
                    $gatewayId = (string)$gateway['id'];
                ?>
                    <!-- ============================================================================ -->
                    <!-- PAYMENT GATEWAY OPTION - INDIVIDUAL RADIO ITEM -->
                    <!-- ============================================================================ -->
                    <div class="radio-item">
                        <div class="w-full border rounded-lg p-2 pb-2 transition-all duration-200 cursor-pointer hover:border-primary-500 hover:bg-slate-50"
                             :class="formData.selected_payment === '<?= $gatewayId ?>' ? 'border-blue-500 bg-blue-50 shadow-sm ring-1 ring-blue-200' : 'border-gray-200 hover:border-gray-300 bg-white'"
                             @click="formData.selected_payment = '<?= $gatewayId ?>'">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center flex-1">
                                    <!-- CUSTOM RADIO BUTTON -->
                                    <div class="radio-container mx-3">
                                        <input type="radio"
                                               id="payment_<?= $gatewayId ?>"
                                               name="payment"
                                               class="radio-input"
                                               value="<?= $gatewayId ?>"
                                               x-model="formData.selected_payment"
                                               :checked="formData.selected_payment === '<?= $gatewayId ?>'">
                                        <div class="radio-custom"
                                             :class="formData.selected_payment === '<?= $gatewayId ?>' ? 'border-blue-500' : 'border-gray-300'">
                                            <div class="radio-dot"
                                                 :class="formData.selected_payment === '<?= $gatewayId ?>' ? '!bg-blue-500' : ''"></div>
                                        </div>
                                    </div>

                                    <!-- GATEWAY TYPE AND NAME -->
                                    <div class="flex-1">
                                        <?php if (!empty($gateway['type'])): ?>
                                            <label for="payment_<?= $gatewayId ?>" class="cursor-pointer block">
                                                <div class="font-semibold text-gray-900 text-base">
                                                    <?= htmlspecialchars(ucwords(str_replace('_', ' ', $gateway['type']))) ?>
                                                </div>
                                            </label>
                                            <div class="text-sm text-gray-600 mt-0">
                                                <?= htmlspecialchars(getGatewayDisplayName($gateway)) ?>
                                            </div>
                                        <?php else: ?>
                                            <label for="payment_<?= $gatewayId ?>" class="cursor-pointer block">
                                                <div class="font-semibold text-gray-900 text-base">
                                                    <?= htmlspecialchars(getGatewayDisplayName($gateway)) ?>
                                                </div>
                                            </label>
                                        <?php endif; ?>
                                        <?php /* Gateway note hidden on the customer booking page (was exposing test-card / internal notes).
                                        if (!empty($gateway['note'])): ?>
                                            <p class="text-xs text-gray-500 mt-1"><?= htmlspecialchars($gateway['note']) ?></p>
                                        <?php endif; */ ?>
                                    </div>
                                </div>

                                <!-- GATEWAY ICON -->
                                <div class="flex items-center me-3">
                                    <span class="material-symbols-outlined text-2xl text-gray-400">payment</span>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php
                // WALLET NUDGE (guests only): wallet is filtered out of the gateway list
                // for a guest (actor rule — only funded customers/agents can spend wallet).
                // Offer a one-line path to sign in and unlock it WITHOUT leaving checkout,
                // by flipping the guest-auth card into its inline login mode (quickLogin()).
                $pmUserLoggedIn = isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
                if (!$pmUserLoggedIn):
                ?>
                <div class="md:col-span-2">
                    <button type="button"
                            class="w-full flex items-center justify-center gap-2 text-sm text-blue-600 hover:text-blue-700 border border-dashed border-blue-200 hover:border-blue-300 rounded-lg py-2.5 transition-colors"
                            @click="(function(){
                                var c = document.querySelector('[x-data*=&quot;bookingAuth&quot;]');
                                if (c && window.Alpine) {
                                    var d = window.Alpine.$data(c);
                                    if (d) { d.bookingType = 'login'; d.guestCollapsed = false; }
                                    c.scrollIntoView({ behavior: 'smooth', block: 'center' });
                                }
                            })()">
                        <span class="material-symbols-outlined text-base">account_balance_wallet</span>
                        <span><?= defined('T::login_to_pay_with_wallet') ? T::login_to_pay_with_wallet : 'Have a wallet? Log in to pay from your balance' ?></span>
                    </button>
                </div>
                <?php endif; ?>

                <?php if (empty($paymentGateways)): ?>
                    <!-- ============================================================================ -->
                    <!-- EMPTY STATE - NO PAYMENT METHODS AVAILABLE -->
                    <!-- ============================================================================ -->
                    <div class="text-center py-8 text-gray-500">
                        <span class="material-symbols-outlined text-4xl mb-2 block">payment</span>
                        <p><?= T::no_payment_methods_available ?? 'No payment methods available at the moment.' ?></p>
                    </div>
                <?php endif; ?>
        </div>
    </div>
</div>

<script>
// Expose a gateway id -> {name,type} map so a host page (e.g. the booking page's
// one-page checkout) can tell whether the selected gateway supports the inline
// Paystack popup, without re-querying. Names are lowercased for easy matching.
window.__gwById = (window.__gwById || {});
<?php foreach ($paymentGateways as $__gw): ?>
window.__gwById['<?= (string) $__gw['id'] ?>'] = { name: '<?= strtolower(trim((string) ($__gw['name'] ?? ''))) ?>', type: '<?= strtolower(trim((string) ($__gw['type'] ?? ''))) ?>' };
<?php endforeach; ?>

// DEBUG: Payment Methods Script
document.addEventListener('DOMContentLoaded', function() {
    console.log('DEBUG - Payment Methods Loaded');
    console.log('DEBUG - Available radio inputs:');
    const radios = document.querySelectorAll('input[name="payment"]');
    radios.forEach((radio, idx) => {
        console.log(`  Radio ${idx}: value="${radio.value}", type="${typeof radio.value}"`);
    });
});
</script>