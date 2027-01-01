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
