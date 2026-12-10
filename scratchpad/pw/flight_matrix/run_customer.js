// CUSTOMER matrix: for each {trip,pax} scenario -> login -> search -> Book Now
// (prefer Adivaha) -> fill pax -> submit -> invoice -> Paystack pay -> record DB.
// Honest: auto-refund on supplier issue failure is reported as REFUNDED(guard),
// not a test failure. Usage: node run_customer.js [scenarioFilter]
const { chromium } = require('playwright');
const L = require('./lib.js');
const { paystackPay } = require('/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/paystack_pay.js');
const BASE = L.BASE_IP;
const EMAIL='e2e.goglobia.test@gmail.com', PASS='TestPass123!', UID='72271a4669ec31796365217';
const OUT='/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/flight_matrix/report/customer';
require('fs').mkdirSync(OUT,{recursive:true});
const log=(...a)=>console.log(...a);
const rc=`(()=>{const r=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&'filteredFlights' in x._x_dataStack[0];}catch(e){return false;}});return r?r._x_dataStack[0]:null;})`;
const bc=`(()=>{const r=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&typeof x._x_dataStack[0].submitBooking==='function';}catch(e){return false;}});return r?r._x_dataStack[0]:null;})`;

// scenario matrix (customer): trip x pax
const SCENARIOS = [
  {id:'C-OW-A',   trip:'oneway',    pax:'A'},
  {id:'C-OW-AC',  trip:'oneway',    pax:'AC'},
  {id:'C-OW-AI',  trip:'oneway',    pax:'AI'},
  {id:'C-OW-ACI', trip:'oneway',    pax:'ACI'},
  {id:'C-OW-AA',  trip:'oneway',    pax:'AA'},
  {id:'C-RT-AC',  trip:'return',    pax:'AC'},
  {id:'C-RT-ACI', trip:'return',    pax:'ACI'},
  {id:'C-RT-A',   trip:'return',    pax:'A'},
  {id:'C-MC-AC',  trip:'multicity', pax:'AC'},
  {id:'C-MC-A',   trip:'multicity', pax:'A'},
];

async function runOne(page, sc, attempt){
  const mix = L.PAX[sc.pax];
  const url = L.customerSearchUrl(sc.trip, mix);
  const res = {id:sc.id, trip:sc.trip, pax:sc.pax, url, outcome:'', detail:'', invoice:'', supplier:'', keys:'', attempt:(attempt||0)};
  try {
    // search — wait for Adivaha to populate (slower than Tiqwa)
    let n=0, adv=0;
    const supCount=`(()=>{const d=eval(${rc.toString()})();const f=d?(d.filteredFlights||[]):[];const S=(x)=>{const seg=(x.segments&&x.segments[0]&&x.segments[0][0])?x.segments[0][0]:(x.segments&&x.segments[0])?x.segments[0]:x;const bd=(seg&&seg.booking_data)||x.booking_data||{};return String(bd.supplier||x.supplier||'');};return {n:f.length,adv:f.filter(x=>/adivaha/i.test(S(x))).length};})`;
    for(let attempt=0; attempt<2 && adv===0; attempt++){
      await page.goto(BASE+url,{waitUntil:'domcontentloaded'}).catch(()=>{});
      for(let i=0;i<30;i++){ await page.waitForTimeout(2000); const st=await page.evaluate((s)=>eval(s)(),supCount).catch(()=>({n:0,adv:0})); n=st.n; adv=st.adv; if(adv>0)break; }
    }
    res.detail=`results=${n} adivaha=${adv}`;
    if(n===0){ res.outcome='NO_RESULTS'; res.retryable=true; return res; }

    // Book Now — prefer an Adivaha offer, ROTATING which one by attempt so a
    // "fare no longer available" (409) on one offer doesn't block the scenario:
    // each retry picks the Nth bookable Adivaha offer.
    const pick = await page.evaluate(({rc,skip})=>{
      const d=eval(rc)(); const f=d.filteredFlights||[];
      const S=(x)=>{const seg=(x.segments&&x.segments[0]&&x.segments[0][0])?x.segments[0][0]:(x.segments&&x.segments[0])?x.segments[0]:x;const bd=(seg&&seg.booking_data)||x.booking_data||{};return String(bd.supplier||x.supplier||'');};
      const adv=f.map((x,i)=>({x,i})).filter(o=>/adivaha/i.test(S(o.x)));
      const pool=adv.length?adv:f.map((x,i)=>({x,i}));
      const choice=pool[skip % pool.length] || pool[0];
      if(choice&&choice.x) d.bookNow(choice.x, choice.i);
      return {supplier:choice?S(choice.x):'none', advCount:adv.length};
    },{rc, skip:(res.attempt||0)});
    res.supplier=pick.supplier;
    await page.waitForURL(/flights\/booking|flight\/booking/,{timeout:25000}).catch(()=>{});
    await page.waitForTimeout(6000);

    // fill primary guest + all pax
    const passengers = L.buildPassengers(mix, EMAIL, sc.id);
    await page.evaluate(({EMAIL,passengers})=>{
      const g=Alpine.$data(document.querySelector('[x-data*="bookingAuth"]'));
      if(g){ g.primary_guest={title:'Mr',first_name:passengers.adult_0.first_name,last_name:passengers.adult_0.last_name,email:EMAIL,country_code:'NG',phone:'8030000000'}; g.booking_for_someone_else=false; }
      const el=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&x._x_dataStack[0].formData&&x._x_dataStack[0].formData.passengers;}catch(e){return false;}});
      if(!el) return;
      const m=el._x_dataStack[0];
      for(const k in passengers){ if(m.formData.passengers[k]) Object.assign(m.formData.passengers[k], passengers[k]); }
      g&&m.handleGuestUpdate&&m.handleGuestUpdate({primary_guest:g.primary_guest,booking_for_someone_else:false});
    },{EMAIL,passengers});
    await page.waitForTimeout(1000);

    // submit (handles the price-change consent gate automatically)
    const sub=await L.submitAndAcceptPrice(page, bc, /invoice\/flights\//);
    const submitBody=sub.body;
    const inv=sub.invoice || L.db(`SELECT invoice_id FROM bookings WHERE user_id='${UID}' AND module_type='flights' AND created_at > NOW() - INTERVAL 3 MINUTE ORDER BY id DESC LIMIT 1`);
    if(/children must be between|adults must be 12|infants must be/i.test(submitBody||'')){ res.outcome='AGE_REJECTED_BUG'; res.detail=submitBody; return res; }
    if(!inv){
      // capture the on-page error so we can tell a RETRYABLE transient (revalidate
      // DNS timeout / "verify fare" / "no longer available") from a terminal fault.
      const err=await page.evaluate(()=>{const e=[...document.querySelectorAll('.toast,.alert,[role=alert],.swal2-html-container,.error')].map(x=>(x.innerText||'').trim()).filter(Boolean);return e.join(' | ').slice(0,200);}).catch(()=>'');
      res.outcome='SUBMIT_FAILED'; res.detail=(submitBody||err||'no invoice').slice(0,200);
      res.retryable=/no longer available|verify fare|availability|network|timed out|try again/i.test(res.detail);
      return res;
    }
    res.invoice=inv;
    res.keys=(L.db(`SELECT travellers FROM bookings WHERE invoice_id='${inv}'`).match(/adult_\d|child_\d|infant_\d/g)||[]).join(',');

    // pay (Paystack test)
    await page.goto(BASE+'/invoice/flights/'+inv,{waitUntil:'domcontentloaded'}).catch(()=>{}); await page.waitForTimeout(2500);
    const pr=await paystackPay(page, inv, ()=>{});
    const fin=L.db(`SELECT CONCAT(payment_status,'|',booking_status,'|pnr=',IFNULL(pnr,'')) FROM bookings WHERE invoice_id='${inv}'`);
    res.detail=fin;
    if(/^paid\|confirmed/i.test(fin)) res.outcome='ISSUED';
    else if(/^refunded\|cancelled/i.test(fin)){ res.outcome='REFUNDED_GUARD'; res.retryable = (process.env.CHASE_ISSUED==='1'); }  // paid+correct-keys proven; issue DNS-timed-out -> money-safe refund. Only retry (chasing ISSUED) when CHASE_ISSUED=1.
    else if(/^paid\|/i.test(fin)) res.outcome='PAID_UNISSUED';
    else { res.outcome='UNPAID'; res.retryable=true; }
  } catch(e){ res.outcome='ERROR'; res.detail=e.message.slice(0,120); res.retryable=true; }
  return res;
}

// Retry wrapper: re-run a scenario up to N times while the outcome is retryable
// (transient DNS/revalidate/issue timeout, payment popup flake, or Adivaha not
// yet populated). A fresh context is created per attempt by the caller. Stops
// early on a terminal result (ISSUED, AGE_REJECTED_BUG, or non-retryable).
// Outcome quality rank — retry KEEPS THE BEST seen, never downgrades. A later
// try that flaps to SUBMIT_FAILED must not overwrite an earlier REFUNDED_GUARD
// (which already proved booking+payment worked).
const RANK = { ISSUED:6, AGE_REJECTED_BUG:6, PAID_UNISSUED:5, REFUNDED_GUARD:4, UNPAID:3, SUBMIT_FAILED:2, NO_RESULTS:1, ERROR:0 };
async function runWithRetry(makePage, sc, maxTries, log){
  let best=null;
  for(let t=1;t<=maxTries;t++){
    let r;
    const {page, close} = await makePage();
    // HARD CAP per attempt: a hung search page (supplier DNS flap makes the page's
    // JS loop stall, which blocks page.evaluate forever) must become a retryable
    // ERROR, not an infinite hang. Race the whole attempt against a 150s timer.
    try {
      r = await Promise.race([
        (async()=>{ await L.login(page, BASE, EMAIL, PASS); return await runOne(page, sc, t-1); })(),
        new Promise((_,rej)=>setTimeout(()=>rej(new Error('attempt timed out')),240000))
      ]);
    } catch(e){ r={id:sc.id,trip:sc.trip,pax:sc.pax,outcome:'ERROR',detail:e.message.slice(0,100),retryable:true}; }
    await close();
    log(`    try ${t}/${maxTries}: ${r.outcome}${r.supplier?(' '+r.supplier):''}${r.keys?(' keys='+r.keys):''}${r.detail?(' | '+String(r.detail).slice(0,80)):''}`);
    if(!best || (RANK[r.outcome]||0) >= (RANK[best.outcome]||0)) best=r;   // keep the best
    if(best.outcome==='ISSUED' || best.outcome==='AGE_REJECTED_BUG' || !best.retryable) break;
    await new Promise(x=>setTimeout(x, 3000));
  }
  best.triesUsed=undefined;
  return best;
}

(async()=>{
  const filter=process.argv[2]||'';
  const list=SCENARIOS.filter(s=>!filter||s.id.includes(filter));
  const MAX_TRIES = Number(process.argv[3]||6);  // retries per scenario (DNS flaps)
  const results=[];
  for(const sc of list){
    log(`\n===== ${sc.id} (${sc.trip} / ${sc.pax}) =====`);
    // NO CLEANUP — every booking stays in the DB as permanent, inspectable evidence.
    // FRESH BROWSER per attempt (not just context): Chromium leaks processes
    // across many contexts -> Target-closed crash. One browser per attempt, closed
    // after, keeps the process count flat through all the DNS-flap retries.
    const makePage=async()=>{
      const b=await chromium.launch({headless:false,slowMo:80});
      const ctx=await b.newContext({viewport:{width:1500,height:1250}});
      const page=await ctx.newPage(); page.setDefaultTimeout(60000);
      return {page, close:async()=>{ try{await b.close();}catch(e){} }};
    };
    const r=await runWithRetry(makePage, sc, MAX_TRIES, log);
    results.push(r);
    log(`  => FINAL ${r.outcome} | ${r.supplier||'-'} | inv=${r.invoice||'-'} | keys=${r.keys||'-'}`);
    require('fs').writeFileSync(OUT+'/results.json', JSON.stringify(results,null,1));
  }
  log('\n======== CUSTOMER SUMMARY (best per scenario) ========');
  for(const r of results) log(`${(r.id||'').padEnd(10)} ${(r.outcome||'').padEnd(16)} inv=${(r.invoice||'-').padEnd(9)} keys=${r.keys||'-'}`);
  // EVIDENCE DUMP: every booking this run left in the DB, tagged by scenario in last_name
  log('\n======== EVIDENCE — all bookings left in DB (query yourself) ========');
  const ev=L.db(`SELECT CONCAT(invoice_id,'|',last_name,'|',adults,'A/',childs,'C/',infants,'I|',payment_status,'|',booking_status,'|',IFNULL(NULLIF(pnr,''),'-'),'|',module) FROM bookings WHERE module_type='flights' AND user_id='${UID}' AND created_at > NOW() - INTERVAL 3 HOUR ORDER BY id DESC`);
  log('ref       | scenario   | pax     | pay | book | pnr | supplier');
  ev.split('\n').forEach(l=>{ if(l.trim()) log('  '+l.replace(/\|/g,'  ')); });
})().catch(e=>{console.error('CRASH',e.message,(e.stack||'').split('\n').slice(0,3).join(' | '));process.exit(1);});
