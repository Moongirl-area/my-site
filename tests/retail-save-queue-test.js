/* B3 execute actual queue, lease, receipt and expired-offer recovery functions. */
const assert=require('node:assert/strict'), fs=require('node:fs'), vm=require('node:vm');
const source=fs.readFileSync(require('node:path').join(__dirname,'../theme/assets/js/calculator.js'),'utf8');
let n=0; const check=(v,label)=>{assert.ok(v,label);n++;};
function part(a,b){const x=source.indexOf(a),y=source.indexOf(b,x+a.length);assert.ok(x>=0&&y>x);return source.slice(x,y);}
let pending=[], statuses=[], timers=[], browser={};
const initial={r1:{egg:{p:10000,u:'عدد'}},r2:{egg:{p:15000,u:'عدد'}}};
const R={id:'r1',items:[{k:'egg',u:'عدد',q:2}]};
const ctx=vm.createContext({
 ME:{in:true,rest:'/store',nonce:'test',store_version:'v0',store:{recipe_reference:{r1:{egg:{p:9000,u:'عدد'}}},recipe_personal:initial}},
 store:{recipes:{r1:{id:'r1',name:'one'},r2:{id:'r2',name:'two'}},prices:{},ings:{},prefs:{},last:{}},
 R, confirmedPersonal:JSON.parse(JSON.stringify(initial)), personalRates:JSON.parse(JSON.stringify(initial)), priceEdits:{},recipeCopies:{},storeVersion:'v0', guestResume:null,migrated:false,
 KEY:'old',PEND:'guest',clone:x=>JSON.parse(JSON.stringify(x)),
 lsGet:k=>browser[k]||null,lsDel:k=>delete browser[k],renderCta:()=>{},status:s=>statuses.push(s),
 setTimeout:(f,ms)=>{timers.push(f);return timers.length;},clearTimeout:()=>{},
 ingOf:()=>({unit:'عدد',name:'تخم مرغ'}),canEdit:()=>true,renderItems:()=>{},calc:()=>{},
 priceOf:k=>ctx.personalRates[ctx.R.id]?.[k]?.p ?? ctx.ME.store.recipe_reference[ctx.R.id]?.[k]?.p ?? 0,
 personalLine:k=>ctx.personalRates[ctx.R.id]?.[k]||null,
 $:()=>({querySelectorAll:()=>[]}),document:{activeElement:null},
 fetch:(url,opts)=>new Promise(resolve=>pending.push({payload:JSON.parse(opts.body),resolve})),
});
vm.runInContext(part('function rememberRate(', 'function carryDraft('),ctx);
vm.runInContext(part('/* ---------- Versioned save queue and explicit expired-offer recovery ---------- */','/* ---------- End versioned save queue ---------- */'),ctx);
const line={p:35500,u:'عدد',retail_choice:{id:'telavang',version:'o1',name:'تلاونگ'}};
const response=(request,data,code=200)=>request.resolve({ok:code===200,status:code,json:async()=>data});
const receipt=(v,personal)=>({ok:true,store_version:v,recipe_reference:{r1:{egg:{p:9000,u:'عدد'}},r2:{egg:{p:12000,u:'عدد'}}},recipe_personal:personal});
// Exercise actual guest-startup branch with fixed ID, full free slot, and recovered save.
function guestStartup(existing, full, savedPending) {
 const cache={guest:JSON.parse(JSON.stringify(savedPending||{r:{name:'guest',kitchen:'sweet',items:[{k:'egg'}],manualDraft:{egg:line}},t:Date.now()}))};
 const entered=[], saved=[];
 const g=vm.createContext({
   ME:{in:true,register:'/register',login:'/login'},PEND:'guest',store:{recipes:existing||{},draft:{},prices:{},ings:{},last:{}},
   D:{recipes:{}},priceEdits:{},guestResume:null,Date,qs:{get:()=>null},want:null,root:{setAttribute:()=>{}},
   lsGet:k=>cache[k]&&JSON.parse(JSON.stringify(cache[k])),lsDel:k=>delete cache[k],
   localStorage:{setItem:(k,v)=>cache[k]=JSON.parse(v)},mergeIn:()=>{},ingOf:()=>({unit:'عدد'}),
   canCreate:()=>!full,isFree:()=>!!full,uid:()=> 'guest-stable-id',
   carryDraft:r=>{saved.push(r.manualDraft);delete r.manualDraft;},persist:()=>{},open:(...a)=>entered.push(a),status:()=>{},proGate:()=>{},
 });
 vm.runInContext(part('var pend = ME.in ? lsGet(PEND) : null;', "if (location.hash === '#sp-sale-price')"),g);
 return {cache,entered,saved,g};
}
const g1=guestStartup({},false);
check(g1.cache.guest.resumeId==='guest-stable-id'&&g1.g.guestResume.id==='guest-stable-id','guest resume retains draft with stable ID until ack');
check(g1.g.store.recipes['guest-stable-id']&&g1.saved[0].egg.retail_choice.id==='telavang','guest carries original explicit receipt, not a fake fresh price');
const g2=guestStartup({'guest-stable-id':{kitchen:'sweet'}},false,g1.cache.guest);
check(!g2.cache.guest&&g2.entered[0][0]==='my:guest-stable-id'&&g2.saved.length===0,'lost acknowledgement reopens existing recipe rather than duplicate');
const g3=guestStartup({existing:{kitchen:'sweet'}},true);
check(g3.cache.guest.resumeId==='guest-stable-id'&&g3.g.store.draft.sweet.resumeGuestId==='guest-stable-id'&&g3.saved.length===0,'full free slot keeps guest draft without auto-saving');
const hint={innerHTML:'',classList:{add(){}}};
let data=null;
const gNeed=vm.createContext({R:{name:'guest',manualDraft:{egg:line}},store:{ings:{},prices:{}},PEND:'guest',Date,ME:{register:'/register',login:'/login'},$:()=>hint,esc:x=>x,localStorage:{setItem:(k,v)=>{data=JSON.parse(v);}}});
vm.runInContext(part('function needAccount()', '/* ---------- پلن: trial / free / pro ---------- */'),gNeed);
check(gNeed.needAccount()&&data.r.manualDraft.egg.retail_choice.id==='telavang','guest saves the exact selection before signup navigation');
gNeed.localStorage.setItem=()=>{throw Error('disabled')};
check(!gNeed.needAccount()&&hint.innerHTML.includes('مرورگر اجازه ذخیره موقت نداد'),'blocked local storage reports failure truthfully');

(async()=>{
 ctx.rememberRate('r1','egg',line);ctx.persist();const first=ctx.doSave();
 check(ctx.saveBusy&&!ctx.savePending&&pending.length===1,'in-flight marked, one REST request');
 check(pending[0].payload.store_version==='v0'&&pending[0].payload.price_edits.r1.egg.retail_choice.id==='telavang','version and explicit choice sent');
 check(!statuses.some(s=>s.includes('✓')),'no optimistic success before response');
 ctx.rememberRate('r2','egg',{p:19000,u:'عدد'});ctx.persist();ctx.doSave();
 check(pending.length===1&&ctx.savePending,'second edit queues, not concurrent write');
 response(pending[0],receipt('v1',{r1:{egg:line},r2:initial.r2}));await first;
 check(ctx.storeVersion==='v1'&&ctx.personalRates.r2.egg.p===19000&&!ctx.saveBusy,'server receipt preserves newer local edit');
 const next=ctx.doSave();check(pending[1].payload.store_version==='v1'&&pending[1].payload.price_edits.r2.egg.p===19000,'next save uses fresh lease');
 response(pending[1],receipt('v2',{r1:{egg:line},r2:{egg:{p:19000,u:'عدد'}}}));await next;
 check(ctx.storeVersion==='v2'&&!ctx.saveFail&&!ctx.savePending&&statuses.at(-1).includes('✓'),'acknowledged success only');

 // A stale offer is retained pending explicit choice; no automatic conversion or retry.
 ctx.rememberRate('r2','egg',{...line,p:41667,retail_choice:{id:'kalleh',version:'expired'}});ctx.persist();const wrong=ctx.doSave();
 response(pending[2],{code:'retail_offer_changed',data:{recipe_id:'r2',ingredient_key:'egg'}},409);await wrong;
 check(ctx.saveIssue.code==='retail_offer_changed'&&ctx.priceEdits.r2.egg.retail_choice.id==='kalleh'&&ctx.saveFail,'expired offer held with original receipt');
 const size=pending.length;ctx.doSave();check(pending.length===size,'blocked stale offer never retries by itself');
 ctx.resolveExpiredChoice(true);
 check(!ctx.saveIssue&&ctx.priceEdits.r2.egg.p===41667&&ctx.priceEdits.r2.egg.quiet&&!ctx.priceEdits.r2.egg.retail_choice,'explicit keep saves personal number, not fake current brand');
 const recovered=ctx.doSave();response(pending[3],receipt('v3',{r1:{egg:line},r2:{egg:{p:41667,u:'عدد'}}}));await recovered;
 check(!ctx.saveFail&&ctx.personalRates.r2.egg.p===41667,'manual recovery successfully acknowledged');

 ctx.rememberRate('r1','egg',{...line,p:44000,retail_choice:{id:'kalleh',version:'bad'}});ctx.persist();const discardReq=ctx.doSave();
 response(pending[4],{code:'retail_offer_changed',data:{recipe_id:'r1',ingredient_key:'egg'}},409);await discardReq;
 ctx.resolveExpiredChoice(false);
 check(!ctx.priceEdits.r1.egg&&ctx.personalRates.r1.egg.p===35500&&ctx.personalRates.r1.egg.retail_choice.id==='telavang','discard restores confirmed historical brand snapshot');
 const discardSave=ctx.doSave();response(pending[5],receipt('v4',{r1:{egg:line},r2:{egg:{p:41667,u:'عدد'}}}));await discardSave;

 // If user had already made a newer edit when a stale response arrives, it wins.
 ctx.rememberRate('r1','egg',{...line,retail_choice:{id:'old',version:'expired'}});ctx.persist();const superseded=ctx.doSave();
 ctx.rememberRate('r1','egg',{p:20000,u:'عدد'});ctx.persist();
 response(pending[6],{code:'retail_offer_changed',data:{recipe_id:'r1',ingredient_key:'egg'}},409);await superseded;
 check(!ctx.saveIssue&&ctx.priceEdits.r1.egg.p===20000&&!ctx.priceEdits.r1.egg.retail_choice,'newer manual edit survives older failure');
 const retry=ctx.doSave();response(pending[7],receipt('v5',{r1:{egg:{p:20000,u:'عدد'}},r2:{egg:{p:41667,u:'عدد'}}}));await retry;

 // Guest and old browser migrations removed only after server confirms save.
 browser.guest={resumeId:'r2',r:{name:'guest'}};browser.old={recipes:{r2:{}}};ctx.guestResume={id:'r2'};ctx.migrated=true;
 ctx.persist();const guest=ctx.doSave();check(browser.guest&&browser.old,'temporary migration data stays until ack');
 response(pending[8],{code:'save_failed',data:{}},503);await guest;
 check(browser.guest&&browser.old&&ctx.saveFail,'network/server failure retains migration drafts');
 const guestRetry=ctx.doSave();response(pending[9],receipt('v6',{r1:{egg:{p:20000,u:'عدد'}},r2:{egg:{p:41667,u:'عدد'}}}));await guestRetry;
 check(!browser.guest&&!browser.old&&!ctx.guestResume&&!ctx.migrated,'confirmed save clears only acknowledged guest/legacy data');

 ctx.rememberRate('r1','egg',{p:30000,u:'عدد'});ctx.persist();const conflict=ctx.doSave();
 response(pending[10],{code:'recipe_store_conflict',data:{}},409);await conflict;
 check(ctx.saveIssue.code==='recipe_store_conflict'&&ctx.priceEdits.r1.egg.p===30000,'server store conflict preserves unsaved input');
 const count=pending.length;ctx.persist();ctx.doSave();
 check(pending.length===count&&ctx.storeVersion==='v6','stale lease never auto-forced or replaced');
 console.log('PASS: '+n+' B3 actual save queue/recovery checks');
})().catch(err=>{console.error(err);process.exitCode=1;});
