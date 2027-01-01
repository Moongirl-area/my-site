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
		.replace(/\/+$/,'')
		.replace(/[۰-۹٠-٩]/g,d=>d.charCodeAt(0)&15)
		.replace(/[\s_\u2010-\u2015]+/g,'-').toLowerCase();
	const slugIssue = value => {
		const raw = String(value??'').trim();
		const full = /^(?:https?:\/\/)?(?:www\.)?soodpaz\.com\/menu\//i.test(raw);
		const checked = full ? normalizeSlug(raw) : raw.replace(/[۰-۹٠-٩]/g,d=>d.charCodeAt(0)&15).replace(/[\s_\u2010-\u2015]+/g,'-');
		const bad = [...new Set([...checked].filter(ch=>!/[a-z0-9-]/i.test(ch)))];
		if (bad.length) return 'این کاراکترها رو حذف کن: ' + bad.join(' ، ');
		if (checked && !/^[a-z]/i.test(checked)) return 'لینک باید با حرف انگلیسی شروع بشه.';
		if (/--/.test(checked)) return 'بین بخش‌های لینک فقط یک خط تیره بذار.';
		if (checked.length > 48) return 'حداکثر ۴۸ کاراکتر.';
		return '';
	};
	const slugPattern = /^(?=.{3,48}$)[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/;
	const reservedSlug = /^(?:admin|api|www|soodpaz|support|official|login|register|dashboard|media|image|wp|menu|calculator|help|report|test)(?:-|$)/;
	const url = () => c.root + (draft.slug || '') + '/';
	const recipe = id => Object.prototype.hasOwnProperty.call(c.recipes, id) ? c.recipes[id] : null;
	let draft = c.draft || { products: [], channel: 'tel', theme: 'classic' };
	let step = 0, opened = -1, preview = '', busy = false, viewed = false;
	const channels = [
		['Instagram','instagram','اینستاگرام','nazanin.cake','handle'],
		['Phone','phone','تماس تلفنی','09123456789','tel'],
		['Telegram','telegram','تلگرام','nazanin_cake','handle'],
		['Bale','bale','بله','nazanin_cake','handle'],
		['Whatsapp','whatsapp','واتساپ','09123456789','tel'],
		['Other','other','سایر','مثلاً سفارش از طریق ایمیل','text']
	];
	if (draft.channel === 'whatsapp' && draft.showPhone && !draft.showWhatsapp) {
		draft.whatsapp = draft.phone; draft.showWhatsapp = true; draft.phone = ''; draft.showPhone = false;
	}
	draft.channel = 'tel';
	draft.others = Array.isArray(draft.others) ? draft.others.slice(0,5) : (draft.other ? [draft.other] : []);
	if (!draft.others.length) draft.others = [''];
	const faPrice = value => value === '' || value == null ? '' : Number(value).toLocaleString('fa-IR',{maximumFractionDigits:0});
	const icons = {
		instagram:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r=".9" fill="currentColor" stroke="none"/></svg>',
		phone:'<svg viewBox="0 0 24 24" fill="currentColor"><path d="M6.6 2.8c.7-.3 1.4 0 1.7.7l2 4.1c.3.6.1 1.3-.4 1.7l-2 1.5a15 15 0 0 0 5.3 5.3l1.5-2c.4-.5 1.1-.7 1.7-.4l4.1 2c.7.3 1 1 .7 1.7l-1 2.8c-.2.5-.7.8-1.3.8C9.6 21 3 14.4 3 5.1c0-.6.3-1.1.8-1.3z"/></svg>',
		telegram:'<svg viewBox="0 0 24 24" fill="currentColor"><path d="M21.5 3.2 2.8 10.4c-1.3.5-1.3 1.3-.2 1.7l4.8 1.5 1.9 5.7c.2.6.1.8.8.8.5 0 .8-.3 1.1-.6l2.4-2.3 5 3.7c.9.5 1.5.2 1.7-.9l3.2-15.1c.3-1.3-.5-2-2-1.7ZM9.1 13.2l10.1-6.4c.5-.3.9-.1.5.3l-8.3 7.5-.3 3.4z"/></svg>',
		bale:"<svg viewBox=\"54 4 32 32\" aria-hidden=\"true\"><path fill=\"currentColor\" d=\"M72.2139 4.1563C72.2051 4.15482 72.1962 4.15433 72.1878 4.15285C71.9482 4.12031 71.707 4.09171 71.464 4.06952C71.3821 4.06213 71.2993 4.0572 71.2169 4.05079C71.0409 4.03747 70.8649 4.02465 70.6869 4.01726C70.5631 4.01183 70.4383 4.01035 70.3141 4.00789C70.2091 4.00592 70.1055 4 70 4C69.9522 4 69.9043 4.00247 69.8565 4.00296C69.8235 4.00345 69.7909 4.00148 69.7579 4.00197C69.6864 4.00296 69.6159 4.0074 69.5449 4.00937C69.4423 4.01233 69.3393 4.01529 69.2367 4.01972C69.1253 4.02515 69.0148 4.03205 68.9039 4.03994C68.8018 4.04684 68.7002 4.05374 68.5987 4.06262C68.4882 4.07248 68.3787 4.08382 68.2688 4.09565C68.1687 4.1065 68.0681 4.11686 67.9685 4.12968C67.859 4.14348 67.7506 4.15975 67.6416 4.17553C67.5425 4.19032 67.4434 4.20413 67.3452 4.22089C67.2368 4.23914 67.1298 4.25935 67.0223 4.27957C66.9247 4.29781 66.827 4.31556 66.7304 4.33578C66.6229 4.35797 66.5169 4.38262 66.4104 4.40727C66.3147 4.42897 66.2191 4.45017 66.1244 4.47384C66.0174 4.50046 65.9119 4.52955 65.8059 4.55815C65.7127 4.5833 65.619 4.60795 65.5268 4.63458C65.4212 4.66515 65.3172 4.69818 65.2132 4.73122C65.1215 4.75982 65.0297 4.78792 64.9385 4.818C64.835 4.85251 64.7324 4.88998 64.6299 4.92647C64.5396 4.95852 64.4494 4.98958 64.3601 5.02311C64.2576 5.06206 64.156 5.10348 64.0539 5.14441C63.9671 5.17941 63.8794 5.21294 63.7931 5.24943C63.69 5.29282 63.589 5.33917 63.4874 5.38453C63.4036 5.422 63.3192 5.458 63.2359 5.49695C63.1343 5.54428 63.0342 5.59507 62.9337 5.64438C62.8528 5.68431 62.7709 5.72277 62.6906 5.76419C62.5895 5.81646 62.4899 5.87119 62.3903 5.92542C62.3124 5.96783 62.2335 6.00826 62.1566 6.05165C62.054 6.10934 61.9539 6.16998 61.8528 6.23014C61.7803 6.27304 61.7074 6.31445 61.6359 6.35834C61.5269 6.42539 61.4204 6.49541 61.3129 6.56493C61.2513 6.60487 60.6329 7.02743 60.6329 7.02743C60.6329 7.02743 57.7178 4.80616 56.5547 4.20018C55.3915 3.59421 54 4.43834 54 5.74989V8.70336V19.6933C54 19.7983 54 19.9014 54 20C54 28.4822 60.6014 35.4182 68.9463 35.9615C68.9946 35.965 69.0424 35.9694 69.0908 35.9724C69.251 35.9813 69.4127 35.9847 69.574 35.9892C69.6741 35.9921 69.7727 35.9985 69.8733 35.9995C69.8945 35.9995 69.9157 35.9985 69.9369 35.9985C69.9581 35.9985 69.9793 36 70.001 36C70.1213 36 70.2396 35.9936 70.3595 35.9911C70.4941 35.9882 70.6292 35.9872 70.7633 35.9808C70.9033 35.9744 71.0424 35.9625 71.1814 35.9522C71.3141 35.9423 71.4467 35.9349 71.5784 35.9221C71.7164 35.9088 71.853 35.8896 71.9901 35.8728C72.1207 35.8565 72.2524 35.8422 72.3826 35.823C72.5182 35.8028 72.6518 35.7771 72.7864 35.754C72.9156 35.7313 73.0448 35.7106 73.173 35.6849C73.3071 35.6578 73.4392 35.6258 73.5719 35.5957C73.6981 35.5671 73.8248 35.54 73.9496 35.5084C74.0812 35.4749 74.2109 35.4364 74.3411 35.3999C74.4649 35.3649 74.5891 35.3324 74.7114 35.2949C74.8406 35.255 74.9673 35.2106 75.095 35.1677C75.2158 35.1273 75.3381 35.0883 75.4574 35.0449C75.5837 34.9991 75.7074 34.9488 75.8322 34.9C75.9505 34.8536 76.0698 34.8092 76.1872 34.7599C76.3105 34.7082 76.4313 34.652 76.5526 34.5972C76.6679 34.5455 76.7843 34.4957 76.8982 34.4409C77.018 34.3837 77.1354 34.3216 77.2532 34.2614C77.3661 34.2038 77.48 34.1485 77.591 34.0884C77.7069 34.0258 77.8198 33.9587 77.9337 33.8936C78.0436 33.8305 78.1551 33.7694 78.2636 33.7038C78.3765 33.6357 78.4864 33.5633 78.5974 33.4923C78.7034 33.4247 78.8109 33.3586 78.9154 33.2886C79.0249 33.2152 79.1309 33.1373 79.2384 33.0608C79.3409 32.9884 79.4445 32.9173 79.5451 32.8429C79.6506 32.764 79.7531 32.6812 79.8567 32.6003C79.9553 32.5229 80.0549 32.448 80.1516 32.3686C80.2541 32.2843 80.3532 32.196 80.4533 32.1092C80.547 32.0284 80.6427 31.949 80.7344 31.8656C80.833 31.7764 80.9282 31.6827 81.0248 31.591C81.1141 31.5062 81.2053 31.4229 81.2925 31.3356C81.3867 31.2414 81.4775 31.1438 81.5692 31.0471C81.6545 30.9579 81.7413 30.8706 81.8246 30.7794C81.9143 30.6808 82.0001 30.5787 82.0874 30.4777C82.1683 30.3845 82.2511 30.2933 82.3295 30.1981C82.4143 30.096 82.4947 29.99 82.5765 29.8855C82.6535 29.7879 82.7323 29.6922 82.8068 29.5926C82.8862 29.4866 82.9611 29.3771 83.0381 29.2692C83.1105 29.1676 83.185 29.0675 83.2545 28.9644C83.3295 28.854 83.3995 28.7401 83.472 28.6277C83.539 28.5231 83.6081 28.4206 83.6727 28.3146C83.7422 28.2007 83.8068 28.0833 83.8738 27.967C83.936 27.859 84.0006 27.7525 84.0602 27.643C84.1248 27.5237 84.185 27.4019 84.2466 27.2806C84.3028 27.1712 84.361 27.0632 84.4147 26.9522C84.4749 26.828 84.5291 26.7008 84.5863 26.575C84.6366 26.4641 84.6894 26.3541 84.7367 26.2417C84.791 26.1135 84.8398 25.9824 84.8911 25.8527C84.9354 25.7398 84.9828 25.6284 85.0247 25.514C85.0735 25.3813 85.1164 25.2457 85.1618 25.1111C85.2002 24.9967 85.2416 24.8843 85.2776 24.7689C85.3205 24.6314 85.3575 24.4913 85.3965 24.3523C85.429 24.2374 85.4645 24.124 85.4941 24.0081C85.5311 23.8656 85.5612 23.7212 85.5942 23.5772C85.6203 23.4618 85.6499 23.3484 85.6736 23.232C85.7042 23.0841 85.7278 22.9342 85.754 22.7848C85.7742 22.6704 85.7973 22.5575 85.8151 22.4427C85.8393 22.2854 85.8565 22.1261 85.8757 21.9678C85.8891 21.8584 85.9063 21.7504 85.9172 21.6399C85.9354 21.4619 85.9463 21.2815 85.9581 21.1015C85.9645 21.0093 85.9744 20.9181 85.9793 20.8254C85.9926 20.5665 85.9985 20.3057 85.999 20.0434C85.999 20.0291 86 20.0148 86 20C86.001 11.9152 80.0026 5.23464 72.2139 4.1563ZM79.3404 17.9528L70.0503 27.2431C69.4404 27.8526 68.6416 28.1573 67.8423 28.1573C67.043 28.1573 66.2442 27.8526 65.6343 27.2431L60.6605 22.2691C59.4412 21.0497 59.4412 19.073 60.6605 17.8537C61.8799 16.6348 63.8567 16.6348 65.0761 17.8537L67.8428 20.6203L74.9254 13.5374C76.1448 12.3185 78.1215 12.3185 79.3409 13.5374C80.5598 14.7572 80.5598 16.7334 79.3404 17.9528Z\"/></svg>",
		whatsapp:'<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 1.8a8.2 8.2 0 0 1 0 16.4c-1.5 0-3-.4-4.3-1.2l-.4-.2-2.7.7.7-2.7-.2-.4A8.2 8.2 0 0 1 12 3.8ZM8.1 7c-.2 0-.5 0-.7.3-.3.3-.9.9-.9 2.1 0 1.4 1 2.7 1.2 2.9.1.2 2 3.1 4.9 4.3 2.4 1 2.9.8 3.4.7.5-.1 1.6-.7 1.9-1.4.2-.7.2-1.3.2-1.4-.1-.1-.3-.2-.6-.4l-2-1c-.2-.1-.4-.1-.6.2l-.9 1.1c-.2.2-.4.3-.7.1a7.3 7.3 0 0 1-3.6-3.2c-.2-.3 0-.5.1-.6l.5-.6.3-.5c0-.2 0-.4-.1-.5l-.9-2.1c-.2-.4-.4-.4-.6-.4z"/></svg>',
		other:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>'
	};
	function contactValue(key, value) {
		let v = String(value ?? '').trim();
		if (key === 'instagram') v = v.replace(/^https?:\/\/(?:www\.)?instagram\.com\//i,'').replace(/\/+$/,'');
		if (key === 'telegram') v = v.replace(/^https?:\/\/(?:www\.)?(?:t\.me|telegram\.me)\//i,'').replace(/\/+$/,'');
		if (key === 'bale') v = v.replace(/^https?:\/\/(?:www\.)?ble\.ir\//i,'').replace(/\/+$/,'');
		return ['instagram','telegram','bale'].includes(key) ? v.replace(/^@+/,'') : v;
	}
	const say = (text, bad = false) => {
		const box = root.querySelector('[role=status]');
		box.textContent = text;
		box.classList.toggle('sm-error', bad);
		if (bad) root.scrollIntoView({ block:'start', behavior:'instant' });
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
		'<label>' + label + '<input data-key="' + key + '" maxlength="' + max + '" value="' + esc(key === 'price' ? faPrice(obj[key]) : obj[key]) + '" ' + attrs + '></label>';
	const check = (obj, key, label) => '<label class="sm-check"><input type="checkbox" data-key="' + key + '" ' + (obj[key] ? 'checked' : '') + '>' + label + '</label>';
	const photo = (obj, key, label) => '<div class="sm-photo" data-photo-box="' + key + '">' +
		'<div class="sm-photo-thumb"><img data-photo-preview alt="" ' + (obj[key] ? 'src="' + esc(c.root + 'image/' + obj[key] + '.jpg') + '"' : 'hidden') + '><span class="sm-photo-placeholder" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8" cy="8" r="1.5"/><path d="m3 17 5-5 4 4 4-5 5 6"/></svg></span></div>' +
		'<div class="sm-photo-control"><span>' + label + '</span>' +
		'<div class="sm-photo-actions"><button type="button" class="sm-pick" data-do="pick-photo" aria-label="' + esc(label + '، انتخاب عکس') + '">' + (obj[key] ? 'تغییر عکس' : 'انتخاب عکس') + '</button>' +
		button('remove-photo','حذف','sm-photo-remove','data-photo-key="' + key + '" aria-label="حذف عکس" ' + (obj[key] ? '' : 'hidden')) + '</div>' +
		'<input type="file" data-photo="' + key + '" accept="image/jpeg,image/png,image/webp" hidden>' +
		'<small class="sm-photo-status" data-photo-status aria-live="polite"></small></div></div>';
	const steps = ['اطلاعات و ظاهر', 'محصولات', 'انتشار'];
	function otherFields() {
		return draft.others.map((value,i)=>'<div class="sm-other-row"><input data-other-index="' + i + '" maxlength="180" aria-label="راه سفارش دیگر ' + (i+1) + '" placeholder="مثلاً ایمیل یا نام پیام‌رسان" value="' + esc(value) + '">' + (draft.others.length>1 ? button('remove-other','×','sm-other-remove','data-other-index="' + i + '" aria-label="حذف این راه سفارش"') : '') + '</div>').join('') +
			(draft.others.length<5 ? button('add-other','+ راه سفارش دیگر','sm-other-add') : '');
	}
	function contacts() {
		return '<section class="sm-wide sm-contact-editor"><h3>مشتری چطور سفارش بده؟</h3><p>حداقل یک راه سفارش رو انتخاب کن؛ می‌تونی چندتا یا همه رو فعال کنی.</p><div class="sm-channel-list">' +
			channels.map(([id,key,label,placeholder,type]) => {
				const enabled = draft['show'+id];
				const attrs = 'data-key="' + key + '" maxlength="' + (type === 'text' ? 180 : type === 'tel' ? 20 : 80) + '" value="' + esc(contactValue(key,draft[key])) + '" placeholder="' + esc(placeholder) + '" autocomplete="off"';
				const input = key === 'other' ? '<div data-other-list>' + otherFields() + '</div>' : type === 'handle' ? '<div class="sm-handle" dir="ltr"><span aria-hidden="true">@</span><input aria-label="شناسه ' + label + '" ' + attrs + ' dir="ltr" autocapitalize="none" spellcheck="false"></div>' :
					'<input aria-label="' + label + '" ' + attrs + (type === 'tel' ? ' dir="ltr" inputmode="tel"' : '') + '>';
				return '<div class="sm-channel" data-contact="' + key + '"><label class="sm-channel-toggle"><input type="checkbox" data-key="show' + id + '" ' + (enabled ? 'checked' : '') + '><span class="sm-channel-icon sm-channel-' + key + '" aria-hidden="true">' + icons[key] + '</span><b>' + label + '</b><span class="sm-channel-switch" aria-hidden="true"></span></label><div class="sm-channel-field">' + input + '</div></div>';
			}).join('') + '</div><small>فقط راه‌هایی که فعال می‌کنی برای مشتری‌ها نمایش داده می‌شن.</small></section>';
	}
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
			'<div class="sm-wide sm-slug-guide"><div class="sm-slug-invalid"><b>غیرمجاز:</b> <bdi class="sm-code" dir="ltr">@ # / . ! فارسی</bdi></div><small>۳ تا ۴۸ کاراکتر، با حرف انگلیسی شروع کن. مثلاً nazanin-cake.</small><small>لینک پس از ذخیره ثابت می‌مونه.</small><p id="sm-slug-warning" aria-live="polite">' + esc(slugIssue(draft.slug)) + '</p><bdi dir="ltr" id="sm-url">' + esc(slugIssue(draft.slug) ? 'لینک نامعتبر' : url()) + '</bdi></div>' +
			contacts() +
			'<div class="sm-wide sm-brand-editor"><h3>ظاهر منوی تو <small>اختیاری</small></h3><p>لوگو و بنرِ برندت رو اضافه کن.</p><div class="sm-brand-photos">' + photo(draft,'logo','لوگو / عکس پروفایل') + photo(draft,'cover','بنر افقی') + '</div></div>' +
			'<details class="sm-wide sm-theme-picker"><summary><span>تم رنگی منو</span><b>' + esc(c.themes[draft.theme]?.label || 'کلاسیک') + ' · ۲۴ تم</b></summary>' + themes() + '</details>' +
			'<details class="sm-wide sm-optional"><summary>توضیحات تکمیلی (اختیاری)</summary><div class="sm-form">' +
			field(draft,'bio','معرفی کوتاه',220) + field(draft,'city','شهر یا محدوده',60) +
			'<div class="sm-wide">' + field(draft,'terms','شرایط سفارش',350,'placeholder="مثلاً دو روز قبل سفارش بده"') + '</div></div></details></div>' +
			'<div class="sm-actions">' + button('products','ادامه و افزودن محصول','') + button('close',c.revision ? 'لغو تغییرات ذخیره‌نشده' : 'بازگشت') + '</div>';
	}
	function categoryField(p) {
		const groups = [...new Set(draft.products.map(x=>String(x.category||'').trim()).filter(Boolean))];
		if (!groups.length) return field(p,'category','دسته‌بندی (اختیاری)',40,'placeholder="مثلاً کیک"');
		const custom = p._newCategory;
		return '<div class="sm-category-editor"><label>دسته‌بندی (اختیاری)<select data-key="categoryChoice"><option value="">بدون دسته‌بندی</option>' +
			groups.map(g=>'<option value="' + esc(g) + '" ' + (!custom && p.category===g?'selected':'') + '>' + esc(g) + '</option>').join('') +
			'<option value="__new" ' + (custom?'selected':'') + '>+ دسته‌بندی جدید</option></select></label>' +
			'<label class="sm-custom-category" ' + (custom?'':'hidden') + '>نام دسته‌بندی جدید<input data-key="category" maxlength="40" placeholder="مثلاً دسر" value="' + esc(custom?p.category:'') + '"></label></div>';
	}
	function product(p,i) {
		const r = recipe(p.recipe);
		const allowed = c.units.filter(u=>u!=='قیمت توافقی');
		const legacy = p.unit==='قیمت توافقی';
		const custom = p._customUnit || (!legacy && !allowed.includes(p.unit));
		const options = (legacy?'<option selected disabled value="">واحد فروش رو انتخاب کن</option>':'') + allowed.map(u => '<option value="' + esc(u) + '" ' + (!custom && p.unit === u ? 'selected' : '') + '>' + esc(u) + '</option>').join('') +
			'<option value="__custom" ' + (custom?'selected':'') + '>سایر (واحد دلخواه)</option>';
		return '<div class="sm-product" data-index="' + i + '"><div class="sm-line">' +
			button('toggle',esc(p.name || 'محصول جدید') + (p.hidden ? ' · مخفی' : ''),'sm-link') +
			'<small>' + (p.price ? fa(p.price) + ' تومان' : esc(p.unit)) + '</small>' +
			button('up','↑','sm-light','aria-label="بالاتر" ' + (i ? '' : 'disabled')) +
			button('down','↓','sm-light','aria-label="پایین‌تر" ' + (i === draft.products.length - 1 ? 'disabled' : '')) +
			button('toggle',opened === i ? 'بستن' : 'ویرایش') + '</div>' +
			'<div class="sm-inventory"><label class="sm-stock-check"><input type="checkbox" data-key="available" ' + (p.available ? 'checked' : '') + '><span>موجود</span></label><label class="sm-stock-qty"><span>تعداد</span><input aria-label="تعداد موجودی (اختیاری)" data-key="stock" maxlength="5" inputmode="numeric" value="' + esc(p.stock ?? '') + '" placeholder="—"></label><small data-stock-status>' + esc(stockLabel(p)) + '</small></div>' +
			(p.hidden ? '<div class="sm-legacy-hidden">این محصول قبلاً مخفی شده. ' + button('show-product','نمایش در منو','sm-light') + '</div>' : '') +
			(opened === i ? '<div class="sm-form">' +
				field(p,'name','نام محصول',80,'required') +
				'<div class="sm-price-unit sm-wide">' + field(p,'price','قیمت (تومان)',15,'inputmode="numeric" dir="ltr" required') +
				'<label>واحد فروش<select data-key="unit">' + options + '</select><small class="sm-unit-note">' + (legacy?'واحد و قیمت واقعی رو انتخاب کن.':p.recipe ? 'تغییر واحد، محاسبه سود این دستور رو از منو جدا می‌کنه.' : '') + '</small></label></div>' +
				'<label class="sm-wide sm-custom-unit" ' + (custom?'':'hidden') + '>واحد دلخواه<input data-key="customUnit" maxlength="30" value="' + esc(custom?p.unit:'') + '" placeholder="مثلاً شیشه یا برش"></label>' +
				categoryField(p) +
				field(p,'description','توضیح کوتاه (اختیاری)',180) + photo(p,'image','عکس محصول') +
				(p.recipe ? '<div class="sm-wide sm-advice sm-price-advice"><h4>قیمت پیشنهادی سودپز</h4>' +
					(r ? '<p>این محصول به دستور «' + esc(r.name) + '» وصله. سودپز بر اساس هزینه‌های دستور و درصد سودی که تعیین کردی، قیمت فروش رو پیشنهاد می‌ده.</p><div class="sm-advice-prices"><div><small>قیمت ثبت‌شده خودت</small><b>' + (r.current>0?fa(r.current)+' تومان':'هنوز ثبت نشده') + '</b></div><div><small>پیشنهاد محاسبه‌شده</small><b>' + fa(r.price) + ' تومان</b></div></div>' +
					(r.unit === p.unit ? button('suggest','جایگزینی قیمت منو با پیشنهاد','sm-suggest-btn') + '<small>با زدن دکمه، فقط قیمت همین محصول در منو تغییر می‌کنه؛ قیمت دستور اصلی دست‌نخورده می‌مونه.</small>' : '<p>واحد دستور عوض شده؛ قیمت رو دستی وارد کن.</p>') : '<p>دستور در دسترس نیست؛ قیمت منو رو دستی تعیین کن.</p>') +
					'<details><summary>اتصال به دستور چه کمکی می‌کنه؟</summary><p>اگه هزینه مواد تغییر کنه، سودپز می‌تونه کاهش سودت رو هشدار بده. با جدا کردن، این هشدار برای محصول غیرفعال می‌شه.</p>' + button('unlink','جدا کردن از دستور','sm-link') + '</details></div>' : '') +
				'<div class="sm-actions sm-wide">' + button('toggle','انجام شد','') + button('delete','حذف محصول','sm-link sm-error') + '</div></div>' : '') + '</div>';
	}
	function stockLabel(p) {
		if (!p.available || p.stock === 0) return 'ناموجود';
		return p.stock != null && p.stock !== '' ? fa(p.stock) + ' موجود' : 'بدون تعداد';
	}
	function products() {
		const entries = Object.entries(c.recipes).filter(([id]) => !draft.products.some(p => p.recipe === id));
		return '<h3>محصولات من · ' + fa(draft.products.length) + ' از ' + fa(c.limit) + '</h3>' +
			'<p class="sm-product-help">تعداد اختیاریه؛ صفر یعنی ناموجود. قیمت و موجودی با انتشار منو به‌روز می‌شن.</p>' +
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
			'<details class="sm-menu-delete"><summary>حذف کامل منوی فروش</summary><p>لینک، محصولات و عکس‌های همین منو پاک می‌شن؛ دستورهای پخت و حساب کاربری دست‌نخورده می‌مونن.</p>' + button('delete-menu','حذف دائمی منو','sm-light sm-error') + '</details>' +
			linked.map(([id,r]) => '<div class="sm-advice ' + (r.warn ? 'sm-warning' : '') + '"><strong>' + esc(r.name) + '</strong>' +
				(r.warn ? '<p>هزینه درست کردن این محصول بیشتر شده و سودت کاهش پیدا کرده. بهتره قیمت فروشش رو دوباره بررسی کنی.</p>' : '') +
				'<p>هزینه هر ' + esc(r.unit) + ' ' + fa(r.cost) + ' · قیمت منوی آنلاین ' + fa(r.live) + ' تومان · حاشیه سود ' + fa(r.margin) + '٪</p>' +
				button('review','بررسی پیشنهاد ' + fa(r.price) + ' تومانی','sm-light','data-id="' + esc(id) + '"') + '</div>').join('') +
			'<details><summary>منوی فروش سودپز چقدر به کارت اومده؟</summary><div class="sm-actions">' +
			[1,2,3,4,5].map(n => '<label><input type="radio" name="sm-rating" value="' + n + '" ' + (n === c.rating ? 'checked' : '') + '>' + fa(n) + '</label>').join('') +
			'</div><label>نظر کوتاه (اختیاری)<input id="sm-feedback" maxlength="350" value="' + esc(c.feedback) + '"></label>' + button('feedback','ثبت بازخورد') + '</details>';
	}
	function render(scroll = false) {
		root.innerHTML = '<div class="sm-box"><div class="sm-line"><h2>منوی فروش من</h2></div><p role="status" aria-live="polite"></p>' +
			(step ? '<div class="sm-steps">' + steps.map((s,i) => '<span class="' + (step === i+1 ? 'sm-current' : '') + '">' + fa(i+1) + ' · ' + s + '</span>').join('') + '</div>' : '') +
			(step === 1 ? business() : step === 2 ? products() : step === 3 ?
				'<p>این پیش‌نویس هنوز منتشر نشده. با تأیید، قیمت‌ها، عکس‌ها و راه‌های تماس زیر برای همه قابل مشاهده می‌شن.</p><div class="sm-preview" inert>' + preview + '</div>' +
				'<div class="sm-actions">' + button('publish', c.active ? 'تأیید و انتشار تغییرات' : 'تأیید و انتشار منو','') + button('products','بازگشت به محصولات') + '</div>' : overview()) +
			'</div>';
		if (scroll) root.scrollIntoView({ block:'start', behavior:'instant' });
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
		if (el.dataset.otherIndex !== undefined && !key) { draft.others[Number(el.dataset.otherIndex)] = el.value; return; }
		if (!key) return;
		const obj = item(el), previous = obj[key], previousUnit = obj.unit;
		obj[key] = el.type === 'checkbox' ? el.checked : el.value;
		if (key === 'theme') {
			const t = c.themes[obj.theme];
			root.querySelector('#sm-theme-name').textContent = t.label;
			const themeSummary = root.querySelector('.sm-theme-picker summary b');
			if (themeSummary) themeSummary.textContent = t.label + ' · ۲۴ تم';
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
			if (obj.price !== '') {
				const tail = el.selectionStart == null ? 0 : el.value.slice(el.selectionStart).replace(/[^0-9۰-۹٠-٩]/g,'').length;
				el.value = faPrice(obj.price);
				let pos = el.value.length, remaining = tail;
				while (pos>0 && remaining>0) if (/[0-9۰-۹٠-٩]/.test(el.value[--pos])) remaining--;
				el.setSelectionRange?.(pos,pos);
			}
		}
		if (key === 'slug') {
			const issue = slugIssue(el.value);
			obj.slug = issue ? el.value.trim() : normalizeSlug(el.value);
			renderSlugStatus(issue,el);
		}
		if (key === 'categoryChoice') {
			obj._newCategory = el.value==='__new';
			obj.category = obj._newCategory ? '' : el.value;
			const row = el.closest('[data-index]'), custom = row.querySelector('.sm-custom-category');
			if (custom) { custom.hidden = !obj._newCategory; const input=custom.querySelector('input'); input.value = obj.category; }
		}
		if (key === 'unit' || key === 'customUnit') {
			const row = el.closest('[data-index]');
			if (key === 'unit') {
				obj._customUnit = el.value === '__custom';
				obj.unit = obj._customUnit ? '' : el.value;
				const custom = row.querySelector('.sm-custom-unit');
				if (custom) { custom.hidden = !obj._customUnit; custom.querySelector('input').value = obj.unit; }
			} else { obj.unit = el.value.trim(); obj._customUnit = true; }
			if (previousUnit !== obj.unit) {
				if (obj.recipe) { obj.recipe = ''; row.querySelector('.sm-advice')?.remove(); }
				const note = row.querySelector('.sm-unit-note');
				if (note) note.textContent = 'واحد تغییر کرد؛ قیمت و تعداد رو بررسی کن.';
			}
		}
	});
	function renderSlugStatus(issue,field) {
		const warning = root.querySelector('#sm-slug-warning');
		if (warning) warning.textContent=issue;
		const link = root.querySelector('#sm-url');
		if (link) link.textContent=issue?'لینک نامعتبر':url();
		field?.setAttribute?.('aria-invalid',issue?'true':'false');
	}
	// Some mobile keyboards and autofill change the actual field without firing input.
	function syncBusiness() {
		for (const key of ['name','slug','bio','city','terms','theme',...channels.flatMap(([id,key])=>[key,'show'+id])]) {
			const el = root.querySelector(key === 'theme' ? '[data-key="theme"]:checked' : '[data-key="' + key + '"]');
			if (!el) continue;
			if (key === 'slug' && c.revision) continue;
			draft[key] = el.type === 'checkbox' ? el.checked : el.value;
		}
		draft.name = String(draft.name ?? '').trim();
		for (const [,key] of channels) {
			if (key==='other') continue;
			draft[key] = contactValue(key,draft[key]);
			const el = root.querySelector('[data-key="' + key + '"]');
			if (el) el.value = draft[key];
		}
		const others = root.querySelectorAll?.('input[data-other-index]');
		if (others?.length) draft.others = Array.from(others,el=>el.value);
		draft.others = (draft.others||[]).map(v=>String(v).trim()).slice(0,5);
		draft.other = draft.others.find(Boolean)||'';
		draft.channel = 'tel';
		const slug = root.querySelector('[data-key="slug"]');
		const issue = slugIssue(draft.slug);
		if (!c.revision && !issue) draft.slug = normalizeSlug(draft.slug);
		if (slug && !issue) slug.value = draft.slug || '';
		renderSlugStatus(issue,slug);
	}
	function businessError(key, message) {
		say(message,true);
		const field = root.querySelector('[data-key="' + key + '"]');
		if (field) {
			field.focus({preventScroll:true});
			field.scrollIntoView?.({block:'center',behavior:'instant'});
		}
	}
	async function run(fn, message) {
		if (busy) return;
		busy = true;
		root.setAttribute?.('aria-busy','true');
		say(message);
		try { await fn(); }
		catch (err) { say(err instanceof TypeError || err instanceof SyntaxError ? 'ارتباط برقرار نشد. دوباره امتحان کن.' : err.message, true); }
		finally { busy = false; root.removeAttribute?.('aria-busy'); }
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
				if (slugIssue(draft.slug)) return businessError('slug',slugIssue(draft.slug));
				if (!slugPattern.test(draft.slug || '')) return businessError('slug','نام لینک باید ۳ تا ۴۸ کاراکتر باشه، با حرف انگلیسی شروع بشه و فقط حرف انگلیسی، عدد یا خط تیره داشته باشه؛ مثلاً nazanin-cake.');
				if (!c.revision && reservedSlug.test(draft.slug)) return businessError('slug','این نام لینک رزرو شده است. یک نام اختصاصی دیگه انتخاب کن.');
				const selected = channels.filter(([id])=>draft['show'+id]);
				if (!selected.length) return businessError('showInstagram','حداقل یکی از راه‌های سفارش رو فعال کن.');
				for (const [,key,label] of selected) {
					if (key==='other') {
						draft.others=(draft.others||[]).map(v=>String(v).trim()).filter(Boolean).slice(0,5);
						if (!draft.others.length) { draft.others=['']; return businessError('showOther','حداقل یک راه سفارش دیگر رو بنویس.'); }
						draft.other=draft.others[0]; continue;
					}
					const value = contactValue(key,draft[key]);
					if (!value) return businessError(key,'اطلاعات ' + label + ' رو وارد کن.');
					if (key === 'instagram' && !/^(?!.*\.\.)[a-z0-9_](?:[a-z0-9_.]{0,28}[a-z0-9_])?$/i.test(value))
						return businessError(key,'شناسه اینستاگرام رو بررسی کن.');
					if (['telegram','bale'].includes(key) && !/^[a-z0-9_]{3,64}$/i.test(value))
						return businessError(key,'شناسه ' + label + ' رو با حروف انگلیسی، عدد یا زیرخط وارد کن.');
					if (['phone','whatsapp'].includes(key) && !/^\+?[0-9۰-۹٠-٩ -]{10,20}$/.test(value))
						return businessError(key,'شماره ' + label + ' رو بررسی کن.');
				}
				step = 2; break;
			case 'add-other':
			case 'remove-other': {
				if (cmd==='add-other' && draft.others.length<5) draft.others.push('');
				if (cmd==='remove-other' && draft.others.length>1) draft.others.splice(Number(b.dataset.otherIndex),1);
				const list=root.querySelector('[data-other-list]');
				if (list) list.innerHTML=otherFields();
				return;
			}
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
			case 'show-product': ps[i].hidden = false; break;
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
			case 'preview': {
				if (!ps.some(p=>!p.hidden)) return say('حداقل یک محصول برای نمایش اضافه کن.',true);
				const invalid = ps.findIndex(p=>!String(p.name??'').trim() || !String(p.unit??'').trim() || (p.unit !== 'قیمت توافقی' && (!Number.isInteger(p.price) || p.price < 1 || p.price > 99999999999)) || (p.stock != null && (!Number.isInteger(p.stock) || p.stock < 0 || p.stock > 99999)));
				if (invalid >= 0) {
					opened = invalid; render();
					const row = root.querySelector('[data-index="' + invalid + '"]');
					say('نام، قیمت، واحد یا تعداد موجودی محصول «' + (ps[invalid].name || 'جدید') + '» رو بررسی کن.',true);
					row?.scrollIntoView({block:'start',behavior:'instant'});
					return;
				}
				return run(async () => {
				const result = await api(cmd,{ draft, revision:c.revision });
				c.revision = result.revision;
				draft = result.draft; c.unpublished = true; preview = result.html; step = 3; render(true);
			},'در حال ذخیره پیش‌نویس…');
			}
			case 'publish': case 'disable': case 'delete-menu':
				if (cmd === 'disable' && !confirm('لینک عمومی غیرفعال بشه؟ پیش‌نویست باقی می‌مونه.')) return;
				if (cmd === 'delete-menu' && !confirm('کل منوی فروش و محصولات و عکس‌های این منو برای همیشه حذف بشن؟ دستورهای پخت دست‌نخورده می‌مونن.')) return;
				return run(async () => {
					await api(cmd==='delete-menu'?'delete':cmd,cmd==='delete-menu'?{ revision:c.revision,slug:draft.slug,confirm:true }:{ revision:c.revision });
					try {
						sessionStorage.setItem('sm-saved',cmd);
						history.scrollRestoration = 'manual';
						history.replaceState(history.state,'',location.pathname + location.search + '#sales');
					} catch { /* Storage is optional. */ }
					root.scrollIntoView({block:'start',behavior:'instant'});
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
			if (saved) {
				say(saved === 'publish' ? 'منوت منتشر شد.' : saved === 'delete-menu' ? 'منوی فروش حذف شد.' : 'لینک غیرفعال شد.');
				const focusMenu = () => { if (!panel.hidden) root.scrollIntoView({block:'start',behavior:'instant'}); };
				history.scrollRestoration = 'manual';
				focusMenu();
				requestAnimationFrame(()=>requestAnimationFrame(focusMenu));
				window.addEventListener('pageshow',focusMenu,{once:true});
			}
		} catch { /* The editor also works when browser storage is disabled. */ }
	}
	render();
	new MutationObserver(view).observe(panel, { attributes:true, attributeFilter:['hidden'] });
	view();
})();
