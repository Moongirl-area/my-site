/* صندوق اعلان‌های داخلی سودپز */
(function () {
	'use strict';

	function init() {
		var root = document.getElementById('sp-notify');
		if (!root || root.dataset.spNotifyInit === '1') return;
		root.dataset.spNotifyInit = '1';
	var button = root.querySelector('.sp-notify__bell');
	var panel = root.querySelector('.sp-notify__panel');
	var list = root.querySelector('.sp-notify__items');
	var count = root.querySelector('.sp-notify__count');
	var endpoint = root.dataset.endpoint;
	var nonce = root.dataset.nonce;
	var loaded = false;
	function request(url, method, data) {
		return fetch(url, {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
			body: data ? JSON.stringify(data) : undefined
		}).then(function (r) { if (!r.ok) throw new Error('request_failed'); return r.json(); });
	}
	function setCount(n) {
		n = Number(n) || 0;
		count.textContent = n > 99 ? '۹۹+' : String(n);
		count.hidden = n < 1;
	}
	function escapeHtml(s) {
		return String(s || '').replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function render(data) {
		setCount(data.unread);
		if (!data.items || !data.items.length) {
			list.innerHTML = '<p class="sp-notify__empty">هنوز اعلانی نداری.</p>';
			return;
		}
		list.innerHTML = data.items.map(function (item) {
			var unread = !item.read_at;
			var date = item.created_at || '';
			var link = item.url ? '<a href="' + escapeHtml(item.url) + '">مشاهده</a>' : '';
			return '<article class="sp-notify__item' + (unread ? ' is-unread' : '') + '" data-id="' + Number(item.id) + '">' +
				'<b>' + escapeHtml(item.title) + '</b><p>' + escapeHtml(item.body) + '</p>' + link +
				'<time>' + escapeHtml(date) + '</time></article>';
		}).join('');
	}
	function load() {
		return request(endpoint, 'GET').then(render).then(function () { loaded = true; }).catch(function () {
			list.innerHTML = '<p class="sp-notify__empty">دریافت اعلان‌ها ممکن نشد. دوباره تلاش کن.</p>';
		});
	}
	function open() {
		panel.hidden = false;
		button.setAttribute('aria-expanded', 'true');
		load();
	}
	function close() {
		panel.hidden = true;
		button.setAttribute('aria-expanded', 'false');
	}
	button.addEventListener('click', function () { panel.hidden ? open() : close(); });
	document.addEventListener('click', function (e) {
		if (!root.contains(e.target)) close();
	});
	list.addEventListener('click', function (e) {
		var item = e.target.closest('.sp-notify__item');
		if (!item || !item.classList.contains('is-unread')) return;
		var id = Number(item.dataset.id);
		request(endpoint + '/read', 'POST', { id: id }).then(function () {
			item.classList.remove('is-unread');
			var n = Math.max(0, Number(count.textContent.replace(/[^\d]/g, '')) - 1);
			setCount(n);
		}).catch(function () {});
	});
	root.querySelector('.sp-notify__all').addEventListener('click', function () {
		request(endpoint + '/read', 'POST', { id: 0 }).then(function () {
			Array.prototype.forEach.call(list.querySelectorAll('.sp-notify__item'), function (item) { item.classList.remove('is-unread'); });
			setCount(0);
		}).catch(function () {});
	});
	// شمارنده هنگام ورود و سپس هر ۶۰ ثانیه به‌روز می‌شود.
	load();
	window.setInterval(load, 60000);
	}

	// ممکن است مارک‌آپ اعلان‌ها بعد از فایل اسکریپت در wp_footer چاپ شود.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init, { once: true });
	} else {
		init();
	}
})();