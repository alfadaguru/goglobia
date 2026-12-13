// REAL paid-popup e2e for the NEW inline checkout path.
// Flow: real adivaha search -> pick a flight -> booking page -> fill the adaptive
// guest form -> select Paystack -> submitBooking -> the INLINE Paystack popup opens
// ON the booking page (not the invoice redirect) -> settle with the Paystack TEST
// card -> poll the DB until payment_status='paid'. adivaha is dev_mode=1 (SIMULATED):
// the "paid" is a test-ledger settle, no real money/ticket — safe to run.
//
// Headed (Cloudflare on the real Paystack test popup needs a real browser context).
const { chromium } = require('/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/node_modules/playwright');
const { settlePaystack } = require('/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/paystack_settle.js');
const { execSync } = require('child_process');

const BASE = 'http://localhost/goglobia';
const db = (sql) => { try { return execSync(`/Applications/XAMPP/xamppfiles/bin/mysql -uroot goglobia -N -e "${sql.replace(/"/g,'\\"')}"`,{encoding:'utf8'}).trim(); } catch(e){ return 'DBERR:'+e.message.slice(0,40); } };
const sleep = (ms) => new Promise(r=>setTimeout(r,ms));

// Domestic LOS->KAN keeps the form lean (no passport) so the happy path is shortest.
const ROUTE = '/flights/LOS/KAN/oneway/economy/2027-01-20/1-0-0';

(async () => {
  const out = { steps: [] };
  const step = (m)=>{ out.steps.push(m); console.log('  · '+m); };
  const browser = await chromium.launch({ headless: false });
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  page.on('pageerror', e => out.steps.push('JSERR: '+e.message.slice(0,80)));

  try {
    // 1) search
    step('search '+ROUTE);
    await page.goto(`${BASE}${ROUTE}`, { waitUntil:'domcontentloaded', timeout:60000 });
    // wait for results to render (adivaha polls)
    // wait for the Alpine listing component to have paginatedFlights()
    let nFlights = 0;
    for (let i=0;i<30;i++){
      await sleep(2000);
      nFlights = await page.evaluate(() => {
        for (const r of document.querySelectorAll('[x-data]')){
          try { const d = window.Alpine.$data(r); if (d && typeof d.paginatedFlights === 'function'){ const arr = d.paginatedFlights(); return Array.isArray(arr) ? arr.length : 0; } } catch(e){}
        }
        return -1;
      }).catch(()=>0);
      if (nFlights > 0) { step(`results after ${(i+1)*2}s (${nFlights} flights)`); break; }
    }
    if (!(nFlights > 0)) { out.result='NO_SEARCH_RESULTS'; out.nFlights=nFlights; throw new Error('no flight results'); }

    // 2) pick an ADIVAHA flight (fare_tolerance 2% absorbs the simulated re-price;
    //    tiqwa has 0% tolerance + hold, so its first-result re-price BLOCKS pay by
    //    design — not an inline bug). Fall back to index 0 if none tagged.
    step('bookNow(adivaha flight)');
    const picked = await page.evaluate(() => {
      for (const r of document.querySelectorAll('[x-data]')){
        try {
          const d = window.Alpine.$data(r);
          if (d && typeof d.bookNow === 'function' && typeof d.paginatedFlights === 'function'){
            const arr = d.paginatedFlights();
            let idx = arr.findIndex(f => String(f.supplier||'').toLowerCase().includes('adivaha'));
            if (idx < 0) idx = 0;
            d.bookNow(arr[idx], idx);
            return { idx, supplier: arr[idx] && arr[idx].supplier, suppliers: [...new Set(arr.map(f=>f.supplier))] };
          }
        } catch(e){}
      }
      return { err:'no component' };
    });
    out.picked = picked;
    step('picked supplier='+(picked.supplier||'?')+' (avail: '+JSON.stringify(picked.suppliers||[])+')');
    await page.waitForURL(/\/flights\/booking\/[a-f0-9]{16}/, { timeout:45000 }).catch(()=>{});
    const url = page.url();
    const m = url.match(/\/flights\/booking\/([a-f0-9]{16})/);
    if (!m) { out.bookingUrl=url; throw new Error('did not reach booking page'); }
    const hash = m[1];
    step('booking page '+hash);
    await sleep(2500);

    // 3) fill the guest form (domestic: title/first/last + lead contact + verify)
    step('filling adaptive form');
    const fill = await page.evaluate(() => {
      const authEl = document.querySelector('[x-data*="bookingAuth"]');
      const a = window.Alpine.$data(authEl);
      a.bookingType='guest';
      Object.assign(a.primary_guest, { title:'Mr', first_name:'Pay', last_name:'Test', email:'paytest@example.com', verify_email:'paytest@example.com', country_code:'NG', phone:'8031234567' });
      let f=null; for(const r of document.querySelectorAll('[x-data]')){ try{const d=window.Alpine.$data(r); if(d&&typeof d.tryInlinePay==='function'){f=d;break;}}catch(e){} }
      if (!f) return {err:'no form'};
      const p = f.formData.passengers['adult_0'];
      Object.assign(p, { title:'Mr', first_name:'Pay', last_name:'Test', dob_day:'01', dob_month:'01', dob_year:'1990' });
      // pick Paystack gateway
      const gw = Object.entries(window.__gwById||{}).find(([id,g])=>g.name==='paystack');
      if (gw) f.formData.selected_payment = gw[0];
      return { ok:true, gw: f.formData.selected_payment, pax:Object.keys(f.formData.passengers) };
    });
    out.fill = fill;
    if (fill.err) throw new Error('fill failed: '+fill.err);
    step('selected paystack gw='+fill.gw);

    // 4) submit -> inline popup should open on this page
    step('submitBooking()');
    await page.evaluate(() => {
      for (const r of document.querySelectorAll('[x-data]')){ try{const d=window.Alpine.$data(r); if(d&&typeof d.tryInlinePay==='function'){ d.submitBooking(); break; }}catch(e){} }
    });

    // Capture the invoice_id created (poll the newest flights booking for this email)
    let invId=null;
    for (let i=0;i<20;i++){
      await sleep(1500);
      const row = db(`SELECT invoice_id FROM bookings WHERE email='paytest@example.com' ORDER BY id DESC LIMIT 1`);
      if (row && !row.startsWith('DBERR') && row.length>=6){ invId=row; break; }
    }
    out.invoiceId = invId;
    if (!invId) throw new Error('no booking row created (revalidation may have blocked a simulated draft)');
    step('booking created invoice '+invId+' status='+db(`SELECT payment_status FROM bookings WHERE invoice_id='${invId}'`));

    // 5) settle the inline Paystack popup
    step('settling Paystack popup');
    const isPaid = async () => db(`SELECT payment_status FROM bookings WHERE invoice_id='${invId}'`)==='paid';
    const settle = await settlePaystack(page, step, isPaid);
    out.settle = settle;

    // 6) poll DB for paid (authoritative)
    let paid=false;
    for (let i=0;i<20;i++){
      const ps = db(`SELECT payment_status FROM bookings WHERE invoice_id='${invId}'`);
      if (ps === 'paid') { paid=true; break; }
      await sleep(2000);
    }
    out.final = {
      payment_status: db(`SELECT payment_status FROM bookings WHERE invoice_id='${invId}'`),
      booking_status: db(`SELECT booking_status FROM bookings WHERE invoice_id='${invId}'`),
    };
    out.result = paid ? 'PAID' : 'NOT_PAID';
  } catch (e) {
    out.result = out.result || 'ERROR';
    out.error = e.message;
  }
  console.log('\n=== RESULT ===');
  console.log(JSON.stringify(out, null, 2));
  await sleep(1500);
  await browser.close();
  process.exit(out.result==='PAID'?0:1);
})();
