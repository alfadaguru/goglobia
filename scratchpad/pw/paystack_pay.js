// PROVEN Paystack-TEST pay helper (cracked 2026-12-04). Given a logged-in page sitting
// on an invoice, selects the Online Payment gateway, calls the real processPayment(),
// drives the Paystack hosted TEST checkout (Card → Success → Pay), and polls the DB
// until payment_status=paid. Returns {paid, txn, finalStatus}.
// Pre-reqs proven to matter: (1) customer email must be Paystack-valid (not @local.test);
// (2) pay in one continuous session (booking-expiry gate else bounces "Session Expired").
const { execSync } = require('child_process');
const db=s=>{try{return execSync(`/Applications/XAMPP/xamppfiles/bin/mysql -uroot goglobia -N -e "${s.replace(/"/g,'\\"')}"`,{encoding:'utf8'}).trim();}catch(e){return'DBERR';}};

async function paystackPay(page, invoiceId, log=console.log){
  // 1. select the external "Online Payment" gateway
  await page.evaluate(()=>{const s=document.getElementById('payment_gateway');if(s){const o=[...s.options].find(x=>/online payment/i.test(x.textContent));if(o){s.value=o.value;s.dispatchEvent(new Event('change',{bubbles:true}));}}});
  await page.waitForTimeout(1200);
  // 2. call the real processPayment() (builds form w/ csrf meta + gateway_id, submits)
  await page.evaluate(()=>{ if(typeof processPayment==='function') processPayment(); });
  // wait for the navigation to settle (either checkout.paystack.com or the proceed page)
  await page.waitForTimeout(3000);
  await page.waitForURL(/checkout\.paystack\.com/,{timeout:15000}).catch(()=>{});
  await page.waitForTimeout(2500);
  const onPaystack=/checkout\.paystack\.com/.test(page.url());
  log('  paystack checkout:', onPaystack?page.url().slice(0,55):'DID NOT REACH ('+page.url().slice(0,55)+')');
  if(!onPaystack){
    // capture why (flash on the invoice/proceed page)
    const txt=(await page.evaluate(()=>document.body?.innerText||'')).replace(/\s+/g,' ').slice(0,200);
    return {paid:false, reason:'no-paystack', pageText:txt, finalStatus:db(`SELECT payment_status FROM bookings WHERE invoice_id='${invoiceId}'`)};
  }
  // 3. TEST checkout: the Success/Declined "options" are styled DIVs (not <input radio>).
  //    Click the one reading exactly "Success", then the green Pay button. Do it with
  //    real Playwright clicks (which dispatch proper pointer events the widget listens for).
  await page.waitForTimeout(3500);
  // the Success option — click its row; try a few robust locators
  let sokClicked=false;
  for(const loc of [
    page.getByText('Success',{exact:true}),
    page.locator('label:has-text("Success")'),
    page.locator('div:has-text("Success")').last(),
  ]){
    if(await loc.count().catch(()=>0)){
      await loc.first().scrollIntoViewIfNeeded().catch(()=>{});
      await loc.first().click({timeout:5000}).catch(()=>{});
      sokClicked=true; break;
    }
  }
  log('  success clicked:', sokClicked);
  await page.waitForTimeout(2000);
  // now the Pay button — RETRY several times with varied locators (the test popup's
  // Pay button is enabled only after Success settles, and its label varies:
  // "Pay NGN 224,162.94" / "Pay ₦..." / "Pay"). Click until the DB flips or we run out.
  const payLocators = () => ([
    page.getByRole('button',{name:/Pay\s*(NGN|₦|N)?\s*[\d,]/i}),
    page.getByRole('button',{name:/^Pay\b/i}),
    page.locator('button:has-text("Pay")'),
    page.locator('button[type=submit]'),
  ]);
  let payClicks=0;
  for(let attempt=0; attempt<6; attempt++){
    const already=db(`SELECT payment_status FROM bookings WHERE invoice_id='${invoiceId}'`);
    if(/^paid$/i.test(already)) break;
    for(const loc of payLocators()){
      const cnt=await loc.count().catch(()=>0);
      if(cnt){ await loc.first().click({timeout:4000}).catch(()=>{}); payClicks++; break; }
    }
    await page.waitForTimeout(2500);
  }
  log('  pay button clicks attempted:', payClicks);
  // 4. poll DB for paid (longer — supplier issue loopback can take ~10s)
  let fin='';
  for(let i=0;i<12;i++){ fin=db(`SELECT CONCAT(payment_status,'|',booking_status,'|',IFNULL(transaction_id,'-')) FROM bookings WHERE invoice_id='${invoiceId}'`); if(/^(paid|refunded)\|/i.test(fin))break; await page.waitForTimeout(2500); }
  const paid=/^paid\|/i.test(fin);
  log('  FINAL DB:', fin, paid?'  >>> PAID':'  >>> NOT PAID');
  return {paid, finalStatus:fin, afterUrl:page.url().slice(0,80)};
}
module.exports = { paystackPay, db };
