(function () {
	'use strict';

	var sel = document.getElementById('vefri_return_order_id');
	if (!sel) {
		return;
	}

	function sync() {
		var id = sel.value;
		document.querySelectorAll('.vefri-return-items').forEach(function (box) {
			var match = box.getAttribute('data-order') === id;
			box.style.display = match ? 'block' : 'none';
			box.querySelectorAll('input[type=checkbox]').forEach(function (cb) {
				cb.disabled = !match;
				if (!match) {
					cb.checked = false;
				}
			});
		});
	}

	sel.addEventListener('change', sync);
	sync();
})();
