const {chromium}=require(process.env.SP_C1_PLAYWRIGHT || 'playwright');
const assert=require('node:assert/strict'),fs=require('node:fs');
let n=0;function check(v,t){assert.ok(v,t);console.log('PASS browser '+(++n)+' '+t);}
// Run only against the disposable local fixture created by retail-wordpress-c1-test.php.
const base=process.env.SP_C1_BASE || 'http://127.0.0.1:18086';
const url=new URL(base);
if(process.env.SP_C1_RUN!=='1'||!['127.0.0.1','localhost'].includes(url.hostname)||!process.env.SP_C1_MEMBER_PASS||!process.env.SP_C1_ADMIN_PASS) throw new Error('C1 requires explicitly enabled local fixture and test credentials');
const errors=[];
function digits(s){return Number(s.replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[^0-9]/g,''));}

(async()=>{
 const browser=await chromium.launch({executablePath:process.env.SP_C1_CHROMIUM || undefined,headless:true,args:['--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--no-zygote']});
 try{
 const adminCtx=await browser.newContext({viewport:{width:1280,height:850}});
 const admin=await adminCtx.newPage();admin.on('pageerror',e=>errors.push(e.message));
 await admin.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/wp-admin/admin.php?page=soodpaz'));
 await admin.locator('#user_login').fill('c1admin');await admin.locator('#user_pass').fill(process.env.SP_C1_ADMIN_PASS);
 await Promise.all([admin.waitForURL(/admin\.php\?page=soodpaz/),admin.locator('#wp-submit').click()]);
 const approve=admin.locator('input[name="approve[egg]"]');
 check(await approve.count()===1&&await approve.isChecked()===false,'actual WP admin shows pending unchecked proposal');
 await approve.check();
 await admin.locator('input[name="brand_approve[egg][kalleh]"]').check();
 await admin.locator('input[name="brand_approve[egg][telavang]"]').check();
 await Promise.all([admin.waitForURL(/saved=1/),admin.getByRole('button',{name:'ذخیرهٔ تصمیم‌های تیک‌خورده'}).click()]);
 check(await approve.count()===0,'real admin POST with nonce consumes proposal');
 await adminCtx.close();
 const ctx=await browser.newContext({viewport:{width:1280,height:850}});
 const p=await ctx.newPage();p.on('pageerror',e=>{errors.push(e.message);console.log('PAGEERROR '+e.message);});p.on('console',m=>{if(m.type()==='error')console.log('CONSOLE '+m.text().slice(0,200));});
 await p.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+'/calculator/?r=r1'),{waitUntil:'domcontentloaded'});
 await p.locator('#user_login').fill('c1-member-a');await p.locator('#user_pass').fill(process.env.SP_C1_MEMBER_PASS);
 await Promise.all([p.waitForURL(/calculator/),p.locator('#wp-submit').click()]);
 await p.locator('#sp-name').waitFor();await p.waitForFunction(()=>window.SP_DATA?.user?.in&&document.querySelector('.sp-retail-choice__select'));
 check(await p.locator('#sp-name').inputValue()==='C1 r1','real login and correct saved recipe');
 const first=p.locator('.sp-irow').first();const price=first.locator('.sp-irow__p');const old=await price.inputValue();
 const select=first.locator('.sp-retail-choice__select'),apply=first.locator('.sp-retail-choice__apply');
 check(await select.locator('option').count()===4&&await apply.isDisabled(),'general, two brands, empty placeholder; no auto apply');
 await select.selectOption('kalleh');check(await price.inputValue()===old&&await apply.isEnabled(),'selection alone does not change the input');
 let resultPromise=p.waitForResponse(r=>r.url().includes('/soodpaz/v1/store')&&r.request().method()==='POST',{timeout:20000});
 await apply.click();let rr=await resultPromise;let body=await rr.json();
 check(rr.status()===200&&body.ok&&body.recipe_personal.r1.egg.p===41667,'explicit brand click saved on real REST/DB');
 check(digits(await p.locator('#r-cost').textContent())===166668 && digits(await p.locator('#r-cost-unit').textContent())===83334,'legacy recipe without extras: correct full and per-unit cost');
 await p.reload();await p.waitForFunction(()=>document.querySelector('.sp-irow__p')?.value);
 check((await p.locator('.sp-irow__src').first().innerText()).includes('کاله'),'selected brand retained after reload');
 check(!(await p.locator('.sp-irow__src').first().innerText()).includes('دیجی'),'store identity absent in ingredient UI');
 const p2=await ctx.newPage();p2.on('pageerror',e=>errors.push(e.message));await p2.goto(base+'/calculator/?r=r2');await p2.locator('.sp-irow__p').first().waitFor();
 // opening another tab auto-saves last state. Wait for both requests to settle before exclusive edit.
 await p2.waitForTimeout(1300);
 const p2old=await p2.locator('.sp-irow__p').first().inputValue();
 check(p2old!==await p.locator('.sp-irow__p').first().inputValue(),'other recipe still holds own price');
 // Reactivate fresh lease in p1, then allow p2 to remain stale.
 await p.reload();await p.locator('.sp-irow__p').first().waitFor();await p.waitForTimeout(1200);
 resultPromise=p.waitForResponse(r=>r.url().includes('/soodpaz/v1/store')&&r.request().method()==='POST',{timeout:20000});
 await p.locator('.sp-irow__p').first().fill('25000');rr=await resultPromise;check(rr.status()===200,'manual price saves in fresh tab');
 resultPromise=p2.waitForResponse(r=>r.url().includes('/soodpaz/v1/store')&&r.request().method()==='POST',{timeout:20000});
 await p2.locator('.sp-irow__p').first().fill('111');rr=await resultPromise;body=await rr.json();
 check(rr.status()===409&&body.code==='recipe_store_conflict','stale real HTTP tab is rejected');
 await p2.waitForFunction(()=>document.querySelector('#r-cta-note').textContent.includes('ذخیره نشده'));
 check((await p2.locator('#r-cta-btn').innerText()).includes('متوقف'),'conflict clearly indicated');
 await p.setViewportSize({width:390,height:844});await p.reload();await p.locator('.sp-retail-choice__select').first().waitFor();
 const box=await p.locator('.sp-retail-choice').first().boundingBox();const width=await p.evaluate(()=>document.documentElement.clientWidth);
 check(box.x>=0&&box.x+box.width<=width+2,'brand selector fits mobile viewport');
 await p.locator('.sp-retail-choice').first().scrollIntoViewIfNeeded();if(process.env.SP_C1_SCREENSHOT) await p.screenshot({path:process.env.SP_C1_SCREENSHOT});
 check(errors.length===0,'no uncaught browser exceptions: '+errors.join('; '));
 console.log('PASS: '+n+' browser checks');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
