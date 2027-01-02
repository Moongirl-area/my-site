/* B2: exercise the actual calculator helpers and delegated events in a minimal DOM stub. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../theme/assets/js/calculator.js'), 'utf8');
let n = 0;
function check(value, label) { assert.ok(value, label); ++n; }
const time = 1798394400;
const egg = { name: 'تخم مرغ', unit: 'عدد', date: '۱۴۰۵/۱۰/۰۷', retail: {
  status:'current', version:'v1', valid_until:time+10, date:'2026-12-28', scope:'تهران', variant:'تخم مرغ تازه',
  options:[{id:'general',name:'قیمت عمومی',p:38583},{id:'kalleh',name:'کاله',p:41667},{id:'telavang',name:'تلاونگ',p:35500}]
}};
let current = egg, editable = true, factor = 1, now = time;
const events = {}, calls = [];
const select = { value:'', classList:{contains: c=>c==='sp-retail-choice__select'} };
let selectedLine = null;
const item = { k:'egg', u:'عدد', q:2 };
const row = { dataset:{i:0}, querySelector: c=>c.endsWith('__select')?select:null };
const ilist = {addEventListener:(name, fn)=>{events[name]=fn;},querySelectorAll:()=>[row]};
const ctx = vm.createContext({
  Date: class extends Date { static now(){return now*1000;} },
  Intl, ingOf:()=>current, rowPriceFactor:()=>factor, canEdit:()=>editable,
  esc:s=>String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/"/g,'&quot;'),
  rowPriceText:p=>String(Math.round(p)), personalRates:{}, priceEdits:{}, R:{items:[item]},
  $:()=>ilist, personalLine:()=>selectedLine, setPersonal:(...a)=>{calls.push(['set',...a]);selectedLine={p:a[1],retail_choice:a[2]};}, touch:()=>calls.push(['touch']), updateRow:()=>calls.push(['update']),
  renderItems:()=>calls.push(['render']), calc:()=>calls.push(['calc']), status:()=>calls.push(['status'])
});
const part = (start,end) => {
 const a=source.indexOf(start), b=source.indexOf(end,a+start.length);
 assert.ok(a>=0 && b>a); return source.slice(a,b);
};
vm.runInContext(part('/* ---------- Explicit approved retail choice ---------- */','/* ---------- End explicit approved retail choice ---------- */'),ctx);
vm.runInContext(part('function rememberRate(', 'function carryDraft('),ctx);
vm.runInContext(part('function rowCtx(e)', '/* ---------- افزودن ماده (جست‌وجو) ---------- */'),ctx);
check(ctx.retailOffers(egg,time).length===3,'generic + 2 approved brands');
check(ctx.retailOffers(egg,time+11).length===0,'past expiry');
check(ctx.retailOffers({...egg,retail:{...egg.retail,status:'previous'}},time).length===0,'previous not selectable');
check(ctx.retailOffers({...egg,retail:{...egg.retail,options:[{id:'bad',name:'bad',p:-1}]}},time).length===0,'invalid price excluded');
check(ctx.resolveRetailChoice(egg,'unknown',time)===null,'unapproved ID unavailable');
const choice=ctx.resolveRetailChoice(egg,'telavang',time);
check(choice.p===35500 && choice.u==='عدد' && choice.retail_choice.version==='v1','approved purchase-unit snapshot');
check(ctx.retailChoiceMarkup(item).includes('35500 تومان / عدد'),'correct displayed purchase rate');
check(ctx.retailChoiceMarkup(item).includes('محدوده: تهران'),'geographic scope');
check(ctx.retailChoiceMarkup(item).includes('disabled selected')&&!ctx.retailChoiceMarkup(item).includes('sp-retail-choice__apply'),'unselected placeholder; no separate apply button');
factor=.001; check(ctx.retailChoiceMarkup({...item,u:'گرم'}).includes('36 تومان / گرم'),'consumption-unit display conversion'); factor=1;
current={...egg,retail:{...egg.retail,options:[{id:'general',name:'<script>"',p:100}]}};
check(ctx.retailChoiceMarkup(item).includes('&lt;script>&quot;')&&!ctx.retailChoiceMarkup(item).includes('<script>'),'text escaped');
check(!ctx.retailChoiceMarkup(item).includes('تلاونگ'),'no invented brands for generic-only');
current=egg; editable=false; check(ctx.retailChoiceMarkup(item)==='','locked recipe no selector'); editable=true;
now=time+11; check(ctx.retailChoiceMarkup(item)==='','expired snapshot no selector'); now=time;
select.closest=c=>c==='.sp-irow'?row:null;
select.value='telavang'; events.input({target:select});
check(calls.length===0,'input event alone never changes price');
events.change({target:select});
check(calls.length===4 && calls[0][0]==='set' && calls[0][1]==='egg' && calls[0][2]===35500 && calls[0][3].id==='telavang','committed selection applies only selected ingredient');
check(calls[2][0]==='update','related row updated without rebuilding the entire list');
check(ctx.retailChoiceMarkup(item).includes('value="telavang" selected'),'chosen option stays visibly selected');
calls.length=0; select.value=''; events.change({target:select});
check(calls.length===0,'empty selection does not apply anything');
select.value='telavang'; editable=false; events.change({target:select});
check(calls.length===0,'locked change cannot update rate'); editable=true;
now=time+11; events.change({target:select});
check(calls.length===2 && calls[0][0]==='status' && calls[1][0]==='render','expired choice refuses and refreshes view'); now=time;
calls.length=0;
editable=false; events.click({target:{closest:c=>c==='.sp-src__reset'?{dataset:{reset:'egg'}}:null}});
check(calls.length===0,'locked reset cannot change rate'); editable=true;
ctx.rememberRate('r1','egg',choice);
check(ctx.priceEdits.r1.egg.p===35500 && ctx.priceEdits.r1.egg.retail_choice.id==='telavang' &&
  Object.keys(ctx.priceEdits.r1.egg.retail_choice).length===2,'explicit receipt sends only id and version');
ctx.rememberRate('r2','egg',choice,true);
check(ctx.priceEdits.r2.egg.quiet===true && !ctx.priceEdits.r2.egg.retail_choice && ctx.priceEdits.r2.egg.p===35500,'quiet copy retains numeric snapshot without stale offer claim');
check(ctx.personalRates.r1.egg.retail_choice.name==='تلاونگ','copy does not change original receipt');
console.log('PASS: '+n+' B2 calculator helper and event checks');
