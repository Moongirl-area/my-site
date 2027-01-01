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
assert.equal(testMenu(87000,false),'87000','new menu draft uses explicitly chosen selling price');
assert.equal(testMenu(0,false),'100000','missing chosen price falls back to suggested price');
assert.equal(testMenu(87000,true),'92000','existing draft price never overwritten on adding the same recipe');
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
