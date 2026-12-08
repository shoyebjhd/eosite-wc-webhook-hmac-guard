(function () {
	'use strict';
	if (typeof window.eositeWchwData === 'undefined') {
		return;
	}
	var cfg = window.eositeWchwData;
	var toastEl = document.getElementById('eosite-wchw-toast');

	function showToast(msg) {
		if (!toastEl) {
			return;
		}
		toastEl.textContent = msg;
		toastEl.classList.add('is-visible');
		window.clearTimeout(toastEl._t);
		toastEl._t = window.setTimeout(function () {
			toastEl.classList.remove('is-visible');
		}, 2800);
	}

	function api(endpoint, payload) {
		return window.fetch(cfg.restUrl + endpoint, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce
			},
			body: JSON.stringify(payload || {})
		}).then(function (r) {
			if (!r.ok) {
				throw new Error('HTTP ' + r.status);
			}
			return r.json();
		});
	}

	document.querySelectorAll('.eosite-wchw-tab').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var tab = btn.getAttribute('data-tab');
			document.querySelectorAll('.eosite-wchw-tab').forEach(function (b) {
				b.classList.toggle('is-active', b === btn);
				b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
			});
			document.querySelectorAll('.eosite-wchw-tab-pane').forEach(function (p) {
				p.classList.toggle('is-active', p.getAttribute('data-pane') === tab);
			});
		});
	});

	document.querySelectorAll('.eosite-wchw-reenable-btn').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var id = parseInt(btn.getAttribute('data-id'), 10);
			api('reenable', { webhook_id: id }).then(function (res) {
				showToast(String(res.message || cfg.i18n.reactivated));
				if (res.ok) {
					window.setTimeout(function () {
						window.location.reload();
					}, 600);
				}
			}).catch(function () {
				showToast(cfg.i18n.error);
			});
		});
	});

	document.querySelectorAll('.eosite-wchw-replay-btn').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var id = parseInt(btn.getAttribute('data-id'), 10);
			showToast(cfg.i18n.replaying);
			api('replay', { webhook_id: id }).then(function (res) {
				showToast(String(res.message || ''));
			}).catch(function () {
				showToast(cfg.i18n.error);
			});
		});
	});

	function runHmac(dispatch) {
		var p = document.getElementById('eosite-wchw-hmac-payload');
		var s = document.getElementById('eosite-wchw-hmac-secret');
		var c = document.getElementById('eosite-wchw-hmac-candidate');
		var u = document.getElementById('eosite-wchw-hmac-url');
		var out = document.getElementById('eosite-wchw-hmac-output');

		api('hmac', {
			payload: p ? p.value : '{}',
			secret: s ? s.value : '',
			signature: c ? c.value : '',
			dispatch: !!dispatch,
			destination_url: u ? u.value.trim() : ''
		}).then(function (res) {
			var lines = ['X-WC-Webhook-Signature: ' + String(res.signature || '')];
			if (res.verified === true) {
				lines.push('Verification: ' + cfg.i18n.match);
			} else if (res.verified === false) {
				lines.push('Verification: ' + cfg.i18n.mismatch);
			}
			if (res.delivery) {
				lines.push('Dispatch Result: ' + JSON.stringify(res.delivery, null, 2));
			}
			if (out) {
				out.textContent = lines.join('\n\n');
			}
			showToast('HMAC-SHA256 computed.');
		}).catch(function () {
			showToast(cfg.i18n.error);
		});
	}

	var signBtn = document.getElementById('eosite-wchw-hmac-sign-btn');
	if (signBtn) {
		signBtn.addEventListener('click', function () {
			runHmac(false);
		});
	}
	var sendBtn = document.getElementById('eosite-wchw-hmac-send-btn');
	if (sendBtn) {
		sendBtn.addEventListener('click', function () {
			runHmac(true);
		});
	}

	var saveBtn = document.getElementById('eosite-wchw-save-btn');
	if (saveBtn) {
		saveBtn.addEventListener('click', function () {
			var email = document.getElementById('eosite-wchw-email');
			var hook = document.getElementById('eosite-wchw-webhook');
			var cd = document.getElementById('eosite-wchw-cooldown');
			var af = document.getElementById('eosite-wchw-alert-fail');
			var lo = document.getElementById('eosite-wchw-log-ok');

			api('settings', {
				alert_email: email ? email.value.trim() : '',
				alert_webhook_url: hook ? hook.value.trim() : '',
				cooldown_minutes: cd ? parseInt(cd.value, 10) : 15,
				alert_on_failure: af ? !!af.checked : true,
				log_successes: lo ? !!lo.checked : true
			}).then(function () {
				showToast(cfg.i18n.saved);
			}).catch(function () {
				showToast(cfg.i18n.error);
			});
		});
	}

	var testAlertBtn = document.getElementById('eosite-wchw-test-alert-btn');
	if (testAlertBtn) {
		testAlertBtn.addEventListener('click', function () {
			api('test-alert', {}).then(function (res) {
				showToast(String(res.message || ''));
			}).catch(function () {
				showToast(cfg.i18n.error);
			});
		});
	}
})();
