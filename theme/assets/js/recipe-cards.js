(function () {
	'use strict';
	function init() {
		var root = document.querySelector('[data-recipe-library]');
		var tools = root && root.querySelector('[data-recipe-tools]');
		if (!tools) return;
		var input = tools.querySelector('[data-recipe-search]');
		var select = tools.querySelector('[data-recipe-filter]');
		var empty = root.querySelector('[data-recipe-empty]');
		var cards = Array.from(root.querySelectorAll('[data-recipe-card]'));
		var kinds = root.querySelector('[data-recipe-kinds]');
		var kind = '';
		function normalize(value) {
			return String(value || '').replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[\s\u200c\u200d\-]+/g, '').toLowerCase();
		}
		function update() {
			var query = normalize(input.value), mode = select.value, count = 0;
			cards.forEach(function (card) {
				var visible = (!kind || card.dataset.kind === kind) && normalize(card.dataset.name).includes(query) && (!mode || (mode === 'changed' ? card.dataset.changed === 'yes' : card.dataset.status === mode));
				card.hidden = !visible;
				if (visible) count++;
			});
			empty.hidden = count > 0;
		}
		if (kinds) {
			kinds.hidden = false;
			kinds.addEventListener('click', function (event) {
				var button = event.target.closest('[data-recipe-kind]');
				if (!button) return;
				kind = button.dataset.recipeKind;
				kinds.querySelectorAll('[data-recipe-kind]').forEach(function (b) {
					b.setAttribute('aria-pressed', b === button ? 'true' : 'false');
				});
				update();
			});
		}
		cards.forEach(function (card) {
			var button = card.querySelector('[data-recipe-delete]');
			var form = card.querySelector('[data-recipe-confirm]');
			if (!button || !form) return;
			var cancel = form.querySelector('[data-recipe-cancel]');
			function close() {
				form.hidden = true;
				button.setAttribute('aria-expanded', 'false');
				button.focus();
			}
			button.hidden = false;
			button.addEventListener('click', function () {
				if (!form.hidden) { close(); return; }
				form.hidden = false;
				button.setAttribute('aria-expanded', 'true');
				cancel.focus();
			});
			cancel.addEventListener('click', close);
			form.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
			form.addEventListener('submit', function () { form.querySelector('[type="submit"]').disabled = true; });
		});
		tools.hidden = false;
		input.addEventListener('input', update);
		select.addEventListener('change', update);
		update();
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
	else init();
})();
