/*
 * ماشین‌حساب سودپز (نسخه‌ی ۲): دستورهای آماده + «دستور خودم».
 * داده‌ها از SP_DATA (inc/prices.php). دستورها، قیمت‌ها و ماده‌های خودِ کاربر فقط برای عضوها و در حساب کاربری (inc/account.php) ذخیره می‌شود.
 */
(function () {
	'use strict';
	var D = window.SP_DATA;
	var app = document.getElementById('sp-calc');
	if (!D || !app) return;

	/* ---------- ابزارها ---------- */
	var $ = function (id) { return document.getElementById(id); };
	var FA = '۰۱۲۳۴۵۶۷۸۹';
	var root = document.documentElement;
	function toEn(s) {
		return String(s == null ? '' : s)
			.replace(/[۰-۹]/g, function (d) { return FA.indexOf(d); })
			.replace(/[٠-٩]/g, function (d) { return '٠١٢٣٤٥٦٧٨٩'.indexOf(d); })
			.replace(/[٫,،/]/g, function (c) { return c === '٫' || c === '/' ? '.' : ''; })
			.replace(/[^0-9.]/g, '');
	}
	function num(v) { var n = parseFloat(toEn(v)); return isFinite(n) ? n : 0; }
	function faNum(n, digits) { return Number(n).toLocaleString('fa-IR', { maximumFractionDigits: digits == null ? 0 : digits }); }
	/* عددهای تومانی موقع تایپ سه‌رقم‌سه‌رقم جدا می‌شوند (۱۰۰٬۰۰۰ به‌جای ۱۰۰۰۰۰) */
	function groupMoney(inp) {
		var sel = inp.selectionStart == null ? -1 : inp.selectionStart;
		var before = sel < 0 ? -1 : toEn(inp.value.slice(0, sel)).replace(/[^0-9]/g, '').length;
		var digits = toEn(inp.value).replace(/[^0-9]/g, '').replace(/^0+(?=\d)/, '');
		var out = digits ? faNum(parseFloat(digits)) : '';
		if (out === inp.value) return;
		inp.value = out;
		if (before < 0) return;
		var seen = 0, pos = out.length;
		if (before === 0) { pos = 0; } else {
			for (var i = 0; i < out.length; i++) {
				if (/[0-9۰-۹]/.test(out[i])) { seen++; if (seen === before) { pos = i + 1; break; } }
			}
		}
		try { inp.setSelectionRange(pos, pos); } catch (e) {}
	}

	function toman(n) { return faNum(Math.round(n)) + ' تومان'; }
	function shortToman(n) {
		n = Math.round(n);
		if (n >= 1e6 && n % 1e4 === 0) return faNum(n / 1e6, 2) + ' میلیون';
		if (n >= 1e4 && n % 1e3 === 0) return faNum(n / 1e3) + ' هزار';
		return faNum(n);
	}
	function priceStep(v) { return v >= 1e6 ? 10000 : v >= 2e5 ? 5000 : v >= 2e4 ? 1000 : 500; }
	function roundTo(n, step) { return Math.round(n / step) * step; }
	function norm(s) { return String(s || '').replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[‌‏\s]+/g, ' ').trim(); }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
	function icon(n) { return D.icons[n] || ''; }
	function uid(p) { return p + Date.now().toString(36) + Math.random().toString(36).slice(2, 6); }
	function clone(o) { return JSON.parse(JSON.stringify(o)); }

	/* ---------- ذخیره: فقط برای عضوها، در حساب کاربری (نه مرورگر) ---------- */
	var KEY = 'sp_calc_v2', PEND = 'sp_calc_pending', ME = D.user || { in: false };
	var store = { recipes: {}, prices: {}, ings: {}, prefs: {}, last: {}, draft: {} };
	function lsGet(k) { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } }
	function lsDel(k) { try { localStorage.removeItem(k); } catch (e) {} }
	function mergeIn(src, keys) { keys.forEach(function (k) { var o = src && src[k]; if (o && typeof o === 'object') for (var id in o) if (!(id in store[k])) store[k][id] = o[id]; }); }
	var confirmedPersonal = clone(ME.store && ME.store.recipe_personal || {});
	var personalRates = Object.assign(Object.create(null), clone(confirmedPersonal));
	var priceEdits = Object.create(null), recipeCopies = Object.create(null);
	var storeVersion = ME.store_version || '', guestResume = null, migrated = false;
	function rememberRate(id, k, line, quiet) {
		if (!personalRates[id]) personalRates[id] = Object.create(null);
		// Copy/migration preserves the numeric snapshot quietly, not a new,
		// possibly expired offer. An explicit selection carries its version.
		var saved = { p: line.p, u: line.u };
		if (!quiet && line.retail_choice) saved.retail_choice = line.retail_choice;
		personalRates[id][k] = saved;
		if (!priceEdits[id]) priceEdits[id] = Object.create(null);
		var edit = { p: saved.p, u: saved.u, quiet: !!quiet };
		if (saved.retail_choice) edit.retail_choice = { id: saved.retail_choice.id, version: saved.retail_choice.version };
		priceEdits[id][k] = edit;
	}
	function carryDraft(r) {
		Object.keys(r.manualDraft || {}).forEach(function (k) { rememberRate(r.id, k, r.manualDraft[k]); });
		delete r.manualDraft;
	}
	function setPersonal(k, p, choice) {
		var line = { p: p, u: ingOf(k).unit };
		if (choice) line.retail_choice = choice;
		if (ME.in && R.id && canEdit()) rememberRate(R.id, k, line);
		else {
			if (!R.manualDraft) R.manualDraft = Object.create(null);
			R.manualDraft[k] = line;
		}
	}

	/* ---------- Versioned save queue and explicit expired-offer recovery ---------- */
	var saving = Promise.resolve(), saveTimer = 0, savePending = false, saveFail = false, saveBusy = false, saveIssue = null;
	function issueEdit() {
		return saveIssue && priceEdits[saveIssue.recipe_id] && priceEdits[saveIssue.recipe_id][saveIssue.ingredient_key];
	}
	function sameOffer(a, b) {
		return !!(a && b && a.retail_choice && b.retail_choice && a.p === b.p && a.u === b.u &&
			a.retail_choice.id === b.retail_choice.id && a.retail_choice.version === b.retail_choice.version);
	}
	function persist() {
		if (!ME.in) return;
		savePending = true;
		// If the user manually resets/edits the particular rejected rate, resume.
		if (saveIssue && saveIssue.code === 'retail_offer_changed' && !sameOffer(issueEdit(), saveIssue.edit)) saveIssue = null;
		renderCta();
		clearTimeout(saveTimer);
		if (!saveIssue) saveTimer = setTimeout(doSave, 700);
	}
	function mergeFailedSave(edits, copies) {
		Object.keys(edits).forEach(function (id) {
			if (store.recipes[id]) priceEdits[id] = Object.assign(Object.create(null), edits[id], priceEdits[id]);
		});
		Object.keys(copies).forEach(function (id) {
			if (store.recipes[id] && !recipeCopies[id]) recipeCopies[id] = copies[id];
		});
	}
	function syncSavedRates(receipt) {
		// Replace the server-owned snapshot; overlay only edits made during the request.
		var local = personalRates, before = R && R.items.map(function (it) { return JSON.stringify([priceOf(it.k), personalLine(it.k)]); });
		confirmedPersonal = clone(receipt.recipe_personal || {});
		personalRates = Object.assign(Object.create(null), clone(confirmedPersonal));
		Object.keys(priceEdits).forEach(function (id) {
			Object.keys(priceEdits[id]).forEach(function (k) {
				if (local[id] && local[id][k]) {
					if (!personalRates[id]) personalRates[id] = Object.create(null);
					personalRates[id][k] = local[id][k];
				}
			});
		});
		ME.store = ME.store || {};
		ME.store.recipe_reference = clone(receipt.recipe_reference || {});
		// An optimistic copied reference for a not-yet-saved duplicate is still needed.
		Object.keys(recipeCopies).forEach(function (id) {
			var source = recipeCopies[id];
			if (ME.store.recipe_reference[source]) ME.store.recipe_reference[id] = clone(ME.store.recipe_reference[source]);
			if (local[id]) personalRates[id] = clone(local[id]);
		});
		if (R && before && R.items.some(function (it, i) { return before[i] !== JSON.stringify([priceOf(it.k), personalLine(it.k)]); })) {
			// Update costs without rebuilding inputs or stealing focus.
			Array.prototype.forEach.call($('sp-ilist').querySelectorAll('.sp-irow'), function (row) {
				var it = R.items[+row.dataset.i];
				if (it) updateRow(row, it, document.activeElement === row.querySelector('.sp-irow__p'));
			});
			calc();
		}
	}
	function doSave() {
		clearTimeout(saveTimer);
		if (!ME.in || saveIssue || !savePending) return saving;
		// One in-flight request. Do not mark the UI saved until its response arrives.
		if (saveBusy) return saving;
		saveBusy = true; savePending = false; renderCta();
		var edits = priceEdits, copies = recipeCopies;
		priceEdits = Object.create(null); recipeCopies = Object.create(null);
		var payload = JSON.stringify({ recipes: store.recipes, prices: store.prices, ings: store.ings, prefs: store.prefs, last: store.last,
			price_edits: edits, recipe_copies: copies, price_mode: 'per_recipe', store_version: storeVersion });
		saving = fetch(ME.rest, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': ME.nonce }, body: payload })
			.then(function (r) {
				return r.json().then(function (data) {
					if (!r.ok) throw { code: data.code || 'save_failed', data: data.data || {}, http: r.status };
					if (!data.ok || typeof data.store_version !== 'string' || !data.recipe_reference || !data.recipe_personal) throw { code: 'save_failed' };
					return data;
				});
			})
			.then(function (data) {
				storeVersion = data.store_version;
				syncSavedRates(data);
				saveFail = false; saveIssue = null;
				if (guestResume && JSON.parse(payload).recipes[guestResume.id]) {
					var cached = lsGet(PEND);
					if (cached && cached.resumeId === guestResume.id) lsDel(PEND);
					guestResume = null;
				}
				if (migrated) { lsDel(KEY); migrated = false; }
				if (!savePending) status('ذخیره شد ✓');
			})
			.catch(function (error) {
				mergeFailedSave(edits, copies);
				saveFail = true; savePending = true;
				var data = error.data || {}, failed = edits[data.recipe_id] && edits[data.recipe_id][data.ingredient_key];
				var current = priceEdits[data.recipe_id] && priceEdits[data.recipe_id][data.ingredient_key];
				if (error.code === 'retail_offer_changed' && sameOffer(failed, current)) {
					saveIssue = { code: error.code, recipe_id: data.recipe_id, ingredient_key: data.ingredient_key, edit: failed };
				} else if (error.http === 409 && error.code !== 'retail_offer_changed') {
					saveIssue = { code: error.code }; // full-store conflict: never force overwrite
				}
				status(saveIssue ? 'ذخیره نشد؛ تغییر قیمت یا دستور رو بررسی کن.' : 'ذخیره نشد؛ دوباره امتحان کن');
			})
			.finally(function () {
				saveBusy = false; renderCta();
				// Only a successful save may automatically flush queued changes.
				if (!saveFail && savePending && !saveIssue) { clearTimeout(saveTimer); saveTimer = setTimeout(doSave, 0); }
			});
		return saving;
	}
	function resolveExpiredChoice(keepAmount) {
		var issue = saveIssue, edit = issueEdit();
		if (!issue || issue.code !== 'retail_offer_changed' || !sameOffer(edit, issue.edit)) return;
		var id = issue.recipe_id, k = issue.ingredient_key;
		if (keepAmount && (!ingOf(k) || ingOf(k).unit !== edit.u)) { status('واحد خرید عوض شده؛ به قیمت ذخیره‌شده برگرد.'); return; }
		if (keepAmount) {
			// Explicit user decision, numeric personal rate only; never claim it is a current brand price.
			rememberRate(id, k, { p: edit.p, u: edit.u }, true);
		} else {
			delete priceEdits[id][k];
			if (personalRates[id]) {
				var saved = confirmedPersonal[id] && confirmedPersonal[id][k];
				if (saved) personalRates[id][k] = clone(saved);
				else delete personalRates[id][k];
			}
		}
		saveIssue = null; saveFail = false; persist();
		if (R && R.id === id) { renderItems(); calc(); }
	}
	/* ---------- End versioned save queue ---------- */
	if (ME.in) {
		var srv = ME.store || {};
		for (var sk in store) if (srv[sk] && typeof srv[sk] === 'object' && !Array.isArray(srv[sk])) store[sk] = srv[sk];
		var old = lsGet(KEY); // دستورهایی که قبل از عضویت در همین مرورگر مانده بود، به حساب منتقل شود
		if (old) { mergeIn(old, ['recipes', 'ings']);
			// Preserve prices from old local recipes only in the recipes that were just migrated.
			Object.keys(old.recipes || {}).forEach(function (id) {
				if (!store.recipes[id] || (srv.recipes && srv.recipes[id])) return;
				(store.recipes[id].items || []).forEach(function (it) {
					var ing = D.ingredients[it.k];
					if (ing && old.prices && old.prices[it.k] > 0) rememberRate(id, it.k, {p: old.prices[it.k], u: ing.unit}, true);
				});
			}); migrated = true; }
	}
	/* مهمان «ذخیره» زد: دستور موقتاً نگه داشته می‌شود تا بعد از عضویت/ورود در حسابش ذخیره شود */
	function needAccount() {
		var h = $('sp-hint'), stored = false;
		try { localStorage.setItem(PEND, JSON.stringify({ r: R, ings: store.ings, prices: store.prices, t: Date.now() })); stored = true; } catch (e) {}
		h.innerHTML = 'برای ذخیره‌ی دستورت <a href="' + esc(ME.register) + '">عضو شو</a> (رایگانه) یا <a href="' + esc(ME.login) + '">وارد شو</a>. ' +
			(stored ? 'دستوری که نوشتی گم نمی‌شه.' : 'مرورگر اجازه ذخیره موقت نداد؛ قبل از خروج، مقدارها رو یادداشت کن.');
		h.classList.add('is-gate');
		return stored;
	}

	/* ---------- پلن: trial / free / pro ---------- */
	var PLAN = ME.in ? (ME.plan || 'trial') : 'guest', todayView = false;
	function isFree() { return PLAN === 'free'; }
	function freeSlotUsed() { return !!(ME.freeId && store.recipes[ME.freeId]); }
	function canEdit() { return !isFree() || !R.id || R.id === ME.freeId; }
	function canCreate() { return !isFree() || !freeSlotUsed(); }
	function useSnap() { return isFree() && R && R.id && !todayView && ME.snap; }
	function proGate(msg) {
		var h = $('sp-hint');
		h.innerHTML = esc(msg) + ' <a href="' + esc(ME.upgrade) + '">پرو رو ببین</a>';
		h.classList.add('is-gate');
	}
	/* دکمه‌ی پایین نتیجه: بسته به پلن، «ثبت دستور» یا دعوت به عضویت/پرو */
	function renderCta() {
		var box = $('r-cta'); if (!box) return;
		var note = $('r-cta-note'), btn = $('r-cta-btn');
		var saved = !!(R && R.id);
		box.hidden = false;
		if (!ME.in) {
			note.textContent = 'دستورت رو ذخیره کن تا گم نشه و هفته‌ی بعد که مواد گرون شد، از اول ننویسیش.';
			btn.textContent = 'عضو شو، رایگانه'; btn.href = ME.register; btn.setAttribute('data-act', 'guest-save');
			return;
		}
		if (saveIssue) {
			btn.href = '#'; ctaStyle(1);
			if (saveIssue.code === 'retail_offer_changed') {
				var failedRecipe = store.recipes[saveIssue.recipe_id], failedIng = ingOf(saveIssue.ingredient_key);
				note.textContent = 'پیشنهاد ' + (failedIng ? failedIng.name : 'ماده') + ' برای «' + (failedRecipe && failedRecipe.name || 'دستور') + '» تغییر کرده. مبلغ قبلی رو به‌عنوان قیمت شخصی نگه می‌داری؟ ';
				var undo = document.createElement('button'); undo.type = 'button'; undo.className = 'sp-linkbtn';
				undo.setAttribute('data-store-recover', 'discard'); undo.textContent = 'برگشت به آخرین قیمت ذخیره‌شده'; note.appendChild(undo);
				btn.textContent = 'نگه‌داشتن مبلغ قبلی و ذخیره'; btn.setAttribute('data-act', 'keep-rate');
			} else {
				note.textContent = 'دستورها در جای دیگری تغییر کرده‌اند یا نسخهٔ صفحه قدیمی است. این تب رو نبند؛ نسخهٔ حساب رو در تب دیگری بررسی کن. تغییرهای این تب هنوز ذخیره نشده.';
				btn.textContent = 'ذخیره متوقف شده'; btn.setAttribute('data-act', 'none'); ctaStyle(0);
			}
			return;
		}
		if (isFree() && (saved ? !canEdit() : !canCreate())) {
			note.textContent = 'توی پلن رایگان یه دستور ذخیره‌شده داری و قیمت‌هاش خودکار به‌روز نمی‌شه. با پرو می‌تونی قیمت‌های پیشنهادی رو روی همهٔ دستورهای قابل‌ویرایش اعمال کنی.';
			btn.textContent = 'پرو رو ببین'; btn.href = ME.upgrade; btn.removeAttribute('data-act');
			return;
		}
		btn.href = '#';
		if (!saved) { // هنوز ذخیره نشده
			note.textContent = 'این دستور هنوز توی حسابت ذخیره نشده.';
			btn.textContent = 'ثبت این دستور توی حسابم'; btn.setAttribute('data-act', 'save'); ctaStyle(1);
			return;
		}
		if (saveFail) {
			note.textContent = 'تغییرهات ذخیره نشد. اینترنتت رو چک کن و دوباره بزن.';
			btn.textContent = 'دوباره ذخیره کن'; btn.setAttribute('data-act', 'flush'); ctaStyle(1);
		} else if (savePending || saveBusy) {
			note.textContent = 'تغییرهای تازه‌ات هنوز ذخیره نشده.';
			btn.textContent = 'ذخیره‌ی تغییرات'; btn.setAttribute('data-act', 'flush'); ctaStyle(1);
		} else {
			note.textContent = 'هر تغییری بدی، خودکار توی حسابت ذخیره می‌شه.';
			btn.textContent = 'تغییرها ذخیره شد ✓'; btn.setAttribute('data-act', 'none'); ctaStyle(0);
		}
	}
	function ctaStyle(on) {
		var b = $('r-cta-btn');
		b.className = 'sp-btn sp-btn--block ' + (on ? 'sp-btn--primary' : 'sp-btn--paper is-done');
	}
	document.addEventListener('click', function (e) {
		var b = e.target.closest('#r-cta-btn[data-act]'); if (!b) return;
		var act = b.getAttribute('data-act');
		e.preventDefault();
		if (act === 'guest-save') {
			if (!norm(R.name)) { $('sp-name').focus(); $('sp-hint').textContent = 'اول یه اسم برای دستورت بنویس.'; return; }
			if (needAccount()) location.assign(ME.register);
		}
		else if (act === 'save') { saveRecipe(); renderCta(); }
		else if (act === 'keep-rate') resolveExpiredChoice(true);
		else if (act === 'flush') { savePending = true; doSave(); renderCta(); }
	});

	document.addEventListener('click', function (e) {
		if (e.target.closest('[data-store-recover="discard"]')) { e.preventDefault(); resolveExpiredChoice(false); }
	});

	function renderPlan() {
		var b = $('sp-plan'); if (!b) return;
		var html = '';
		if (PLAN === 'trial' && ME.daysLeft) {
			html = '<b>پرو رایگانت فعاله:</b> ' + faNum(ME.daysLeft) + ' روز مونده. <a href="' + esc(ME.upgrade) + '">پلن‌ها</a>';
		} else if (isFree() && R.id) {
			if (!canEdit()) html = '<b>این دستور فقط‌خواندنیه.</b> توی پلن رایگان یه دستور رو می‌تونی ویرایش کنی. ';
			html += todayView
				? 'داری با <b>قیمت امروز</b> می‌بینی. <button type="button" class="sp-linkbtn" data-plan="snap">قیمت‌های ذخیره‌شده</button>'
				: 'داری با <b>قیمت‌های ذخیره‌شده</b> می‌بینی. <button type="button" class="sp-linkbtn" data-plan="today">با قیمت امروز ببین</button>';
			html += ' · قیمت مرجع رو از میز کار بررسی کن. <a href="' + esc(ME.upgrade) + '">پرو بگیر</a>';
		}
		b.innerHTML = html; b.hidden = !html;
	}
	document.addEventListener('click', function (e) {
		var t = e.target.closest('[data-plan]'); if (!t) return;
		todayView = t.dataset.plan === 'today'; renderPlan(); renderItems(); calc();
	});

	/* ---------- آشپزخونه ---------- */
	function kitchen() { return root.getAttribute('data-k') === 'food' ? 'food' : 'sweet'; }
	function isFood() { return R ? R.kitchen === 'food' : kitchen() === 'food'; }

	/* ---------- مواد و واحدها ---------- */
	var U = D.units;
	function ingOf(k) {
		if (k.indexOf('c:') === 0) {
			var c = store.ings[k.slice(2)];
			return c ? { name: c.name, unit: c.unit, d: 0, each: 0, p: 0, custom: true } : { name: 'ماده‌ی حذف‌شده', unit: 'کیلو', d: 0, each: 0, p: 0, custom: true };
		}
		return D.ingredients[k];
	}
	function marketPrice(k) { var i = ingOf(k); return i && !i.custom ? i.p || 0 : 0; }
	function savedReference(k) {
		var rates = ME.store && ME.store.recipe_reference;
		return R && R.id && rates && rates[R.id] && rates[R.id][k];
	}
	function refPrice(k) {
		var entry = savedReference(k);
		if (!todayView && entry && ingOf(k)) return entry.u === ingOf(k).unit ? +entry.p : 0;
		if (useSnap() && !ME.priceReview && ME.snap.prices[k] != null) return +ME.snap.prices[k];
		return marketPrice(k);
	}
	function personalLine(k) {
		var line = R && ((R.manualDraft && R.manualDraft[k]) || (R.id && personalRates[R.id] && personalRates[R.id][k]));
		return line && ingOf(k) && line.u === ingOf(k).unit ? line : null;
	}
	function priceOf(k) {
		var line = personalLine(k);
		if (line && line.p != null) return line.p;
		if (k.indexOf('c:') === 0) { var c = store.ings[k.slice(2)]; return c ? (c.p || 0) : 0; }
		return !line && Object.prototype.hasOwnProperty.call(store.prices, k) ? store.prices[k] : refPrice(k);
	}
	function unitsFor(ing) {
		var b = U[ing.unit]; if (!b) return [ing.unit];
		return Object.keys(U).filter(function (u) {
			var d = U[u].d;
			if (d === b.d) return true;
			if ((b.d === 'm' && d === 'v') || (b.d === 'v' && d === 'm')) return ing.d > 0;
			if (b.d === 'n' && d === 'm') return ing.each > 0;
			if (b.d === 'm' && d === 'n') return ing.each > 0;
			return false;
		});
	}
	/* مقدار q در واحد u → مقدار به واحد خرید ماده؛ NaN اگر تبدیل‌پذیر نیست. */
	function toBuy(ing, q, u) {
		var a = U[u], b = U[ing.unit];
		if (!a || !b) return u === ing.unit ? q : NaN;
		if (a.d === b.d) return q * a.f / b.f;
		var g; // به گرم
		if (a.d === 'm') g = q * a.f;
		else if (a.d === 'v') g = ing.d > 0 ? q * a.f * ing.d : NaN;
		else g = ing.each > 0 ? q * ing.each : NaN;
		if (!isFinite(g)) return NaN;
		if (b.d === 'm') return g / b.f;
		if (b.d === 'v') return ing.d > 0 ? g / ing.d / b.f : NaN;
		return ing.each > 0 ? g / ing.each : NaN;
	}
	function niceUnit(ing, q) {
		if (ing.unit === 'کیلو' && q < 1) return { q: Math.round(q * 1000), u: 'گرم' };
		if (ing.unit === 'لیتر' && q < 1) return { q: Math.round(q * 1000), u: 'میلی‌لیتر' };
		return { q: ing.unit === 'عدد' ? Math.ceil(q) : Math.round(q * 100) / 100, u: ing.unit };
	}
	function qtyStr(q, u) { return faNum(q, U[u] && (u === 'گرم' || u === 'میلی‌لیتر') ? 0 : 2); }

	/* ---------- مدل دستورِ در حال ویرایش ---------- */
	var R = null;        // دستور فعلی
	var dirty = false;   // دستور آماده عوض شده و ذخیره نشده

	function prefsFor(k) {
		var p = store.prefs || {};
		return {
			wage: p.wage != null ? p.wage : D.defaults.wage,
			margin: p.margin != null ? p.margin : (D.defaults.margin || 30),
			oven: p['oven_' + k] != null ? p['oven_' + k] : (k === 'food' ? D.defaults.stove : D.defaults.oven),
			pack: p['pack_' + k] != null ? p['pack_' + k] : (k === 'food' ? D.defaults.container : D.defaults.packaging)
		};
	}
	function fromLibrary(key) {
		var L = D.recipes[key], pf = prefsFor(L.kitchen);
		return {
			id: null, from: key, kitchen: L.kitchen, name: L.name, img: L.imgUrl || '',
			yq: L.yield[0], yu: L.yield[1], hours: L.hours, ovenh: L.oven,
			oven: pf.oven, pack: pf.pack, packPer: L.kitchen === 'food' ? 'unit' : 'batch', margin: pf.margin,
			wage: pf.wage, current: '',
			items: Object.keys(L.items).map(function (k) { var n = niceUnit(D.ingredients[k], L.items[k]); return { k: k, q: n.q, u: n.u }; }),
			extras: []
		};
	}
	function blank(k) {
		var pf = prefsFor(k);
		return {
			id: null, from: null, kitchen: k, name: '', img: '',
			yq: k === 'food' ? 10 : 1, yu: k === 'food' ? 'پرس' : 'کیلو', hours: '', ovenh: '',
			oven: pf.oven, pack: pf.pack, packPer: k === 'food' ? 'unit' : 'batch', margin: pf.margin,
			wage: pf.wage, current: '', items: [], extras: []
		};
	}

	/* کدام دستور الان باز است: 'lib:key' | 'my:id' | 'new' */
	function currentRef() { return R.id ? 'my:' + R.id : (R.from ? 'lib:' + R.from : 'new'); }

	function open(ref, k) {
		k = k || kitchen();
		if (ref === 'new') {
			R = store.draft[k] ? clone(store.draft[k]) : blank(k);
			R.id = null; R.from = null; R.kitchen = k;
		} else if (ref.indexOf('my:') === 0 && store.recipes[ref.slice(3)]) {
			R = clone(store.recipes[ref.slice(3)]);
		} else {
			var key = ref.indexOf('lib:') === 0 ? ref.slice(4) : ref;
			if (!D.recipes[key] || D.recipes[key].kitchen !== k) {
				key = Object.keys(D.recipes).filter(function (x) { return D.recipes[x].kitchen === k; })[0];
			}
			R = fromLibrary(key);
		}
		// Legacy saved recipes may omit optional row collections or encode them as objects.
		// Normalize only the active copy; do not rewrite saved recipes until an edit.
		['items', 'extras'].forEach(function (key) {
			if (!Array.isArray(R[key])) { R[key] = R[key] && typeof R[key] === 'object' ? Object.values(R[key]).filter(function (row) { return row && typeof row === 'object'; }) : []; }
		});
		dirty = false; todayView = false;
		store.last[k] = currentRef(); persist();
		renderAll();
	}

	/* ---------- ذخیره‌ی خودکار دستورهای من ---------- */
	function touch() {
		if (R.id && !canEdit()) { proGate('تغییرهای این دستور ذخیره نمی‌شه؛ توی پلن رایگان فقط یه دستور قابل ویرایشه.'); return; }
		if (R.id) {
			R.updated = Date.now();
			store.recipes[R.id] = clone(R);
			persist(); status('در حال ذخیره…');
		} else if (!R.from) {
			store.draft[R.kitchen] = clone(R); persist();
		} else if (!dirty) {
			dirty = true; renderHead();
		}
	}
	var stTimer = 0;
	function status(t) { var s = $('sp-status'); s.textContent = t; clearTimeout(stTimer); stTimer = setTimeout(function () { s.textContent = ''; }, 1800); }

	/* ---------- انتخاب دستور ---------- */
	function myRecipesOf(k) {
		return Object.keys(store.recipes).map(function (id) { return store.recipes[id]; })
			.filter(function (r) { return r.kitchen === k; })
			.sort(function (a, b) { return (b.updated || 0) - (a.updated || 0); });
	}
	function renderPicker() {
		var k = kitchen(), q = norm($('sp-rsearch').value), grid = $('sp-rgrid'), cur = currentRef();
		grid.innerHTML = '';
		function card(ref, name, sub, imgUrl, iconSvg, color, extraCls) {
			if (q && norm(name).indexOf(q) < 0 && ref !== 'new') return;
			var b = el('button', 'sp-rcard' + (extraCls ? ' ' + extraCls : '') + (ref === cur ? ' is-on' : ''));
			b.type = 'button'; b.dataset.ref = ref;
			b.style.setProperty('--c', color || '#E8673C');
			b.setAttribute('aria-pressed', ref === cur ? 'true' : 'false');
			b.innerHTML = (imgUrl ? '<img class="sp-rcard__img" src="' + esc(imgUrl) + '" alt="" loading="lazy" decoding="async">' : '<span class="sp-rcard__ph">' + iconSvg + '</span>') +
				'<span class="sp-rcard__name">' + esc(name) + '</span>' + (sub ? '<span class="sp-rcard__sub">' + sub + '</span>' : '');
			grid.appendChild(b);
		}
		card('new', 'دستور خودم', 'غذا یا کیک دلخواه', '', icon('plus'), '#2E2A6B', 'sp-rcard--new');
		myRecipesOf(k).forEach(function (r) { card('my:' + r.id, r.name || 'بی‌نام', '<i>مال من</i>', r.img || '', icon('user'), '#149C98', 'sp-rcard--mine'); });
		Object.keys(D.recipes).forEach(function (key) {
			var L = D.recipes[key]; if (L.kitchen !== k) return;
			card('lib:' + key, L.name, faNum(L.yield[0]) + ' ' + L.yield[1], L.imgUrl, L.iconSvg, L.color);
		});
		if (q && grid.children.length === 1) grid.appendChild(el('p', 'sp-rgrid__empty', 'دستوری با این اسم نداریم. «دستور خودم» رو بزن و خودت بسازش.'));
	}
	$('sp-rgrid').addEventListener('click', function (e) {
		var b = e.target.closest('.sp-rcard'); if (!b) return;
		open(b.dataset.ref);
		if (window.innerWidth < 900) { var t = document.querySelector('.sp-ed-head'); if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
		if (b.dataset.ref === 'new' && !R.name) setTimeout(function () { var a = document.activeElement; if (!a || a === document.body || a.classList.contains('sp-rcard')) $('sp-name').focus({ preventScroll: true }); }, 350);
	});
	$('sp-rsearch').addEventListener('input', renderPicker);

	/* ---------- سربرگ ویرایشگر ---------- */
	function renderHead() {
		$('sp-name').value = R.name || '';
		var badge = $('sp-badge'), hint = $('sp-hint'), save = $('sp-save');
		hint.classList.remove('is-gate');
		renderPlan(); renderCta();
		$('sp-del').hidden = !R.id;
		if (R.id) {
			badge.textContent = canEdit() ? 'مال من' : 'فقط‌خواندنی'; badge.className = 'sp-ed-badge is-mine';
			save.hidden = true; hint.textContent = canEdit() ? 'تغییرهات خودکار توی حسابت ذخیره می‌شه.' : 'می‌تونی عددها رو عوض کنی و حساب کنی، ولی ذخیره نمی‌شه.';
		} else if (R.from) {
			badge.textContent = 'دستور آماده'; badge.className = 'sp-ed-badge';
			save.hidden = false;
			hint.textContent = dirty ? 'تغییرش دادی. برای اینکه بمونه، «ذخیره در دستورهای من» رو بزن.' : 'مقدارها نمونه‌ان. هر چیزی رو با دستور خودت عوض کن.';
		} else {
			badge.textContent = 'دستور جدید'; badge.className = 'sp-ed-badge is-new';
			save.hidden = false;
			hint.textContent = R.items.length ? 'مواد رو کامل کن و «ذخیره در دستورهای من» رو بزن.' : 'اسم بذار، تعداد پرس یا وزن رو بنویس و مواد رو یکی‌یکی اضافه کن.';
		}
	}
	$('sp-name').addEventListener('input', function () { R.name = this.value; touch(); updateResultHead(); if (R.id) renderPicker(); });

	function saveRecipe() {
		if (!norm(R.name)) { $('sp-name').focus(); $('sp-hint').textContent = 'اول یه اسم برای دستورت بنویس.'; return; }
		if (!ME.in) { needAccount(); return; }
		if (!canCreate()) { proGate('توی پلن رایگان یه دستور ذخیره‌شده داری. برای دستورهای بیشتر، پرو بگیر.'); return; }
		if (!R.from) delete store.draft[R.kitchen];
		var guestId = R.resumeGuestId;
		R.id = guestId || uid('r'); delete R.resumeGuestId; R.from = R.from || null; R.updated = Date.now();
		if (guestId) {
			var cached = lsGet(PEND);
			if (cached && cached.resumeId === guestId) guestResume = {id: guestId};
		}
		carryDraft(R);
		if (isFree()) ME.freeId = R.id;
		store.recipes[R.id] = clone(R); store.last[R.kitchen] = currentRef();
		dirty = false; persist(); renderHead(); renderPicker(); status('در حال ذخیره…');
	}
	$('sp-save').addEventListener('click', saveRecipe);
	$('sp-dup').addEventListener('click', async function () {
		if (!ME.in) { needAccount(); return; }
		if (!canCreate()) { proGate('توی پلن رایگان یه دستور ذخیره‌شده داری. برای کپی و دستورهای بیشتر، پرو بگیر.'); return; }
		var source = R.id, original = R, button = this;
		button.disabled = true;
		try {
			if (source) {
				await saving; await doSave();
				if (saveFail || savePending || saveBusy || saveIssue || R !== original || !store.recipes[source]) {
					status('اول تغییرهای دستور مبدأ رو ذخیره کن.'); return;
				}
			}
			var c = clone(R); delete c.resumeGuestId; c.id = uid('r'); c.name = (R.name || 'دستور') + ' (کپی)'; c.updated = Date.now();
			if (isFree()) ME.freeId = c.id;
			if (source) {
				recipeCopies[c.id] = source;
				var refs = ME.store && ME.store.recipe_reference;
				if (refs && refs[source]) refs[c.id] = clone(refs[source]);
			}
			// The server copies its own receipt, even if it is now historical.
			if (source && personalRates[source]) personalRates[c.id] = clone(personalRates[source]);
			carryDraft(c);
			store.recipes[c.id] = c; persist(); open('my:' + c.id); status('کپی در حال ذخیره…');
		} finally { button.disabled = false; }
	});
	var delArmed = 0;
	$('sp-del').addEventListener('click', function () {
		var b = this;
		if (!canEdit()) { proGate('این دستور فقط‌خواندنیه.'); return; }
		if (!delArmed) {
			delArmed = setTimeout(function () { delArmed = 0; b.classList.remove('is-armed'); b.innerHTML = icon('trash'); }, 3000);
			b.classList.add('is-armed'); b.textContent = 'حذف بشه؟';
			return;
		}
		clearTimeout(delArmed); delArmed = 0; b.classList.remove('is-armed'); b.innerHTML = icon('trash');
		delete store.recipes[R.id]; delete priceEdits[R.id]; delete recipeCopies[R.id]; store.last[R.kitchen] = ''; persist();
		open('lib:'); status('حذف شد');
	});

	/* ---------- خروجی، ساعت، دستمزد ---------- */
	function fillSelect(sel, opts, val) {
		sel.innerHTML = '';
		opts.forEach(function (o) { var op = document.createElement('option'); op.value = o[0]; op.textContent = o[1]; if (String(o[0]) === String(val)) op.selected = true; sel.appendChild(op); });
	}
	function renderBasics() {
		$('sp-yq').value = R.yq ? faNum(R.yq, 2) : '';
		var yus = D.yieldUnits.slice(); if (yus.indexOf(R.yu) < 0) yus.push(R.yu);
		fillSelect($('sp-yu'), yus.map(function (u) { return [u, u]; }), R.yu);
		$('sp-hours').value = R.hours !== '' && R.hours != null ? faNum(R.hours, 2) : '';
		$('sp-wage').value = R.wage ? faNum(R.wage) : '';
		$('sp-oven').value = R.oven ? faNum(R.oven) : '';
		$('sp-ovenh').value = R.ovenh !== '' && R.ovenh != null ? faNum(R.ovenh, 2) : '';
		$('sp-pack').value = R.pack ? faNum(R.pack) : '';
		$('sp-margin').value = R.margin != null ? faNum(R.margin, 1) : '';
		$('sp-current').value = R.current ? faNum(R.current) : '';
		renderPackPer();
	}
	function renderPackPer() { fillSelect($('sp-packper'), [['batch', 'برای کل'], ['unit', 'برای هر ' + R.yu]], R.packPer); }

	var lastYq = null;
	$('sp-yq').addEventListener('focus', function () { lastYq = num(this.value) || R.yq; });
	$('sp-yq').addEventListener('input', function () {
		var n = num(this.value); if (!(n > 0)) return;
		var old = R.yq || n, s = n / old;
		R.yq = n;
		if (s !== 1 && isFinite(s)) {
			R.items.forEach(function (it) {
				var q = it.q * s;
				it.q = it.u === 'عدد' ? Math.max(1, Math.round(q)) : (q >= 10 ? Math.round(q) : Math.round(q * 100) / 100);
			});
			if (num(R.hours)) R.hours = Math.round(num(R.hours) * (0.5 + 0.5 * s) * 4) / 4;
			if (num(R.ovenh)) R.ovenh = Math.round(num(R.ovenh) * (0.6 + 0.4 * s) * 4) / 4;
			$('sp-hours').value = R.hours !== '' ? faNum(R.hours, 2) : '';
			$('sp-ovenh').value = R.ovenh !== '' ? faNum(R.ovenh, 2) : '';
			renderItems();
		}
		touch(); calc();
	});
	$('sp-yu').addEventListener('change', function () { R.yu = this.value; renderPackPer(); touch(); calc(); });

	function bindNum(id, field, prefKey, money) {
		$(id).addEventListener('input', function () {
			if (money) groupMoney(this);
			R[field] = this.value.trim() === '' ? '' : num(this.value);
			if (prefKey) { store.prefs[typeof prefKey === 'function' ? prefKey() : prefKey] = num(this.value); persist(); }
			touch(); calc();
		});
	}
	bindNum('sp-hours', 'hours');
	bindNum('sp-wage', 'wage', 'wage', 1);
	bindNum('sp-oven', 'oven', function () { return 'oven_' + R.kitchen; }, 1);
	bindNum('sp-ovenh', 'ovenh');
	bindNum('sp-pack', 'pack', function () { return 'pack_' + R.kitchen; }, 1);
	bindNum('sp-margin', 'margin', 'margin');
	$('sp-current').addEventListener('input', function () { groupMoney(this); R.current = num(this.value); touch(); calc(); });
	$('sp-use-suggested').addEventListener('click', function () {
		if (!canEdit() || !R.sum || R.sum.miss || !(R.sum.p > 0) || num(R.current) > 0) return;
		$('sp-current').value = faNum(R.sum.p);
		$('sp-current').dispatchEvent(new Event('input', { bubbles: true }));
		$('sp-current').focus();
	});
	$('sp-packper').addEventListener('change', function () { R.packPer = this.value; touch(); calc(); });
	$('sp-margin-box').addEventListener('click', function (e) {
		var c = e.target.closest('[data-margin]'); if (!c) return;
		R.margin = +c.dataset.margin; store.prefs.margin = R.margin; persist();
		$('sp-margin').value = faNum(R.margin, 1); touch(); calc();
	});

	/* ---------- ردیف‌های مواد ---------- */
	/* Prices remain stored per purchase unit; only the row uses the consumption unit. */
	function rowPriceFactor(it) { return toBuy(ingOf(it.k), 1, it.u); }
	function rowPriceText(price) { return price > 0 ? faNum(price, 6) : ''; }
	function setRowPrice(row, it, keepValue) {
		var factor = rowPriceFactor(it), input = row.querySelector('.sp-irow__p');
		var label = 'قیمت هر ' + it.u;
		row.querySelector('.sp-irow__pl').textContent = label;
		input.setAttribute('aria-label', label + ' ' + ingOf(it.k).name);
		input.disabled = !(factor > 0 && isFinite(factor));
		if (!keepValue || input.disabled) input.value = input.disabled ? '' : rowPriceText(priceOf(it.k) * factor);
	}
	/* ---------- Explicit approved retail choice ---------- */
	function retailOffers(ing, now) {
		var r = ing && ing.retail;
		if (!r || r.status !== 'current' || typeof r.version !== 'string' || !r.version ||
			!Number.isFinite(r.valid_until) || now > r.valid_until || !Array.isArray(r.options)) return [];
		return r.options.filter(function (o) {
			return o && typeof o.id === 'string' && typeof o.name === 'string' && Number.isFinite(o.p) && o.p > 0;
		});
	}
	function resolveRetailChoice(ing, id, now) {
		var offer = retailOffers(ing, now).find(function (o) { return o.id === id; });
		if (!offer) return null;
		var r = ing.retail;
		return { p: offer.p, u: ing.unit, retail_choice: { id: offer.id, name: offer.name, version: r.version, date: r.date, scope: r.scope, variant: r.variant } };
	}
	function retailDate(date) {
		if (!date || !/^\d{4}-\d{2}-\d{2}$/.test(date)) return '';
		try { return new Intl.DateTimeFormat('fa-IR-u-ca-persian', { year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' }).format(new Date(date + 'T12:00:00Z')); }
		catch (e) { return date; }
	}
	function retailChoiceMarkup(it) {
		var ing = ingOf(it.k), factor = rowPriceFactor(it);
		if (!canEdit() || !ing || ing.custom || !(factor > 0) || !isFinite(factor)) return '';
		var options = retailOffers(ing, Date.now() / 1000);
		if (!options.length) return '';
		var r = ing.retail, meta = [r.variant, r.scope ? 'محدوده: ' + r.scope : '', ing.date].filter(Boolean).join(' · ');
		var local = personalLine(it.k), chosen = local && local.retail_choice;
		var selected = chosen && chosen.version === r.version && options.some(function (o) { return o.id === chosen.id; }) ? chosen.id : '';
		return '<div class="sp-retail-choice"><label class="sp-retail-choice__hint">با انتخاب، قیمت همین دستور تغییر می‌کنه.</label>' +
			'<select class="sp-retail-choice__select" aria-label="انتخاب و استفاده از قیمت پیشنهادی سودپز برای ' + esc(ing.name) + '"><option value="" disabled' + (!selected ? ' selected' : '') + '>قیمت عمومی یا برند…</option>' +
			options.map(function (o) { return '<option value="' + esc(o.id) + '"' + (selected === o.id ? ' selected' : '') + '>' + esc(o.name + ' · ' + rowPriceText(o.p * factor) + ' تومان / ' + it.u) + '</option>'; }).join('') +
			'</select>' + (meta ? '<small class="sp-retail-choice__scope">' + esc(meta) + '</small>' : '') + '</div>';
	}
	/* ---------- End explicit approved retail choice ---------- */
	function srcNote(it) {
		var ing = ingOf(it.k), ref = refPrice(it.k), mine = priceOf(it.k);
		var pinned = savedReference(it.k), market = marketPrice(it.k);
		var local = personalLine(it.k);
		var manual = local ? local.p != null : Object.prototype.hasOwnProperty.call(store.prices, it.k);
		if (local && local.p != null && local.retail_choice) {
			var chosen = local.retail_choice;
			var date = retailDate(chosen.date);
			return '<span class="sp-src">' + icon('tag') + ' قیمت انتخاب‌شده: ' + esc(chosen.name) +
				(date ? ' · ' + esc(date) : '') + (chosen.scope ? ' · محدوده: ' + esc(chosen.scope) : '') +
				' <button type="button" class="sp-src__reset" data-reset="' + esc(it.k) + '">برگرد به قیمت مرجع این دستور</button></span>';
		}
		if (local && local.p != null) {
			return '<span class="sp-src is-mine">' + icon('user') + ' قیمت خودت برای همین دستور' +
				(ME.in && R.id ? ' · <a href="' + esc(ME.priceReview) + '">تغییر قیمت مواد</a>' : '') +
				(!ing.custom ? ' <button type="button" class="sp-src__reset" data-reset="' + esc(it.k) + '">برگرد به قیمت مرجع</button>' : '') + '</span>';
		}
		if (ing.custom) return mine ? '<span class="sp-src is-mine">' + icon('user') + ' ماده‌ی خودت</span>' : '<span class="sp-src is-warn">قیمت خریدت رو بنویس</span>';
		if (!todayView && pinned && Math.abs(ref - market) > 0.000001 && !manual) {
			var kept = ref ? 'قیمت ذخیره‌شده: ' + rowPriceText(ref * rowPriceFactor(it)) + ' تومان هر ' + esc(it.u) : 'قیمت ذخیره‌شده نداره';
			return '<span class="sp-src">' + icon('tag') + ' ' + kept + (market > 0 ? ' · <a href="' + esc(ME.priceReview) + '">بررسی تغییر قیمت مواد</a>' : '') + '</span>';
		}
		if (!ref) return mine ? '<span class="sp-src is-mine">' + icon('user') + ' قیمت خودت</span>' : '<span class="sp-src is-warn">' + icon('info') + ' قیمت مرجع نداریم؛ قیمت خریدت رو بنویس</span>';
		var cur = ing.retail && ing.retail.status === 'current' && retailOffers(ing, Date.now() / 1000).length > 0;
		var refTxt = (cur ? 'پیشنهاد سودپز: ' : 'قیمت مرجع قبلی سودپز: ') + rowPriceText(ref * rowPriceFactor(it)) + ' تومان هر ' + esc(it.u);
		var srcTxt = (ing.date ? ' · ' + esc(ing.date) : '') + (ing.retail && ing.retail.scope ? ' · محدوده: ' + esc(ing.retail.scope) : '') + (!cur ? ' · نیاز به بررسی روز' : '');
		if (Math.abs(mine - ref) > 0.5) return '<span class="sp-src is-mine">' + icon('user') + ' قیمت خودت · ' + refTxt + ' <button type="button" class="sp-src__reset" data-reset="' + esc(it.k) + '">برگرد به قیمت مرجع این دستور</button></span>';
		return '<span class="sp-src">' + icon('tag') + ' ' + refTxt + srcTxt + '</span>';
	}
	function rowCost(it) {
		var ing = ingOf(it.k), b = toBuy(ing, num(it.q), it.u), p = priceOf(it.k);
		return { ok: isFinite(b) && p > 0, v: isFinite(b) ? b * p : 0, conv: isFinite(b) };
	}
	function renderItems() {
		var list = $('sp-ilist'); list.innerHTML = '';
		if (!R.items.length) {
			list.appendChild(el('p', 'sp-ilist__empty', icon('list') + ' هنوز ماده‌ای نداری. از کادر پایین اولین ماده رو اضافه کن.'));
			return;
		}
		R.items.forEach(function (it, i) {
			var ing = ingOf(it.k), row = el('div', 'sp-irow' + (ing.custom ? ' is-custom' : '')); row.dataset.i = i;
			var units = ing.custom ? Object.keys(U).filter(function (u) { return U[u].d === (U[ing.unit] || {}).d; }) : unitsFor(ing);
			if (units.indexOf(it.u) < 0) units.unshift(it.u);
			row.innerHTML =
				'<div class="sp-irow__name">' + (ing.custom ? '<input class="sp-irow__nm" type="text" value="' + esc(ing.name) + '" aria-label="اسم ماده">' : '<b>' + esc(ing.name) + '</b>') + '</div>' +
				'<div class="sp-irow__qty"><label>مقدار</label><div class="sp-qty"><input class="sp-irow__q" type="text" inputmode="decimal" value="' + (it.q !== '' ? qtyStr(it.q, it.u) : '') + '" aria-label="مقدار ' + esc(ing.name) + '"><select class="sp-irow__u" aria-label="واحد مقدار"></select></div></div>' +
				'<div class="sp-irow__price"><label class="sp-irow__pl"></label><div class="sp-qty sp-qty--solo"><input class="sp-irow__p" type="text" inputmode="decimal" placeholder="تومان"></div>' + (ing.custom ? '<label class="sp-irow__buy">واحد خرید<select class="sp-irow__bu" aria-label="واحد خرید"></select></label>' : '') + '</div>' +
				'<div class="sp-irow__cost"><label>هزینه</label><b>—</b></div>' +
				'<button type="button" class="sp-iconbtn sp-irow__del" aria-label="حذف ' + esc(ing.name) + '">' + icon('x') + '</button>' +
				'<div class="sp-irow__src">' + srcNote(it) + retailChoiceMarkup(it) + '</div>';
			fillSelect(row.querySelector('.sp-irow__u'), units.map(function (u) { return [u, u]; }), it.u);
			if (ing.custom) fillSelect(row.querySelector('.sp-irow__bu'), ['کیلو', 'گرم', 'لیتر', 'میلی‌لیتر', 'عدد'].map(function (u) { return [u, u]; }), ing.unit);
			list.appendChild(row);
			updateRow(row, it);
		});
	}
	function updateRow(row, it, keepValue) {
		setRowPrice(row, it, keepValue);
		var c = rowCost(it), cell = row.querySelector('.sp-irow__cost b');
		cell.textContent = c.ok ? shortToman(c.v) : '—';
		row.classList.toggle('is-missing', !c.ok);
		row.querySelector('.sp-irow__src').innerHTML = !c.conv ? '<span class="sp-src is-warn">' + icon('info') + ' این واحد برای این ماده قابل تبدیل نیست</span>' : srcNote(it) + retailChoiceMarkup(it);
	}
	function rowCtx(e) { var row = e.target.closest('.sp-irow'); return row ? { row: row, it: R.items[+row.dataset.i] } : null; }
	var ilist = $('sp-ilist');
	ilist.addEventListener('input', function (e) {
		var c = rowCtx(e); if (!c) return; var t = e.target, it = c.it;
		if (t.classList.contains('sp-retail-choice__select')) return; // apply only the committed change event
		if (t.classList.contains('sp-irow__q')) it.q = t.value.trim() === '' ? '' : num(t.value);
		else if (t.classList.contains('sp-irow__p')) {
			var factor = rowPriceFactor(it), v = num(t.value) / factor;
			if (!(factor > 0) || !isFinite(v)) return;
			setPersonal(it.k, t.value.trim() === '' || v <= 0 ? null : v);
			// Other rows may use the same ingredient in a different consumption unit.
			Array.prototype.forEach.call(ilist.querySelectorAll('.sp-irow'), function (r) { var o = R.items[+r.dataset.i]; if (r !== c.row && o.k === it.k) updateRow(r, o); });
		} else if (t.classList.contains('sp-irow__nm')) { store.ings[it.k.slice(2)].name = t.value; persist(); }
		updateRow(c.row, it, t.classList.contains('sp-irow__p')); touch(); calc();
	});
	ilist.addEventListener('focusout', function (e) {
		if (!e.target.classList.contains('sp-irow__p')) return;
		var c = rowCtx(e); if (c) setRowPrice(c.row, c.it);
	});
	ilist.addEventListener('change', function (e) {
		var c = rowCtx(e); if (!c) return; var t = e.target;
		if (t.classList.contains('sp-retail-choice__select')) {
			if (!canEdit() || !t.value) return;
			var line = resolveRetailChoice(ingOf(c.it.k), t.value, Date.now() / 1000);
			if (!line) { status('این پیشنهاد معتبر نیست؛ صفحه را تازه کن.'); renderItems(); return; }
			// Choosing a price is explicit consent for this recipe only, not a bulk update.
			setPersonal(c.it.k, line.p, line.retail_choice);
			touch();
			Array.prototype.forEach.call(ilist.querySelectorAll('.sp-irow'), function (row) {
				var it = R.items[+row.dataset.i];
				if (it.k === c.it.k) updateRow(row, it);
			});
			calc(); return;
		}
		if (t.classList.contains('sp-irow__q')) { if (c.it.q !== '' && num(c.it.q) > 0 && window.SP_UA_EVENT) { var qtyIng = ingOf(c.it.k); window.SP_UA_EVENT('ingredient_quantity_set', { object_key: c.it.k, object_name: qtyIng.name, details: { quantity: num(c.it.q), unit: c.it.u, custom: !!qtyIng.custom, kitchen: R.kitchen, recipe_name: R.name } }); } }
		else if (t.classList.contains('sp-irow__u')) { c.it.u = t.value; updateRow(c.row, c.it); }
		else if (t.classList.contains('sp-irow__bu')) {
			var ci = store.ings[c.it.k.slice(2)], nextUnit = t.value;
			if (!ci) return;
			var conversion = toBuy(ingOf(c.it.k), 1, nextUnit), personal = personalLine(c.it.k);
			ci.p = isFinite(conversion) ? (ci.p || 0) * conversion : 0;
			ci.unit = nextUnit;
			if (personal && personal.p != null) setPersonal(c.it.k, isFinite(conversion) ? personal.p * conversion : null);
			persist();
			if ((U[c.it.u] || {}).d !== U[nextUnit].d) c.it.u = nextUnit;
			renderItems();
		}
		touch(); calc();
	});
	ilist.addEventListener('click', function (e) {
		var rs = e.target.closest('.sp-src__reset');
		if (rs) { if (!canEdit()) return; setPersonal(rs.dataset.reset, null); touch(); renderItems(); calc(); return; }
		var d = e.target.closest('.sp-irow__del'); if (!d) return;
		var c = rowCtx(e); R.items.splice(+c.row.dataset.i, 1); renderItems(); touch(); calc(); renderHead();
	});

	/* ---------- افزودن ماده (جست‌وجو) ---------- */
	var addIn = $('sp-iadd'), pop = $('sp-ilist-pop'), opts = [], act = -1;
	var popular = {
		sweet: ['flour', 'sugar', 'egg', 'butter', 'cream', 'milk', 'oil', 'cocoa', 'chocolate', 'bakingpowder', 'vanilla', 'creamcheese'],
		food: ['rice', 'meat', 'chicken', 'mince', 'onion', 'oil', 'tomatopaste', 'potato', 'saffron', 'splitpea', 'herbs', 'spice']
	};
	function searchIngs(q) {
		var nq = norm(q), out = [];
		var all = Object.keys(D.ingredients).map(function (k) { return { k: k, ing: D.ingredients[k] }; })
			.concat(Object.keys(store.ings).map(function (id) { return { k: 'c:' + id, ing: ingOf('c:' + id) }; }));
		if (!nq) {
			var mine = Object.keys(store.ings).slice(-3).map(function (id) { return { k: 'c:' + id, ing: ingOf('c:' + id) }; });
			return mine.concat(popular[R.kitchen].map(function (k) { return { k: k, ing: D.ingredients[k] }; }));
		}
		all.forEach(function (x) {
			var hay = norm(x.ing.name + ' ' + (x.ing.alias || ''));
			var i = hay.indexOf(nq); if (i < 0) return;
			out.push({ k: x.k, ing: x.ing, score: (norm(x.ing.name).indexOf(nq) === 0 ? 0 : 1) + (i > 0 ? 0.5 : 0) });
		});
		out.sort(function (a, b) { return a.score - b.score; });
		return out.slice(0, 8);
	}
	function openPop() {
		var q = addIn.value; opts = searchIngs(q); act = opts.length ? 0 : -1;
		var nq = norm(q);
		if (nq && !opts.some(function (o) { return norm(o.ing.name) === nq; })) opts.push({ k: '__new', name: q.trim() });
		if (act < 0 && opts.length) act = 0;
		pop.innerHTML = '';
		if (!nq) pop.appendChild(el('li', 'sp-combo__label', 'پرکاربردها'));
		opts.forEach(function (o, i) {
			var li = el('li', 'sp-combo__opt' + (i === act ? ' is-act' : '')); li.setAttribute('role', 'option'); li.id = 'sp-opt-' + i; li.dataset.i = i;
			if (o.k === '__new') {
				li.classList.add('is-new');
				li.innerHTML = icon('plus') + '<span>ماده‌ی جدید: «<b>' + esc(o.name) + '</b>»</span><small>با واحد و قیمت خودت</small>';
			} else {
				var p = priceOf(o.k), used = R.items.some(function (it) { return it.k === o.k; });
				li.innerHTML = '<span>' + esc(o.ing.name) + (used ? ' <em>(توی لیست هست)</em>' : '') + '</span><small>' + (o.ing.custom ? 'ماده‌ی خودت' : esc(D.groups[o.ing.group] || '')) + (p ? ' · ' + shortToman(p) + ' هر ' + esc(o.ing.unit) : '') + '</small>';
			}
			pop.appendChild(li);
		});
		pop.hidden = !opts.length; addIn.setAttribute('aria-expanded', opts.length ? 'true' : 'false');
		if (act >= 0) addIn.setAttribute('aria-activedescendant', 'sp-opt-' + act);
	}
	function closePop() { pop.hidden = true; addIn.setAttribute('aria-expanded', 'false'); addIn.removeAttribute('aria-activedescendant'); }
	function choose(i) {
		var o = opts[i]; if (!o) return;
		var k = o.k;
		if (k === '__new') {
			var id = uid('i'); store.ings[id] = { name: o.name, unit: 'کیلو', p: 0 }; persist(); k = 'c:' + id;
		}
		var idx = -1; R.items.forEach(function (it, j) { if (it.k === k) idx = j; });
		if (idx < 0) {
			var ing = ingOf(k);
			var u = ing.unit === 'کیلو' ? 'گرم' : ing.unit === 'لیتر' ? 'میلی‌لیتر' : ing.unit;
			R.items.push({ k: k, q: '', u: u }); idx = R.items.length - 1;
			if (window.SP_UA_EVENT) { var addedIng = ingOf(k); window.SP_UA_EVENT('ingredient_added', { object_key: k, object_name: addedIng.name, details: { custom: !!addedIng.custom, kitchen: R.kitchen, recipe_name: R.name } }); }
			renderItems(); touch(); calc(); renderHead();
		}
		addIn.value = ''; closePop();
		var row = ilist.querySelector('.sp-irow[data-i="' + idx + '"]');
		if (row) { row.classList.add('is-flash'); setTimeout(function () { row.classList.remove('is-flash'); }, 900); var f = row.querySelector(k.indexOf('c:') === 0 && !num(row.querySelector('.sp-irow__q').value) ? '.sp-irow__q' : '.sp-irow__q'); f.focus(); }
	}
	addIn.addEventListener('input', openPop);
	addIn.addEventListener('focus', openPop);
	addIn.addEventListener('keydown', function (e) {
		if (pop.hidden && (e.key === 'ArrowDown' || e.key === 'Enter')) { openPop(); }
		if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
			e.preventDefault(); act = (act + (e.key === 'ArrowDown' ? 1 : -1) + opts.length) % opts.length;
			Array.prototype.forEach.call(pop.querySelectorAll('.sp-combo__opt'), function (li, i) { li.classList.toggle('is-act', i === act); });
			addIn.setAttribute('aria-activedescendant', 'sp-opt-' + act);
		} else if (e.key === 'Enter') { e.preventDefault(); if (act >= 0) choose(act); }
		else if (e.key === 'Escape') closePop();
	});
	pop.addEventListener('mousedown', function (e) { e.preventDefault(); });
	pop.addEventListener('click', function (e) { var li = e.target.closest('.sp-combo__opt'); if (li) choose(+li.dataset.i); });
	addIn.addEventListener('blur', function () { setTimeout(closePop, 120); });

	/* ---------- پیشنهاد ماده به کتابخانه‌ی عمومی ---------- */
	var suggestToggle = $('sp-ing-suggest-toggle');
	var suggestBox = $('sp-ing-suggest');
	var suggestName = $('sp-ing-suggest-name');
	var suggestGroup = $('sp-ing-suggest-group');
	var suggestUnit = $('sp-ing-suggest-unit');
	var suggestSubmit = $('sp-ing-suggest-submit');
	var suggestMessage = $('sp-ing-suggest-message');
	if (suggestToggle && suggestBox) {
		suggestToggle.addEventListener('click', function () {
			if (!ME.in) {
				suggestMessage.textContent = '';
				var hint = $('sp-hint');
				hint.innerHTML = 'برای پیشنهاد ماده باید <a href="' + esc(ME.login) + '">وارد حسابت</a> بشی یا <a href="' + esc(ME.register) + '">عضو سودپز</a> بشی.';
				hint.classList.add('is-gate');
				return;
			}
			suggestBox.hidden = !suggestBox.hidden;
			if (!suggestBox.hidden) suggestName.focus();
		});
		$('sp-ing-suggest-cancel').addEventListener('click', function () {
			suggestBox.hidden = true;
			suggestMessage.textContent = '';
		});
		suggestName.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); suggestSubmit.click(); } });
		suggestSubmit.addEventListener('click', function () {
			var name = suggestName.value.trim();
			if (!name) {
				suggestMessage.textContent = 'اول اسم ماده رو بنویس.';
				suggestName.focus();
				return;
			}
			if (!ME.in || !ME.suggest || !ME.nonce) {
				suggestMessage.textContent = 'برای ارسال پیشنهاد باید وارد حساب کاربری باشی.';
				return;
			}
			suggestSubmit.disabled = true;
			suggestMessage.textContent = 'در حال ارسال پیشنهاد…';
			fetch(ME.suggest, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': ME.nonce },
				body: JSON.stringify({ name: name, group: suggestGroup.value, unit: suggestUnit.value })
			}).then(function (response) {
				return response.json().then(function (data) {
					if (!response.ok) throw new Error(data.message || 'ارسال پیشنهاد انجام نشد.');
					return data;
				});
			}).then(function (data) {
				suggestMessage.textContent = data.message || 'پیشنهادت برای بررسی مدیر فرستاده شد.';
				suggestName.value = '';
			}).catch(function (error) {
				suggestMessage.textContent = error.message || 'مشکلی پیش اومد؛ دوباره تلاش کن.';
			}).finally(function () {
				suggestSubmit.disabled = false;
			});
		});
	}

	/* ---------- هزینه‌های دیگر ---------- */
	function renderExtras() {
		var box = $('sp-extras'); box.innerHTML = '';
		R.extras.forEach(function (x, i) {
			var row = el('div', 'sp-xrow'); row.dataset.i = i;
			row.innerHTML = '<input class="sp-xrow__n" type="text" value="' + esc(x.n) + '" placeholder="مثلاً پیک" aria-label="اسم هزینه">' +
				'<div class="sp-qty"><input class="sp-xrow__a" type="text" inputmode="numeric" value="' + (x.a ? faNum(x.a) : '') + '" placeholder="تومان" aria-label="مبلغ"><select class="sp-xrow__per" aria-label="برای"></select></div>' +
				'<button type="button" class="sp-iconbtn sp-xrow__del" aria-label="حذف این هزینه">' + icon('x') + '</button>';
			fillSelect(row.querySelector('.sp-xrow__per'), [['batch', 'برای کل'], ['unit', 'برای هر ' + R.yu]], x.per);
			box.appendChild(row);
		});
	}
	$('sp-xadd').addEventListener('click', function () { R.extras.push({ n: '', a: '', per: 'batch' }); renderExtras(); touch(); $('sp-extras').lastChild.querySelector('input').focus(); });
	$('sp-extras').addEventListener('input', function (e) {
		var row = e.target.closest('.sp-xrow'); if (!row) return; var x = R.extras[+row.dataset.i];
		if (e.target.classList.contains('sp-xrow__n')) x.n = e.target.value; else if (e.target.classList.contains('sp-xrow__a')) { groupMoney(e.target); x.a = num(e.target.value); }
		touch(); calc();
	});
	$('sp-extras').addEventListener('change', function (e) { var row = e.target.closest('.sp-xrow'); if (row && e.target.classList.contains('sp-xrow__per')) { R.extras[+row.dataset.i].per = e.target.value; touch(); calc(); } });
	$('sp-extras').addEventListener('click', function (e) { var d = e.target.closest('.sp-xrow__del'); if (!d) return; R.extras.splice(+d.closest('.sp-xrow').dataset.i, 1); renderExtras(); touch(); calc(); });

	/* ---------- محاسبه و نتیجه ---------- */
	var resultVisible = false;
	function updateResultHead() {
		var n = R.yq || 1;
		$('r-name').textContent = (R.name || (R.from ? '' : 'دستور خودم')) + '، ' + faNum(n, 2) + ' ' + R.yu;
		[['r-plate', 'r-img'], ['sp-hero-plate', 'sp-hero-img']].forEach(function (p) { $(p[0]).hidden = !R.img; if (R.img) $(p[1]).src = R.img; });
	}
	function calc() {
		var n = num(R.yq) || 1, per = function (v, p) { return num(v) * (p === 'unit' ? n : 1); };
		var mat = 0, missing = 0;
		R.items.forEach(function (it) { if (it.q === '' || !num(it.q)) return; var c = rowCost(it); if (!c.ok) missing++; mat += c.v; });
		var wage = num(R.wage) * num(R.hours);
		var oven = num(R.oven) * num(R.ovenh);
		var other = oven + per(R.pack, R.packPer) + R.extras.reduce(function (s, x) { return s + per(x.a, x.per); }, 0);
		var margin = Math.min(num(R.margin), 90);
		var cost = mat + wage + other, unitCost = cost / n;
		var raw = unitCost / (1 - margin / 100), price = cost > 0 ? roundTo(raw, priceStep(raw)) : 0;
		var uu = R.yu, one = n === 1;

		updateResultHead();
		$('r-mat').textContent = mat ? toman(mat) : '—';
		$('r-wage').textContent = wage ? toman(wage) : '—';
		$('r-other').textContent = other ? toman(other) : '—';
		$('r-cost').textContent = cost ? toman(cost) : '—';
		$('r-cu-row').hidden = one;
		$('r-cu-label').textContent = 'تمام‌شده‌ی هر ' + uu;
		$('r-cost-unit').textContent = cost ? toman(unitCost) : '—';
		$('r-price-label').textContent = 'قیمت پیشنهادی ' + (one && uu === 'کیلو' ? '(کیلویی)' : 'هر ' + uu);
		$('r-price').textContent = price ? toman(price) : '—';
		$('r-perkg').textContent = price && !one ? 'کل ' + faNum(n, 2) + ' ' + uu + ': ' + toman(price * n) : '';
		$('r-current-label').textContent = 'قیمت فروش خودت برای هر ' + uu + ' (تومان)';
		$('r-current-help').textContent = 'مبلغی که از مشتری برای هر ' + uu + ' می‌گیری یا قصد داری بگیری؛ نه تعداد فروش. اختیاریه.';
		$('sp-use-suggested').hidden = !(canEdit() && price > 0 && !missing && R.items.some(function (it) { return num(it.q) > 0; }) && !(num(R.current) > 0));
		var mini = $('r-mini'), miniLabel = $('r-mini-label');
		if (mini) {
			if (miniLabel) miniLabel.textContent = R.from && !R.id && !dirty ? 'قیمت نمونه' : 'قیمت پیشنهادی';
			mini.textContent = price ? toman(price) : '—';
			$('sp-minibar').hidden = !price || !!missing || resultVisible;
		}

		var split = $('r-split'), profitAmt = Math.max(price - unitCost, 0);
		var mh = $('sp-margin-hint');
		if (mh) {
			mh.textContent = !margin ? 'بدون سود هدف، فقط هزینه‌هات درمیاد و چیزی برای خودت نمی‌مونه.'
				: price > 0 && !missing ? 'با ' + faNum(margin, 1) + '٪، از هر ' + uu + ' ' + toman(profitAmt) + ' سود برات می‌مونه' + (one ? '.' : '؛ از کل این ' + faNum(n, 2) + ' ' + uu + ' ' + toman(profitAmt * n) + '.')
				: 'عددش رو بنویس تا سودت رو حساب کنم.';
			mh.classList.toggle('is-zero', !margin);
			Array.prototype.forEach.call($('sp-margin-box').querySelectorAll('[data-margin]'), function (c) {
				c.classList.toggle('is-on', +c.dataset.margin === Math.round(margin));
			});
		}
		split.hidden = !(price > 0 && !missing);
		if (!split.hidden) {
			var parts = [mat / n, wage / n, other / n, profitAmt], colors = ['#F2A33A', '#7FC8C4', '#B9A3D6', '#5FD08F'], ids = ['s-mat', 's-wage', 's-other', 's-profit'], acc = 0, stops = [];
			parts.forEach(function (p, i) { var pct = p / price * 100; stops.push(colors[i] + ' ' + acc + '% ' + (acc + pct) + '%'); acc += pct; $(ids[i]).textContent = faNum(Math.round(pct)) + '٪'; });
			$('r-donut').style.background = 'conic-gradient(' + stops.join(',') + ')';
			$('r-donut-c').textContent = faNum(Math.round(profitAmt / price * 100)) + '٪ سود';
		}

		// خلاصه‌ی این دستور برای داشبورد (قیمت، سود، سهم هزینه‌ها)
		R.sum = { p: price, c: unitCost, pr: profitAmt, n: n, u: uu, m: margin, cur: num(R.current), mat: mat / n, wg: wage / n, ot: other / n, miss: missing };
		if (R.id && store.recipes[R.id]) { store.recipes[R.id].sum = R.sum; }

		var qBox = $('r-quote-box'); qBox.hidden = !(price > 0 && !missing);
		if (!qBox.hidden) {
			var nm = R.name || 'سفارش شما';
			$('r-quote').value = 'سلام 🌸\n' + nm + (one && uu === 'کیلو' ? ' کیلویی: ' : '، هر ' + uu + ': ') + toman(price) +
				'\nبرای ثبت سفارش، ' + (R.kitchen === 'food' ? 'تعداد و روز تحویل' : 'تاریخ تحویل') + ' رو بفرستید.';
		}

		var v = $('r-verdict'), current = num(R.current), what = 'هر ' + uu;
		if (!R.items.length) verdict(v, 'info', 'مواد دستورت رو اضافه کن تا حساب کنم.');
		else if (missing) verdict(v, 'info', 'قیمت ' + faNum(missing) + ' تا از مواد رو هنوز ننوشتی. تا ننویسی، حساب کامل نیست.');
		else if (current > 0 && unitCost > 0) {
			var profit = current - unitCost, pct = Math.round(profit / current * 100);
			if (profit < 0) verdict(v, 'bad', '▼ با این قیمت، سر ' + what + ' ' + toman(-profit) + ' ضرر می‌کنی' + (!one ? '. یعنی سر کل این ' + faNum(n) + ' ' + uu + ' ' + toman(-profit * n) + '.' : '.'));
			else if (pct < margin) verdict(v, 'warn', '! سودت از ' + what + ' ' + toman(profit) + 'ه، یعنی ' + faNum(pct) + '٪. از ' + faNum(margin) + '٪ که می‌خواستی کمتره.');
			else verdict(v, 'good', '▲ از ' + what + ' ' + toman(profit) + ' سود می‌بری، یعنی ' + faNum(pct) + '٪. دمت گرم!');
		} else v.hidden = true;
	}
	function verdict(v, kind, text) {
		v.hidden = false; v.className = 'sp-verdict sp-verdict--' + kind; v.textContent = '';
		var span = document.createElement('span'); span.textContent = text; v.appendChild(span);
	}

	function renderAll() { renderPicker(); renderHead(); renderBasics(); renderItems(); renderExtras(); calc(); }

	/* ---------- کپی متن مشتری ---------- */
	var copyBtn = $('r-copy');
	copyBtn.addEventListener('click', function () {
		var ta = $('r-quote'), label = copyBtn.querySelector('span');
		var done = function () { label.textContent = 'کپی شد ✓'; setTimeout(function () { label.textContent = 'کپی برای دایرکت'; }, 2000); };
		if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(ta.value).then(done, function () { ta.select(); document.execCommand('copy'); done(); });
		else { ta.select(); document.execCommand('copy'); done(); }
	});
	if ('IntersectionObserver' in window) new IntersectionObserver(function (en) { resultVisible = en[0].isIntersecting; if (R) calc(); }, { threshold: 0.25 }).observe($('sp-result'));

	// Transfer only the sale fields. Never include a recipe body or cost in a URL.
	var transfer = $('sm-transfer');
	if (transfer) transfer.addEventListener('click', async function () {
		var note = $('sm-transfer-status');
		if (!R.sum || !R.sum.p || R.sum.miss || !norm(R.name)) {
			note.textContent = 'نام محصول و قیمت مواد رو کامل کن.'; return;
		}
		if (R.id && !canEdit()) { note.textContent = 'این دستور در پلن فعلی فقط خواندنیه.'; return; }
		transfer.disabled = true;
		try {
			if (ME.in && R.id) {
				await saving;
				await doSave();
				if (saveFail || saveBusy || savePending || saveIssue) { note.textContent = 'اول ذخیره دستور رو دوباره امتحان کن.'; return; }
			}
			sessionStorage.setItem('sp_menu_transfer', JSON.stringify({
				at: Date.now(), product: R.id ? { recipe: R.id } : { name: R.name, price: num(R.current) || R.sum.p, unit: R.yu === 'کیلو' ? 'کیلوگرم' : R.yu }
			}));
			location.assign(transfer.dataset.url);
		} catch (e) {
			note.textContent = 'ذخیره موقت مرورگر در دسترس نیست. از بخش دستورهای من استفاده کن.';
		} finally { transfer.disabled = false; }
	});

	/* ---------- شروع ---------- */
	document.addEventListener('sp:kitchen', function () { open(store.last[kitchen()] || 'lib:'); });
	var qs = new URLSearchParams(location.search), want = qs.get('dish') || qs.get('cake');
	var pend = ME.in ? lsGet(PEND) : null;
	if (pend && pend.resumeId && store.recipes[pend.resumeId]) {
		// A prior save succeeded but its response was lost. Never create a duplicate.
		lsDel(PEND);
		var already = store.recipes[pend.resumeId];
		root.setAttribute('data-k', already.kitchen === 'food' ? 'food' : 'sweet');
		open('my:' + pend.resumeId, already.kitchen);
	} else if (pend && pend.r && Date.now() - (pend.t || 0) < 7 * 864e5) {
		mergeIn(pend, ['ings']);
		// Old pending guest drafts used a local global price map. Adopt it only on this recipe.
		if (!pend.r.manualDraft) {
			pend.r.manualDraft = Object.create(null);
			(pend.r.items || []).forEach(function (it) {
				var i = ingOf(it.k);
				if (i && pend.prices && pend.prices[it.k] > 0) pend.r.manualDraft[it.k] = { p: pend.prices[it.k], u: i.unit };
			});
		}
		var pr = pend.r; if (!D.recipes[pr.from]) pr.from = null;
		root.setAttribute('data-k', pr.kitchen === 'food' ? 'food' : 'sweet');
		if (!canCreate()) { // رایگان و جای دستور رایگان پر است: فقط باز شود
			pend.resumeId = pend.resumeId || uid('r');
			try { localStorage.setItem(PEND, JSON.stringify(pend)); } catch (e) {}
			pr.id = null; pr.resumeGuestId = pend.resumeId; pr.from = null; store.draft[pr.kitchen] = pr; open('new', pr.kitchen);
			proGate('توی پلن رایگان یه دستور ذخیره‌شده داری. برای ذخیره‌ی این یکی، پرو بگیر.');
		} else {
			pr.id = pend.resumeId || uid('r'); pr.updated = Date.now(); if (isFree()) ME.freeId = pr.id;
			pend.resumeId = pr.id; guestResume = {id: pr.id};
			try { localStorage.setItem(PEND, JSON.stringify(pend)); } catch (e) {}
			carryDraft(pr);
			store.recipes[pr.id] = pr; persist(); open('my:' + pr.id, pr.kitchen); status('دستورت در حال ذخیره توی حسابه…');
		}
	} else if (qs.get('r') && store.recipes[qs.get('r')]) {
		var rr = store.recipes[qs.get('r')];
		root.setAttribute('data-k', rr.kitchen === 'food' ? 'food' : 'sweet');
		open('my:' + qs.get('r'), rr.kitchen);
	} else if (want && D.recipes[want]) { root.setAttribute('data-k', D.recipes[want].kitchen); open('lib:' + want, D.recipes[want].kitchen); }
	else if (qs.get('new')) open('new');
	else open(store.last[kitchen()] || 'lib:');
	if (location.hash === '#sp-sale-price') {
		requestAnimationFrame(function () { $('sp-sale-price').scrollIntoView({ block: 'start' }); });
	}
	if (migrated) persist();
	if (ME.in && qs.get('welcome')) status('خوش اومدی! حالا دستورهات ذخیره می‌شه ✓');
})();
