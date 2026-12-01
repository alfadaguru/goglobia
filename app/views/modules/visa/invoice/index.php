<?php
// ============================================================================
// VISA INVOICE PAGE - Display visa inquiry details
// ============================================================================
@$SECURE or die('Access Denied!');

$getVisaDocumentItems = function ($traveler) {
    $documents = [];
    $documentFields = [
        [
            'key' => 'national_id_front_copy',
            'title' => 'National ID Front Side',
        ],
        [
            'key' => 'national_id_back_copy',
            'title' => 'National ID Back Side',
        ],
        [
            'key' => 'passport_copy',
            'title' => 'Passport Copy',
        ],
    ];

    foreach ($documentFields as $documentField) {
        $documentPath = str_replace('\\', '/', ltrim((string)($traveler[$documentField['key']] ?? ''), '/'));
        if ($documentPath === '' || strpos($documentPath, 'uploads/visa/') !== 0) {
            continue;
        }

        $documents[] = [
            'title' => $documentField['title'],
            'path' => $documentPath,
            'key' => $documentField['key'],
            'extension' => strtolower(pathinfo($documentPath, PATHINFO_EXTENSION)),
        ];
    }

    return $documents;
};
?>

<div class="bg-gray-100 dark:bg-gray-900 min-h-screen py-6">
    <div class="container mx-auto px-4">

        <!-- Breadcrumb -->
        <div class="flex gap-1 items-center text-sm text-gray-500 mb-5">
            <a href="<?= root ?>visa" class="text-slate-600 hover:text-slate-700 text-[13px] font-medium"><?=T::visa?></a>
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24">
                <path fill="currentColor" d="m13.292 12l-4.6-4.6l.708-.708L14.708 12L9.4 17.308l-.708-.708z"/>
            </svg>
            <span class="text-gray-700 text-[13px] font-medium">Visa Inquiry #<?= $invoiceId ?></span>
        </div>

        <!-- SUCCESS MESSAGE -->
        <div class="alert alert-success mb-6" id="successMessage" x-data="{ show: true }" x-show="show" x-transition>
            <span class="material-symbols-outlined">check_circle</span>
            <div>
                <p class="font-semibold">Visa Inquiry Submitted Successfully!</p>
                <p class="text-sm">Our team will review your application and contact you shortly. Inquiry ID: <strong><?= $invoiceId ?></strong></p>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-3">

            <!-- LEFT SIDE - Invoice Details -->
            <div class="lg:col-span-2 space-y-3">

                <!-- INVOICE HEADER CARD -->
                <div class="card p-0">
                    <div class="card-header">
                        <div>
                            <span class="card-header-icon">description</span>
                            <h3>Inquiry Details</h3>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <h4 class="font-semibold text-gray-900 dark:text-gray-100 mb-3">Inquiry Information</h4>
                                <div class="space-y-2 text-sm">
                                    <div class="flex justify-between">
                                        <span class="text-gray-600 dark:text-gray-400">Inquiry ID:</span>
                                        <span class="font-medium">#<?= $invoiceId ?></span>
                                    </div>
                                    <div class="flex justify-between">
                                        <span class="text-gray-600 dark:text-gray-400">Submission Date:</span>
                                        <span class="font-medium"><?= date('d M Y, H:i', strtotime($booking['booking_date'])) ?></span>
                                    </div>
                                    <div class="flex justify-between">
                                        <span class="text-gray-600 dark:text-gray-400">Status:</span>
                                        <span class="badge <?= $booking['booking_status'] === 'confirmed' ? 'badge-success' : 'badge-warning' ?>">
                                            <?= ucfirst($booking['booking_status'] ?: 'pending') ?>
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <h4 class="font-semibold text-gray-900 dark:text-gray-100 mb-3">Applicant Information</h4>
                                <div class="space-y-2 text-sm">
                                    <div class="flex justify-between">
                                        <span class="text-gray-600 dark:text-gray-400">Name:</span>
                                        <span class="font-medium"><?= htmlspecialchars((string)$booking['first_name'].' '.(string)$booking['last_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                    <div class="flex justify-between">
                                        <span class="text-gray-600 dark:text-gray-400">Email:</span>
                                        <span class="font-medium"><?= htmlspecialchars((string)$booking['email'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                    <div class="flex justify-between">
                                        <span class="text-gray-600 dark:text-gray-400">Phone:</span>
                                        <span class="font-medium">+<?= htmlspecialchars((string)$booking['phone_country_code'], ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)$booking['phone'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- VISA DETAILS CARD -->
                <div class="card p-0">
                    <div class="card-header">
                        <div>
                            <span class="card-header-icon">assignment</span>
                            <h3>Visa Requirements</h3>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="flex items-start gap-4 pb-4">
                            <div class="flex-1">
                                <h4 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-3 flex items-center gap-2">
                                    <span class="material-symbols-outlined text-blue-500">public</span>
                                    <?= htmlspecialchars((string) ($bookingData['from_country_name'] ?? '')) ?> to <?= htmlspecialchars((string) ($bookingData['to_country_name'] ?? '')) ?>
                                </h4>

                                <?php
                                    // SPEED-TIER SLA: prefer the SLA frozen at purchase; fall back to a
                                    // live computation for bookings created before this feature.
                                    $__sla = (isset($bookingData['processing_sla']) && is_array($bookingData['processing_sla']))
                                        ? $bookingData['processing_sla']
                                        : (function_exists('visaProcessingSla')
                                            ? visaProcessingSla((string) ($bookingData['processing_speed'] ?? 'standard'), null, null, $booking['booking_date'] ?? null)
                                            : null);
                                ?>
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div class="p-3 bg-gray-50 dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700">
                                        <p class="text-xs text-gray-500 mb-1">Visa Type</p>
                                        <p class="text-sm font-semibold"><?= $bookingData['visa_type_name'] ?? 'General Visa' ?></p>
                                    </div>
                                    <div class="p-3 bg-gray-50 dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700">
                                        <p class="text-xs text-gray-500 mb-1">Processing Time</p>
                                        <p class="text-sm font-semibold"><?= htmlspecialchars((string) ($bookingData['processing_speed_name'] ?? 'Standard')) ?></p>
                                        <?php if ($__sla && !empty($__sla['label'])): ?>
                                            <p class="text-xs text-gray-500 mt-0.5"><?= htmlspecialchars($__sla['label']) ?></p>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="mt-4 space-y-2 text-sm">
                                    <div class="flex items-center gap-2 text-gray-600 dark:text-gray-400">
                                        <span class="material-symbols-outlined text-sm">event</span>
                                        <span>Submission Date: <?= date('d M Y', strtotime($booking['booking_date'])) ?></span>
                                    </div>
                                    <?php if ($__sla && !empty($__sla['est_label'])): ?>
                                    <div class="flex items-center gap-2 text-green-700 dark:text-green-400 font-medium">
                                        <span class="material-symbols-outlined text-sm">event_available</span>
                                        <span>Estimated Delivery: <?= htmlspecialchars($__sla['est_label']) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <div class="flex items-center gap-2 text-gray-600 dark:text-gray-400">
                                        <span class="material-symbols-outlined text-sm">group</span>
                                        <?php $count = $bookingData['travelers_count'] ?? count($travellersData ?? []); ?>
                                        <span>Applicants: <?= $count ?> Traveler<?= $count > 1 ? 's' : '' ?></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- APPLICANTS INFORMATION CARD -->
                <div class="card p-0">
                    <div class="card-header">
                        <div>
                            <span class="card-header-icon">group</span>
                            <h3>Applicants Information</h3>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="space-y-3">
                            <?php if (!empty($travellersData)): ?>
                                <?php foreach ($travellersData as $__travelerIdx => $traveler): ?>
                                    <?php $documents = $getVisaDocumentItems($traveler); ?>
                                    <div class="p-3 bg-gray-50 dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700">
                                        <div class="flex items-center gap-3">
                                            <div class="w-10 h-10 rounded-full bg-blue-100 flex items-center justify-center text-blue-600 font-bold">
                                                <?= strtoupper(substr($traveler['first_name'] ?? 'U', 0, 1) . substr($traveler['last_name'] ?? 'A', 0, 1)) ?>
                                            </div>
                                            <div class="flex-1">
                                                <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                                                    <?= htmlspecialchars((string)($traveler['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)($traveler['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)($traveler['last_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                                </p>
                                                <?php if (!empty($traveler['passport_number'])): ?>
                                                    <p class="text-xs text-gray-500">Passport: <?= htmlspecialchars((string)$traveler['passport_number'], ENT_QUOTES, 'UTF-8') ?></p>
                                                <?php endif; ?>
                                            </div>
                                        </div>

                                        <?php if (!empty($documents)): ?>
                                            <div class="mt-4 pt-4 border-t border-gray-200 dark:border-gray-700">
                                                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                                    <?php foreach ($documents as $document): ?>
                                                        <?php
                                                            // PRIVACY: uploads/visa/ is read-denied at the web server; serve the
                                                            // doc through the access-guarded route (enforceInvoiceAccess) instead
                                                            // of a direct /uploads/ URL.
                                                            $documentUrl = root . 'api/visa/booking/applicant-document/'
                                                                . rawurlencode((string) $invoiceId) . '/'
                                                                . (int) $__travelerIdx . '/'
                                                                . rawurlencode((string) ($document['key'] ?? ''));
                                                            // SVG intentionally excluded (defense-in-depth): uploads reject it, and an
                                                            // inline-rendered SVG can carry a script payload (stored XSS).
                                                            $isImage = in_array($document['extension'], ['jpg', 'jpeg', 'png', 'webp'], true);
                                                            $isPdf = $document['extension'] === 'pdf';
                                                        ?>
                                                        <div class="overflow-hidden rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900">
                                                            <div class="h-44 bg-gray-100 dark:bg-gray-800 flex items-center justify-center overflow-hidden">
                                                                <?php if ($isImage): ?>
                                                                    <img src="<?= htmlspecialchars($documentUrl) ?>"
                                                                         alt="<?= htmlspecialchars($document['title']) ?>"
                                                                         class="w-full h-full object-contain">
                                                                <?php elseif ($isPdf): ?>
                                                                    <iframe src="<?= htmlspecialchars($documentUrl) ?>"
                                                                            title="<?= htmlspecialchars($document['title']) ?>"
                                                                            class="w-full h-full border-0 bg-white"></iframe>
                                                                <?php else: ?>
                                                                    <div class="flex flex-col items-center justify-center text-gray-500">
                                                                        <span class="material-symbols-outlined text-4xl">description</span>
                                                                        <span class="text-xs font-medium mt-1"><?= htmlspecialchars(strtoupper($document['extension'] ?: 'FILE')) ?></span>
                                                                    </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="p-3">
                                                                <div class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                                                                    <?= htmlspecialchars($document['title']) ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- NOTES / SPECIAL REQUESTS -->
                <?php if (!empty($bookingData['special_requests']) || !empty($booking['special_requests'])): ?>
                <div class="card p-0">
                    <div class="card-header">
                        <div>
                            <span class="card-header-icon">notes</span>
                            <h3>Special Requests</h3>
                        </div>
                    </div>
                    <div class="card-body">
                        <p class="text-sm text-gray-600 dark:text-gray-400 whitespace-pre-line">
                            <?= htmlspecialchars($bookingData['special_requests'] ?: $booking['special_requests']) ?>
                        </p>
                    </div>
                </div>
                <?php endif; ?>

            </div>

            <!-- RIGHT SIDE - Status and Actions -->
            <div class="lg:col-span-1">
                <div class="space-y-3">
                    <!-- PRICING SUMMARY CARD (Only if price > 0) -->
                    <?php if ($booking['price_markup'] > 0): ?>
                    <div class="card p-0">
                        <div class="card-header">
                            <div>
                                <span class="card-header-icon">payments</span>
                                <h3>Pricing Summary</h3>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="space-y-3">
                                <?php
                                    // Fee transparency: show the government fee vs our service fee
                                    // split (per person) when the booking carries it. All competitors
                                    // surface this; the data is persisted at submit (booking_data).
                                    $__govFee = (float) ($bookingData['govt_fee'] ?? 0);
                                    $__svcFee = (float) ($bookingData['service_fee'] ?? 0);
                                    $__hasFeeSplit = ($__govFee > 0 || $__svcFee > 0);
                                ?>
                                <?php if ($__hasFeeSplit): ?>
                                <div class="flex justify-between items-center text-sm">
                                    <span class="text-gray-500 flex items-center gap-1"><span class="material-symbols-outlined !text-base text-gray-400">account_balance</span>Government Fee <span class="text-xs text-gray-400">/ person</span></span>
                                    <span class="font-medium text-gray-900 dark:text-gray-100"><?= $booking['currency_markup'] ?> <?= number_format($__govFee, 2) ?></span>
                                </div>
                                <div class="flex justify-between items-center text-sm">
                                    <span class="text-gray-500 flex items-center gap-1"><span class="material-symbols-outlined !text-base text-gray-400">support_agent</span>Service Fee <span class="text-xs text-gray-400">/ person</span></span>
                                    <span class="font-medium text-gray-900 dark:text-gray-100"><?= $booking['currency_markup'] ?> <?= number_format($__svcFee, 2) ?></span>
                                </div>
                                <div class="flex justify-between items-center text-sm pt-1 border-t border-dashed border-gray-200 dark:border-gray-700">
                                    <span class="text-gray-500">Price Per Person</span>
                                    <span class="font-semibold text-gray-900 dark:text-gray-100"><?= $booking['currency_markup'] ?> <?= number_format($bookingData['price_per_traveler'] ?? $bookingData['price_per_person'] ?? $bookingData['price'] ?? 0, 2) ?></span>
                                </div>
                                <?php else: ?>
                                <div class="flex justify-between items-center text-sm">
                                    <span class="text-gray-500">Price Per Person</span>
                                    <span class="font-semibold text-gray-900 dark:text-gray-100"><?= $booking['currency_markup'] ?> <?= number_format($bookingData['price_per_traveler'] ?? $bookingData['price_per_person'] ?? $bookingData['price'] ?? 0, 2) ?></span>
                                </div>
                                <?php endif; ?>

                                <div class="flex justify-between items-center text-sm">
                                    <span class="text-gray-500">Total Applicants</span>
                                    <span class="font-semibold text-gray-900 dark:text-gray-100">× <?= $bookingData['travelers_count'] ?? count($bookingData['travelers'] ?? []) ?></span>
                                </div>

                                <?php
                                    $visaPromoData = !empty($booking['promo_codes']) ? json_decode($booking['promo_codes'], true) : null;
                                    if ($visaPromoData && !empty($visaPromoData['discount_amount']) && $visaPromoData['discount_amount'] > 0):
                                ?>
                                <div class="flex justify-between items-center text-sm text-green-600 dark:text-green-400">
                                    <span class="flex items-center gap-1.5">
                                        <span class="material-symbols-outlined text-base">confirmation_number</span>
                                        <?= T::promo_code ?>: <span class="font-mono font-semibold"><?= htmlspecialchars($visaPromoData['code']) ?></span>
                                    </span>
                                    <span class="font-semibold">-<?= $booking['currency_markup'] ?> <?= number_format($visaPromoData['discount_amount'], 2) ?></span>
                                </div>
                                <?php endif; ?>

                                <div class="pt-3 border-t border-gray-100 dark:border-gray-800 flex justify-between items-center">
                                    <span class="text-base font-bold text-gray-900 dark:text-gray-100">Total Amount</span>
                                    <span class="text-lg font-bold text-blue-600"><?= $booking['currency_markup'] ?> <?= number_format($booking['price_markup'], 2) ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php
                    // ONLINE PAYMENT (2026-11-29): a PRICED visa (price_markup > 0) that is
                    // NOT yet paid gets the shared payment UI (gateway select + pay button +
                    // Paystack), exactly like every other service. An INQUIRY visa
                    // (price_markup <= 0) keeps the "Under Review / we'll call you" flow —
                    // nothing to pay. An already-PAID visa shows the status card only.
                    $__visaPayable = ((float) ($booking['price_markup'] ?? 0) > 0)
                        && strtolower((string) ($booking['payment_status'] ?? 'unpaid')) !== 'paid';
                    if ($__visaPayable):
                        $moduleType = 'visa';
                        include __DIR__ . '/../../../includes/invoice/summary.php';
                    endif;
                    ?>

                    <?php
                    // ========================================================================
                    // DOCUMENT RE-UPLOAD PANEL (2026-11-30). Shown only when staff have an OPEN
                    // request (booking_data.documents_requested). Lets the customer re-submit a
                    // specific document against this booking without leaving the platform.
                    $__docReq = (isset($bookingData['documents_requested']) && is_array($bookingData['documents_requested']))
                        ? $bookingData['documents_requested'] : null;
                    if ($__docReq):
                    ?>
                    <div class="card p-0 overflow-hidden border-2 border-amber-300 dark:border-amber-700" id="reuploadPanel">
                        <div class="card-header bg-amber-50 dark:bg-amber-900/20">
                            <div>
                                <span class="card-header-icon text-amber-600">upload_file</span>
                                <h3 class="text-amber-800 dark:text-amber-300">Action Needed: Re-upload a Document</h3>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="p-3 mb-4 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg">
                                <p class="text-xs font-semibold text-amber-700 dark:text-amber-400 mb-0.5">What we need</p>
                                <p class="text-sm text-amber-800 dark:text-amber-200 whitespace-pre-line"><?= htmlspecialchars((string) ($__docReq['message'] ?? '')) ?></p>
                            </div>
                            <form id="reuploadForm" class="space-y-3" onsubmit="return submitReupload(event)">
                                <?php if (!empty($travellersData) && count($travellersData) > 1): ?>
                                <div class="form-control">
                                    <label class="text-xs font-medium text-gray-600 dark:text-gray-400">Traveler</label>
                                    <select id="reupload_traveler" class="input text-sm w-full">
                                        <?php foreach ($travellersData as $__ti => $__t): ?>
                                            <option value="<?= (int) $__ti ?>"><?= htmlspecialchars(trim(((string)($__t['first_name'] ?? '')) . ' ' . ((string)($__t['last_name'] ?? ''))) ?: ('Traveler ' . ($__ti + 1))) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php else: ?>
                                <input type="hidden" id="reupload_traveler" value="0">
                                <?php endif; ?>
                                <div class="form-control">
                                    <label class="text-xs font-medium text-gray-600 dark:text-gray-400">Document type</label>
                                    <select id="reupload_field" class="input text-sm w-full">
                                        <option value="passport_copy">Passport Copy</option>
                                        <option value="national_id_front_copy">National ID — Front</option>
                                        <option value="national_id_back_copy">National ID — Back</option>
                                    </select>
                                </div>
                                <div class="form-control">
                                    <label class="text-xs font-medium text-gray-600 dark:text-gray-400">File (PDF or image, max 5MB)</label>
                                    <input type="file" id="reupload_file" class="input text-sm w-full" accept=".pdf,.png,.jpg,.jpeg,.webp" required>
                                </div>
                                <button type="submit" id="reuploadBtn" class="btn primary w-full flex items-center justify-center gap-2">
                                    <span class="material-symbols-outlined text-lg">cloud_upload</span>
                                    <span>Upload Document</span>
                                </button>
                                <p id="reuploadMsg" class="text-xs text-center hidden"></p>
                            </form>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php
                    // ========================================================================
                    // CUSTOMER STATUS TRACKER (2026-11-30). The admin sets a granular status
                    // into booking_data['visa_status'] (pending→processing→approved→completed,
                    // or rejected/cancelled). Surface it here as a real progress tracker instead
                    // of the old permanent "Under Review". For a terminal/negative state we show
                    // a distinct banner (+rejection reason / admin note when present).
                    $__vStatus = strtolower(trim((string) ($bookingData['visa_status'] ?? $booking['booking_status'] ?? 'pending')));
                    // Map the ENUM-coerced values back to a sensible granular default.
                    if ($__vStatus === 'confirmed') { $__vStatus = 'processing'; }
                    if ($__vStatus === '' )          { $__vStatus = 'pending'; }
                    // Ordered pipeline the customer walks through (negative states handled apart).
                    $__steps = [
                        'pending'    => ['Submitted',  'inventory_2'],
                        'processing' => ['Processing', 'autorenew'],
                        'approved'   => ['Approved',   'verified'],
                        'completed'  => ['Issued',     'task_alt'],
                    ];
                    $__isNegative = in_array($__vStatus, ['rejected', 'cancelled'], true);
                    // Index of current step (for the pipeline fill). Negative states don't fill it.
                    $__order = array_keys($__steps);
                    $__curIdx = $__isNegative ? -1 : array_search($__vStatus, $__order, true);
                    if ($__curIdx === false) { $__curIdx = 0; }
                    // Headline + colour per state.
                    $__headMap = [
                        'pending'    => ['Under Review',    'Our visa specialists are reviewing your application.',              'yellow', 'hourglass_empty'],
                        'processing' => ['Processing',      'Your application is being processed. We will keep you updated.',    'blue',   'autorenew'],
                        'approved'   => ['Approved',        'Great news — your visa has been approved. Issuance is next.',       'green',  'verified'],
                        'completed'  => ['Visa Issued',     'Your visa has been issued and your application is complete.',       'green',  'task_alt'],
                        'rejected'   => ['Not Approved',    'Your application was not successful at this stage.',                'red',    'cancel'],
                        'cancelled'  => ['Cancelled',       'This visa application has been cancelled.',                         'gray',   'block'],
                    ];
                    [$__hTitle, $__hSub, $__hColor, $__hIcon] = $__headMap[$__vStatus] ?? $__headMap['pending'];
                    $__colorBg = ['yellow'=>'bg-yellow-100 text-yellow-600','blue'=>'bg-blue-100 text-blue-600','green'=>'bg-green-100 text-green-600','red'=>'bg-red-100 text-red-600','gray'=>'bg-gray-200 text-gray-600'][$__hColor] ?? 'bg-yellow-100 text-yellow-600';
                    $__adminNote = trim((string) ($bookingData['admin_notes'] ?? ''));
                    $__rejReason = trim((string) ($bookingData['rejection_reason'] ?? ''));
                    ?>
                    <!-- STATUS CARD -->
                    <div class="card p-0 overflow-hidden">
                        <div class="card-header">
                            <div>
                                <span class="card-header-icon">info</span>
                                <h3><?php echo $__visaPayable ? 'Application Status' : 'Inquiry Status'; ?></h3>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="text-center py-4">
                                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full <?= $__colorBg ?> mb-4">
                                    <span class="material-symbols-outlined text-4xl"><?= htmlspecialchars($__hIcon) ?></span>
                                </div>
                                <h4 class="text-xl font-bold mb-1"><?= htmlspecialchars($__hTitle) ?></h4>
                                <p class="text-sm text-gray-500 mb-6 font-medium"><?= htmlspecialchars($__hSub) ?></p>

                                <?php if (!$__isNegative): ?>
                                <!-- PROGRESS PIPELINE -->
                                <div class="flex items-center justify-between mb-6 px-1">
                                    <?php $__i = 0; $__n = count($__steps); foreach ($__steps as $__sk => $__sv): ?>
                                        <?php $__done = $__i < $__curIdx; $__active = $__i === $__curIdx; ?>
                                        <div class="flex flex-col items-center flex-1 relative">
                                            <?php if ($__i > 0): ?>
                                                <span class="absolute top-4 right-1/2 w-full h-0.5 -z-0 <?= ($__i <= $__curIdx) ? 'bg-blue-500' : 'bg-gray-200 dark:bg-gray-700' ?>"></span>
                                            <?php endif; ?>
                                            <div class="relative z-10 w-8 h-8 rounded-full flex items-center justify-center text-sm <?= $__done ? 'bg-blue-500 text-white' : ($__active ? 'bg-blue-600 text-white ring-4 ring-blue-100 dark:ring-blue-900/40' : 'bg-gray-200 dark:bg-gray-700 text-gray-400') ?>">
                                                <span class="material-symbols-outlined !text-base"><?= $__done ? 'check' : htmlspecialchars($__sv[1]) ?></span>
                                            </div>
                                            <span class="mt-1.5 text-[10px] font-medium leading-tight <?= ($__done || $__active) ? 'text-gray-900 dark:text-gray-100' : 'text-gray-400' ?>"><?= htmlspecialchars($__sv[0]) ?></span>
                                        </div>
                                        <?php $__i++; endforeach; ?>
                                </div>
                                <?php endif; ?>

                                <?php if ($__isNegative && $__rejReason !== ''): ?>
                                <div class="text-left p-3 mb-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg">
                                    <p class="text-xs font-semibold text-red-700 dark:text-red-400 mb-0.5">Reason</p>
                                    <p class="text-xs text-red-600 dark:text-red-300"><?= htmlspecialchars($__rejReason) ?></p>
                                </div>
                                <?php endif; ?>

                                <?php if ($__adminNote !== ''): ?>
                                <div class="text-left p-3 mb-4 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg">
                                    <p class="text-xs font-semibold text-amber-700 dark:text-amber-400 mb-0.5 flex items-center gap-1"><span class="material-symbols-outlined !text-sm">sticky_note_2</span>Note from our team</p>
                                    <p class="text-xs text-amber-700 dark:text-amber-300 whitespace-pre-line"><?= htmlspecialchars($__adminNote) ?></p>
                                </div>
                                <?php endif; ?>

                                <div class="space-y-4">
                                    <div class="flex flex-col gap-2 p-3 bg-gray-50 dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700 text-left">
                                        <div class="flex justify-between items-center text-xs">
                                            <span class="text-gray-500 font-medium">Visa Status:</span>
                                            <?php
                                                $__badgeClass = in_array($__vStatus, ['approved','completed'], true) ? 'badge-success'
                                                    : ($__isNegative ? 'badge-danger' : 'badge-warning');
                                            ?>
                                            <span class="badge badge-sm <?= $__badgeClass ?>"><?= htmlspecialchars(ucfirst($__vStatus)) ?></span>
                                        </div>
                                        <div class="flex justify-between items-center text-xs">
                                            <span class="text-gray-500 font-medium">Payment Status:</span>
                                            <span class="badge badge-sm <?= $booking['payment_status'] === 'paid' ? 'badge-success' : 'badge-warning' ?>">
                                                <?= ucfirst($booking['payment_status'] ?: 'unpaid') ?>
                                            </span>
                                        </div>
                                    </div>

                                    <?php if (!in_array($__vStatus, ['completed','approved'], true)): ?>
                                    <div class="flex items-center gap-3 text-left p-3 bg-blue-50 dark:bg-blue-900/20 rounded-lg">
                                        <span class="material-symbols-outlined text-blue-500">support_agent</span>
                                        <div>
                                            <p class="text-xs font-semibold text-blue-700">Assistance Required?</p>
                                            <p class="text-xs text-blue-600">Our team will call you at +<?= htmlspecialchars((string)$booking['phone_country_code'], ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)$booking['phone'], ENT_QUOTES, 'UTF-8') ?></p>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="p-4 bg-gray-50 dark:bg-gray-800 border-t border-gray-200 dark:border-gray-700 space-y-2">
                            <?php
                            // DELIVERY: when the visa is issued (approved/completed) and the admin
                            // has attached the e-visa/sticker document, give the customer a guarded
                            // download button.
                            $__hasVisaDoc = !empty($bookingData['visa_document'])
                                && in_array($__vStatus, ['approved', 'completed'], true);
                            if ($__hasVisaDoc):
                            ?>
                            <a href="<?= root ?>api/visa/booking/visa-document/<?= $invoiceId ?>" class="btn primary w-full flex items-center justify-start gap-2 cursor-pointer">
                                <span class="material-symbols-outlined text-lg">verified</span>
                                <?= defined('T::download_visa') ? T::download_visa : 'Download Your Visa' ?>
                            </a>
                            <?php endif; ?>
                            <!-- No-price travel document (ticket), separate from the priced invoice. -->
                            <a href="<?= root ?>api/booking/download-ticket/<?= $invoiceId ?>" class="btn light w-full flex items-center justify-start gap-2 cursor-pointer">
                                <span class="material-symbols-outlined text-lg">confirmation_number</span>
                                <?= defined('T::download_ticket') ? T::download_ticket : 'Download Document' ?>
                            </a>
                            <button onclick="downloadInvoice()" class="btn light w-full flex items-center justify-start gap-2 cursor-pointer">
                                <span class="material-symbols-outlined text-lg">download</span>
                                Download Invoice
                            </button>
                            <button onclick="openResendModal()" class="btn light w-full flex items-center justify-start gap-2 cursor-pointer">
                                <span class="material-symbols-outlined text-lg">email</span>
                                Resend to Email
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- RESEND INVOICE MODAL -->
<div class="modal-overlay" id="resendInvoiceModal" style="display:none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 1000; align-items: center; justify-content: center;">
    <div class="modal-content bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-md mx-4 overflow-hidden">
        <div class="modal-header p-4 border-b dark:border-gray-700 flex justify-between items-center">
            <h3 class="text-lg font-bold text-gray-900 dark:text-gray-100 flex items-center gap-2">
                <span class="material-symbols-outlined">email</span>
                Resend Invoice
            </h3>
            <button onclick="closeResendModal()" class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>
        <div class="modal-body p-6">
            <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                Please confirm the email address where you would like to resend the invoice.
            </p>
            <div class="form-control">
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Recipient Email Address</label>
                <input type="email" id="resend_customer_email" class="input w-full" value="<?= htmlspecialchars((string)$booking['email'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Enter email address">
            </div>
        </div>
        <div class="modal-footer p-4 bg-gray-50 dark:bg-gray-800/50 border-t dark:border-gray-700 flex justify-end gap-3">
            <button onclick="closeResendModal()" class="btn light">Cancel</button>
            <button onclick="confirmResendInvoice()" id="confirmResendBtn" class="btn primary">
                <span class="material-symbols-outlined !text-sm">send</span>
                Send Invoice
            </button>
        </div>
    </div>
</div>

<script>
function downloadInvoice() {
    window.location.href = '<?= root ?>api/visa/booking/download-invoice/<?= $invoiceId ?>';
}

// processPayment(): called by the shared summary.php pay button for a PRICED visa.
// Mirrors every other service's invoice — POST invoice_id + gateway_id to the central
// /payment/process (with the page CSRF token, since form.submit() bypasses the global
// interceptor). Paystack then confirms the visa (pg_confirms_on_payment_module('visa')).
function processPayment() {
    const gateway = document.getElementById('payment_gateway') ? document.getElementById('payment_gateway').value : '';
    if (!gateway) {
        alert('<?= T::select_payment_method ?? 'Please select a payment method' ?>');
        return;
    }
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = '<?= root ?>payment/process';
    const __csrfMeta = document.querySelector('meta[name="csrf-token"]');
    if (__csrfMeta && __csrfMeta.content) {
        const csrfInput = document.createElement('input');
        csrfInput.type = 'hidden'; csrfInput.name = 'csrf_token'; csrfInput.value = __csrfMeta.content;
        form.appendChild(csrfInput);
    }
    const invoiceInput = document.createElement('input');
    invoiceInput.type = 'hidden'; invoiceInput.name = 'invoice_id'; invoiceInput.value = '<?= $invoiceId ?>';
    const gatewayInput = document.createElement('input');
    gatewayInput.type = 'hidden'; gatewayInput.name = 'gateway_id'; gatewayInput.value = gateway;
    form.appendChild(invoiceInput); form.appendChild(gatewayInput);
    document.body.appendChild(form); form.submit();
}

// submitReupload(): customer re-uploads a staff-requested document against this
// booking. Posts multipart to /api/visa/booking/reupload-document/{inv} with the
// page CSRF token; on success the panel is replaced with a confirmation.
function submitReupload(ev) {
    ev.preventDefault();
    const btn = document.getElementById('reuploadBtn');
    const msg = document.getElementById('reuploadMsg');
    const fileEl = document.getElementById('reupload_file');
    if (!fileEl.files || !fileEl.files[0]) { return false; }

    const fd = new FormData();
    fd.append('file', fileEl.files[0]);
    fd.append('field_type', document.getElementById('reupload_field').value);
    fd.append('traveler_index', document.getElementById('reupload_traveler').value || '0');
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    if (csrfMeta && csrfMeta.content) { fd.append('csrf_token', csrfMeta.content); }

    const original = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="material-symbols-outlined animate-spin text-lg">sync</span><span>Uploading…</span>';
    msg.classList.add('hidden');

    fetch('<?= root ?>api/visa/booking/reupload-document/<?= $invoiceId ?>', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': (csrfMeta ? csrfMeta.content : '') },
        body: fd
    })
    .then(r => r.json().then(d => ({ ok: r.ok, d })))
    .then(({ ok, d }) => {
        if (ok && d.success) {
            const panel = document.getElementById('reuploadPanel');
            if (panel) {
                panel.querySelector('.card-body').innerHTML =
                    '<div class="text-center py-4"><div class="inline-flex items-center justify-center w-14 h-14 rounded-full bg-green-100 text-green-600 mb-3"><span class="material-symbols-outlined text-3xl">task_alt</span></div>' +
                    '<p class="font-semibold text-gray-900 dark:text-gray-100">Document received</p>' +
                    '<p class="text-sm text-gray-500 mt-1">' + (d.message || 'Our team will review it shortly.') + '</p></div>';
            }
        } else {
            msg.textContent = d.message || 'Upload failed. Please try again.';
            msg.className = 'text-xs text-center text-red-600';
            btn.disabled = false; btn.innerHTML = original;
        }
    })
    .catch(() => {
        msg.textContent = 'Network error. Please try again.';
        msg.className = 'text-xs text-center text-red-600';
        btn.disabled = false; btn.innerHTML = original;
    });
    return false;
}

function openResendModal() {
    document.getElementById('resendInvoiceModal').style.display = 'flex';
}

function closeResendModal() {
    document.getElementById('resendInvoiceModal').style.display = 'none';
}

function confirmResendInvoice() {
    const email = document.getElementById('resend_customer_email').value;
    const btn = document.getElementById('confirmResendBtn');
    const originalContent = btn.innerHTML;
    const invoiceId = '<?= $invoiceId ?>';

    if (!email || !email.includes('@')) {
        alert('Please enter a valid email address');
        return;
    }

    // Show loading state
    btn.disabled = true;
    btn.innerHTML = '<span class="material-symbols-outlined animate-spin !text-sm">sync</span> Sending...';

    fetch('<?= root ?>api/booking/resend-invoice', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            invoice_id: invoiceId,
            customer_email: email
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            alert('Invoice has been resent successfully to ' + email);
            closeResendModal();
        } else {
            alert('Error: ' + (data.message || 'Failed to resend invoice'));
        }
    })
    .catch(error => {
        console.error('Error:', error);
        alert('Network error. Please try again.');
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = originalContent;
    });
}

// AUTO-HIDE SUCCESS MESSAGE
document.addEventListener('DOMContentLoaded', function() {
    const successMessage = document.getElementById('successMessage');
    const invoiceId = '<?= $invoiceId ?>';
    const dismissedKey = `success_dismissed_visa_${invoiceId}`;

    if (localStorage.getItem(dismissedKey)) {
        successMessage.style.display = 'none';
        return;
    }

    setTimeout(function() {
        successMessage.style.display = 'none';
        localStorage.setItem(dismissedKey, 'true');
    }, 8000);
});

// PRINT STYLES
const style = document.createElement('style');
style.textContent = `@media print { .btn, .card-header, nav, footer, .alert { display: none !important; } .card { border: 1px solid #ddd !important; shadow: none !important; } body { background: white !important; } }`;
document.head.appendChild(style);
</script>
