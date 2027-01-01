const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('theme/assets/js/sales-menu.js','utf8');
function testMenu(current, existing) {
  const panel={hidden:true};
  const b={dataset:{addRecipe:'r1'}};
  const status={textContent:'',classList:{toggle(){}}};
  const root={innerHTML:'',closest:()=>panel,addEventListener(){},scrollIntoView(){},
    querySelector(s){return s==='[role=status]'?status:{scrollIntoView(){}};}};
  const config={revision:1,root:'/menu/',api:'/api/',limit:20,
    units:['عدد'],recipes:{r1:{name:'Cake',price:100000,current,unit:'عدد'}},
    draft:{slug:'test',name:'test',products:existing?[{recipe:'r1',name:'Cake',unit:'عدد',price:92000,available:true}]:[]}};
  const doc={querySelector:s=>s==='#sm-editor'?root:{click(){}},
    getElementById:()=>({textContent:JSON.stringify(config)}),querySelectorAll:()=>[b]};
  vm.runInNewContext(source,{document:doc,navigator:{},MutationObserver:class{observe(){}},console});
  b.onclick();
  return root.innerHTML.match(/data-key="price"[^>]*value="([^"]*)"/)?.[1];
}
assert.equal(testMenu(87000,false),'۸۷٬۰۰۰','new menu draft uses explicitly chosen selling price');
assert.equal(testMenu(0,false),'۱۰۰٬۰۰۰','missing chosen price falls back to suggested price');
assert.equal(testMenu(87000,true),'۹۲٬۰۰۰','existing draft price never overwritten on adding the same recipe');
const calculator=fs.readFileSync('theme/page-calculator.php','utf8');
assert.match(calculator,/id="sp-current"[^>]*aria-describedby="r-current-help"/);
assert.match(calculator,/id="sp-use-suggested" hidden/);
assert.match(calculator,/نه تعداد فروش/);
console.log('PASS sale-price labels and draft price selection');

function testEmptyStorefront() {
  const panel={hidden:true};
  const status={textContent:'',classList:{toggle(){}}};
  let handler;
  const root={innerHTML:'',closest:()=>panel,addEventListener(type,fn){if(type==='click')handler=fn},scrollIntoView(){},
    querySelector:s=>s==='[role=status]'?status:null};
  const config={revision:0,root:'/menu/',api:'/api/',limit:20,units:['عدد'],recipes:{},
    themes:{classic:{label:'کلاسیک',ink:'#70412D',wash:'#FFF7ED',accent:'#E7B68E',dark:false},noir:{label:'مشکی و طلایی',ink:'#29251B',wash:'#111111',accent:'#F8D477',dark:true}}};
  const doc={querySelector:s=>s==='#sm-editor'?root:{click(){}},getElementById:()=>({textContent:JSON.stringify(config)}),querySelectorAll:()=>[]};
  vm.runInNewContext(source,{document:doc,navigator:{},MutationObserver:class{observe(){}},console});
  assert.match(root.innerHTML,/sm-launch-demo/,'new seller gets a storefront visual');
  assert.match(root.innerHTML,/data-do="start"/,'free creation button preserved');
  assert.match(root.innerHTML,/۲۴ تم رنگی/);
  assert.match(root.innerHTML,/مدیریت موجودی/);
  assert.match(root.innerHTML,/نمونه ویترین/,'example stays explicitly a sample');
  const button={dataset:{do:'start'},closest:()=>null};
  handler({target:{closest:()=>button}});
  assert.match(root.innerHTML,/data-key="name"/,'start action opens actual business editor');
  assert.match(root.innerHTML,/روشن و رنگی/);
  assert.match(root.innerHTML,/تیره و لوکس/);
  assert.match(root.innerHTML,/sm-swatch-dark/);
  const channelOrder=['instagram','phone','telegram','bale','whatsapp','other'].map(k=>root.innerHTML.indexOf('data-contact="'+k+'"'));
  assert.ok(channelOrder.every((v,i)=>v>=0&&(!i||v>channelOrder[i-1])),'all optional order channels in requested order');
  assert.match(root.innerHTML,/class="sm-handle" dir="ltr"><span aria-hidden="true">@<\/span><input aria-label="شناسه اینستاگرام"/);
  assert.match(root.innerHTML,/sm-slug-invalid/);
  assert.doesNotMatch(root.innerHTML,/sm-code sm-ok/);
  assert.match(root.innerHTML,/id="sm-slug-warning"/);
  assert.match(root.innerHTML,/data-do="add-other"/);
  assert.match(root.innerHTML,/sm-channel-instagram[^>]*><svg/);
  assert.doesNotMatch(root.innerHTML,/آزمایشی/);
  assert.doesNotMatch(root.innerHTML,/sm-launch-demo/);
}
testEmptyStorefront();
console.log('PASS storefront empty state and creation entry point');

async function testBusinessValidation() {
  const panel={hidden:true};
  const status={textContent:'',classList:{toggle(){}},scrollIntoView(){}};
  const fields={}; let focused='', click;
  const set=(key,value,type='text')=>fields[key]={value,type,checked:value===true,focus(){focused=key}};
  const link={textContent:''};
  const root={innerHTML:'',closest:()=>panel,addEventListener(type,fn){if(type==='click')click=fn},scrollIntoView(){},
    querySelector(s){
      if(s==='[role=status]')return status;
      if(s==='#sm-url')return link;
      const match=s.match(/data-key="([^"]+)"/);
      return match?fields[match[1]]||null:null;
    }};
  const config={revision:0,root:'/menu/',api:'/api/',limit:20,units:['عدد'],recipes:{},
    themes:{classic:{label:'کلاسیک',ink:'#70412D',wash:'#FFF7ED',accent:'#E7B68E'}}};
  const doc={querySelector:s=>s==='#sm-editor'?root:{click(){}},getElementById:()=>({textContent:JSON.stringify(config)}),querySelectorAll:()=>[]};
  vm.runInNewContext(source,{document:doc,navigator:{},MutationObserver:class{observe(){}},console});
  const press=async cmd=>click({target:{closest:()=>({dataset:{do:cmd},closest:()=>null})}});
  await press('start');
  // Simulate autofill without an input event; verify each error targets its own field.
  set('name',''); set('slug','valid-shop'); set('showPhone',true,'checkbox');set('phone','09123456789');
  await press('products'); assert.equal(focused,'name');assert.match(status.textContent,/نام کسب‌وکارت/);
  set('name',' شیرینی خانه ');set('slug','ab');await press('products');assert.equal(focused,'slug');assert.match(status.textContent,/۳ تا ۴۸/);
  set('slug','admin');await press('products');assert.match(status.textContent,/رزرو/);
  set('slug','https://soodpaz.com/menu/Nazanin_cake۰۲/  ');await press('products');
  assert.match(root.innerHTML,/افزودن دستی محصول/,'autofilled values proceed to products');
  assert.equal(fields.slug.value,'nazanin-cake02');assert.equal(link.textContent,'/menu/nazanin-cake02/');
}
testBusinessValidation().then(()=>console.log('PASS mobile autofill, normalized menu links and clear field errors')).catch(e=>{console.error(e);process.exitCode=1;});

async function testPhotoPickerStaysInPlace() {
  const panel={hidden:true}, events={};
  const status={textContent:'',classList:{toggle(){}}};
  const localStatus={textContent:'',classList:{toggle(){}}};
  const preview={hidden:true,removeAttribute(k){delete this[k]}};
  let pickerCalls=0, scrolls=0, requests=0;
  const pick={dataset:{do:'pick-photo'},textContent:'انتخاب عکس',setAttribute(){},removeAttribute(){},closest:s=>s==='[data-photo-box]'?box:null};
  const remove={dataset:{do:'remove-photo',photoKey:'logo'},hidden:true,closest:s=>s==='[data-photo-box]'?box:null};
  const input={dataset:{photo:'logo'},files:[],value:'',click(){pickerCalls++},closest:s=>s==='[data-photo-box]'?box:null};
  const box={querySelector:s=>({'[data-photo]':input,'[data-photo-preview]':preview,'[data-photo-status]':localStatus,'[data-do="pick-photo"]':pick,'[data-do="remove-photo"]':remove}[s])};
  const mini={innerHTML:''};
  const root={innerHTML:'',closest:()=>panel,addEventListener(type,fn){events[type]=fn},scrollIntoView(){scrolls++},
    querySelector(s){return s==='[role=status]'?status:s==='.sm-mini-logo'?mini:null;}};
  const config={revision:0,root:'/menu/',api:'/api/',limit:20,units:['عدد'],recipes:{},themes:{classic:{label:'کلاسیک',ink:'#70412D',wash:'#FFF7ED',accent:'#E7B68E'}}};
  const doc={querySelector:s=>s==='#sm-editor'?root:{click(){}},getElementById:()=>({textContent:JSON.stringify(config)}),querySelectorAll:()=>[]};
  const ctx={document:doc,navigator:{},MutationObserver:class{observe(){}},FormData:class{append(){}},fetch:async(url)=>{if(url.endsWith('image'))requests++;return {ok:true,json:async()=>({token:'uploaded'})}},console};
  vm.runInNewContext(source,ctx);
  const press=b=>events.click({target:{closest:()=>b}});
  await press({dataset:{do:'start'},closest:()=>null});
  const html=root.innerHTML, before=scrolls;
  assert.match(html,/data-photo-box="logo"/);
  assert.match(html,/data-photo-box="cover"/);
  await press(pick);assert.equal(pickerCalls,1);
  input.files=[{size:4194305}];
  await events.change({target:input});
  assert.match(localStatus.textContent,/۴ مگابایت/);
  assert.equal(requests,0);
  input.files=[{size:1234}];
  await events.change({target:input});
  assert.equal(requests,1);
  assert.equal(preview.hidden,false);
  assert.equal(preview.src,'/menu/image/uploaded.jpg');
  assert.match(mini.innerHTML,/uploaded/);
  assert.equal(remove.hidden,false);
  assert.equal(root.innerHTML,html,'photo upload must not render the entire form');
  assert.equal(scrolls,before,'photo upload must not trigger scrolling');
  assert.notEqual(root.inert,true);
  await press(remove);
  assert.equal(preview.hidden,true);
  assert.equal(remove.hidden,true);
  assert.equal(root.innerHTML,html,'photo removal must not render the form');
  assert.equal(scrolls,before);
}
testPhotoPickerStaysInPlace().then(()=>console.log('PASS photo picker, inline upload feedback and stable form')).catch(e=>{console.error(e);process.exitCode=1;});

async function testMobileBuilderFlow() {
  const panel={hidden:true}, events={}, calls=[], data={};
  const status={textContent:'',classList:{toggle(){}}};
  const note={textContent:''}, price={disabled:false,required:true}, advice={remove(){calls.push('unlink-advice')}};
  const row={dataset:{index:'0'},querySelector:s=>s==='[data-key="price"]'?price:s==='.sm-advice'?advice:s==='.sm-unit-note'?note:null,scrollIntoView(){calls.push('row-scroll')}};
  const root={innerHTML:'',closest:()=>panel,addEventListener(type,fn){events[type]=fn},scrollIntoView(opts){calls.push(opts.block)},setAttribute(){},removeAttribute(){},
    querySelector(s){return s==='[role=status]'?status:s==='[data-index="0"]'?row:data[s]||null;}};
  const config={revision:1,root:'/menu/',api:'/api/',limit:20,units:['عدد','پرس','قیمت توافقی'],
    themes:{classic:{label:'کلاسیک',ink:'#70412D',wash:'#FFF7ED',accent:'#E7B68E'}},
    recipes:{r1:{name:'Cake',price:100000,current:95000,unit:'عدد'}},
    draft:{slug:'my-shop',name:'کیک خانگی',theme:'classic',showTelegram:true,telegram:'@myshop',showBale:true,bale:'myshop',products:[{recipe:'r1',name:'Cake',unit:'عدد',price:95000,available:true}]}};
  const doc={querySelector:s=>s==='#sm-editor'?root:{click(){}},getElementById:()=>({textContent:JSON.stringify(config)}),querySelectorAll:()=>[]};
  const history={state:null,replaceState(...args){calls.push(args[2])}};
  const location={pathname:'/dashboard/',search:'',reload(){calls.push('reload')}};
  let saved;
  const ctx={document:doc,navigator:{},MutationObserver:class{observe(){}},FormData:class{},history,location,sessionStorage:{setItem(k,v){saved=v}},
    fetch:async(url,options)=>{
      const body=JSON.parse(options.body);
      if(url.endsWith('preview')){
        assert.equal(body.draft.telegram,'myshop');
        assert.equal(body.draft.bale,'myshop');
        assert.equal(body.draft.products[0].unit,'پرس');
        assert.equal(body.draft.products[0].recipe,'');
        return {ok:true,json:async()=>({revision:2,draft:body.draft,html:'<div>preview</div>'})};
      }
      return {ok:true,json:async()=>({revision:3})};
    },console};
  vm.runInNewContext(source,ctx);
  const press=(cmd,product=false)=>events.click({target:{closest:()=>({dataset:{do:cmd},closest:()=>product?row:null})}});
  await press('business');
  await press('products');
  await press('toggle',true);
  assert.match(root.innerHTML,/data-key="unit">/);
  assert.doesNotMatch(root.innerHTML,/data-key="unit" disabled/);
  assert.doesNotMatch(root.innerHTML,/option[^>]*>قیمت توافقی/);
  assert.match(root.innerHTML,/سایر \(واحد دلخواه\)/);
  assert.match(root.innerHTML,/۹۵٬۰۰۰/);
  assert.match(root.innerHTML,/قیمت پیشنهادی سودپز/);
  assert.doesNotMatch(root.innerHTML,/در منو مخفی باشه/);
  assert.match(root.innerHTML,/sm-stock-check/);
  await events.input({target:{dataset:{key:'unit'},type:'select-one',value:'پرس',closest:()=>row}});
  assert.equal(note.textContent,'واحد تغییر کرد؛ قیمت و تعداد رو بررسی کن.');
  assert.ok(calls.includes('unlink-advice'));
  await press('preview');
  assert.match(root.innerHTML,/تأیید و انتشار منو/);
  await press('publish');
  assert.equal(saved,'publish');
  assert.equal(history.scrollRestoration,'manual');
  assert.ok(calls.includes('/dashboard/#sales'));
  assert.equal(calls.at(-1),'reload');
  assert.equal(calls.at(-2),'start','scroll to menu before reload, never footer');
}
testMobileBuilderFlow().then(()=>console.log('PASS multiple contacts, sale unit change, and publish returns to menu')).catch(e=>{console.error(e);process.exitCode=1;});

async function testLiveSlugAndFurtherOptions() {
  const panel={hidden:true}, events={}, status={textContent:'',classList:{toggle(){}}}, warning={textContent:''}, link={textContent:''}, list={innerHTML:''};
  const fields={};
  const root={innerHTML:'',closest:()=>panel,addEventListener(type,fn){events[type]=fn},scrollIntoView(){},
    querySelector(s){
      if(s==='[role=status]')return status;
      if(s==='#sm-slug-warning')return warning;
      if(s==='#sm-url')return link;
      if(s==='[data-other-list]')return list;
      return fields[s]||null;
    }};
  const config={revision:0,root:'/menu/',api:'/api/',limit:20,units:['عدد','پرس','قیمت توافقی'],recipes:{},themes:{classic:{label:'کلاسیک',ink:'#70412D',wash:'#FFF7ED',accent:'#E7B68E'}}};
  const doc={querySelector:s=>s==='#sm-editor'?root:{click(){}},getElementById:()=>({textContent:JSON.stringify(config)}),querySelectorAll:()=>[]};
  vm.runInNewContext(source,{document:doc,navigator:{},MutationObserver:class{observe(){}},console});
  const press=(cmd,extras={})=>events.click({target:{closest:()=>({dataset:{do:cmd,...extras},closest:()=>null})}});
  await press('start');
  const slug={dataset:{key:'slug'},type:'text',value:'mahsa-27@#',closest:()=>null,setAttribute(k,v){this[k]=v}};
  events.input({target:slug});
  assert.match(warning.textContent,/@ ، #/);assert.equal(link.textContent,'لینک نامعتبر');assert.equal(slug['aria-invalid'],'true');
  slug.value='mahsa-27';events.input({target:slug});
  assert.equal(warning.textContent,'');assert.equal(link.textContent,'/menu/mahsa-27/');
  await press('add-other');assert.match(list.innerHTML,/data-other-index="1"/);
  events.input({target:{dataset:{otherIndex:'1'},value:'email@example.invalid'}});
  await press('add-other');assert.match(list.innerHTML,/email@example.invalid/);
  await press('remove-other',{otherIndex:'0'});assert.match(list.innerHTML,/email@example.invalid/);
}
testLiveSlugAndFurtherOptions().then(()=>console.log('PASS live invalid slug characters and repeatable other channels')).catch(e=>{console.error(e);process.exitCode=1;});

async function testDeleteMenuAction() {
  const panel={hidden:true}, events={};
  const status={textContent:'',classList:{toggle(){}}}, root={innerHTML:'',closest:()=>panel,addEventListener(type,fn){events[type]=fn},scrollIntoView(){},querySelector:s=>s==='[role=status]'?status:null,setAttribute(){},removeAttribute(){}};
  const config={revision:3,active:true,root:'/menu/',api:'/api/',limit:20,recipes:{},draft:{slug:'demo-shop',name:'نمونه',products:[]}};
  const doc={querySelector:s=>s==='#sm-editor'?root:{click(){}},getElementById:()=>({textContent:JSON.stringify(config)}),querySelectorAll:()=>[]};
  let asked=0,request=null,reloaded=false,allow=false;
  vm.runInNewContext(source,{document:doc,navigator:{},MutationObserver:class{observe(){}},FormData:class{},console,
    confirm:()=>{asked++;return allow},fetch:async(url,options)=>{request={url,body:JSON.parse(options.body)};return {ok:true,json:async()=>({ok:true,deleted:true,revision:0})}},
    sessionStorage:{setItem(){}},history:{replaceState(){}},location:{pathname:'/dashboard/',search:'',reload(){reloaded=true}}});
  assert.match(root.innerHTML,/data-do="delete-menu"/);
  const event={target:{closest:()=>({dataset:{do:'delete-menu'},closest:()=>null})}};
  await events.click(event);assert.equal(request,null);assert.equal(asked,1);
  allow=true;await events.click(event);assert.equal(request.url,'/api/delete');assert.equal(request.body.slug,'demo-shop');assert.equal(request.body.revision,3);assert.equal(request.body.confirm,true);assert.equal(reloaded,true);
}
testDeleteMenuAction().then(()=>console.log('PASS explicit permanent menu delete confirmation and scope')).catch(e=>{console.error(e);process.exitCode=1;});
