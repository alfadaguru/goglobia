// Diagnose why oneway bookings end UNPAID: book one, then pay with VERBOSE logging.
const { chromium } = require('playwright');
const L = require('./lib.js');
const { paystackPay } = require('/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/paystack_pay.js');
const BASE=L.BASE_IP, EMAIL='e2e.goglobia.test@gmail.com', PASS='TestPass123!', UID='72271a4669ec31796365217';
const log=(...a)=>console.log(...a);
const rc=`(()=>{const r=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&'filteredFlights' in x._x_dataStack[0];}catch(e){return false;}});return r?r._x_dataStack[0]:null;})`;
const bc=`(()=>{const r=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&typeof x._x_dataStack[0].submitBooking==='function';}catch(e){return false;}});return r?r._x_dataStack[0]:null;})`;
(async()=>{
  const b=await chromium.launch({headless:false,slowMo:150});
  const page=await (await b.newContext({viewport:{width:1500,height:1250}})).newPage(); page.setDefaultTimeout(60000);
  await L.login(page, BASE, EMAIL, PASS);
  const url=L.customerSearchUrl('oneway', L.PAX.AC);
  let n=0,adv=0;
  const sc=`(()=>{const d=eval(${rc.toString()})();const f=d?(d.filteredFlights||[]):[];const S=(x)=>{const seg=(x.segments&&x.segments[0]&&x.segments[0][0])?x.segments[0][0]:(x.segments&&x.segments[0])?x.segments[0]:x;const bd=(seg&&seg.booking_data)||x.booking_data||{};return String(bd.supplier||x.supplier||'');};return {n:f.length,adv:f.filter(x=>/adivaha/i.test(S(x))).length};})`;
  for(let attempt=0;attempt<2&&adv===0;attempt++){ await page.goto(BASE+url,{waitUntil:'domcontentloaded'}); for(let i=0;i<30;i++){await page.waitForTimeout(2000);const st=await page.evaluate((s)=>eval(s)(),sc);n=st.n;adv=st.adv;if(adv>0)break;} }
  log('results',n,'adivaha',adv);
  await page.evaluate(({rc})=>{const d=eval(rc)();const f=d.filteredFlights||[];const S=(x)=>{const seg=(x.segments&&x.segments[0]&&x.segments[0][0])?x.segments[0][0]:(x.segments&&x.segments[0])?x.segments[0]:x;const bd=(seg&&seg.booking_data)||x.booking_data||{};return String(bd.supplier||x.supplier||'');};let idx=f.findIndex(x=>/adivaha/i.test(S(x)));if(idx<0)idx=0;d.bookNow(f[idx],idx);},{rc});
  await page.waitForURL(/flights\/booking|flight\/booking/,{timeout:25000}).catch(()=>{});
  await page.waitForTimeout(6000);
  const passengers=L.buildPassengers(L.PAX.AC, EMAIL);
  await page.evaluate(({EMAIL,passengers})=>{const g=Alpine.$data(document.querySelector('[x-data*="bookingAuth"]'));if(g){g.primary_guest={title:'Mr',first_name:'Adult1',last_name:'Test',email:EMAIL,country_code:'NG',phone:'8030000000'};g.booking_for_someone_else=false;}const el=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&x._x_dataStack[0].formData&&x._x_dataStack[0].formData.passengers;}catch(e){return false;}});const m=el._x_dataStack[0];for(const k in passengers){if(m.formData.passengers[k])Object.assign(m.formData.passengers[k],passengers[k]);}g&&m.handleGuestUpdate&&m.handleGuestUpdate({primary_guest:g.primary_guest,booking_for_someone_else:false});},{EMAIL,passengers});
  await page.waitForTimeout(1000);
  let invId=null; page.on('response',async r=>{if(/flight\/booking\/submit/.test(r.url())){try{const j=JSON.parse(await r.text());if(j.invoice_id)invId=j.invoice_id;}catch(e){}}});
  await page.evaluate((bc)=>{const d=eval(bc)();if(d)d.submitBooking();},bc);
  await page.waitForURL(/invoice\/flights\//,{timeout:45000}).catch(()=>{});
  await page.waitForTimeout(3000);
  const inv=invId||(page.url().match(/invoice\/flights\/([A-Z0-9]+)/)||[])[1];
  log('INVOICE',inv,'| url',page.url().replace(BASE,''));
  log('pre-pay db:', L.db(`SELECT CONCAT(payment_status,'|',booking_status) FROM bookings WHERE invoice_id='${inv}'`));
  // PAY with VERBOSE logging
  await page.goto(BASE+'/invoice/flights/'+inv,{waitUntil:'domcontentloaded'}); await page.waitForTimeout(2500);
  log('--- invoice page loaded, url', page.url().replace(BASE,''));
  // is the gateway select present? is Make Payment present?
  const uiState=await page.evaluate(()=>{const g=document.getElementById('payment_gateway');const btns=[...document.querySelectorAll('button,a')].filter(x=>/make payment|pay/i.test(x.textContent||'')).map(x=>x.textContent.trim().slice(0,30));return {gatewaySelect:!!g, options:g?[...g.options].map(o=>o.textContent.trim()):[], payButtons:btns, hasProcessFn:typeof processPayment};});
  log('UI state:', JSON.stringify(uiState));
  const r=await paystackPay(page, inv, log);
  log('paystackPay:', JSON.stringify(r));
  log('FINAL db:', L.db(`SELECT CONCAT(payment_status,'|',booking_status,'|pnr=',IFNULL(pnr,'')) FROM bookings WHERE invoice_id='${inv}'`));
  await page.screenshot({path:'/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/flight_matrix/report/diag_pay.png',fullPage:true}).catch(()=>{});
  await b.close();
})().catch(e=>{console.error('CRASH',e.message);process.exit(1);});
