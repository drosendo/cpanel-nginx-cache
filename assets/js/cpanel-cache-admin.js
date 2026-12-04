/**
 * cPanel Nginx Cache admin screen behaviour.
 *
 * Progressive enhancement only: every control works without this file.
 */
(function () {
	'use strict';

	function ready(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	ready(function () {
		var root = document.querySelector('.wc-cache-admin');

		if (!root) {
			return;
		}

		enhanceTriggers(root);
		enhanceSecret(root);
		enhanceBusyForms(root);
	});

	/* ------------------------------------------------------------- triggers */

	function enhanceTriggers(root) {
		var inputs = root.querySelectorAll('input[name="cpan_nginx_settings[purge_events][]"]');
		var count = root.querySelector('[data-wc-cache-trigger-count]');

		if (!inputs.length) {
			return;
		}

		function refreshCount() {
			if (!count) {
				return;
			}

			var checked = 0;

			for (var i = 0; i < inputs.length; i++) {
				if (inputs[i].checked) {
					checked++;
				}
			}

			count.textContent = checked + ' of ' + inputs.length + ' selected';
		}

		root.addEventListener('click', function (event) {
			var button = event.target.closest('[data-wc-cache-select]');

			if (!button) {
				return;
			}

			event.preventDefault();

			var mode = button.getAttribute('data-wc-cache-select');

			for (var i = 0; i < inputs.length; i++) {
				inputs[i].checked = mode === 'all';
			}

			refreshCount();
		});

		root.addEventListener('change', function (event) {
			if (event.target.matches('input[name="cpan_nginx_settings[purge_events][]"]')) {
				refreshCount();
			}
		});

		refreshCount();
	}

	/* --------------------------------------------------------------- secret */

	function enhanceSecret(root) {
		var toggle = root.querySelector('[data-wc-cache-secret-toggle]');
		var input = root.querySelector('#cpanel_password');

		if (!toggle || !input) {
			return;
		}

		toggle.addEventListener('click', function (event) {
			event.preventDefault();

			var show = input.getAttribute('type') === 'password';

			input.setAttribute('type', show ? 'text' : 'password');
			toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
			toggle.setAttribute('aria-label', show ? 'Hide secret' : 'Show secret');
			toggle.textContent = show ? 'Hide' : 'Show';
			input.focus();
		});
	}

	/* ----------------------------------------------------------- busy state */

	function setButtonLabel(button, text) {
		var label = button.querySelector('[data-wc-cache-label]');

		if (label) {
			label.textContent = text;

			return;
		}

		if ('BUTTON' === button.tagName) {
			button.textContent = text;
		} else {
			button.value = text;
		}
	}

	function enhanceBusyForms(root) {
		var forms = root.querySelectorAll('[data-wc-cache-busy]');

		for (var i = 0; i < forms.length; i++) {
			forms[i].addEventListener('submit', function (event) {
				var button = event.submitter && event.submitter.form === this
					? event.submitter
					: this.querySelector('button[type="submit"], input[type="submit"]');

				if (!button) {
					return;
				}

				var busyLabel = this.getAttribute('data-wc-cache-busy') || 'Working…';
				var label = button.querySelector('[data-wc-cache-label]');

				this.classList.add('is-busy');

				button.setAttribute('data-wc-cache-original', label ? label.textContent : ('BUTTON' === button.tagName ? button.textContent : button.value));
				setButtonLabel(button, busyLabel);
				button.disabled = true;
			});
		}

		// Never keep a stale busy state when the page is restored from cache.
		window.addEventListener('pageshow', function () {
			var buttons = root.querySelectorAll('[data-wc-cache-original]');

			for (var j = 0; j < buttons.length; j++) {
				var button = buttons[j];

				setButtonLabel(button, button.getAttribute('data-wc-cache-original'));
				button.removeAttribute('data-wc-cache-original');
				button.disabled = false;
			}

			var busyForms = root.querySelectorAll('.is-busy');

			for (var k = 0; k < busyForms.length; k++) {
				busyForms[k].classList.remove('is-busy');
			}
		});
	}
})();
