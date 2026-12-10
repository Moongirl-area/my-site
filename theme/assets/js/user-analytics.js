/* ثبت زمان حضور فعال اعضای سودپز؛ بدون کوکی یا شناسه‌ی شخص ثالث. */
(function () {
	'use strict';
	var cfg = window.SP_UA;
	if (!cfg || !cfg.endpoint || !cfg.nonce) return;
	var lastInput = Date.now();
	var lastBeat = Date.now();
	var total = 0;
	var page = String(cfg.page || 'other').replace(/[^a-zA-Z0-9_\/-]/g, '').slice(0, 191);
	var endpoint = cfg.endpoint;
	function send(path, payload, keepalive) {
		return fetch(endpoint + path, {
			method: 'POST',
			credentials: 'same-origin',
			keepalive: !!keepalive,
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify(payload || {})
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
		if (active && elapsed) {
			total += elapsed;
			send('/heartbeat', { seconds: elapsed, page: page }, force);
		}
	}
	window.setInterval(function () { beat(false); }, 15000);
	document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') beat(true); else { lastBeat = Date.now(); activity(); } });
	window.addEventListener('pagehide', function () { beat(true); });
	window.SP_UA_EVENT = function (eventType, data) {
		data = data || {};
		data.event_type = eventType;
		data.page = page;
		send('/event', data);
	};
})();
