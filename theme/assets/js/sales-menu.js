(() => {
	'use strict';
	const root = document.querySelector('#sm-editor');
	if (!root) return;
	const c = JSON.parse(document.getElementById('sm-state').textContent);
	const tab = document.querySelector('[data-tab="sales"]');
	const panel = root.closest('[data-panel]');
	const fa = n => Number(n).toLocaleString('fa-IR', { maximumFractionDigits: 1 });
	const esc = s => String(s ?? '').replace(/[&<>"']/g, ch => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[ch]));
	// Normalize ordinary mobile-keyboard and pasted address variants before validation.
	const normalizeSlug = value => String(value ?? '').trim()
		.replace(/[\u200e\u200f\u061c]/g,'')
		.replace(/^(?:https?:\/\/)?(?:www\.)?soodpaz\.com\/menu\//i,'')
		.replace(/^@/,'').replace(/\/+$/,'')
		.replace(/[۰-۹٠-٩]/g,d=>d.charCodeAt(0)&15)
		.replace(/[\s_\u2010-\u2015]+/g,'-').toLowerCase();
	const slugPattern = /^(?=.{3,48}$)[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/;
	const reservedSlug = /^(?:admin|api|www|soodpaz|support|official|login|register|dashboard|media|image|wp|menu|calculator|help|report|test)(?:-|$)/;
	const url = () => c.root + (draft.slug || '') + '/';
	const recipe = id => Object.prototype.hasOwnProperty.call(c.recipes, id) ? c.recipes[id] : null;
	let draft = c.draft || { products: [], channel: 'tel', theme: 'classic' };
	let step = 0, opened = -1, preview = '', busy = false, viewed = false;
	const say = (text, bad = false) => {
		const box = root.querySelector('[role=status]');
		box.textContent = text;
		box.classList.toggle('sm-error', bad);
		if (bad) box.scrollIntoView({ block: 'nearest' });
	};
	async function api(op, data) {
		const form = data instanceof FormData;
		const headers = { 'X-WP-Nonce': c.nonce };
		if (!form) headers['Content-Type'] = 'application/json';
		const res = await fetch(c.api + op, { method:'POST', credentials:'same-origin', headers,
			body: form ? data : JSON.stringify(data), keepalive: op === 'event' });
		const body = await res.json();
		if (!res.ok) throw new Error(body.message || 'ذخیره نشد. دوباره امتحان کن.');
		return body;
	}
	const log = event => api('event', { event }).catch(() => {});
	const button = (action, text, style = 'sm-light', attrs = '') =>
		'<button type="button" class="sm-btn ' + style + '" data-do="' + action + '" ' + attrs + '>' + text + '</button>';
	const field = (obj, key, label, max, attrs = '') =>
		'<label>' + label + '<input data-key="' + key + '" maxlength="' + max + '" value="' + esc(obj[key]) + '" ' + attrs + '></label>';
	const check = (obj, key, label) => '<label class="sm-check"><input type="checkbox" data-key="' + key + '" ' + (obj[key] ? 'checked' : '') + '>' + label + '</label>';
	const photo = (obj, key, label) => '<div class="sm-photo" data-photo-box="' + key + '">' +
		'<div class="sm-photo-thumb"><img data-photo-preview alt="" ' + (obj[key] ? 'src="' + esc(c.root + 'image/' + obj[key] + '.jpg') + '"' : 'hidden') + '><span class="sm-photo-placeholder" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8" cy="8" r="1.5"/><path d="m3 17 5-5 4 4 4-5 5 6"/></svg></span></div>' +
		'<div class="sm-photo-control"><span>' + label + '</span>' +
		'<button type="button" class="sm-pick" data-do="pick-photo" aria-label="' + esc(label + '، انتخاب عکس') + '">' + (obj[key] ? 'تغییر عکس' : 'انتخاب عکس') + '</button>' +
		'<input type="file" data-photo="' + key + '" accept="image/jpeg,image/png,image/webp" hidden>' +
		'<small class="sm-photo-status" data-photo-status aria-live="polite"></small></div>' +
		button('remove-photo','حذف عکس','sm-link','data-photo-key="' + key + '" ' + (obj[key] ? '' : 'hidden')) + '</div>';
	const steps = ['کسب‌وکار و ظاهر', 'محصولات و موجودی', 'انتشار'];
	function themes() {
		const selected = draft.theme && c.themes[draft.theme] ? draft.theme : 'classic';
		const t = c.themes[selected];
		return '<div class="sm-wide sm-theme-panel"><div class="sm-theme-heading"><div><h3>استایل ویترینت رو انتخاب کن</h3><p>۲۴ تم رنگی هماهنگ با لوگو و برندت</p></div><span id="sm-theme-name">' + esc(c.themes[selected]?.label || 'کلاسیک') + '</span></div><div class="sm-theme-mini ' + (t.dark ? 'sm-mini-dark' : '') + '" style="--mini-ink:' + esc(t.ink) + ';--mini-wash:' + esc(t.wash) + ';--mini-accent:' + esc(t.accent) + '"><div class="sm-mini-cover"></div><div class="sm-mini-body"><span class="sm-mini-logo">' + (draft.logo ? '<img alt="" src="' + esc(c.root + 'image/' + draft.logo + '.jpg') + '">' : esc((draft.name || 'م').slice(0,1))) + '</span><b>' + esc(draft.name || 'نام کسب‌وکار تو') + '</b><span class="sm-mini-cta">سفارش محصول</span></div></div><div class="sm-theme-groups">' +
			[false,true].map(dark => '<div class="sm-theme-group"><h4>' + (dark ? 'تیره و لوکس' : 'روشن و رنگی') + '</h4><div class="sm-theme-grid">' + Object.entries(c.themes).filter(([,t]) => !!t.dark === dark).map(([key,t]) => '<label class="sm-theme-option' + (t.dark ? ' sm-swatch-dark' : '') + '" style="--swatch-ink:' + esc(t.ink) + ';--swatch-wash:' + esc(t.wash) + ';--swatch-accent:' + esc(t.accent) + '"><input type="radio" name="sm-theme" data-key="theme" value="' + esc(key) + '" ' + (selected === key ? 'checked' : '') + '><span class="sm-theme-swatch"><i></i><i></i><i></i></span><span>' + esc(t.label) + '</span></label>').join('') + '</div></div>').join('') +
			'</div></div>';
	}
	function business() {
		return '<div class="sm-form">' +
			field(draft,'name','نام کسب‌وکار',70,'required placeholder="مثلاً شیرینی‌خانه نازنین"') +
			field(draft,'slug','نام لینک اختصاصی',200,'required dir="ltr" inputmode="url" autocapitalize="none" autocorrect="off" spellcheck="false" placeholder="nazanin-cake" ' + (c.revision ? 'readonly' : '')) +
			'<small class="sm-wide">۳ تا ۴۸ کاراکتر؛ با حرف انگلیسی شروع کن. عدد و خط تیره مجازه؛ فاصله و زیرخط به خط تیره تبدیل می‌شن. لینک بعد از ذخیره پیش‌نویس ثابت می‌مونه. <bdi dir="ltr" id="sm-url">' + esc(url()) + '</bdi></small>' +
			'<div class="sm-wide sm-brand-editor"><h3>هویت بصری کسب‌وکارت</h3><p>عکس پروفایل اینستاگرام یا لوگو (مربع) و بنر دلخواه (افقی) رو بارگذاری کن.</p><div class="sm-brand-photos">' + photo(draft,'logo','لوگو / عکس پروفایل') + photo(draft,'cover','بنر افقی (اختیاری)') + '</div></div>' + themes() +
			field(draft,'bio','معرفی کوتاه',220) + field(draft,'city','شهر یا محدوده (اختیاری)',60) +
			'<h3 class="sm-wide">مشتری چطور سفارش بده؟</h3>' +
			'<div>' + field(draft,'phone','موبایل سفارش',20,'dir="ltr" inputmode="tel" placeholder="09…"') +
			'<label>راه ارتباطی<select data-key="channel"><option value="tel">تماس تلفنی</option><option value="whatsapp" ' + (draft.channel === 'whatsapp' ? 'selected' : '') + '>واتساپ</option></select></label>' +
			check(draft,'showPhone','شماره‌ام عمومی باشه') + '</div><div>' +
			field(draft,'instagram','آدرس اینستاگرام',80,'dir="ltr" placeholder="@nazanin"') +
			check(draft,'showInstagram','اینستاگرامم عمومی باشه') + '</div>' +
			'<div class="sm-wide">' + field(draft,'terms','شرایط سفارش (اختیاری)',350,'placeholder="مثلاً دو روز قبل سفارش بده"') +
			'<small>فقط راه‌های تماس انتخابی ذخیره و منتشر می‌شن. در متن‌ها و عکس‌ها اطلاعات خصوصی نذار.</small></div></div>' +
			'<div class="sm-actions">' + button('products','ادامه و افزودن محصول','') + button('close',c.revision ? 'لغو تغییرات ذخیره‌نشده' : 'بازگشت') + '</div>';
	}
	function product(p,i) {
		const r = recipe(p.recipe);
		const options = c.units.map(u => '<option ' + (p.unit === u ? 'selected' : '') + '>' + esc(u) + '</option>').join('');
		return '<div class="sm-product" data-index="' + i + '"><div class="sm-line">' +
			button('toggle',esc(p.name || 'محصول جدید') + (p.hidden ? ' · مخفی' : ''),'sm-link') +
			'<small>' + (p.price ? fa(p.price) + ' تومان' : esc(p.unit)) + '</small>' +
			button('up','↑','sm-light','aria-label="بالاتر" ' + (i ? '' : 'disabled')) +
			button('down','↓','sm-light','aria-label="پایین‌تر" ' + (i === draft.products.length - 1 ? 'disabled' : '')) +
			button('toggle',opened === i ? 'بستن' : 'ویرایش') + '</div>' +
			'<div class="sm-inventory">' + check(p,'available','موجود برای فروش') + field(p,'stock','موجودی به واحد فروش (اختیاری)',5,'inputmode="numeric" placeholder="بدون شمارش"') + '<small data-stock-status>' + esc(stockLabel(p)) + '</small></div>' +
			(opened === i ? '<div class="sm-form">' +
				field(p,'name','نام محصول',80,'required') + field(p,'category','دسته‌بندی',40,'list="sm-groups" placeholder="مثلاً کیک"') +
				field(p,'description','توضیح کوتاه',180) + photo(p,'image','عکس محصول') +
				field(p,'price','قیمت قابل نمایش به مشتری (تومان)',15,'inputmode="numeric" ' + (p.unit === 'قیمت توافقی' ? 'disabled' : 'required')) +
				'<label>واحد فروش<select data-key="unit" ' + (p.recipe ? 'disabled' : '') + '>' + options + '</select></label>' +
				check(p,'hidden','در منو مخفی باشه') +
				(p.recipe ? '<div class="sm-wide sm-advice">' +
					(r ? 'متصل به «' + esc(r.name) + '» · ' + (r.current > 0 ? 'قیمت فروش خودت: ' + fa(r.current) + ' تومان · ' : '') + 'پیشنهاد سودپز: ' + fa(r.price) + ' تومان ' +
					(r.unit === p.unit ? button('suggest','استفاده از پیشنهاد') : 'واحد دستور عوض شده') : 'دستور حذف شده، ناقصه یا در پلن فعلی در دسترس نیست.') +
					button('unlink','قطع اتصال','sm-link') + '</div>' : '') +
				'<div class="sm-actions sm-wide">' + button('toggle','انجام شد','') + button('delete','حذف محصول','sm-link sm-error') + '</div></div>' : '') + '</div>';
	}
	function stockLabel(p) {
		if (!p.available || p.stock === 0) return 'ناموجود';
		return p.stock != null && p.stock !== '' ? fa(p.stock) + ' موجود' : 'موجود (بدون تعداد)';
	}
	function products() {
		const entries = Object.entries(c.recipes).filter(([id]) => !draft.products.some(p => p.recipe === id));
		return '<h3>محصولات من · ' + fa(draft.products.length) + ' از ' + fa(c.limit) + '</h3>' +
			'<p>محصول‌های هر دسته کنار هم نمایش داده می‌شن. ترتیب دسته‌ها با اولین محصولشون مشخص می‌شه. موجودی رو مستقیم همین‌جا تغییر بده. اگر تعداد نمی‌خوای، خالی بذار؛ صفر یعنی ناموجود. پس از تأیید انتشار، مشتری‌ها آخرین موجودی رو می‌بینن.</p>' +
			'<datalist id="sm-groups">' + [...new Set(draft.products.map(p => p.category).filter(Boolean))].map(s => '<option value="' + esc(s) + '"></option>').join('') + '</datalist>' +
			draft.products.map(product).join('') +
			'<div class="sm-actions">' + (entries.length ? '<select id="sm-source" aria-label="دستور ذخیره‌شده"><option value="">انتخاب دستور قیمت‌گذاری‌شده</option>' +
			entries.map(([id,r]) => '<option value="' + esc(id) + '">' + esc(r.name) + ' · ' + (r.current > 0 ? 'قیمت خودت: ' + fa(r.current) : 'پیشنهاد: ' + fa(r.price)) + ' تومان</option>').join('') + '</select>' : '') +
			button('manual','+ افزودن دستی محصول') + '</div>' +
			'<div class="sm-actions">' + button('preview','ذخیره پیش‌نویس و پیش‌نمایش','') + button('business','مرحله قبل') + '</div>';
	}
	function overview() {
		if (c.blocked) return '<p>مدیریت نمایش این منو رو متوقف کرده. برای پیگیری با پشتیبانی تماس بگیر.</p>';
		if (!c.revision) return '<section class="sm-launch" aria-label="ساخت منوی فروش">' +
			'<div class="sm-launch-copy"><span class="sm-launch-kicker"><span></span> ویترین آنلاین کسب‌وکار تو</span>' +
			'<h2>منوی فروشت،<br><em>به سبک خودت!</em></h2>' +
			'<p>محصولاتت رو با عکس، قیمت و موجودی به مشتری‌هات نشون بده. منوت رو بساز، با برند خودت شخصی‌سازی کن و لینکش رو توی بیو یا دایرکت بذار.</p>' +
			'<div class="sm-launch-perks"><span><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 3v18M3 12h18"/></svg>۲۴ تم رنگی</span><span><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m8 12 2 2 6-6"/></svg>مدیریت موجودی</span><span><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-2 2M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l2-2"/></svg>لینک اختصاصی</span></div>' +
			button('start','ساخت رایگان منوی فروش <svg viewBox="0 0 24 24"><path d="m14 6-6 6 6 6M8 12h13"/></svg>','sm-launch-cta') +
			'<small class="sm-launch-note">بدون نیاز به ساخت سایت یا طراحی جداگانه</small></div>' +
			'<div class="sm-launch-art" aria-label="نمونه نمایشی منوی فروش"><div class="sm-launch-decoration" aria-hidden="true"></div><div class="sm-launch-demo">' +
			'<div class="sm-demo-banner"><span>نمونه ویترین</span></div>' +
			'<div class="sm-demo-profile"><span class="sm-demo-avatar" aria-hidden="true">ن</span><div><b>آشپزخانه نازنین</b><small>خونگی، تازه، با عشق</small></div><span class="sm-demo-link" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M9 15l6-6M8 11l-2 2a4 4 0 0 0 6 6l2-2M10 7l2-2a4 4 0 0 1 6 6l-2 2"/></svg></span></div>' +
			'<div class="sm-demo-heading"><b>محصولات من</b><small>فقط موجودها</small></div>' +
			'<div class="sm-demo-products"><div class="sm-demo-product"><div class="sm-demo-photo sm-demo-cake"></div><div><span class="sm-demo-stock">۳ عدد موجود</span><b>چیزکیک آلبالویی</b><small>۴۸۰٬۰۰۰ تومان</small></div></div><div class="sm-demo-product"><div class="sm-demo-photo sm-demo-food"></div><div><span class="sm-demo-stock">۵ پرس موجود</span><b>ته‌چین مرغ</b><small>۲۵۰٬۰۰۰ تومان</small></div></div></div>' +
			'<div class="sm-demo-footer"><span>رنگ برند تو</span><div class="sm-demo-swatches" aria-label="نمونه رنگ‌ها"><i></i><i></i><i></i><i></i><i></i></div><span class="sm-demo-choose">۲۴ تم</span></div>' +
			'</div></div></section>';
		const linked = Object.entries(c.recipes).filter(([,r]) => r.live);
		return '<h2>' + esc(c.active ? c.liveName : draft.name) + ' · ' + (c.active ? 'منتشر شده' : 'غیرفعال') + '</h2>' +
			(c.active && c.unpublished ? '<p>تغییرات پیش‌نویس هنوز عمومی نشده. برای انتشار، ویرایش منو رو باز کن.</p>' : '') +
			(c.active ? '<a class="sm-url" dir="ltr" href="' + esc(url()) + '" target="_blank" rel="noopener">' + esc(url()) + '</a>' +
			'<div class="sm-actions">' + button('copy','کپی لینک','') + (navigator.share ? button('share','اشتراک‌گذاری') : '') +
			'<a class="sm-btn sm-light" href="' + esc(url()) + '" target="_blank" rel="noopener">مشاهده منوی عمومی</a></div>' +
			'<details><summary>لینک رو چطور در بیوی اینستاگرام بذارم؟</summary>لینک رو کپی کن. توی پروفایل، «ویرایش نمایه» و بعد «پیوندها» رو بزن. «افزودن پیوند خارجی» رو انتخاب کن، لینک رو بچسبون و ذخیره کن.</details>' : '<p>پیش‌نویست ذخیره شده. برای انتشار، پیش‌نمایش رو بررسی کن.</p>') +
			'<div class="sm-actions">' + button('business','ویرایش ظاهر و اطلاعات') + button('inventory','مدیریت محصولات و موجودی','') + (c.active ? button('disable','غیرفعال کردن','sm-link sm-error') : '') + '</div>' +
			linked.map(([id,r]) => '<div class="sm-advice ' + (r.warn ? 'sm-warning' : '') + '"><strong>' + esc(r.name) + '</strong>' +
				(r.warn ? '<p>هزینه درست کردن این محصول بیشتر شده و سودت کاهش پیدا کرده. بهتره قیمت فروشش رو دوباره بررسی کنی.</p>' : '') +
				'<p>هزینه هر ' + esc(r.unit) + ' ' + fa(r.cost) + ' · قیمت منوی آنلاین ' + fa(r.live) + ' تومان · حاشیه سود ' + fa(r.margin) + '٪</p>' +
				button('review','بررسی پیشنهاد ' + fa(r.price) + ' تومانی','sm-light','data-id="' + esc(id) + '"') + '</div>').join('') +
			'<details><summary>منوی فروش سودپز چقدر به کارت اومده؟</summary><div class="sm-actions">' +
			[1,2,3,4,5].map(n => '<label><input type="radio" name="sm-rating" value="' + n + '" ' + (n === c.rating ? 'checked' : '') + '>' + fa(n) + '</label>').join('') +
			'</div><label>نظر کوتاه (اختیاری)<input id="sm-feedback" maxlength="350" value="' + esc(c.feedback) + '"></label>' + button('feedback','ثبت بازخورد') + '</details>';
	}
	function render(scroll = false) {
		root.innerHTML = '<div class="sm-box"><div class="sm-line"><h2>منوی فروش من</h2></div>' +
			(step ? '<div class="sm-steps">' + steps.map((s,i) => '<span class="' + (step === i+1 ? 'sm-current' : '') + '">' + fa(i+1) + ' · ' + s + '</span>').join('') + '</div>' : '') +
			(step === 1 ? business() : step === 2 ? products() : step === 3 ?
				'<p>این پیش‌نویس هنوز منتشر نشده. با تأیید، قیمت‌ها، عکس‌ها و راه‌های تماس زیر برای همه قابل مشاهده می‌شن.</p><div class="sm-preview" inert>' + preview + '</div>' +
				'<div class="sm-actions">' + button('publish', c.active ? 'تأیید و انتشار تغییرات' : 'تأیید و انتشار منو','') + button('products','بازگشت به محصولات') + '</div>' : overview()) +
			'<p role="status" aria-live="polite"></p></div>';
		if (scroll) root.scrollIntoView({ block:'start' });
	}
	function add(data) {
		if (busy) return;
		const id = data.recipe;
		const existing = id ? draft.products.findIndex(p => p.recipe === id) : -1;
		const r = id ? recipe(id) : data;
		if (!r) return say('دستور در دسترس نیست. وضعیت ذخیره و پلن رو بررسی کن.', true);
		if (existing === -1) {
			if (draft.products.length >= c.limit) return say('سقف تعداد محصول‌ها پر شده.', true);
			draft.products.push({ recipe:id || '', name:r.name || '', unit:r.unit || c.units[0], price:r.current > 0 ? r.current : (r.price || ''), available:true, hidden:false });
		}
		opened = existing === -1 ? draft.products.length - 1 : existing;
		if (!c.revision && !step) log('sales_menu_creation_started');
		step = c.revision || step === 2 ? 2 : 1;
		render(true);
		if (step === 1) say(id ? 'دستور و قیمت برای مرحله دوم آماده است؛ قبل از انتشار قیمت قابل نمایش به مشتری رو بررسی کن.' : 'نام و قیمت برای مرحله دوم آماده است. برای هشدار تغییر هزینه، دستور ذخیره‌شده رو انتخاب کن.');
		else root.querySelector('[data-index="' + opened + '"]').scrollIntoView({ block:'nearest' });
	}
	function item(el) {
		const row = el.closest('[data-index]');
		return row ? draft.products[+row.dataset.index] : draft;
	}
	root.addEventListener('input', e => {
		const el = e.target, key = el.dataset.key;
		if (!key) return;
		const obj = item(el);
		obj[key] = el.type === 'checkbox' ? el.checked : el.value;
		if (key === 'theme') {
			const t = c.themes[obj.theme];
			root.querySelector('#sm-theme-name').textContent = t.label;
			const mini = root.querySelector('.sm-theme-mini');
			mini.classList.toggle('sm-mini-dark', !!t.dark);
			['ink','wash','accent'].forEach(k => mini.style.setProperty('--mini-' + k,t[k]));
		}
		if (key === 'stock') {
			const raw = el.value.replace(/[۰-۹٠-٩]/g, d => d.charCodeAt(0) & 15).trim();
			obj.stock = raw === '' ? null : /^\d{1,5}$/.test(raw) ? Number(raw) : raw;
			if (typeof obj.stock === 'number') obj.available = obj.stock > 0;
			const row = el.closest('[data-index]');
			row.querySelector('[data-key="available"]').checked = !!obj.available;
			row.querySelector('[data-stock-status]').textContent = stockLabel(obj);
		}
		if (key === 'available') {
			if (!obj.available && obj.stock != null) obj.stock = 0;
			else if (obj.available && obj.stock === 0) obj.stock = null;
			const row = el.closest('[data-index]');
			row.querySelector('[data-key="stock"]').value = obj.stock ?? '';
			row.querySelector('[data-stock-status]').textContent = stockLabel(obj);
		}
		if (key === 'price') {
			const raw = el.value.replace(/[۰-۹٠-٩]/g, d => d.charCodeAt(0) & 15).replace(/[,٬ ]/g,'');
			obj.price = /^\d+$/.test(raw) ? Number(raw) : '';
		}
		if (key === 'slug') {
			obj.slug = normalizeSlug(el.value);
			root.querySelector('#sm-url').textContent = url();
		}
		if (key === 'unit') render();
	});
	// Some mobile keyboards and autofill change the actual field without firing input.
	function syncBusiness() {
		for (const key of ['name','slug','bio','city','phone','channel','showPhone','instagram','showInstagram','terms','theme']) {
			const el = root.querySelector(key === 'theme' ? '[data-key="theme"]:checked' : '[data-key="' + key + '"]');
			if (!el) continue;
			if (key === 'slug' && c.revision) continue;
			draft[key] = el.type === 'checkbox' ? el.checked : el.value;
		}
		draft.name = String(draft.name ?? '').trim();
		if (!c.revision) draft.slug = normalizeSlug(draft.slug);
		const slug = root.querySelector('[data-key="slug"]');
		if (slug) slug.value = draft.slug || '';
		const link = root.querySelector('#sm-url');
		if (link) link.textContent = url();
	}
	function businessError(key, message) {
		say(message,true);
		const field = root.querySelector('[data-key="' + key + '"]');
		if (field) field.focus();
	}
	async function run(fn, message) {
		if (busy) return;
		busy = true;
		root.inert = true;
		say(message);
		try { await fn(); }
		catch (err) { say(err instanceof TypeError || err instanceof SyntaxError ? 'ارتباط برقرار نشد. دوباره امتحان کن.' : err.message, true); }
		finally { busy = false; root.inert = false; }
	}
	// Keep photo feedback and updates next to the picker; replacing the whole form
	// or making it inert drops focus and can jump the viewport on mobile.
	function photoStatus(box, message, bad = false) {
		const status = box.querySelector('[data-photo-status]');
		status.textContent = message;
		status.classList.toggle('sm-error',bad);
	}
	function updatePhoto(box, obj, key) {
		const token = obj[key];
		const image = box.querySelector('[data-photo-preview]');
		image.hidden = !token;
		if (token) image.src = c.root + 'image/' + token + '.jpg';
		else image.removeAttribute('src');
		box.querySelector('[data-do="pick-photo"]').textContent = token ? 'تغییر عکس' : 'انتخاب عکس';
		box.querySelector('[data-do="remove-photo"]').hidden = !token;
		if (key === 'logo') {
			const mini = root.querySelector('.sm-mini-logo');
			if (mini) mini.innerHTML = token ? '<img alt="" src="' + esc(c.root + 'image/' + token + '.jpg') + '">' : esc((draft.name || 'م').slice(0,1));
		}
	}
	root.addEventListener('change', async e => {
		const el = e.target;
		if (busy) return;
		if (el.id === 'sm-source' && el.value) add({ recipe:el.value });
		if (!el.dataset.photo || !el.files[0]) return;
		const f = el.files[0], key = el.dataset.photo, obj = item(el);
		const box = el.closest('[data-photo-box]'), pick = box.querySelector('[data-do="pick-photo"]');
		// Reset the input to allow retrying the same file.
		el.value = '';
		if (f.size > 4194304) return photoStatus(box,'حداکثر حجم عکس ۴ مگابایته.',true);
		const form = new FormData();
		form.append('photo', f); form.append('kind', key);
		busy = true;
		photoStatus(box,'در حال بارگذاری عکس…');
		pick.setAttribute('aria-busy','true');
		try {
			obj[key] = (await api('image',form)).token;
			updatePhoto(box,obj,key);
			photoStatus(box,'عکس آماده است.');
		} catch (err) {
			photoStatus(box,err instanceof TypeError || err instanceof SyntaxError ? 'ارتباط برقرار نشد. دوباره امتحان کن.' : err.message,true);
		} finally {
			busy = false;
			pick.removeAttribute('aria-busy');
		}
	});
	root.addEventListener('click', async e => {
		const b = e.target.closest('button[data-do]');
		if (!b || busy) return;
		const cmd = b.dataset.do, ps = draft.products;
		const i = Number(b.closest('[data-index]')?.dataset.index);
		switch (cmd) {
			case 'start': log('sales_menu_creation_started'); step = 1; break;
			case 'close':
				if (c.revision) { location.reload(); return; }
				step = 0; break;
			case 'business': step = 1; break;
			case 'inventory': step = 2; opened = -1; break;
			case 'products':
				if (step === 1) syncBusiness();
				if (!draft.name?.trim()) return businessError('name','نام کسب‌وکارت رو وارد کن؛ فارسی یا انگلیسی فرقی نداره.');
				if (!slugPattern.test(draft.slug || '')) return businessError('slug','نام لینک باید ۳ تا ۴۸ کاراکتر باشه، با حرف انگلیسی شروع بشه و فقط حرف انگلیسی، عدد یا خط تیره داشته باشه؛ مثلاً nazanin-cake.');
				if (!c.revision && reservedSlug.test(draft.slug)) return businessError('slug','این نام لینک رزرو شده است. یک نام اختصاصی دیگه انتخاب کن.');
				if (!(draft.showPhone && draft.phone) && !(draft.showInstagram && draft.instagram))
					return say('حداقل یک راه سفارش وارد کن و نمایش عمومی اون رو انتخاب کن.', true);
				step = 2; break;
			case 'manual': return add({});
			case 'review': return add({ recipe:b.dataset.id });
			case 'pick-photo':
				// A real button activates a hidden file input without focusing the overlay.
				b.closest('[data-photo-box]').querySelector('[data-photo]').click(); return;
			case 'remove-photo': {
				const box = b.closest('[data-photo-box]'), obj = item(b), key = b.dataset.photoKey;
				obj[key] = '';
				updatePhoto(box,obj,key);
				photoStatus(box,'عکس حذف شد.');
				return;
			}
			case 'toggle': opened = opened === i ? -1 : i; break;
			case 'delete':
				if (!confirm('محصول از پیش‌نویس حذف بشه؟')) return;
				ps.splice(i,1); opened = -1; break;
			case 'up': case 'down': {
				const j = i + (cmd === 'up' ? -1 : 1);
				[ps[i],ps[j]] = [ps[j],ps[i]]; opened = -1; break;
			}
			case 'unlink': ps[i].recipe = ''; break;
			case 'suggest': ps[i].price = recipe(ps[i].recipe).price; break;
			case 'copy':
				log('sales_menu_link_copied');
				try { await navigator.clipboard.writeText(url()); say('لینک کپی شد.'); }
				catch { window.prompt('کپی لینک',url()); } return;
			case 'share':
				log('sales_menu_share_clicked');
				try { await navigator.share({ title:c.liveName, url:url() }); }
				catch (err) { if (err.name !== 'AbortError') say('لینک رو کپی کن.'); } return;
			case 'feedback': return run(async () => {
				const rating = Number(root.querySelector('[name=sm-rating]:checked')?.value);
				const feedback = root.querySelector('#sm-feedback').value;
				await api('feedback',{ rating, feedback });
				Object.assign(c,{ rating, feedback }); say('ممنون، نظرت ثبت شد.');
			},'در حال ثبت…');
			case 'preview': return run(async () => {
				const result = await api(cmd,{ draft, revision:c.revision });
				c.revision = result.revision;
				draft = result.draft; c.unpublished = true; preview = result.html; step = 3; render(true);
			},'در حال ذخیره پیش‌نویس…');
			case 'publish': case 'disable':
				if (cmd === 'disable' && !confirm('لینک عمومی غیرفعال بشه؟ پیش‌نویست باقی می‌مونه.')) return;
				return run(async () => {
					await api(cmd,{ revision:c.revision });
					try { sessionStorage.setItem('sm-saved',cmd); } catch { /* Storage is optional. */ }
					location.reload();
				},'در حال ذخیره…');
		}
		render(['start','business','products','inventory','close'].includes(cmd));
	});
	document.querySelectorAll('[data-add-recipe]').forEach(b => b.onclick = () => {
		tab.click(); if (!c.blocked) add({ recipe:b.dataset.addRecipe });
	});
	function view() {
		if (panel.hidden || c.blocked || viewed) return;
		viewed = true;
		log('sales_menu_feature_viewed');
		try {
			const pending = JSON.parse(sessionStorage.getItem('sp_menu_transfer') || 'null');
			sessionStorage.removeItem('sp_menu_transfer');
			if (pending && Date.now() - pending.at < 30 * 60000) add(pending.product);
			const saved = sessionStorage.getItem('sm-saved');
			sessionStorage.removeItem('sm-saved');
			if (saved) say(saved === 'publish' ? 'منوت منتشر شد.' : 'لینک غیرفعال شد.');
		} catch { /* The editor also works when browser storage is disabled. */ }
	}
	render();
	new MutationObserver(view).observe(panel, { attributes:true, attributeFilter:['hidden'] });
	view();
})();
