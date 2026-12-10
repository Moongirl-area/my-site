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

	function activity() {
		var now = Date.now();
		// بعد از یک دوره‌ی بیکاری، مبدأ سرور را بدون افزودن زمان تازه می‌کنیم.
		if (document.visibilityState === 'visible' && now - lastInput >= 60000) {
			lastBeat = now;
			send('/heartbeat', { seconds: 0, page: page });
		}
		lastInput = now;
	}
	['pointerdown', 'keydown', 'scroll', 'touchstart', 'click'].forEach(function (name) {
		document.addEventListener(name, activity, { passive: true });
	});

	send('/event', { event_type: 'page_view', page: page });
	if (page === 'dashboard') send('/event', { event_type: 'dashboard_viewed', page: page });

	function beat() {
		if (document.visibilityState !== 'visible') return;
		var now = Date.now();
		var elapsed = Math.max(0, Math.min(30, Math.round((now - lastBeat) / 1000)));
		lastBeat = now;
		if (elapsed && now - lastInput < 60000) {
			send('/heartbeat', { seconds: elapsed, page: page });
		}
	}

	window.setInterval(beat, 15000);
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') {
			lastBeat = Date.now();
		} else {
			lastBeat = Date.now();
			activity();
		}
	});

	window.SP_UA_EVENT = function (eventType, data) {
		data = data || {};
		data.event_type = eventType;
		data.page = page;
		send('/event', data);
	};
})();
