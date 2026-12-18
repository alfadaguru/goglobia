<?php
// ============================================================================
// FILE: app/lib/flight_deferred_booking.php
// LAYER D — no bookings row until payment (flights gateway path).
//
// When a GUEST/CUSTOMER pays a flight by an external gateway (Paystack/Stripe),
// /api/flight/booking/submit does NOT create the bookings row. It stashes the
// fully-computed row payload into the logs_bookings draft
// (data.pending_booking_row) and returns defer_payment:true. The row is then
// created HERE, at the payment-intent moment inside /payment/process (after every
// money-safety guard passes, before the gateway token is minted).
//
// IDEMPOTENT: if the row already exists for this invoice_id (a retry, a second
// Pay click, a concurrent request) it is reused — never double-inserted. This is
// the money path, so creation must be safe to call more than once.
//
// Only applies to the deferred GATEWAY path (non-agent, non-wallet). Wallet +
// agent bookings still create their row at submit and never reach this helper.
// ============================================================================

if (!function_exists('flight_create_deferred_booking')) {
    /**
     * Create the deferred flights bookings row from its logs_bookings draft.
     *
     * @return array ['ok'=>bool, 'created'=>bool, 'booking'=>array|null, 'message'=>string]
     *   ok=true with created=false means the row already existed (idempotent reuse).
     */
    function flight_create_deferred_booking($db, string $bookingHash, string $invoiceId): array
    {
        if ($bookingHash === '' || $invoiceId === '') {
            return ['ok' => false, 'created' => false, 'booking' => null, 'message' => 'missing hash/invoice'];
        }

        // Idempotency: if a row already exists for this invoice, reuse it.
        $existing = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
        if (is_array($existing)) {
            return ['ok' => true, 'created' => false, 'booking' => $existing, 'message' => 'exists'];
        }

        // Load the draft + its stashed payload.
        $draft = $db->get('logs_bookings', ['data'], ['hash' => $bookingHash]);
        if (!$draft || empty($draft['data'])) {
            // No draft: either already consumed (row should have been found above) or
            // expired. Nothing we can create — caller handles the miss.
            return ['ok' => false, 'created' => false, 'booking' => null, 'message' => 'draft not found'];
        }
        $draftData = json_decode($draft['data'], true) ?: [];
        $payload   = $draftData['pending_booking_row'] ?? null;
        if (!is_array($payload) || empty($payload['invoice_id'])) {
            return ['ok' => false, 'created' => false, 'booking' => null, 'message' => 'no pending row payload'];
        }

        // Safety: the payload's invoice_id must match the one we were asked to create
        // (defends against a mismatched hash/invoice pairing).
        if ((string) $payload['invoice_id'] !== $invoiceId) {
            error_log('flight_create_deferred_booking: invoice mismatch hash=' . $bookingHash
                . ' payload=' . $payload['invoice_id'] . ' asked=' . $invoiceId);
            return ['ok' => false, 'created' => false, 'booking' => null, 'message' => 'invoice mismatch'];
        }

        // Create the row — the SAME fully-computed payload the submit built, inserted
        // now at pay-intent instead of at Confirm. No pricing/data divergence.
        try {
            $db->insert('bookings', $payload);
        } catch (\Throwable $e) {
            // A concurrent request may have inserted it between our existence check and
            // here (UNIQUE invoice_id or a race). Re-read; if it now exists, that's a
            // benign idempotent win. Otherwise it's a real failure.
            $raced = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
            if (is_array($raced)) {
                return ['ok' => true, 'created' => false, 'booking' => $raced, 'message' => 'raced-create'];
            }
            error_log('flight_create_deferred_booking insert: ' . $e->getMessage());
            return ['ok' => false, 'created' => false, 'booking' => null, 'message' => 'insert failed'];
        }

        // Post-create side-effects — mirror the submit's (minus the confirmed-webhook
        // + PDF, which Layer A moved to the paid path; minus agent attribution, which
        // never applies to this non-agent gateway path).
        $ctx = is_array($draftData['pending_ctx'] ?? null) ? $draftData['pending_ctx'] : [];

        // KEEP THE DRAFT at payment-intent — do NOT delete it here. (Previously this
        // deleted it, which dead-ended a retry: the customer opens the Paystack popup
        // [this runs, draft gone], the popup fails/closes, they click Pay again →
        // submitBooking() re-runs the pre-pay /revalidate, which looks the draft up by
        // hash → "Booking draft not found. Please search again." — with no way to
        // recover even though this unpaid row already exists.) The real double-booking
        // guard is the invoice_id idempotency check at the top of this function (an
        // existing row is reused, never duplicated), NOT the draft deletion — so
        // keeping the draft is safe and lets a retry revalidate succeed. Stale drafts
        // (paid or abandoned) are purged by the abandoned-booking sweep, which now
        // also drops flight drafts older than its grace window — so this does not leak
        // (drafts are tiny JSON rows and already accumulated harmlessly before this).

        // Record promo-code usage (idempotent per invoice).
        try {
            $promoCode = (string) ($ctx['promo_code'] ?? '');
            $promoDisc = (float) ($ctx['promo_discount'] ?? 0);
            $promoData = is_array($ctx['promo_data'] ?? null) ? $ctx['promo_data'] : null;
            if ($promoCode !== '' && $promoDisc > 0 && $promoData && function_exists('recordPromoUsage')) {
                recordPromoUsage(
                    $db, $promoData, $invoiceId,
                    ($ctx['user_id'] ?? '') !== '' ? (string) $ctx['user_id'] : null,
                    ($ctx['email'] ?? '') !== '' ? (string) $ctx['email'] : null,
                    $promoDisc, 'flights', (string) ($ctx['base_currency'] ?? '')
                );
            }
        } catch (\Throwable $e) { error_log('flight_create_deferred_booking promo: ' . $e->getMessage()); }

        // Record auto-discount use (bumps discounts.used_count).
        try {
            $autoDisc = (float) ($ctx['auto_discount'] ?? 0);
            $discRow  = is_array($ctx['discount_row'] ?? null) ? $ctx['discount_row'] : null;
            if ($autoDisc > 0 && $discRow && function_exists('discount_record_use')) {
                discount_record_use($db, $discRow);
            }
        } catch (\Throwable $e) { error_log('flight_create_deferred_booking discount: ' . $e->getMessage()); }

        // Session ownership so the (guest) payer can reach their invoice post-payment.
        try { if (function_exists('grantInvoiceSessionOwnership')) { grantInvoiceSessionOwnership($invoiceId); } }
        catch (\Throwable $e) { error_log('flight_create_deferred_booking ownership: ' . $e->getMessage()); }

        $booking = $db->get('bookings', '*', ['invoice_id' => $invoiceId]);
        return ['ok' => true, 'created' => true, 'booking' => is_array($booking) ? $booking : null, 'message' => 'created'];
    }
}
