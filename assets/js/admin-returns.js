(function () {
	'use strict';

	function closest(el, sel) {
		return el && el.closest ? el.closest(sel) : null;
	}

	function closeAll(except) {
		document.querySelectorAll('.vefri-returns-dd.is-open').forEach(function (dd) {
			if (except && dd === except) {
				return;
			}
			dd.classList.remove('is-open');
			var toggle = dd.querySelector('.vefri-returns-dd-toggle');
			var menu = dd.querySelector('.vefri-returns-dd-menu');
			if (toggle) {
				toggle.setAttribute('aria-expanded', 'false');
			}
			if (menu) {
				menu.hidden = true;
			}
			var cell = closest(dd, '.vefri-returns-update');
			if (cell) {
				cell.classList.remove('is-dd-open');
			}
		});
	}

	function openDd(dd) {
		closeAll(dd);
		var toggle = dd.querySelector('.vefri-returns-dd-toggle');
		var menu = dd.querySelector('.vefri-returns-dd-menu');
		if (!toggle || !menu) {
			return;
		}
		dd.classList.add('is-open');
		toggle.setAttribute('aria-expanded', 'true');
		menu.hidden = false;

		var cell = closest(dd, '.vefri-returns-update');
		if (cell) {
			cell.classList.add('is-dd-open');
		}

		// Pin menu below the toggle in viewport space so table overflow can't clip it.
		var rect = toggle.getBoundingClientRect();
		menu.style.position = 'fixed';
		menu.style.top = Math.round(rect.bottom + 4) + 'px';
		menu.style.left = Math.round(rect.left) + 'px';
		menu.style.minWidth = Math.round(Math.max(rect.width, 128)) + 'px';
		menu.style.right = 'auto';
		menu.style.zIndex = '100000';

		var selected = menu.querySelector('.vefri-returns-dd-option.is-selected');
		(selected || menu.querySelector('.vefri-returns-dd-option') || toggle).focus();
	}

	function toggleDd(dd) {
		if (dd.classList.contains('is-open')) {
			closeAll();
		} else {
			openDd(dd);
		}
	}

	function submitStatus(form, value, label) {
		if (!form || form.classList.contains('is-saving')) {
			return;
		}
		var input = form.querySelector('input.vefri-returns-status-value[name="vefri_return_status"]');
		if (!input) {
			return;
		}
		input.value = value;

		var labelEl = form.querySelector('.vefri-returns-dd-label');
		if (labelEl && label) {
			labelEl.textContent = label;
		}

		form.classList.add('is-saving');
		var hint = form.querySelector('.vefri-returns-saving');
		if (hint) {
			hint.hidden = false;
			hint.textContent = hint.getAttribute('data-label') || 'Saving…';
		}

		closeAll();
		form.submit();
	}

	document.addEventListener('click', function (event) {
		var toggle = closest(event.target, '.vefri-returns-dd-toggle');
		if (toggle) {
			event.preventDefault();
			event.stopPropagation();
			var dd = closest(toggle, '.vefri-returns-dd');
			if (dd) {
				toggleDd(dd);
			}
			return;
		}

		var option = closest(event.target, '.vefri-returns-dd-option');
		if (option) {
			event.preventDefault();
			event.stopPropagation();
			var form = closest(option, 'form.vefri-returns-actions-form');
			var value = option.getAttribute('data-value') || '';
			var label = (option.textContent || '').trim();
			if (form && value) {
				submitStatus(form, value, label);
			}
			return;
		}

		if (!closest(event.target, '.vefri-returns-dd')) {
			closeAll();
		}
	});

	document.addEventListener('keydown', function (event) {
		var open = document.querySelector('.vefri-returns-dd.is-open');
		if (!open) {
			var focusedToggle = closest(event.target, '.vefri-returns-dd-toggle');
			if (focusedToggle && (event.key === 'Enter' || event.key === ' ' || event.key === 'ArrowDown')) {
				event.preventDefault();
				openDd(closest(focusedToggle, '.vefri-returns-dd'));
			}
			return;
		}

		var menu = open.querySelector('.vefri-returns-dd-menu');
		var options = menu ? Array.prototype.slice.call(menu.querySelectorAll('.vefri-returns-dd-option')) : [];
		var current = document.activeElement;
		var idx = options.indexOf(current);

		if (event.key === 'Escape') {
			event.preventDefault();
			closeAll();
			var t = open.querySelector('.vefri-returns-dd-toggle');
			if (t) {
				t.focus();
			}
			return;
		}

		if (event.key === 'ArrowDown') {
			event.preventDefault();
			var next = options[Math.min(idx + 1, options.length - 1)] || options[0];
			if (next) {
				next.focus();
			}
			return;
		}

		if (event.key === 'ArrowUp') {
			event.preventDefault();
			var prev = options[Math.max(idx - 1, 0)] || options[options.length - 1];
			if (prev) {
				prev.focus();
			}
			return;
		}

		if (event.key === 'Enter' || event.key === ' ') {
			if (current && current.classList && current.classList.contains('vefri-returns-dd-option')) {
				event.preventDefault();
				var form = closest(current, 'form.vefri-returns-actions-form');
				submitStatus(
					form,
					current.getAttribute('data-value') || '',
					(current.textContent || '').trim()
				);
			}
		}
	});

	window.addEventListener(
		'scroll',
		function () {
			closeAll();
		},
		true
	);

	window.addEventListener('resize', function () {
		closeAll();
	});

	var statusFilter = document.getElementById('vefri_status');
	if (statusFilter && statusFilter.form) {
		statusFilter.addEventListener('change', function () {
			statusFilter.form.submit();
		});
	}
})();
