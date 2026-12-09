// Shared helpers for the flight booking matrix (customer / agent / admin BM).
// Every claim here is DB-verified; nothing is assumed.
const { execSync } = require('child_process');

const BASE_LH = 'http://localhost/goglobia';     // admin BM (localhost session)
const BASE_IP = 'http://127.0.0.1/goglobia';     // customer/agent funnel
const MYSQL = '/Applications/XAMPP/xamppfiles/bin/mysql';

const db = (s) => { try { return execSync(`${MYSQL} -uroot goglobia -N -e "${s.replace(/"/g,'\\"')}"`,{encoding:'utf8'}).trim(); } catch(e){ return 'DBERR:'+e.message.slice(0,80); } };

// --- pax mixes: counts of each type ---
const PAX = {
  A:   { adults:1, children:0, infants:0 },          // single adult
  AA:  { adults:2, children:0, infants:0 },          // two adults
  AC:  { adults:1, children:1, infants:0 },          // adult + child
  AI:  { adults:1, children:0, infants:1 },          // adult + infant
  ACI: { adults:1, children:1, infants:1 },          // adult + child + infant
};
// Correct DOBs per type on a 2026/2027 travel date (adult >=12, child 2-11, infant <2)
const DOB = {
  adult:  { y:'1995', m:'01', d:'01' },   // ~31
  child:  { y:'2020', m:'06', d:'15' },   // ~6
  infant: { y:'2025', m:'08', d:'10' },   // ~1
};
// Build the formData.passengers object the customer booking page expects.
// `tag` (the scenario id) is stamped into last_name so every booking in the DB
// is self-identifying evidence. NAMES MUST BE ALPHA-ONLY — Adivaha's issue API
// rejects any digit or symbol in a name ("Traveller 1: first name is invalid"),
// so we spell out indices (One/Two/...) and strip non-letters from the tag.
const ORD=['One','Two','Three','Four','Five','Six'];
const alpha=(s)=>String(s||'').replace(/[^A-Za-z]/g,'') || 'Test';
function buildPassengers(mix, email, tag){
  const ln = alpha(tag);
  const P = {};
  for(let i=0;i<mix.adults;i++)   P['adult_'+i]  = { title:'Mr',     first_name:'Adult'+ORD[i],  last_name:ln, dob_year:DOB.adult.y,  dob_month:DOB.adult.m,  dob_day:DOB.adult.d,  nationality:'NG', passport_number:'', ...(i===0?{email, phone:'8030000000'}:{}) };
  for(let i=0;i<mix.children;i++) P['child_'+i]  = { title:'Master', first_name:'Child'+ORD[i],  last_name:ln, dob_year:DOB.child.y,  dob_month:DOB.child.m,  dob_day:DOB.child.d,  nationality:'NG', passport_number:'' };
  for(let i=0;i<mix.infants;i++)  P['infant_'+i] = { title:'Master', first_name:'Infant'+ORD[i], last_name:ln, dob_year:DOB.infant.y, dob_month:DOB.infant.m, dob_day:DOB.infant.d, nationality:'NG', passport_number:'' };
  return P;
}
// pax[] array for the admin BM form (type/title/first/last/dob)
function buildBmPax(mix){
  const out=[];
  const add=(type,i)=>{ const d=DOB[type]; out.push({ type, title:(type==='adult'?'Mr':'Master'), first_name:(type[0].toUpperCase()+type.slice(1))+(i+1), last_name:'Test', passport_number:'', nationality:'NG', dob:`${d.y}-${d.m}-${d.d}`, ticket_number:'' }); };
  for(let i=0;i<mix.adults;i++)   add('adult',i);
  for(let i=0;i<mix.children;i++) add('child',i);
  for(let i=0;i<mix.infants;i++)  add('infant',i);
  return out;
}

// --- routes (domestic NG so suppliers return offers) ---
const DEPART = '2026-12-26', RETURN = '2027-01-05';
const ROUTE  = { from:'LOS', to:'ABV' };
const LEGS   = [ {from:'LOS',to:'ABV',date:'2026-12-26'}, {from:'ABV',to:'KAN',date:'2026-12-29'} ];  // multicity

// customer search URL per trip type
function customerSearchUrl(trip, mix){
  const a=mix.adults, c=mix.children, inf=mix.infants;
  if(trip==='oneway')  return `/flights/${ROUTE.from}/${ROUTE.to}/oneway/economy/${DEPART}/${a}/${c}/${inf}`;
  if(trip==='return')  return `/flights/${ROUTE.from}/${ROUTE.to}/roundtrip/economy/${DEPART}/${RETURN}/${a}/${c}/${inf}`;
  if(trip==='multicity'){ const slug=LEGS.map(l=>`${l.from}-${l.to}-${l.date}`).join('/'); return `/flights/multicity/economy/${slug}/${a}/${c}/${inf}`; }
  return '';
}

// supplier of a result card (masked visually, present in booking_data)
function cardSupplier(x){
  const seg=(x.segments&&x.segments[0]&&x.segments[0][0])?x.segments[0][0]:(x.segments&&x.segments[0])?x.segments[0]:x;
  const bd=(seg&&seg.booking_data)||x.booking_data||{};
  return String(bd.supplier||x.supplier||'');
}

async function login(page, base, email, pass){
  await page.goto(base+'/login',{waitUntil:'domcontentloaded'}); await page.waitForTimeout(1200);
  await page.fill('#email',email).catch(async()=>await page.fill('input[name=email]',email));
  await page.fill('#password',pass).catch(async()=>await page.fill('input[name=password]',pass));
  // the page has MULTIPLE forms (resend-verification, lang, etc.); submit the
  // ACTUAL login form (#login-form), not the first stray button[type=submit].
  const loginBtn = page.locator('#login-form button[type=submit]').first();
  if(await loginBtn.count()){ await loginBtn.click().catch(()=>{}); }
  else { await page.locator('#password').press('Enter').catch(()=>{}); }
  // wait for navigation away from /login (agent -> /agent/dashboard, customer -> /dashboard)
  await page.waitForURL(u=>!/\/login(\?|$)/.test(u.toString()),{timeout:15000}).catch(()=>{});
  await page.waitForTimeout(1500);
  return page.url();
}

// Submit the flight booking, handling the PRICE-CHANGE CONSENT gate: when the
// supplier revalidate returns a higher fare, the page stops and waits for the
// user to click Accept (acceptPriceChange(), which re-runs submitBooking). The
// customer/agent funnel is identical here. Returns {invoice, body} or {invoice:null}.
async function submitAndAcceptPrice(page, bc, waitInvoiceRe, timeoutMs=90000){
  let invId=null, body=null;
  const onResp=async r=>{ if(/flight\/booking\/submit/.test(r.url())){ try{const t=await r.text(); body=t.slice(0,300); const j=JSON.parse(t); if(j.invoice_id)invId=j.invoice_id;}catch(e){} } };
  page.on('response',onResp);
  await page.evaluate((bc)=>{const d=eval(bc)();if(d)d.submitBooking();},bc).catch(()=>{});
  // poll: either we navigate to the invoice, OR a price-change gate appears (accept it), OR timeout
  const start=Date.now();
  while(Date.now()-start < timeoutMs){
    await page.waitForTimeout(1500);
    if(invId || /invoice\/flights\//.test(page.url())) break;
    // price-change gate? the component sets a flag + shows acceptPriceChange button
    const gate=await page.evaluate((bc)=>{ const d=eval(bc)(); if(!d) return {acc:false}; const needsAccept = d.priceChange && (d.priceChange.direction==='up') && d.priceChangeAccepted!==true && d.submitting!==true; if(needsAccept && typeof d.acceptPriceChange==='function'){ d.acceptPriceChange(); return {acc:true}; } return {acc:false}; },bc).catch(()=>({acc:false}));
    // also click a visible Accept button if present
    if(!gate.acc){ const btn=page.locator('button:has-text("Accept"), [onclick*=acceptPriceChange]').first(); if(await btn.count().catch(()=>0)){ await btn.click().catch(()=>{}); } }
  }
  page.off('response',onResp);
  return { invoice: invId || (page.url().match(/invoice\/flights\/([A-Z0-9]+)/)||[])[1] || null, body };
}

module.exports = { BASE_LH, BASE_IP, db, PAX, DOB, buildPassengers, buildBmPax, DEPART, RETURN, ROUTE, LEGS, customerSearchUrl, cardSupplier, login, submitAndAcceptPrice };
