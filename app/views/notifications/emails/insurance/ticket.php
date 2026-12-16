<?php
/**
 * INSURANCE VOUCHER — Travel Insurance Confirmation (NO PRICE). Shared ticket base.
 *
 * A travel-insurance booking is a POLICY record, not a travel credential — the
 * document reflects that: plan, insurer, coverage (sum insured + area), the
 * covered trip window, the policy/reference number, and the insured persons.
 * Price-free by design (the priced invoice is a separate document).
 *
 * Reads BOTH stored shapes so the voucher is complete regardless of how the
 * booking was made:
 *   • storefront flow (insurance/bookingRoutes.php): plan_name, provider_label,
 *     coverage_amount, coverage_details, duration_days, region, travellers (count)
 *   • admin-created flow: plan_name, provider, coverage, coverage_area,
 *     trip_start, trip_end, travellers_count, policy_number
 *
 * Vars from GENERATE_BOOKING_PDF: $booking,$bookingData,$settings,$businessName,
 *   $businessEmail,$businessPhone,$siteUrl,$wlPdfLogo,$pdfLogoSrc,$agentBrandColors,
 *   $bookingDate.
 */
if (!isset($SECURE)) die('Direct access not permitted');
require_once __DIR__ . '/../_ticket_base.php';

$e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
$invoiceId = (string) ($booking['invoice_id'] ?? '');

// Policy / reference number: prefer an explicit policy number, then the PNR, then
// the stored booking_data policy_number. A confirmed/paid policy shows "Active".
$policyNo = trim((string) ($bookingData['policy_number'] ?? ($booking['pnr'] ?? '')));
$payStatus = strtolower((string) ($booking['payment_status'] ?? ''));
$bookStatus = strtolower((string) ($booking['booking_status'] ?? ''));
$isActive = $policyNo !== '' || $payStatus === 'paid' || $bookStatus === 'confirmed';

// ---- Plan + insurer --------------------------------------------------------
$planName = (string) ($bookingData['plan_name'] ?? ($bookingData['title'] ?? 'Travel Insurance'));
$insurer  = trim((string) ($bookingData['provider_label'] ?? ($bookingData['provider'] ?? '')));

// ---- Coverage: a sum-insured amount (string OR number) + an area/region ----
$coverageAmount = $bookingData['coverage_amount'] ?? ($bookingData['coverage'] ?? '');
if (is_array($coverageAmount)) { $coverageAmount = $coverageAmount['label'] ?? ($coverageAmount['amount'] ?? ''); }
$coverageAmount = trim((string) $coverageAmount);
$coverageArea = trim((string) ($bookingData['coverage_area'] ?? ($bookingData['region'] ?? '')));
$coverageDetails = trim((string) ($bookingData['coverage_details'] ?? ''));

// ---- Covered trip window ---------------------------------------------------
$tripStartRaw = (string) ($bookingData['trip_start'] ?? '');
$tripEndRaw   = (string) ($bookingData['trip_end'] ?? '');
$fmt = function ($d) { $d = trim((string) $d); return $d !== '' && strtotime($d) ? date('D, d M Y', strtotime($d)) : ''; };
$tripStart = $fmt($tripStartRaw);
$tripEnd   = $fmt($tripEndRaw);
$durationDays = (int) ($bookingData['duration_days'] ?? 0);
if ($tripStart !== '' && $tripEnd !== '') {
    $tripWindow = $tripStart . ' &rarr; ' . $tripEnd;
} elseif ($durationDays > 0) {
    $tripWindow = $durationDays . ' day' . ($durationDays === 1 ? '' : 's') . ' of cover';
} else {
    $tripWindow = 'As per policy';
}

// ---- Insured persons -------------------------------------------------------
// travellers may be a COUNT (int) or a LIST (array of people). Prefer the list
// from the row's travellers column; fall back to the booking contact.
$insured = json_decode((string) ($booking['travellers'] ?? '[]'), true);
if (!is_array($insured) || empty($insured)) { $insured = []; }
// booking_data.travellers can be a count (storefront) — ignore when numeric.
if (empty($insured) && is_array($bookingData['travellers'] ?? null)) {
    $insured = $bookingData['travellers'];
}
if (empty($insured)) {
    $insured = [['first_name' => $booking['first_name'] ?? '', 'last_name' => $booking['last_name'] ?? '']];
}
$travellersCount = (int) ($bookingData['travellers_count'] ?? ($bookingData['travellers'] ?? 0));
if ($travellersCount < 1) { $travellersCount = count($insured); }

ob_start();
?>
<div class="sec-h">Policy</div>
<div class="card">
    <div class="card-top"><table><tr>
        <td class="card-title"><?= $e($planName) ?></td>
        <td style="text-align:right;"><?php if ($insurer !== ''): ?><span class="tag"><?= $e(strtoupper($insurer)) ?></span><?php endif; ?></td>
    </tr></table></div>
    <div class="card-body"><table><tr>
        <td style="width:50%;">
            <div class="k">Coverage</div>
            <div class="mid"><?= $e($coverageAmount !== '' ? $coverageAmount : 'As per plan') ?></div>
            <?php if ($coverageArea !== ''): ?><div class="vs"><?= $e($coverageArea) ?></div><?php endif; ?>
        </td>
        <td style="width:50%; text-align:right;">
            <div class="k">Covered Trip</div>
            <div class="mid"><?= $tripWindow /* pre-escaped / contains &rarr; */ ?></div>
        </td>
    </tr></table></div>
    <div class="cardfoot">
        <span class="fic">INSURED</span> <b><?= (int) $travellersCount ?></b> &nbsp;&middot;&nbsp;
        <span class="fic">STATUS</span> <b><?= $isActive ? 'Active' : 'Processing' ?></b>
    </div>
</div>

<?php if ($coverageDetails !== ''): ?>
<div class="sec-h">What's covered</div>
<table class="infotable"><tr><td><div class="vs"><?= $e($coverageDetails) ?></div></td></tr></table>
<?php endif; ?>

<div class="sec-h">Insured Person<?= $travellersCount === 1 ? '' : 's' ?></div>
<table class="infotable">
    <?php foreach ($insured as $p):
        if (!is_array($p)) { continue; }
        $fn = trim((string) ($p['first_name'] ?? ''));
        $ln = trim((string) ($p['last_name'] ?? ''));
        $dob = trim((string) ($p['dob'] ?? $p['date_of_birth'] ?? ''));
        $pp = trim((string) ($p['passport_number'] ?? $p['passport'] ?? ''));
        $name = trim($fn . ' ' . $ln);
    ?>
    <tr>
        <td style="width:64%;">
            <div class="v"><?= $e($name !== '' ? $name : 'Insured traveller') ?></div>
            <?php if ($dob !== '' && strtotime($dob)): ?><div class="vs">DOB <?= $e(date('d M Y', strtotime($dob))) ?></div><?php endif; ?>
        </td>
        <td style="width:36%; text-align:right;">
            <?php if ($pp !== ''): ?><span class="k">Passport&nbsp;&nbsp;</span><span class="v" style="font-size:8pt;"><?= $e($pp) ?></span><?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
</table>
<?php
$bodyHtml = ob_get_clean();

echo goglobia_ticket_render([
    'booking' => $booking, 'bookingData' => $bookingData, 'settings' => $settings,
    'businessName' => $businessName, 'businessEmail' => $businessEmail, 'businessPhone' => $businessPhone,
    'siteUrl' => $siteUrl, 'wlPdfLogo' => $wlPdfLogo, 'pdfLogoSrc' => ($pdfLogoSrc ?? ''), 'agentBrandColors' => $agentBrandColors,
    'bookingDate' => $bookingDate,
    'docTitle' => 'Insurance Policy', 'docSub' => 'Travel Insurance · Confirmation',
    'statusOk' => $isActive, 'statusOkText' => 'Active', 'statusPendText' => 'Processing',
    'refPrimaryLabel' => 'Policy / Ref', 'refPrimaryValue' => $policyNo,
    'refPrimaryHint' => 'Quote this when you make a claim',
    'managePath' => 'booking/',
    'bodyHtml' => $bodyHtml,
    'guidanceTitle' => 'If you need to claim',
    'guidanceItems' => [
        'Keep this voucher and your policy/reference number — you will need them to make a claim.',
        'Contact our support line as soon as possible after any incident; keep all receipts, reports and medical documents.',
        'This voucher confirms your cover summary — the full policy wording and claim conditions govern what is payable.',
    ],
    'footerNote' => 'This voucher confirms your travel-insurance cover. Prices and payment details appear on your separate invoice/receipt. Cover is subject to the full policy terms and conditions.',
]);
