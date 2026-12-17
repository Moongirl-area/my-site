/* دکمه‌ی «ذخیره برای بعد» روی مطلب‌های مجله */
(function () {
	var A = window.SP_ACC || {};
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-bm]');
		if (!b) return;
		if (!A.in) { location.href = A.login; return; }
		var on = b.getAttribute('aria-pressed') !== 'true';
		b.setAttribute('aria-pressed', on ? 'true' : 'false');
		b.classList.toggle('is-on', on);
		var t = b.querySelector('.sp-bm__t');
		if (t) t.textContent = on ? 'ذخیره شد' : 'ذخیره برای بعد';
		fetch(A.rest, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': A.nonce },
			body: JSON.stringify({ id: +b.dataset.bm, on: on })
		}).then(function (r) { if (!r.ok) throw 0; }).catch(function () {
			b.setAttribute('aria-pressed', on ? 'false' : 'true');
			b.classList.toggle('is-on', !on);
			if (t) t.textContent = !on ? 'ذخیره شد' : 'ذخیره برای بعد';
		});
		if (b.dataset.row) { // در میز کار: حذف از فهرست
			var card = b.closest('.sp-dcard');
			if (card && !on) { card.style.opacity = .4; }
		}
	});
})();

/* تب‌های میز کار */
(function () {
	var rail = document.querySelector('.sp-rail');
	if (!rail) return;
	var btns = rail.querySelectorAll('[data-tab]');
	var panels = document.querySelectorAll('[data-panel]');
	function show(name, push) {
		if (!Array.prototype.some.call(panels, function (panel) { return panel.dataset.panel === name; })) name = 'home';
		var found = false;
		Array.prototype.forEach.call(panels, function (p) {
			var on = p.dataset.panel === name;
			if (on) found = true;
			p.classList.toggle('is-on', on);
			p.hidden = !on;
		});
		if (!found) return false;
		Array.prototype.forEach.call(btns, function (b) {
			var on = b.dataset.tab === name;
			b.classList.toggle('is-on', on);
			b.setAttribute('aria-selected', on ? 'true' : 'false');
		});
		rail.dataset.currentTab = name;
		try { localStorage.setItem('sp_dash_tab', name); } catch (e) {}
		replay(document.querySelector('[data-panel="' + name + '"]'));
		if (push && history.replaceState) history.replaceState(null, '', '#' + name);
		return true;
	}
	Array.prototype.forEach.call(btns, function (b) {
		b.addEventListener('click', function () { show(b.dataset.tab, true); window.scrollTo({ top: 0, behavior: 'smooth' }); });
	});
	function replay(panel) { // انیمیشن نمودارها با هر بار باز شدن تب دوباره اجرا شود
		if (!panel) return;
		var els = panel.querySelectorAll('.sp-col__t i, .sp-col__v, .sp-ring__s, .sp-dpie__key li, .sp-ring__c');
		Array.prototype.forEach.call(els, function (el) {
			el.style.animation = 'none'; void el.offsetWidth; el.style.animation = '';
		});
	}
	var start = (location.hash || '').replace('#', '');
	if (!start) { try { start = localStorage.getItem('sp_dash_tab') || ''; } catch (e) {} }
	if (start) show(start, false);
	window.addEventListener('hashchange', function () { show((location.hash || '').replace('#', ''), false); });
})();

/* میز کار: کپی شماره کارت، هماهنگی مبلغ با پلن، دکمه‌های رفتن به تب */
(function () {
	document.addEventListener('click', function (e) {
		var c = e.target.closest('[data-copy]');
		if (c) {
			var t = c.dataset.copy;
			var label = c.querySelector('[data-copy-label]');
			var box = c.closest('.sp-cardbox');
			var feedback = box && box.querySelector('[role="status"]');
			var old = c._spCopyDefault || (label ? label.textContent : c.textContent);
			c._spCopyDefault = old;
			function finish(ok) {
				if (feedback) {
					feedback.hidden = false;
					feedback.textContent = ok ? 'شماره کارت کپی شد.' : 'کپی نشد. شماره رو انتخاب کن و دستی کپی کن.';
					feedback.classList.toggle('is-error', !ok);
				}
				if (!ok || !label) return;
				label.textContent = 'کپی شد ✓';
				clearTimeout(c._spCopyReset);
				c._spCopyReset = setTimeout(function () { label.textContent = old; }, 1600);
			}
			function fallback() {
				var input = document.createElement('textarea');
				input.value = t;
				input.setAttribute('readonly', '');
				input.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
				document.body.appendChild(input);
				input.select();
				var copied = false;
				try { copied = document.execCommand('copy'); } catch (err) {}
				input.remove();
				c.focus({ preventScroll: true });
				finish(copied);
			}
			if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
				navigator.clipboard.writeText(t).then(function () { finish(true); }, fallback);
			} else fallback();
			return;
		}
		var jump = e.target.closest('[data-receipt-jump]');
		var receipt = jump && document.getElementById('sp-pay-receipt');
		if (receipt) {
			e.preventDefault();
			receipt.querySelector('h2').focus({ preventScroll: true });
			receipt.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
			return;
		}
		var g = e.target.closest('[data-tab-go]');
		if (g) {
			var b = document.querySelector('.sp-rail [data-tab="' + g.dataset.tabGo + '"]');
			if (b) b.click();
		}
	});
	var amt = document.getElementById('sp-pay-amount');
	if (amt) {
		Array.prototype.forEach.call(document.querySelectorAll('input[name="plan"]'), function (r) {
			r.addEventListener('change', function () {
				if (!r.checked) return;
				var formatted = (+r.dataset.price || 0).toLocaleString('fa-IR');
				amt.value = formatted;
				var total = document.getElementById('sp-pay-plan-total');
				var title = document.getElementById('sp-pay-plan-name');
				if (total) total.textContent = formatted;
				if (title) title.textContent = r.dataset.planName || '';
			});
		});
	}
})();
