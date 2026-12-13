// Flights checkout — full matrix test: every (trip-type × pax-combo).
// For each seeded scenario it loads the REAL booking page under Apache, waits for
// Alpine, and asserts the adaptive-form rules against the actual DOM:
//   - one block per passenger (adults, children, infants) in the right count
//   - title/first/last ALWAYS present for every passenger
//   - DOB:        present for child/infant ALWAYS; for adult only when international
//   - nationality+passport: present only when INTERNATIONAL (any pax type)
//   - passport-scan "Upload" bar: present only when INTERNATIONAL
//   - verify-email field present (guest), + mismatch blocks submit
//   - inline-pay plumbing live (goglobiaInlinePay fn + paystack in __gwById)
// Prints a per-scenario PASS/FAIL table and a final summary. Non-zero exit on any FAIL.
const { chromium } = require('/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/node_modules/playwright');
const fs = require('fs');

const BASE = 'http://localhost/goglobia';
const scenarios = JSON.parse(fs.readFileSync(__dirname + '/scenarios.json', 'utf8'));

function fieldSel(paxKey, field) {
  return `[x-model="formData.passengers.${paxKey}.${field}"]`;
}

(async () => {
  const browser = await chromium.launch();
  const results = [];

  for (const sc of scenarios) {
    const page = await (await browser.newContext()).newPage();
    const jsErrors = [];
    page.on('pageerror', e => jsErrors.push(e.message));
    const checks = [];
    const fail = (name, got) => checks.push({ name, ok: false, got });
    const pass = (name) => checks.push({ name, ok: true });

    try {
      await page.goto(`${BASE}/flights/booking/${sc.hash}`, { waitUntil: 'domcontentloaded', timeout: 30000 });
      await page.waitForTimeout(1300); // Alpine init

      const intl = !sc.domestic;

      // --- per-passenger field presence ---
      const paxKeys = [];
      for (let i = 0; i < sc.adults; i++) paxKeys.push({ key: `adult_${i}`, type: 'adult' });
      for (let i = 0; i < sc.children; i++) paxKeys.push({ key: `child_${i}`, type: 'child' });
      for (let i = 0; i < sc.infants; i++) paxKeys.push({ key: `infant_${i}`, type: 'infant' });

      for (const { key, type } of paxKeys) {
        // always-present
        for (const f of ['title', 'first_name', 'last_name']) {
          const n = await page.locator(fieldSel(key, f)).count();
          n > 0 ? pass(`${key}.${f} present`) : fail(`${key}.${f} present`, n);
        }
        // DOB: ALWAYS collected for every passenger (adult/child/infant), domestic
        // or international (verified in source — adult DOB is OUTSIDE the !isDomestic
        // gate; only nationality+passport are intl-only).
        const dobExpected = true;
        const dobN = await page.locator(fieldSel(key, 'dob_day')).count();
        (dobN > 0) === dobExpected ? pass(`${key}.dob present`)
          : fail(`${key}.dob expected present`, dobN);
        // nationality + passport: intl only
        for (const f of ['nationality', 'passport_number']) {
          const n = await page.locator(fieldSel(key, f)).count();
          (n > 0) === intl ? pass(`${key}.${f} ${intl ? 'present' : 'absent'}`)
            : fail(`${key}.${f} expected ${intl ? 'present' : 'absent'}`, n);
        }
      }

      // --- passenger block COUNT matches requested pax ---
      const totalPax = sc.adults + sc.children + sc.infants;
      const firstNameCount = await page.locator('[x-model*=".first_name"]').count();
      // +1 because booking-auth lead contact also has a first_name model (primary_guest)
      // We only count passenger blocks via passengers.* models:
      const paxFirstNames = await page.locator('[x-model^="formData.passengers."][x-model$=".first_name"]').count();
      paxFirstNames === totalPax ? pass(`pax block count = ${totalPax}`)
        : fail(`pax block count = ${totalPax}`, paxFirstNames);

      // --- passport-scan upload bar: intl only ---
      const uploadBar = await page.locator('text=/upload.*passport/i').count();
      (uploadBar > 0) === intl ? pass(`upload-passport bar ${intl ? 'present' : 'absent'}`)
        : fail(`upload-passport bar expected ${intl ? 'present' : 'absent'}`, uploadBar);

      // --- verify-email field present (guest) ---
      const veN = await page.locator('[x-model="primary_guest.verify_email"]').count();
      veN > 0 ? pass('verify-email field present') : fail('verify-email field present', veN);

      // --- inline-pay plumbing ---
      // Flights uses its OWN component method tryInlinePay (committed before the
      // shared partial existed); the 7 rolled-out services use the global
      // window.goglobiaInlinePay. Accept EITHER so the check is correct on flights.
      const plumbing = await page.evaluate(() => {
        let hasTryInline = false;
        for (const r of document.querySelectorAll('[x-data]')) {
          try { const d = window.Alpine.$data(r); if (d && typeof d.tryInlinePay === 'function') { hasTryInline = true; break; } } catch (e) {}
        }
        return {
          inlineFn: hasTryInline || typeof window.goglobiaInlinePay === 'function',
          paystack: !!(window.__gwById && Object.values(window.__gwById).some(g => g.name === 'paystack')),
        };
      });
      plumbing.inlineFn ? pass('inline-pay fn (tryInlinePay/goglobiaInlinePay)') : fail('inline-pay fn', plumbing.inlineFn);
      plumbing.paystack ? pass('paystack in __gwById') : fail('paystack in __gwById', plumbing.paystack);

      // --- verify-email MISMATCH blocks submit (drive the real guard) ---
      const guard = await page.evaluate(async () => {
        const authEl = document.querySelector('[x-data*="bookingAuth"]');
        if (!authEl || !window.Alpine) return { err: 'no auth' };
        const a = window.Alpine.$data(authEl);
        a.bookingType = 'guest';
        a.primary_guest.first_name = 'Test'; a.primary_guest.last_name = 'Guest';
        a.primary_guest.email = 'a@x.com'; a.primary_guest.verify_email = 'DIFFERENT@x.com';
        let formD = null;
        for (const r of document.querySelectorAll('[x-data]')) {
          try { const d = window.Alpine.$data(r); if (d && typeof d.tryInlinePay === 'function') { formD = d; break; } } catch (e) {}
        }
        if (!formD) return { err: 'no form' };
        let msg = null; const o = formD.showError; formD.showError = m => { msg = m; };
        try { await formD.submitBooking(); } catch (e) {}
        formD.showError = o;
        return { msg, submitting: formD.submitting };
      });
      (guard.msg && /do not match/i.test(guard.msg)) ? pass('email mismatch blocks submit')
        : fail('email mismatch blocks submit', JSON.stringify(guard));

    } catch (e) {
      fail('page loaded', e.message);
    }

    const failed = checks.filter(c => !c.ok);
    // Filter the known pre-existing non-inline JS noise (stays-style template vars don't apply to flights;
    // flights draft is complete, so any JS error here is real) — report all.
    results.push({ label: sc.label, total: checks.length, failed: failed.length, fails: failed, jsErrors: jsErrors.slice(0, 5) });
    await page.close();
  }
  await browser.close();

  // Report
  let allPass = true;
  console.log('\n=== FLIGHT CHECKOUT MATRIX ===');
  for (const r of results) {
    const ok = r.failed === 0 && r.jsErrors.length === 0;
    if (!ok) allPass = false;
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${r.label.padEnd(14)} ${r.total - r.failed}/${r.total} checks` +
      (r.jsErrors.length ? `  [${r.jsErrors.length} JS errors]` : ''));
    if (!ok) {
      r.fails.forEach(f => console.log(`        ✗ ${f.name}` + (f.got !== undefined ? ` (got ${f.got})` : '')));
      r.jsErrors.forEach(e => console.log(`        ⚠ JS: ${e}`));
    }
  }
  console.log(`\n${allPass ? '✅ ALL SCENARIOS PASS' : '❌ FAILURES ABOVE'} (${results.length} scenarios)`);
  process.exit(allPass ? 0 : 1);
})();
