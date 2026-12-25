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
