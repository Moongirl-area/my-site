/* Optional first-party growth analytics: no tracking before consent. */
(function(){
  'use strict';
  var c=window.SP_GROWTH;if(!c)return;
  var key='sp_growth_consent',name='sp_growth_id';
  function cookie(){var m=document.cookie.match(/(?:^|;\s*)sp_growth_id=([a-f0-9]{32})(?:;|$)/);return m?m[1]:'';}
  function pref(){try{return localStorage.getItem(key);}catch(e){return null;}}
  function setPref(v){try{localStorage.setItem(key,v);}catch(e){}}
  function source(){
    var p=new URLSearchParams(location.search),s=p.get('utm_source');
    if(c.inline && p.get('via')==='menu')return 'sales_menu';
    if(s)return s.slice(0,40);
    try{var h=new URL(document.referrer).hostname.toLowerCase();if(h===location.hostname)return 'direct';if(/(^|\.)instagram\.com$/.test(h))return 'instagram';if(/(^|\.)t\.me$|(^|\.)telegram\.org$/.test(h))return 'telegram';if(/(^|\.)google\.[a-z.]+$|(^|\.)bing\.com$/.test(h))return 'search';if(/(^|\.)youtube\.com$/.test(h))return 'youtube';if(/(^|\.)whatsapp\.com$/.test(h))return 'whatsapp';return 'other';}catch(e){return 'direct';}
  }
  var firstSource=source();
  function send(event){
    if(!cookie()&&!(event==='forget'&&c.nonce))return Promise.resolve();
    var headers={'Content-Type':'application/json'};if(c.nonce)headers['X-WP-Nonce']=c.nonce;
    return fetch(c.url,{method:'POST',credentials:'same-origin',headers:headers,body:JSON.stringify({event:event,source:firstSource}),keepalive:true}).catch(function(){});
  }
  function start(){
    if(!cookie()){
      if(!window.crypto||!crypto.getRandomValues)return;
      var a=new Uint8Array(16);crypto.getRandomValues(a);var id=Array.from(a,function(x){return x.toString(16).padStart(2,'0');}).join('');
      document.cookie=name+'='+id+'; Path=/; Max-Age=7776000; SameSite=Lax'+(location.protocol==='https:'?'; Secure':'');
    }
    send(c.calculator?'calculator':'visit');
  }
  function forget(){
    setPref('no');
    send('forget').finally(function(){document.cookie=name+'=; Path=/; Max-Age=0; SameSite=Lax'+(location.protocol==='https:'?'; Secure':'');});
  }
  var settings=document.getElementById('sp-growth-optout');
  if(settings)settings.addEventListener('click',function(){forget();settings.textContent='تحلیل اختیاری غیرفعال شد';});
  var optin=document.getElementById('sp-growth-optin');
  if(optin)optin.addEventListener('click',function(){setPref('yes');start();optin.textContent='تحلیل اختیاری فعال شد';var panel=document.querySelector('.sp-v1-consent');if(panel)panel.remove();});
  var choice=pref();
  if(choice==='yes'){start();return;}
  if(choice==='no')return;
  var box=document.createElement('aside');box.className='sp-v1-consent';box.setAttribute('dir','rtl');box.setAttribute('aria-label','انتخاب تحلیل اختیاری');
  var p=document.createElement('p');p.textContent='اجازه می‌دی برای بهتر شدن سودپز، مسیر بازدید تا ثبت‌نام رو با یک شناسه مرورگر ثبت کنیم؟ این انتخاب اختیاریه.';
  var a=document.createElement('a');a.href=c.privacy;a.textContent=' حریم خصوصی';p.appendChild(a);box.appendChild(p);
  ['موافقم','نه، ممنون'].forEach(function(label,i){var b=document.createElement('button');b.type='button';b.textContent=label;b.addEventListener('click',function(){setPref(i?'no':'yes');if(!i)start();box.remove();});box.appendChild(b);});
  (document.querySelector('.sm-consent')||document.body).appendChild(box);
})();