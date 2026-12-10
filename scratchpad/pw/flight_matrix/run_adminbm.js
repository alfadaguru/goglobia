// ADMIN BOOKING MANAGER matrix: for each {trip,pax} -> admin login -> BM LIVE
// flight search (oneway/return/multicity) -> select Adivaha offer -> fill pax
// (alpha names, correct Types+DOBs, tagged in last_name) -> Create -> manual
// transfer -> click the REAL "Verify & confirm" button -> issued. Bookings LEFT
// in DB as evidence. Usage: node run_adminbm.js [filter] [maxTries]
const { chromium } = require('playwright');
const L = require('./lib.js');
const BASE='http://localhost/goglobia';   // admin uses localhost session
const ADMIN='admin@goglobia.com', PASS='TestPass123!';
const OUT='/Applications/XAMPP/xamppfiles/htdocs/goglobia/scratchpad/pw/flight_matrix/report/adminbm';
require('fs').mkdirSync(OUT,{recursive:true});
const log=(...a)=>console.log(...a);
const db=L.db;
const comp=`[...document.querySelectorAll('[x-data]')].find(x=>{try{return x._x_dataStack&&x._x_dataStack[0].createBooking&&x._x_dataStack[0].pax;}catch(e){return false;}})`;

// admin BM scenarios: BM supports oneway + return + (now) multicity
const SCENARIOS = [
  {id:'BM-OW-A',   trip:'oneway',    pax:'A'},
  {id:'BM-OW-AC',  trip:'oneway',    pax:'AC'},
  {id:'BM-OW-AI',  trip:'oneway',    pax:'AI'},
  {id:'BM-OW-ACI', trip:'oneway',    pax:'ACI'},
  {id:'BM-OW-AA',  trip:'oneway',    pax:'AA'},
  {id:'BM-RT-AC',  trip:'return',    pax:'AC'},
  {id:'BM-RT-ACI', trip:'return',    pax:'ACI'},
  {id:'BM-MC-AC',  trip:'multicity', pax:'AC'},
];
const DEPART='2026-12-26', RET='2027-01-05';
const ORD=['One','Two','Three','Four','Five'];
const alpha=(s)=>String(s||'').replace(/[^A-Za-z]/g,'')||'Test';
// BM pax[] rows (alpha names, correct type+dob), tagged in last_name
function bmPax(mix, tag){
  const ln=alpha(tag); const out=[];
  const add=(type,i)=>{ const d=L.DOB[type]; out.push({type,title:(type==='adult'?'Mr':'Mstr'),first_name:(type[0].toUpperCase()+type.slice(1))+ORD[i],last_name:ln,passport_number:'',nationality:'NG',dob:`${d.y}-${d.m}-${d.d}`,ticket_number:''}); };
  for(let i=0;i<mix.adults;i++)add('adult',i);
  for(let i=0;i<mix.children;i++)add('child',i);
  for(let i=0;i<mix.infants;i++)add('infant',i);
  return out;
}

async function loginAdmin(p){
  await p.goto(BASE+'/login',{waitUntil:'domcontentloaded'}); await p.waitForTimeout(1200);
  await p.fill('#email',ADMIN).catch(async()=>await p.fill('input[name=email]',ADMIN));
  await p.fill('#password',PASS).catch(async()=>await p.fill('input[name=password]',PASS));
  if(await p.locator('#login-form button[type=submit]').first().count()) await p.locator('#login-form button[type=submit]').first().click().catch(()=>{});
  else await p.locator('#password').press('Enter').catch(()=>{});
  await p.waitForURL(u=>!/\/login(\?|$)/.test(u.toString()),{timeout:15000}).catch(()=>{});
  await p.waitForTimeout(1500);
  return p.url();
}

async function runOne(p, sc, attempt){
  const mix=L.PAX[sc.pax];
  const res={id:sc.id,trip:sc.trip,pax:sc.pax,outcome:'',detail:'',invoice:'',supplier:'',keys:'',attempt:(attempt||0)};
  try {
    await p.goto(BASE+'/admin/booking-manager/flights',{waitUntil:'domcontentloaded',timeout:60000}).catch(()=>{}); await p.waitForTimeout(2500);
    // configure LIVE search by trip type
    await p.evaluate(({comp,sc,mix,DEPART,RET})=>{
      const d=eval(comp)._x_dataStack[0];
      d.mode='live'; d.service='flights'; d.intl=false; d.live.class='economy';
      d.live.adults=mix.adults; d.live.children=mix.children; d.live.infants=mix.infants;
      d.cust.first_name='BM'; d.cust.last_name='Matrix'; d.cust.email='bmmatrix@goglobia.com'; d.cust.phone='09046024293';
      if(sc.trip==='multicity'){
        d.live.type='multicity';
        if(typeof d.initLegs==='function') d.initLegs();
        d.live.legs=[{from:'LOS',to:'ABV',date:'2026-12-26'},{from:'ABV',to:'KAN',date:'2026-12-29'}];
      } else {
        d.live.type=(sc.trip==='return'?'return':'oneway');
        d.live.origin='LOS'; d.live.destination='ABV'; d.live.departure_date=DEPART;
        if(sc.trip==='return') d.live.return_date=RET;
      }
    },{comp,sc,mix,DEPART,RET});
    // run search, wait for Adivaha
    let results=0,hasAdv=false;
    for(let a=0;a<3&&!hasAdv;a++){
      await p.evaluate(({comp})=>eval(comp)._x_dataStack[0].runSearch(),{comp});
      for(let i=0;i<40;i++){
        await p.waitForTimeout(1500);
        const st=await p.evaluate(({comp})=>{const d=eval(comp)._x_dataStack[0];const S=(r)=>{const seg=(r.segments&&r.segments[0]&&r.segments[0][0])?r.segments[0][0]:(r.segments&&r.segments[0])?r.segments[0]:r;const bd=(seg&&seg.booking_data)||r.booking_data||{};return String(bd.supplier||r.supplier||'');};return {searching:d.searching,searched:d.searched,n:(d.results||[]).length,adv:(d.results||[]).filter(r=>/adivaha/i.test(S(r))).length};},{comp});
        if(!st.searching&&st.searched){results=st.n;hasAdv=st.adv>0;break;}
        if(st.adv>0){results=st.n;hasAdv=true;break;}
      }
    }
    res.detail=`results=${results} adivaha=${hasAdv}`;
    if(results===0){res.outcome='NO_RESULTS';res.retryable=true;return res;}

    // select Nth Adivaha offer (rotate by attempt), fill pax
    const pick=await p.evaluate(({comp,skip,pax})=>{
      const d=eval(comp)._x_dataStack[0];
      const S=(r)=>{const seg=(r.segments&&r.segments[0]&&r.segments[0][0])?r.segments[0][0]:(r.segments&&r.segments[0])?r.segments[0]:r;const bd=(seg&&seg.booking_data)||r.booking_data||{};return String(bd.supplier||r.supplier||'');};
      const advIdx=(d.results||[]).map((r,i)=>({r,i})).filter(o=>/adivaha/i.test(S(o.r)));
      const pool=advIdx.length?advIdx:(d.results||[]).map((r,i)=>({r,i}));
      const ch=pool[skip%pool.length]||pool[0];
      if(typeof d.selectOffer==='function') d.selectOffer(ch.i); else {d.selectedOffer=ch.i;d.selectedRaw=d.results[ch.i].raw;d.selectedSupplier=d.results[ch.i].supplier;}
      const r=d.results[ch.i]||{};
      const price=Number(r.price||r.total||r.amount||(r.raw&&(r.raw.price||r.raw.amount))||0)||160000;
      d.pax=pax;
      d.price.sell=Math.round(price); d.price.cost=Math.round(price*0.95);
      return {supplier:d.selectedSupplier, sell:d.price.sell};
    },{comp, skip:res.attempt, pax:bmPax(mix, sc.id)});
    res.supplier=pick.supplier;
    await p.waitForTimeout(600);

    // CREATE
    await p.evaluate(({comp})=>eval(comp)._x_dataStack[0].createBooking(),{comp});
    await p.waitForTimeout(5000);
    const created=await p.evaluate(({comp})=>{const d=eval(comp)._x_dataStack[0];return {created:d.created,inv:d.invoiceId,msg:d.formMsg};},{comp});
    const inv=created.inv || db(`SELECT invoice_id FROM bookings WHERE email='bmmatrix@goglobia.com' AND created_at > NOW() - INTERVAL 3 MINUTE ORDER BY id DESC LIMIT 1`);
    if(!inv){ res.outcome='CREATE_FAILED'; res.detail=(created.msg||'no invoice').slice(0,160); res.retryable=/available|try again|reselect|missing/i.test(res.detail); return res; }
    res.invoice=inv;
    res.keys=(db(`SELECT travellers FROM bookings WHERE invoice_id='${inv}'`).match(/adult_\d|child_\d|infant_\d/g)||[]).join(',');

    // PAY manual_transfer
    await p.evaluate(({comp})=>eval(comp)._x_dataStack[0].payManual(),{comp});
    await p.waitForTimeout(2500);

    // VERIFY — go to the queue, click the real button (dialog auto-accepted)
    p.on('dialog', async dlg=>{ await dlg.accept().catch(()=>{}); });
    await p.goto(BASE+'/admin/booking-manager/verify',{waitUntil:'domcontentloaded'}); await p.waitForTimeout(2500);
    const btn=p.locator('tr',{hasText:inv}).locator('button',{hasText:/Verify/i}).first();
    if(await btn.count()){ await btn.scrollIntoViewIfNeeded().catch(()=>{}); await btn.click().catch(()=>{}); }
    // the admin BM verify -> supplier issue loopback is async (~15-25s:
    // compliance-quote then book). POLL the DB until confirmed/refunded or ~40s.
    let fin='';
    for(let i=0;i<20;i++){
      await p.waitForTimeout(2500);
      fin=db(`SELECT CONCAT(payment_status,'|',booking_status,'|pnr=',IFNULL(pnr,'')) FROM bookings WHERE invoice_id='${inv}'`);
      if(/\|confirmed\|/i.test(fin) || /^refunded/i.test(fin)) break;
    }
    res.detail=fin;
    if(/^paid\|confirmed/i.test(fin)) res.outcome='ISSUED';
    else if(/^paid\|pending/i.test(fin)){ res.outcome='PAID_HELD'; res.retryable=(process.env.CHASE_ISSUED==='1'); }   // issue held (tiqwa async / fare guard)
    else if(/^refunded/i.test(fin)){ res.outcome='REFUNDED_GUARD'; res.retryable=(process.env.CHASE_ISSUED==='1'); }
    else { res.outcome='UNVERIFIED'; res.retryable=true; }
  } catch(e){ res.outcome='ERROR'; res.detail=e.message.slice(0,120); res.retryable=true; }
  return res;
}

const RANK={ISSUED:6,PAID_HELD:4,REFUNDED_GUARD:3,UNVERIFIED:2,CREATE_FAILED:1,NO_RESULTS:1,ERROR:0};
(async()=>{
  const filter=process.argv[2]||''; const MAX=Number(process.argv[3]||4);
  const list=SCENARIOS.filter(s=>!filter||s.id.includes(filter));
  const b=await chromium.launch({headless:false,slowMo:120});
  const results=[];
  for(const sc of list){
    log(`\n===== ${sc.id} (${sc.trip}/${sc.pax}) =====`);
    let best=null;
    for(let t=1;t<=MAX;t++){
      const ctx=await b.newContext({viewport:{width:1500,height:1100}}); const p=await ctx.newPage(); p.setDefaultTimeout(60000);
      let r;
      try { r=await Promise.race([ (async()=>{ await loginAdmin(p); return await runOne(p,sc,t-1); })(), new Promise((_,rej)=>setTimeout(()=>rej(new Error('attempt timed out')),240000)) ]); }
      catch(e){ r={id:sc.id,trip:sc.trip,pax:sc.pax,outcome:'ERROR',detail:e.message.slice(0,100),retryable:true}; }
      await ctx.close().catch(()=>{});
      log(`    try ${t}/${MAX}: ${r.outcome}${r.supplier?(' '+r.supplier):''}${r.keys?(' keys='+r.keys):''}${r.detail?(' | '+String(r.detail).slice(0,70)):''}`);
      if(!best||(RANK[r.outcome]||0)>=(RANK[best.outcome]||0)) best=r;
      if(best.outcome==='ISSUED'||!best.retryable) break;
      await new Promise(x=>setTimeout(x,3000));
    }
    results.push(best);
    log(`  => FINAL ${best.outcome} | inv=${best.invoice||'-'} | keys=${best.keys||'-'}`);
    require('fs').writeFileSync(OUT+'/results.json', JSON.stringify(results,null,1));
  }
  log('\n======== ADMIN BM SUMMARY ========');
  for(const r of results) log(`${(r.id||'').padEnd(11)} ${(r.outcome||'').padEnd(15)} inv=${r.invoice||'-'} keys=${r.keys||'-'}`);
  await b.close();
})().catch(e=>{console.error('CRASH',e.message,(e.stack||'').split('\n').slice(0,3).join(' | '));process.exit(1);});
