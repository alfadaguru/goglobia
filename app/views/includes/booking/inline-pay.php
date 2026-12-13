<?php
// ============================================================================
// INLINE PAY — shared one-page-checkout finish for ALL services
// ----------------------------------------------------------------------------
// After a booking is created, open the Paystack InlineJS popup RIGHT ON the
// booking page instead of bouncing to invoice/<module>/<id>. This is the exact,
// money-safe flow proven on the flights page and in invoice/summary.php:
//   POST /payment/process?inline=1  ->  { access_code, callback_url, authorization_url }
//   -> Paystack InlineJS v2 popup -> onSuccess navigates to the same verify
//      callback the redirect flow uses (handle_payment_callback re-verifies with
//      Paystack — "always verify before giving value").
// ALL money-safety guards stay server-side at /payment/process; this only changes
// WHERE the popup opens. Any failure (gateway isn't Paystack, popup blocked, no
// access_code, network error, user cancel) FALLS BACK to the invoice page — never
// a dead end.
//
// REQUIRES: payment-methods.php included on the same page (it defines
//   window.__gwById = { id: {name,type} } so we can tell the gateway is Paystack).
//
// USAGE (in a service's submitBooking success handler, instead of
//   window.location.href = invoiceUrl):
//
//   const took = await window.goglobiaInlinePay(data.invoice_id, {
//       gatewayId: this.formData.selected_payment,
//       fallbackUrl: '<?= root ?>invoice/<module>/' + data.invoice_id
//   });
//   if (!took) { window.location.href = fallbackUrl; }   // non-inline gateway
//
// goglobiaInlinePay RETURNS true if it took over (popup opened, or a fallback
// navigation was already scheduled) — in which case the caller must NOT also
// redirect. It returns false ONLY when the gateway isn't inline-capable, so the
// caller does its normal redirect.
// ============================================================================
@$SECURE or die('Access Denied!');
?>
<script>
(function () {
    if (window.goglobiaInlinePay) { return; } // include-once guard

    var ROOT = '<?= root ?>';

    function loadPaystackInline(cb) {
        if (window.PaystackPop) { cb(); return; }
        var s = document.createElement('script');
        s.src = 'https://js.paystack.co/v2/inline.js';
        s.onload = function () { cb(); };
        s.onerror = function () { cb(new Error('Could not load Paystack')); };
        document.head.appendChild(s);
    }

    function csrf() {
        var m = document.querySelector('meta[name="csrf-token"]');
        if (m && m.content) { return m.content; }
        var i = document.querySelector('input[name="csrf_token"]');
        return (i && i.value) || '';
    }

    // invoiceId: the booking's invoice/booking id
    // opts.gatewayId: formData.selected_payment (the chosen gateway's id)
    // opts.fallbackUrl: where to go if inline can't run / fails (the invoice page)
    window.goglobiaInlinePay = async function (invoiceId, opts) {
        opts = opts || {};
        var gwId = String(opts.gatewayId || '');
        var fallbackUrl = opts.fallbackUrl || (ROOT + 'invoice/' + invoiceId);
        var gw = (window.__gwById && window.__gwById[gwId]) || null;

        // Only Paystack pays in-page; any other gateway uses the normal flow.
        if (!gw || gw.name !== 'paystack') { return false; }

        var token = csrf();
        try {
            var form = new URLSearchParams();
            form.set('invoice_id', invoiceId);
            form.set('gateway_id', gwId);
            form.set('inline', '1');
            form.set('csrf_token', token);
            var res = await fetch(ROOT + 'payment/process', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-TOKEN': token,
                    'Accept': 'application/json'
                },
                body: form.toString(),
                // 'manual' so a server 302 is NOT silently followed (which would swallow
                // the redirect and strand the customer on a spinner). Opaque → go invoice.
                redirect: 'manual'
            });
            if (res.type === 'opaqueredirect' || res.status === 0 || (res.status >= 300 && res.status < 400)) {
                window.location.href = fallbackUrl;
                return true;
            }
            var data = await res.json().catch(function () { return null; });
            if (!data || !data.status || !data.access_code) {
                // Server money-guard block comes back as {status:false, message, redirect}
                // (or an init failure). Land on the invoice page (which shows the notice).
                if (data && data.authorization_url) { window.location.href = data.authorization_url; return true; }
                window.location.href = (data && data.redirect) ? data.redirect : fallbackUrl;
                return true;
            }
            loadPaystackInline(function (err) {
                if (err || !window.PaystackPop) {
                    if (data.authorization_url) { window.location.href = data.authorization_url; return; }
                    window.location.href = fallbackUrl;
                    return;
                }
                try {
                    var popup = new window.PaystackPop();
                    popup.resumeTransaction(data.access_code, {
                        onSuccess: function () { window.location.href = data.callback_url || fallbackUrl; },
                        onCancel:  function () { window.location.href = fallbackUrl; },
                        onError:   function () {
                            if (data.authorization_url) { window.location.href = data.authorization_url; return; }
                            window.location.href = fallbackUrl;
                        }
                    });
                } catch (e) {
                    if (data.authorization_url) { window.location.href = data.authorization_url; return; }
                    window.location.href = fallbackUrl;
                }
            });
            return true;
        } catch (e) {
            console.error('[PAYLOG] inline pay error', e);
            window.location.href = fallbackUrl;
            return true;
        }
    };
})();
</script>
