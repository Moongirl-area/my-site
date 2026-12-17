/* صندوق اعلان‌های سودپز: پیش‌نمایش ورود و تاریخچهٔ میز کار. */
(function () {
	'use strict';

	function request(url, nonce, data) {
		return fetch(url, {
			method: data ? 'POST' : 'GET',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
			body: data ? JSON.stringify(data) : undefined
		}).then(function (response) {
			if (!response.ok) throw new Error('notification_request_failed');
			return response.json();
		});
	}
	function fa(value) {
		return String(value).replace(/\d/g, function (digit) { return '۰۱۲۳۴۵۶۷۸۹'[digit]; });
	}
	function element(tag, className, value) {
		var node = document.createElement(tag);
		if (className) node.className = className;
		if (value != null) node.textContent = value;
		return node;
	}

	function initInbox(root) {
		var tab = document.querySelector('[data-tab="notifications"]');
		var badge = document.getElementById('sp-inbox-badge');
		var summary = root.querySelector('[data-inbox-summary]');
		var all = root.querySelector('[data-inbox-all]');
		var retry = root.querySelector('[data-inbox-retry]');
		var list = root.querySelector('.sp-inbox__items');
		var nonce = root.dataset.nonce;
		var seen = null;
		var busy = false;
		var reading = false;

		function render(data) {
			var unread = Number(data.unread) || 0;
			var label = unread ? fa(unread) + ' اعلان نخونده' : 'اعلان نخونده‌ای نداری';
			summary.textContent = label;
			all.hidden = !unread;
			retry.hidden = true;
			if (badge && tab) {
				badge.textContent = unread > 99 ? '+۹۹' : fa(unread);
				badge.hidden = !unread;
				tab.setAttribute('aria-label', unread ? 'اعلان‌ها، ' + label : 'اعلان‌ها');
			}
			var items = Array.isArray(data.items) ? data.items : [];
			var fingerprint = JSON.stringify(items);
			if (fingerprint === seen) return;
			seen = fingerprint;
			list.replaceChildren();
			if (!items.length) {
				list.appendChild(element('p', 'sp-inbox__empty', 'هنوز اعلانی برات نیومده.'));
				return;
			}
			items.forEach(function (item) {
				var article = element('article', 'sp-inbox__item' + (item.read_at ? '' : ' is-unread'));
				var title = element('h3', '', item.title);
				if (!item.read_at) title.appendChild(element('span', 'sp-inbox__new', 'نخونده'));
				var meta = element('div', 'sp-inbox__meta');
				var time = element('time', '', fa(item.created_at || ''));
				time.dir = 'ltr';
				meta.appendChild(time);
				if (!item.read_at) {
					var button = element('button', 'sp-inbox__action', 'خواندم');
					button.type = 'button';
					button.setAttribute('aria-label', 'خواندم: ' + item.title);
					button.addEventListener('click', function () { mark(Number(item.id), button); });
					meta.appendChild(button);
				}
				if (item.url) {
					try {
						var url = new URL(item.url, location.href);
						if (/^https?:$/.test(url.protocol)) {
							var link = element('a', 'sp-inbox__action', 'باز کردن لینک');
							link.href = url.href;
							meta.appendChild(link);
						}
					} catch (error) {}
				}
				article.append(title, element('p', 'sp-inbox__body', item.body), meta);
				list.appendChild(article);
			});
		}

		function load() {
			if (busy || reading) return Promise.resolve();
			busy = true;
			return request(root.dataset.endpoint, nonce).then(render).catch(function () {
				summary.textContent = 'اعلان‌ها به‌روز نشدن.';
				retry.hidden = false;
			}).finally(function () { busy = false; });
		}
		function mark(id, control) {
			if (reading || busy) return;
			reading = true;
			control.disabled = true;
			request(root.dataset.read, nonce, { id: id }).then(function () {
				reading = false;
				return load();
			}).catch(function () {
				summary.textContent = 'وضعیت اعلان ثبت نشد. دوباره امتحان کن.';
			}).finally(function () {
				reading = false;
				control.disabled = false;
				if (!control.isConnected || control.hidden) {
					var next = list.querySelector('button') || tab;
					if (next) next.focus({ preventScroll: true });
				}
			});
		}
		all.addEventListener('click', function () { mark(0, all); });
		retry.addEventListener('click', load);
		if (tab) tab.addEventListener('click', load);
		load();
		window.setInterval(function () { if (!document.hidden) load(); }, 60000);
		window.addEventListener('pageshow', function (event) { if (event.persisted) load(); });
	}

	function initLoginPreview(toast) {
		if (!toast) return;
		var key = 'sp_notice_preview_' + toast.dataset.previewKey;
		var opened = false;
		var live = document.getElementById('sp-inbox-toast-live');
		function persist() {
			return request(toast.dataset.endpoint, toast.dataset.nonce, {}).then(function () {
				try { localStorage.removeItem(key); } catch (error) {}
			}).catch(function () {});
		}
		function openWhenVisible() {
			if (opened || document.hidden) return;
			opened = true;
			document.removeEventListener('visibilitychange', openWhenVisible);
			try {
				if (localStorage.getItem(key) === '1') { persist(); return; }
			} catch (error) {}
			toast.hidden = false;
			if (live) live.textContent = 'اعلان جدید: ' + toast.querySelector('strong').textContent.trim() + '، ' + toast.querySelector('p').textContent.trim();
			try { localStorage.setItem(key, '1'); } catch (error) {}
			persist();
		}
		function close(animate) {
			if (toast.hidden || toast.classList.contains('is-leaving')) return;
			if (!animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
				toast.hidden = true;
				return;
			}
			toast.classList.add('is-leaving');
			window.setTimeout(function () { toast.hidden = true; }, 180);
		}
		document.addEventListener('visibilitychange', openWhenVisible);
		toast.querySelector('.sp-inbox-toast__close').addEventListener('click', function () { close(true); });
		toast.querySelector('a').addEventListener('click', function () { close(false); });
		toast.addEventListener('keydown', function (event) { if (event.key === 'Escape') close(true); });
		openWhenVisible();
	}
	function init() {
		var root = document.getElementById('sp-inbox');
		if (root) initInbox(root);
		initLoginPreview(document.getElementById('sp-inbox-login'));
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init, { once: true });
	} else {
		init();
	}
})();
