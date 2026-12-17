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
		function normalize(value) {
			return String(value || '').replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[\s\u200c\u200d\-]+/g, '').toLowerCase();
		}
		function update() {
			var query = normalize(input.value), mode = select.value, count = 0;
			cards.forEach(function (card) {
				var visible = normalize(card.dataset.name).includes(query) && (!mode || (mode === 'changed' ? card.dataset.changed === 'yes' : card.dataset.status === mode));
				card.hidden = !visible;
				if (visible) count++;
			});
			empty.hidden = count > 0;
		}
		tools.hidden = false;
		input.addEventListener('input', update);
		select.addEventListener('change', update);
		update();
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
	else init();
})();
