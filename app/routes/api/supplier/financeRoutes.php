<?php
// ============================================================================
// app/routes/api/supplier/financeRoutes.php
// GlobiaStay OS mobile — P4 money back-office (READ-FIRST).
//   WALLET / PAYOUTS
//     GET  /wallet                      balances + recent ledger
//     GET  /payouts                     available + requests + bank accounts
//     POST /payouts/request             request a payout (RESERVES, not sends)
//     GET  /bank-accounts/banks?country= bank list (Paystack)
//     POST /bank-accounts/resolve       resolve account name (Paystack)
//     POST /bank-accounts               add a bank account
//   LEDGERS (read)
//     GET  /settlement                  earnings statement + chargebacks
//     GET  /ar                          receivables ageing
//     GET  /ap                          vendor invoices
//     POST /ap/invoices/{id}/approve    approve a draft (posts GL liability)
//     GET  /finance                     trial balance / P&L / balance sheet
//     GET  /treasury                    cash accounts + balances
//     GET  /trust                       client-money bonds
//     GET  /corporate                   city-ledger accounts
//     GET  /tax                         tax profiles + report
//
// Thin wrappers. Scope decision: the money back-office is READ on the phone; the
// only writes exposed are (1) payout REQUEST — verified to RESERVE funds only
// (admin approve/send stays off mobile), (2) bank-account add/resolve, and
// (3) AP invoice approve — verified fully guarded (FOR UPDATE + draft-only +
// balanced GL that rolls back on failure). Manual GL journals, treasury
// movements/transfers, trust release/fee, AR receive/writeoff, chargebacks and
// payout approval are DESKTOP-ONLY and intentionally not exposed here.
// RBAC via supplier_can_orgwide (org money) per module.
// ============================================================================
@$SECURE or die('Access Denied!');

require_once __DIR__ . '/_supplier_api.php';

if (!function_exists('_supplier_api_fin_auth')) {
    /** Authenticate, require an orgwide money permission, return [owner, org]. */
    function _supplier_api_fin_auth($db, string $module, string $action): array
    {
        $auth  = supplier_api_authenticate($db);
        $owner = (string) $auth['ctx']['owner'];
        if (!supplier_can_orgwide($db, $module, $action)) {
            supplier_api_json(['status' => false, 'message' => 'You do not have access to this.'], 403);
        }
        $org = function_exists('supplier_org_for_owner') ? (int) supplier_org_for_owner($db, $owner) : 0;
        return [$owner, $org];
    }
}

// ===== WALLET ================================================================

$router->get('/api/supplier/wallet', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);          // owner-level; wallet is the owner's
    $owner = (string) $auth['ctx']['owner'];
    $wallets = [];
    try {
        foreach ($db->select('wallets', ['currency', 'balance', 'kind'], ['user_id' => $owner]) ?: [] as $w) {
            $wallets[] = [
                'currency' => (string) ($w['currency'] ?? ''),
                'balance'  => round((float) ($w['balance'] ?? 0), 2),
                'kind'     => (string) ($w['kind'] ?? ''),
            ];
        }
    } catch (\Throwable $e) { error_log('supplier api wallet: ' . $e->getMessage()); }
    $ledger = [];
    try {
        $rows = $db->select('wallet_ledger',
            ['direction', 'amount', 'balance_after', 'currency', 'reason', 'note', 'created_at'],
            ['user_id' => $owner, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 50]) ?: [];
        foreach ($rows as $r) {
            $ledger[] = [
                'direction'     => (string) ($r['direction'] ?? ''),
                'amount'        => round((float) ($r['amount'] ?? 0), 2),
                'balance_after' => round((float) ($r['balance_after'] ?? 0), 2),
                'currency'      => (string) ($r['currency'] ?? ''),
                'reason'        => (string) ($r['reason'] ?? ($r['note'] ?? '')),
                'created_at'    => (string) ($r['created_at'] ?? ''),
            ];
        }
    } catch (\Throwable $e) { error_log('supplier api wallet ledger: ' . $e->getMessage()); }
    supplier_api_json(['status' => true, 'data' => ['wallets' => $wallets, 'ledger' => $ledger]]);
});

// ===== PAYOUTS ===============================================================

$router->get('/api/supplier/payouts', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    $available = function_exists('supplier_payable_available') ? supplier_payable_available($db, $owner) : [];
    $summary   = function_exists('supplier_earning_summary') ? supplier_earning_summary($db, $owner) : [];
    $accounts  = function_exists('supplier_bank_accounts_for_owner') ? supplier_bank_accounts_for_owner($db, $owner) : [];
    $settings  = function_exists('supplier_payout_settings') ? supplier_payout_settings($db) : ['enabled' => false];
    $requests = [];
    try {
        $rows = $db->select('supplier_payouts',
            ['id', 'amount', 'fee', 'currency', 'state', 'bank_name', 'account_number', 'created_at'],
            ['owner_user_id' => $owner, 'ORDER' => ['id' => 'DESC'], 'LIMIT' => 50]) ?: [];
        foreach ($rows as $r) {
            $requests[] = [
                'id'       => (int) $r['id'],
                'amount'   => round((float) $r['amount'], 2),
                'fee'      => round((float) ($r['fee'] ?? 0), 2),
                'currency' => (string) $r['currency'],
                'state'    => (string) $r['state'],
                'bank'     => trim((string) ($r['bank_name'] ?? '') . ' ' . (string) ($r['account_number'] ?? '')),
                'created_at' => (string) $r['created_at'],
            ];
        }
    } catch (\Throwable $e) { error_log('supplier api payouts: ' . $e->getMessage()); }

    // Available payable per currency (sum of unreserved 'available' earnings).
    $payable = [];
    foreach ((array) $available as $a) {
        $cur = strtoupper((string) ($a['currency'] ?? ''));
        if ($cur === '') { continue; }
        $payable[$cur] = ($payable[$cur] ?? 0) + (float) ($a['net_amount'] ?? 0);
    }
    $payableOut = [];
    foreach ($payable as $cur => $amt) { $payableOut[] = ['currency' => $cur, 'available' => round($amt, 2)]; }

    $acctOut = array_map(fn($x) => [
        'id'             => (int) ($x['id'] ?? 0),
        'bank_name'      => (string) ($x['bank_name'] ?? ''),
        'account_number' => (string) ($x['account_number'] ?? ''),
        'account_name'   => (string) ($x['account_name'] ?? ($x['verified_name'] ?? '')),
        'is_default'     => (int) ($x['is_default'] ?? 0) === 1,
    ], (array) $accounts);

    supplier_api_json(['status' => true, 'data' => [
        'enabled'   => !empty($settings['enabled']),
        'payable'   => $payableOut,
        'summary'   => $summary,
        'accounts'  => $acctOut,
        'requests'  => $requests,
    ]]);
});

$router->post('/api/supplier/payouts/request', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (empty($auth['ctx']['is_owner'])) {
        supplier_api_json(['status' => false, 'message' => 'Only the account owner can request a payout.'], 403);
    }
    $in = supplier_api_body();
    $amount   = round((float) ($in['amount'] ?? 0), 2);
    $currency = strtoupper(trim((string) ($in['currency'] ?? 'NGN')));
    $acctId   = (int) ($in['account_id'] ?? 0);
    if ($amount <= 0) { supplier_api_json(['status' => false, 'message' => 'Enter a positive amount.'], 422); }
    if (!function_exists('supplier_payout_request')) {
        supplier_api_json(['status' => false, 'message' => 'Payouts are unavailable.'], 503);
    }
    // Server-side rules gate (enabled / min-max / caps / available balance) + fee.
    $fee = 0.0;
    if (function_exists('supplier_payout_precheck')) {
        $pre = supplier_payout_precheck($db, $owner, $amount, $currency);
        if (empty($pre['ok'])) { supplier_api_json(['status' => false, 'message' => (string) ($pre['message'] ?? 'Payout not allowed.')], 422); }
        $fee = (float) ($pre['fee'] ?? 0);
    }
    // Resolve the chosen bank account (snapshot) for the destination.
    $opts = ['fee' => $fee];
    if ($acctId > 0 && function_exists('supplier_bank_accounts_for_owner')) {
        foreach (supplier_bank_accounts_for_owner($db, $owner) as $a) {
            if ((int) ($a['id'] ?? 0) === $acctId) { $opts['account'] = $a; break; }
        }
    }
    $res = supplier_payout_request($db, $owner, $amount, $currency, $opts);
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => [
        'payout_id' => (int) ($res['payout_id'] ?? 0),
        'message'   => (string) ($res['message'] ?? ($ok ? 'Payout requested.' : 'Could not request a payout.')),
    ]], $ok ? 200 : 422);
});

// ===== BANK ACCOUNTS =========================================================

$router->get('/api/supplier/bank-accounts/banks', function () use ($SECURE, $db) {
    supplier_api_authenticate($db);
    $country = (string) ($_GET['country'] ?? 'NG');
    $res = function_exists('supplier_payout_bank_list') ? supplier_payout_bank_list($db, $country) : ['ok' => false, 'banks' => []];
    supplier_api_json(['status' => !empty($res['ok']), 'data' => ['banks' => (array) ($res['banks'] ?? [])]]);
});

$router->post('/api/supplier/bank-accounts/resolve', function () use ($SECURE, $db) {
    supplier_api_authenticate($db);
    $in = supplier_api_body();
    $res = function_exists('supplier_payout_resolve_account')
        ? supplier_payout_resolve_account($db, (string) ($in['bank_code'] ?? ''), (string) ($in['account_number'] ?? ''))
        : ['ok' => false, 'message' => 'Unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => [
        'account_name' => (string) ($res['account_name'] ?? ''),
        'message'      => (string) ($res['message'] ?? ''),
    ]], $ok ? 200 : 422);
});

$router->post('/api/supplier/bank-accounts', function () use ($SECURE, $db) {
    $auth  = supplier_api_authenticate($db);
    $owner = (string) $auth['ctx']['owner'];
    if (empty($auth['ctx']['is_owner'])) {
        supplier_api_json(['status' => false, 'message' => 'Only the account owner can add a bank account.'], 403);
    }
    $in = supplier_api_body();
    $res = function_exists('supplier_bank_account_add')
        ? supplier_bank_account_add($db, $owner, [
            'name'           => (string) ($in['name'] ?? ''),
            'country'        => (string) ($in['country'] ?? 'NG'),
            'bank_code'      => (string) ($in['bank_code'] ?? ''),
            'account_number' => (string) ($in['account_number'] ?? ''),
            'make_default'   => !empty($in['make_default']),
          ])
        : ['ok' => false, 'message' => 'Unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => [
        'account_id' => (int) ($res['account_id'] ?? 0),
        'message'    => (string) ($res['message'] ?? ''),
    ]], $ok ? 200 : 422);
});

// ===== SETTLEMENT (read) =====================================================

$router->get('/api/supplier/settlement', function () use ($SECURE, $db) {
    [$owner] = _supplier_api_fin_auth($db, 'settlement', 'view');
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : date('Y-m-01');
    $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : date('Y-m-d');
    $cur  = strtoupper((string) ($_GET['currency'] ?? 'NGN'));
    $stmt = function_exists('supplier_settlement_statement') ? supplier_settlement_statement($db, $owner, $cur, $from, $to) : [];
    $cbs  = function_exists('supplier_chargebacks_for_owner') ? supplier_chargebacks_for_owner($db, $owner) : [];
    supplier_api_json(['status' => true, 'data' => [
        'from' => $from, 'to' => $to, 'currency' => $cur,
        'statement'   => $stmt,
        'chargebacks' => array_map(fn($c) => [
            'invoice_id' => (string) ($c['invoice_id'] ?? ''),
            'amount'     => round((float) ($c['amount'] ?? 0), 2),
            'state'      => (string) ($c['state'] ?? ''),
            'reason'     => (string) ($c['reason'] ?? ''),
            'created_at' => (string) ($c['created_at'] ?? ''),
        ], (array) $cbs),
    ]]);
});

// ===== AR (read) =============================================================

$router->get('/api/supplier/ar', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_fin_auth($db, 'ar', 'view');
    $ageing = ($org > 0 && function_exists('ar_ext_ageing')) ? ar_ext_ageing($db, $org) : [];
    supplier_api_json(['status' => true, 'data' => $ageing]);
});

// ===== AP (read + approve) ===================================================

$router->get('/api/supplier/ap', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_fin_auth($db, 'ap', 'view');
    $rows = ($org > 0 && function_exists('ap_invoices_list')) ? ap_invoices_list($db, $org) : [];
    $out = array_map(fn($i) => [
        'id'         => (int) ($i['id'] ?? 0),
        'reference'  => (string) ($i['reference'] ?? ''),
        'vendor'     => (string) ($i['vendor_name'] ?? ($i['vendor'] ?? '')),
        'amount'     => round((float) ($i['amount'] ?? 0), 2),
        'currency'   => (string) ($i['currency'] ?? ''),
        'status'     => (string) ($i['status'] ?? ''),
        'issue_date' => (string) ($i['issue_date'] ?? ''),
        'due_date'   => (string) ($i['due_date'] ?? ''),
    ], (array) $rows);
    supplier_api_json(['status' => true, 'data' => ['invoices' => $out]]);
});

$router->post('/api/supplier/ap/invoices/([0-9]+)/approve', function ($invId) use ($SECURE, $db) {
    [, $org] = _supplier_api_fin_auth($db, 'ap', 'edit');
    $res = ($org > 0 && function_exists('ap_invoice_approve')) ? ap_invoice_approve($db, $org, (int) $invId) : ['ok' => false, 'message' => 'Unavailable.'];
    $ok = !empty($res['ok']);
    supplier_api_json(['status' => $ok, 'data' => [
        'invoice_id' => (int) $invId, 'message' => (string) ($res['message'] ?? ''),
    ]], $ok ? 200 : 422);
});

// ===== FINANCE (read) ========================================================

$router->get('/api/supplier/finance', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_fin_auth($db, 'gl', 'view');
    $fin = ($org > 0 && function_exists('gl_financial_summary')) ? gl_financial_summary($db, $org) : [];
    supplier_api_json(['status' => true, 'data' => $fin]);
});

// ===== TREASURY (read) =======================================================

$router->get('/api/supplier/treasury', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_fin_auth($db, 'treasury', 'view');
    $rows = ($org > 0 && function_exists('treasury_accounts_list')) ? treasury_accounts_list($db, $org) : [];
    $out = array_map(fn($a) => [
        'id'       => (int) ($a['id'] ?? 0),
        'name'     => (string) ($a['name'] ?? ''),
        'kind'     => (string) ($a['kind'] ?? ($a['type'] ?? '')),
        'currency' => (string) ($a['currency'] ?? ''),
        'balance'  => round((float) ($a['balance'] ?? 0), 2),
    ], (array) $rows);
    supplier_api_json(['status' => true, 'data' => ['accounts' => $out]]);
});

// ===== TRUST (read) ==========================================================

$router->get('/api/supplier/trust', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_fin_auth($db, 'corporate', 'view');
    $rows = ($org > 0 && function_exists('trust_bond_list')) ? trust_bond_list($db, $org) : [];
    $out = array_map(fn($b) => [
        'id'       => (int) ($b['id'] ?? 0),
        'party'    => (string) ($b['party'] ?? ($b['name'] ?? '')),
        'amount'   => round((float) ($b['amount'] ?? 0), 2),
        'held'     => round((float) ($b['held'] ?? ($b['balance'] ?? 0)), 2),
        'currency' => (string) ($b['currency'] ?? ''),
        'status'   => (string) ($b['status'] ?? ''),
    ], (array) $rows);
    supplier_api_json(['status' => true, 'data' => ['bonds' => $out]]);
});

// ===== CORPORATE (read) ======================================================

$router->get('/api/supplier/corporate', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_fin_auth($db, 'corporate', 'view');
    $rows = ($org > 0 && function_exists('corp_list')) ? corp_list($db, $org) : [];
    $out = array_map(fn($c) => [
        'id'      => (int) ($c['id'] ?? 0),
        'name'    => (string) ($c['name'] ?? ''),
        'type'    => (string) ($c['type'] ?? ''),
        'status'  => (string) ($c['status'] ?? ''),
        'balance' => round((float) ($c['balance'] ?? 0), 2),
        'credit_limit' => round((float) ($c['credit_limit'] ?? 0), 2),
    ], (array) $rows);
    supplier_api_json(['status' => true, 'data' => ['accounts' => $out]]);
});

// ===== TAX (read) ============================================================

$router->get('/api/supplier/tax', function () use ($SECURE, $db) {
    [, $org] = _supplier_api_fin_auth($db, 'tax', 'view');
    $profiles = ($org > 0 && function_exists('tax_ext_profiles')) ? tax_ext_profiles($db, $org) : [];
    $from = date('Y-m-01'); $to = date('Y-m-d');
    $report = ($org > 0 && function_exists('tax_ext_report')) ? tax_ext_report($db, $org, $from, $to) : [];
    $out = array_map(fn($p) => [
        'id'      => (int) ($p['id'] ?? 0),
        'name'    => (string) ($p['name'] ?? ''),
        'rate'    => round((float) ($p['rate'] ?? ($p['rate_pct'] ?? 0)), 2),
        'mode'    => (string) ($p['mode'] ?? ''),
        'active'  => (int) ($p['active'] ?? 0) === 1,
    ], (array) $profiles);
    supplier_api_json(['status' => true, 'data' => ['profiles' => $out, 'report' => $report]]);
});
