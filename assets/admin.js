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

	function api(endpoint, payload, method) {
		var reqMethod = method || 'POST';
		var opts = {
			method: reqMethod,
			headers: {
				'X-WP-Nonce': cfg.nonce
			}
		};
		if (reqMethod !== 'GET') {
			opts.headers['Content-Type'] = 'application/json';
			opts.body = JSON.stringify(payload || {});
		}
		return window.fetch(cfg.restUrl + endpoint, opts).then(function (r) {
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

	function applySettingsToForm(s) {
		if (!s) {
			return;
		}
		var email = document.getElementById('eosite-wchw-email');
		var hook = document.getElementById('eosite-wchw-webhook');
		var cd = document.getElementById('eosite-wchw-cooldown');
		var af = document.getElementById('eosite-wchw-alert-fail');
		var lo = document.getElementById('eosite-wchw-log-ok');

		if (email && typeof s.alert_email !== 'undefined') { email.value = String(s.alert_email || ''); }
		if (hook && typeof s.alert_webhook_url !== 'undefined') { hook.value = String(s.alert_webhook_url || ''); }
		if (cd && typeof s.cooldown_minutes !== 'undefined') { cd.value = String(s.cooldown_minutes); }
		if (af && typeof s.alert_on_failure !== 'undefined') { af.checked = !!s.alert_on_failure; }
		if (lo && typeof s.log_successes !== 'undefined') { lo.checked = !!s.log_successes; }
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

	var exportBtn = document.getElementById('eosite-wchw-export-btn');
	if (exportBtn) {
		exportBtn.addEventListener('click', function () {
			var maskEl = document.getElementById('eosite-wchw-mask-export');
			var mask = maskEl ? (maskEl.checked ? '1' : '0') : '1';
			api('export-settings?mask=' + mask, null, 'GET').then(function (data) {
				var blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
				var url = window.URL.createObjectURL(blob);
				var a = document.createElement('a');
				a.href = url;
				a.download = 'hookwatch-settings-' + new Date().toISOString().slice(0, 10) + '.json';
				document.body.appendChild(a);
				a.click();
				document.body.removeChild(a);
				window.URL.revokeObjectURL(url);
				showToast(cfg.i18n.exported);
			}).catch(function () {
				showToast(cfg.i18n.error);
			});
		});
	}

	var importFile = document.getElementById('eosite-wchw-import-file');
	var importArea = document.getElementById('eosite-wchw-import-json');
	if (importFile && importArea) {
		importFile.addEventListener('change', function () {
			var f = importFile.files && importFile.files[0];
			if (!f) {
				return;
			}
			var reader = new FileReader();
			reader.onload = function (ev) {
				importArea.value = String((ev && ev.target && ev.target.result) || '');
			};
			reader.readAsText(f);
		});
	}

	var importBtn = document.getElementById('eosite-wchw-import-btn');
	if (importBtn) {
		importBtn.addEventListener('click', function () {
			var raw = importArea ? importArea.value.trim() : '';
			if (!raw) {
				showToast(cfg.i18n.invalidJson);
				return;
			}
			var parsed;
			try {
				parsed = JSON.parse(raw);
			} catch (e) {
				showToast(cfg.i18n.invalidJson);
				return;
			}
			api('import-settings', parsed, 'POST').then(function (res) {
				if (res && res.settings) {
					applySettingsToForm(res.settings);
				}
				showToast(cfg.i18n.imported);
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
