/* ثبت زمان حضور فعال اعضای سودپز؛ بدون کوکی یا شناسه‌ی شخص ثالث. */
(function () {
	'use strict';
	var cfg = window.SP_UA;
	if (!cfg || !cfg.endpoint || !cfg.nonce) return;

	var lastInput = Date.now();
	var lastBeat = Date.now();
	var page = String(cfg.page || 'other').replace(/[^a-zA-Z0-9_\/-]/g, '').slice(0, 191);
	var endpoint = cfg.endpoint;
	var sessionId = 'ua-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);

	function send(path, payload, keepalive) {
		payload = payload || {};
		payload.session_id = sessionId;
		return fetch(endpoint + path, {
			method: 'POST',
			credentials: 'same-origin',
			keepalive: !!keepalive,
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify(payload)
		}).catch(function () {});
	}

	function activity() { lastInput = Date.now(); }
	['pointerdown', 'keydown', 'scroll', 'touchstart', 'click'].forEach(function (name) {
		document.addEventListener(name, activity, { passive: true });
	});

	send('/event', { event_type: 'page_view', page: page });
	if (page === 'dashboard') send('/event', { event_type: 'dashboard_viewed', page: page });

	function beat(force) {
		var now = Date.now();
		var elapsed = Math.max(0, Math.min(30, Math.round((now - lastBeat) / 1000)));
		lastBeat = now;
		var active = document.visibilityState === 'visible' && (now - lastInput) < 60000;
		// ارسال صفر در زمان بیکاری، مبدأ زمانی سمت سرور را تازه می‌کند تا زمان idle شمرده نشود.
		send('/heartbeat', { seconds: active ? elapsed : 0, page: page }, force);
	}

	window.setInterval(function () { beat(false); }, 15000);
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') {
			beat(true);
		} else {
			lastBeat = Date.now();
			activity();
		}
	});
	window.addEventListener('pagehide', function () { beat(true); });

	window.SP_UA_EVENT = function (eventType, data) {
		data = data || {};
		data.event_type = eventType;
		data.page = page;
		send('/event', data);
	};
})();
