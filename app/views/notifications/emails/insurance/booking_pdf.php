<?php
/**
 * INSURANCE INVOICE / RECEIPT (WITH PRICE) — premium, on the shared invoice base.
 *
 * The priced money document for a travel-insurance booking. Builds a compact
 * policy summary (plan + insurer + coverage + trip window) + insured-person
 * list, then feeds the premium _invoice_base.php (header band, bill-to,
 * line-item price block, payment status + method, notes).
 *
 * Financials are computed + currency-converted by GENERATE_BOOKING_PDF and passed
 * in ($rawTotal,$totalAmount,$taxAmount,$subtotalAmount,$currency,$statusText,…) —
 * we only DISPLAY them, never re-price here. Mirrors the per-person × count
 * display used by the visa invoice.
 *
 * Reads BOTH stored shapes (storefront bookingRoutes + admin-created) — see the
 * matching insurance/ticket.php for the field map.
 *
 * Vars: $booking,$bookingData,$settings,$businessName,$businessEmail,$businessPhone,
 *   $siteUrl,$wlPdfLogo,$pdfLogoSrc,$agentBrandColors,$currency,$language,
 *   $rawTotal,$totalAmount,$taxAmount,$subtotalAmount,$bookingDate,$travellersData.
 */
if (!isset($SECURE)) die('Direct access not permitted');
require_once __DIR__ . '/../_invoice_base.php';

$e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
$invoiceId = (string) ($booking['invoice_id'] ?? '');
$lang = $language ?? 'en';
$T = function ($key, $fallback = '') use ($lang) {
    if (function_exists('translateTo')) { $v = translateTo($key, $lang); if ($v !== '' && $v !== $key) { return $v; } }
    return $fallback !== '' ? $fallback : ucwords(str_replace('_', ' ', $key));
};

// ---- Plan / insurer / coverage / trip --------------------------------------
$planName = (string) ($bookingData['plan_name'] ?? ($bookingData['title'] ?? 'Travel Insurance'));
$insurer  = trim((string) ($bookingData['provider_label'] ?? ($bookingData['provider'] ?? '')));

$coverageAmount = $bookingData['coverage_amount'] ?? ($bookingData['coverage'] ?? '');
if (is_array($coverageAmount)) { $coverageAmount = $coverageAmount['label'] ?? ($coverageAmount['amount'] ?? ''); }
$coverageAmount = trim((string) $coverageAmount);
$coverageArea = trim((string) ($bookingData['coverage_area'] ?? ($bookingData['region'] ?? '')));
$coverageDetails = trim((string) ($bookingData['coverage_details'] ?? ''));
$policyNo = trim((string) ($bookingData['policy_number'] ?? ($booking['pnr'] ?? '')));

$fmt = function ($d) { $d = trim((string) $d); return $d !== '' && strtotime($d) ? date('D, M d, Y', strtotime($d)) : ''; };
$tripStart = $fmt($bookingData['trip_start'] ?? '');
$tripEnd   = $fmt($bookingData['trip_end'] ?? '');
$durationDays = (int) ($bookingData['duration_days'] ?? 0);
if ($tripStart !== '' && $tripEnd !== '') {
    $tripWindow = $tripStart . ' &rarr; ' . $tripEnd;
} elseif ($durationDays > 0) {
    $tripWindow = $durationDays . ' ' . $T('days_of_cover', 'day(s) of cover');
} else {
    $tripWindow = $T('as_per_policy', 'As per policy');
}

// ---- Insured persons (list from the row, else booking_data, else contact) ---
$insured = is_array($travellersData ?? null) && !empty($travellersData) ? $travellersData : [];
if (empty($insured) && is_array($bookingData['travellers'] ?? null)) { $insured = $bookingData['travellers']; }
if (empty($insured)) {
    $insured = [['first_name' => $booking['first_name'] ?? '', 'last_name' => $booking['last_name'] ?? '']];
}
$insuredCount = (int) ($bookingData['travellers_count'] ?? ($bookingData['travellers'] ?? 0));
if ($insuredCount < 1) { $insuredCount = count($insured); }

// ---- HERO: policy summary --------------------------------------------------
ob_start(); ?>
<div class="hero"><table><tr>
    <td style="width:62%;">
        <div class="k"><?= $e($T('plan', 'Plan')) ?></div>
        <div class="mid" style="margin-top:2pt;"><?= $e($planName) ?></div>
        <?php if ($insurer !== ''): ?>
        <div class="vs" style="margin-top:4pt;"><?= $e($T('insurer', 'Insurer')) ?>: <b><?= $e($insurer) ?></b></div>
        <?php endif; ?>
        <?php if ($coverageAmount !== '' || $coverageArea !== ''): ?>
        <div class="vs" style="margin-top:4pt;"><?= $e($T('coverage', 'Coverage')) ?>: <?= $e(trim($coverageAmount . ($coverageArea !== '' ? ' · ' . $coverageArea : ''), ' ·')) ?></div>
        <?php endif; ?>
    </td>
    <td style="width:38%; text-align:right;">
        <div class="k"><?= $e($T('covered_trip', 'Covered Trip')) ?></div>
        <div class="v" style="margin-top:2pt;"><?= $tripWindow /* contains &rarr; */ ?></div>
        <?php if ($policyNo !== ''): ?>
        <div class="vs" style="margin-top:4pt;"><?= $e($T('policy_number', 'Policy / Ref')) ?>: <b><?= $e($policyNo) ?></b></div>
        <?php endif; ?>
    </td>
</tr></table></div>
<?php
$heroHtml = ob_get_clean();

// ---- BODY: policyholder + insured persons + coverage details ---------------
ob_start();
?>
<div class="sec-h"><?= $e($T('policyholder', 'Policyholder')) ?></div>
<div class="infobox">
    <div class="inforow"><span class="infok"><?= $e($T('name', 'Name')) ?>:</span> <span class="infov"><?= $e(trim((string) ($booking['first_name'] ?? '') . ' ' . (string) ($booking['last_name'] ?? ''))) ?></span></div>
    <div class="inforow"><span class="infok"><?= $e($T('email', 'Email')) ?>:</span> <span class="infov"><?= $e((string) ($booking['email'] ?? '')) ?></span></div>
    <div class="inforow"><span class="infok"><?= $e($T('phone', 'Phone')) ?>:</span> <span class="infov"><?= $e(trim((string) ($booking['phone_country_code'] ?? '') . ' ' . (string) ($booking['phone'] ?? ''))) ?></span></div>
</div>

<?php if (!empty($insured) && (count($insured) > 1 || !empty($insured[0]['passport_number']) || !empty($insured[0]['dob']))): ?>
<div class="sec-h"><?= $e($T('insured_persons', 'Insured Persons')) ?><?= count($insured) > 1 ? ' &middot; ' . count($insured) : '' ?></div>
<?php foreach ($insured as $index => $p):
    if (!is_array($p)) { continue; }
    $nm = trim((string) ($p['title'] ?? '') . ' ' . (string) ($p['first_name'] ?? '') . ' ' . (string) ($p['last_name'] ?? ''));
?>
<div class="card">
    <div class="card-top"><table><tr>
        <td><span class="card-title"><?= $e($T('insured', 'Insured')) ?> <?= (int) $index + 1 ?></span><?= $nm !== '' ? ' <span class="card-sub">' . $e($nm) . '</span>' : '' ?></td>
    </tr></table></div>
    <div class="card-body"><table><tr>
        <td style="width:50%;">
            <div class="k"><?= $e($T('date_of_birth', 'Date of Birth')) ?></div>
            <div class="vs"><?= !empty($p['dob']) ? $e((string) $p['dob']) : (!empty($p['date_of_birth']) ? $e((string) $p['date_of_birth']) : '-') ?></div>
        </td>
        <td style="width:50%;">
            <div class="k"><?= $e($T('passport_number', 'Passport Number')) ?></div>
            <div class="vs"><?= $e((string) ($p['passport_number'] ?? $p['passport'] ?? '-')) ?></div>
        </td>
    </tr></table></div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php if ($coverageDetails !== ''): ?>
<div class="card" style="margin-top:8pt;"><div class="card-body">
    <div class="k" style="margin-bottom:3pt;"><?= $e($T('what_is_covered', "What's covered")) ?></div>
    <div class="vs"><?= nl2br($e($coverageDetails)) ?></div>
</div></div>
<?php endif; ?>
<?php
$bodyHtml = ob_get_clean();

// ---- Price rows (per-person × insured, like the visa invoice) --------------
$pricePerPerson = $bookingData['net_unit'] ?? $bookingData['price_per_person'] ?? $bookingData['price'] ?? 0;
$priceRows = [];
if ((float) ($totalAmount ?? 0) > 0 && (float) $pricePerPerson > 0 && $insuredCount > 1) {
    $priceRows[] = ['label' => $T('premium_per_person', 'Premium Per Person'), 'value' => number_format((float) $pricePerPerson, 2), 'muted' => true];
    $priceRows[] = ['label' => $T('insured_persons', 'Insured Persons'), 'value' => '× ' . (int) $insuredCount, 'muted' => true, 'plain' => true];
}
if ((float) ($taxAmount ?? 0) > 0) {
    $priceRows[] = ['label' => $T('subtotal', 'Subtotal'), 'value' => (string) ($subtotalAmount ?? '0.00'), 'muted' => true];
    $priceRows[] = ['label' => $T('tax', 'Tax'), 'value' => number_format((float) $taxAmount, 2), 'muted' => true];
}

$paid = strtolower((string) ($booking['payment_status'] ?? '')) === 'paid';
$statusText = ucfirst((string) ($booking['payment_status'] ?? ($paid ? 'Paid' : 'Pending')));

echo goglobia_invoice_render([
    'booking' => $booking, 'settings' => $settings,
    'businessName' => $businessName, 'businessEmail' => $businessEmail, 'businessPhone' => $businessPhone,
    'siteUrl' => $siteUrl, 'wlPdfLogo' => $wlPdfLogo, 'pdfLogoSrc' => ($pdfLogoSrc ?? ''), 'agentBrandColors' => $agentBrandColors,
    'bookingDate' => $bookingDate,
    'docTitle' => 'Invoice', 'docSub' => 'Travel Insurance',
    'paid' => $paid, 'statusText' => $statusText,
    'billToName' => trim((string) ($booking['first_name'] ?? '') . ' ' . (string) ($booking['last_name'] ?? '')),
    'billToEmail' => (string) ($booking['email'] ?? ''),
    'billToPhone' => trim('+' . (string) ($booking['phone_country_code'] ?? '') . ' ' . (string) ($booking['phone'] ?? '')),
    'heroHtml' => $heroHtml,
    'bodyHtml' => $bodyHtml,
    'currency' => $currency,
    'priceRows' => $priceRows,
    'totalLabel' => $T('total_amount', 'Total Amount'),
    'totalValue' => (string) ($totalAmount ?? number_format((float) ($rawTotal ?? 0), 2)),
    'paymentMethod' => (string) ($booking['payment_gateway'] ?? ''),
    'notesTitle' => $T('important_information', 'Important information'),
    'notesItems' => array_values(array_filter([
        $T('insurance_policy_notice', 'Your travel-insurance cover is subject to the full policy terms and conditions.'),
        $T('insurance_claim_notice', 'Keep this invoice and your policy/reference number — you will need them to make a claim.'),
        $T('insurance_passport_notice', 'Ensure the insured persons’ details match their travel documents.'),
    ])),
    'footerNote' => $T('automated_voucher_disclaimer', 'This is a computer-generated invoice and is valid without a signature. Your policy document is issued separately.'),
]);
