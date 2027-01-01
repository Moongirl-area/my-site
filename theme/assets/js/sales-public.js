(() => {
	'use strict';
	const root = document.querySelector('main[data-slug]');
	if (!root || !root.dataset.slug) return;
	const send = event => fetch(root.dataset.api, {
		method: 'POST', credentials: 'omit', keepalive: true,
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({ slug: root.dataset.slug, event })
	}).then(r => r.ok).catch(() => false);
	if (document.visibilityState === 'visible') send('sales_menu_public_viewed');
	else document.addEventListener('visibilitychange', () => {
		if (!document.hidden) send('sales_menu_public_viewed');
	}, { once: true });
	root.querySelectorAll('[data-event]').forEach(link => link.addEventListener('click', () => send(link.dataset.event)));
	const filter = root.querySelector('[data-stock-filter]');
	if (filter) filter.addEventListener('click', () => {
		const active = filter.getAttribute('aria-pressed') !== 'true';
		filter.setAttribute('aria-pressed', String(active));
		filter.textContent = active ? 'نمایش همه محصولات' : 'فقط موجودها';
		root.querySelectorAll('[data-in-stock]').forEach(card => { card.hidden = active && card.dataset.inStock !== '1'; });
		root.querySelectorAll('.sm-list section').forEach(section => { section.hidden = active && !section.querySelector('[data-in-stock="1"]'); });
		root.querySelectorAll('.sm-cats a').forEach(link => {
			const section = document.getElementById(link.hash.slice(1));
			link.hidden = !!section?.hidden;
		});
		root.querySelector('[data-no-stock]').hidden = !active || !!root.querySelector('[data-in-stock="1"]');
	});
	const url = document.querySelector('link[rel=canonical]').href;
	const share = root.querySelector('[data-share]');
	const status = root.querySelector('[role=status]');
	if (navigator.share) {
		share.hidden = false;
		share.onclick = async () => {
			send('sales_menu_share_clicked');
			try { await navigator.share({ url, title: document.title }); }
			catch (e) { if (e.name !== 'AbortError') status.textContent = 'لینک رو کپی کن'; }
		};
	}
	root.querySelector('[data-copy]').onclick = async () => {
		send('sales_menu_link_copied');
		try {
			await navigator.clipboard.writeText(url);
			status.textContent = 'کپی شد';
			setTimeout(() => { status.textContent = ''; }, 2400);
		} catch { window.prompt('کپی لینک منو', url); }
	};
	const report = root.querySelector('[data-report]');
	report.onclick = async () => {
		if (!confirm('این منو برای بررسی محتوای نامناسب گزارش بشه؟')) return;
		report.disabled = true;
		const ok = await send('report');
		report.textContent = ok ? 'گزارش ثبت شد' : 'مشکلی پیش اومد، دوباره تلاش کن';
		report.disabled = ok;
	};
})();
