// AGENT matrix: agent logs in -> books via the SAME /flights funnel (agent markup
// applies) -> settles from WALLET at /agent/booking/{inv}/pay (click the real
// "Pay from wallet" button) -> record DB. Usage: node run_agent.js [filter]
const { chromium } = require('playwright');
const L = require('./lib.js');
const BASE = L.BASE_IP;
const EMAIL='agentb@e2e.test', PASS='TestPass123!';
const OUT='/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/flight_matrix/report/agent';
require('fs').mkdirSync(OUT,{recursive:true});
const log=(...a)=>console.log(...a);
const rc=`(()=>{const r=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&'filteredFlights' in x._x_dataStack[0];}catch(e){return false;}});return r?r._x_dataStack[0]:null;})`;
const bc=`(()=>{const r=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&typeof x._x_dataStack[0].submitBooking==='function';}catch(e){return false;}});return r?r._x_dataStack[0]:null;})`;

const SCENARIOS = [
  {id:'AG-OW-A',   trip:'oneway',    pax:'A'},
  {id:'AG-OW-AC',  trip:'oneway',    pax:'AC'},
  {id:'AG-OW-AI',  trip:'oneway',    pax:'AI'},
  {id:'AG-OW-ACI', trip:'oneway',    pax:'ACI'},
  {id:'AG-OW-AA',  trip:'oneway',    pax:'AA'},
  {id:'AG-RT-AC',  trip:'return',    pax:'AC'},
  {id:'AG-RT-ACI', trip:'return',    pax:'ACI'},
  {id:'AG-MC-AC',  trip:'multicity', pax:'AC'},
];
let AGID='';

async function runOne(page, sc){
  const mix=L.PAX[sc.pax]; const url=L.customerSearchUrl(sc.trip, mix);
  const res={id:sc.id,trip:sc.trip,pax:sc.pax,url,outcome:'',detail:'',invoice:'',supplier:'',keys:''};
  try {
    let n=0,adv=0;
    const supCount=`(()=>{const d=eval(${rc.toString()})();const f=d?(d.filteredFlights||[]):[];const S=(x)=>{const seg=(x.segments&&x.segments[0]&&x.segments[0][0])?x.segments[0][0]:(x.segments&&x.segments[0])?x.segments[0]:x;const bd=(seg&&seg.booking_data)||x.booking_data||{};return String(bd.supplier||x.supplier||'');};return {n:f.length,adv:f.filter(x=>/adivaha/i.test(S(x))).length};})`;
    for(let attempt=0;attempt<2&&adv===0;attempt++){
      await page.goto(BASE+url,{waitUntil:'domcontentloaded'}).catch(()=>{});
      for(let i=0;i<30;i++){await page.waitForTimeout(2000);const st=await page.evaluate((s)=>eval(s)(),supCount).catch(()=>({n:0,adv:0}));n=st.n;adv=st.adv;if(adv>0)break;}
    }
    res.detail=`results=${n} adivaha=${adv}`;
    if(n===0){res.outcome='NO_RESULTS';res.retryable=true;return res;}
    const pick=await page.evaluate(({rc})=>{const d=eval(rc)();const f=d.filteredFlights||[];const S=(x)=>{const seg=(x.segments&&x.segments[0]&&x.segments[0][0])?x.segments[0][0]:(x.segments&&x.segments[0])?x.segments[0]:x;const bd=(seg&&seg.booking_data)||x.booking_data||{};return String(bd.supplier||x.supplier||'');};let idx=f.findIndex(x=>/adivaha/i.test(S(x)));if(idx<0)idx=0;const chosen=f[idx];if(chosen)d.bookNow(chosen,idx);return{supplier:chosen?S(chosen):'none'};},{rc});
    res.supplier=pick.supplier;
    await page.waitForURL(/flights\/booking|flight\/booking/,{timeout:25000}).catch(()=>{});
    await page.waitForTimeout(6000);
    const passengers=L.buildPassengers(mix, EMAIL, sc.id);
    await page.evaluate(({EMAIL,passengers})=>{
      const g=Alpine.$data(document.querySelector('[x-data*="bookingAuth"]'));
      if(g){g.primary_guest={title:'Mr',first_name:passengers.adult_0.first_name,last_name:passengers.adult_0.last_name,email:EMAIL,country_code:'NG',phone:'8030000000'};g.booking_for_someone_else=false;}
      const el=[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&x._x_dataStack[0].formData&&x._x_dataStack[0].formData.passengers;}catch(e){return false;}});
      if(!el)return;const m=el._x_dataStack[0];
      for(const k in passengers){if(m.formData.passengers[k])Object.assign(m.formData.passengers[k],passengers[k]);}
      g&&m.handleGuestUpdate&&m.handleGuestUpdate({primary_guest:g.primary_guest,booking_for_someone_else:false});
    },{EMAIL,passengers});
    await page.waitForTimeout(1000);
    const sub=await L.submitAndAcceptPrice(page, bc, /invoice\/flights\//);
    const submitBody=sub.body;
    const inv=sub.invoice||L.db(`SELECT invoice_id FROM bookings WHERE user_id='${AGID}' AND module_type='flights' AND created_at > NOW() - INTERVAL 3 MINUTE ORDER BY id DESC LIMIT 1`);
    if(/children must be between|adults must be 12|infants must be/i.test(submitBody||'')){res.outcome='AGE_REJECTED_BUG';res.detail=submitBody;return res;}
    if(!inv){ const err=await page.evaluate(()=>{const e=[...document.querySelectorAll('.toast,.alert,[role=alert],.swal2-html-container,.error')].map(x=>(x.innerText||'').trim()).filter(Boolean);return e.join(' | ').slice(0,200);}).catch(()=>''); res.outcome='SUBMIT_FAILED';res.detail=(submitBody||err||'no invoice').slice(0,200); res.retryable=/no longer available|verify fare|availability|network|timed out|try again/i.test(res.detail); return res; }
    res.invoice=inv;
    res.keys=(L.db(`SELECT travellers FROM bookings WHERE invoice_id='${inv}'`).match(/adult_\d|child_\d|infant_\d/g)||[]).join(',');

    // AGENT WALLET PAY: go to /agent/booking/{inv}/pay and click the real pay button
    await page.goto(BASE+'/agent/booking/'+inv+'/pay',{waitUntil:'domcontentloaded'}).catch(()=>{});
    await page.waitForTimeout(2500);
    page.on('dialog',async d=>{await d.accept().catch(()=>{});});
    // confirm screen: data-testid="booking-pay-submit" inside booking-pay-form
    const payBtn=page.locator('[data-testid=booking-pay-submit]').first();
    if(await payBtn.count()){ await payBtn.scrollIntoViewIfNeeded().catch(()=>{}); await payBtn.click().catch(()=>{}); }
    else { await page.evaluate(()=>{const f=document.querySelector('[data-testid=booking-pay-form]')||document.querySelector('form[action*="/pay"]');if(f)f.submit();}); }
    await page.waitForTimeout(8000);
    const fin=L.db(`SELECT CONCAT(payment_status,'|',booking_status,'|pnr=',IFNULL(pnr,'')) FROM bookings WHERE invoice_id='${inv}'`);
    res.detail=fin;
    if(/^paid\|confirmed/i.test(fin))res.outcome='ISSUED';
    else if(/^refunded\|cancelled/i.test(fin)){res.outcome='REFUNDED_GUARD';res.retryable=(process.env.CHASE_ISSUED==='1');}
    else if(/^paid\|/i.test(fin))res.outcome='PAID_UNISSUED';
    else {res.outcome='UNPAID';res.retryable=true;}
  } catch(e){res.outcome='ERROR';res.detail=e.message.slice(0,120);res.retryable=true;}
  return res;
}

const RANK = { ISSUED:6, AGE_REJECTED_BUG:6, PAID_UNISSUED:5, REFUNDED_GUARD:4, UNPAID:3, SUBMIT_FAILED:2, NO_RESULTS:1, ERROR:0 };
async function runWithRetry(makePage, sc, maxTries, log){
  let best=null;
  for(let t=1;t<=maxTries;t++){
    let r;
    const {page, close}=await makePage();
    try {
      r = await Promise.race([
        (async()=>{ await L.login(page, BASE, EMAIL, PASS); return await runOne(page, sc); })(),
        new Promise((_,rej)=>setTimeout(()=>rej(new Error('attempt timed out')),240000))
      ]);
    } catch(e){ r={id:sc.id,trip:sc.trip,pax:sc.pax,outcome:'ERROR',detail:e.message.slice(0,100),retryable:true}; }
    await close();
    log(`    try ${t}/${maxTries}: ${r.outcome}${r.supplier?(' '+r.supplier):''}${r.keys?(' keys='+r.keys):''}${r.detail?(' | '+String(r.detail).slice(0,80)):''}`);
    if(!best || (RANK[r.outcome]||0) >= (RANK[best.outcome]||0)) best=r;
    if(best.outcome==='ISSUED'||best.outcome==='AGE_REJECTED_BUG'||!best.retryable) break;
    await new Promise(x=>setTimeout(x,3000));
  }
  return best;
}

(async()=>{
  const filter=process.argv[2]||'';
  const MAX_TRIES=Number(process.argv[3]||6);
  const list=SCENARIOS.filter(s=>!filter||s.id.includes(filter));
  AGID=L.db(`SELECT user_id FROM users WHERE email='${EMAIL}'`);
  log('agent wallet:', L.db(`SELECT balance FROM wallets WHERE user_id='${AGID}' AND currency='NGN'`));
  const results=[];
  for(const sc of list){
    log(`\n===== ${sc.id} (${sc.trip}/${sc.pax}) =====`);
    const makePage=async()=>{ const b=await chromium.launch({headless:false,slowMo:80}); const ctx=await b.newContext({viewport:{width:1500,height:1250}}); const page=await ctx.newPage(); page.setDefaultTimeout(60000); return {page, close:async()=>{ try{await b.close();}catch(e){} }}; };
    const r=await runWithRetry(makePage, sc, MAX_TRIES, log);
    results.push(r);
    log(`  => FINAL ${r.outcome} | ${r.supplier||'-'} | inv=${r.invoice||'-'} | keys=${r.keys||'-'}`);
    require('fs').writeFileSync(OUT+'/results.json', JSON.stringify(results,null,1));
  }
  log('\n======== AGENT SUMMARY ========');
  for(const r of results) log(`${(r.id||'').padEnd(11)} ${(r.outcome||'').padEnd(16)} inv=${(r.invoice||'-').padEnd(9)} keys=${r.keys||'-'}`);
  log('final wallet:', L.db(`SELECT balance FROM wallets WHERE user_id='${AGID}' AND currency='NGN'`));
  log('\n======== EVIDENCE — all agent bookings left in DB ========');
  const ev=L.db(`SELECT CONCAT(invoice_id,'|',last_name,'|',adults,'A/',childs,'C/',infants,'I|',payment_status,'|',booking_status,'|',IFNULL(NULLIF(pnr,''),'-'),'|',module) FROM bookings WHERE module_type='flights' AND (user_id='${AGID}' OR email='${EMAIL}') AND created_at > NOW() - INTERVAL 3 HOUR ORDER BY id DESC`);
  log('ref       | scenario   | pax     | pay | book | pnr | supplier');
  ev.split('\n').forEach(l=>{ if(l.trim()) log('  '+l.replace(/\|/g,'  ')); });
  log('\n======== WALLET LEDGER (debit/refund proof) ========');
  const wl=L.db(`SELECT CONCAT(created_at,'|',direction,'|',amount,'|bal=',balance_after,'|',IFNULL(reason,''),'|ref=',IFNULL(ref_id,'')) FROM wallet_ledger WHERE user_id='${AGID}' AND created_at > NOW() - INTERVAL 3 HOUR ORDER BY id DESC LIMIT 20`);
  wl.split('\n').forEach(l=>{ if(l.trim()) log('  '+l.replace(/\|/g,'  ')); });
})().catch(e=>{console.error('CRASH',e.message,(e.stack||'').split('\n').slice(0,3).join(' | '));process.exit(1);});
