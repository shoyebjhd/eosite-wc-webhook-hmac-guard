(function () {
	'use strict';
	if (typeof window.eositeWcmData === 'undefined') {
		return;
	}
	var cfg = window.eositeWcmData;
	var i18n = cfg.i18n || {};
	var currentLog = Array.isArray(cfg.log) ? cfg.log : [];
	var toastEl = document.getElementById('eosite-wcm-toast');

	function showToast(msg) {
		if (!toastEl || !msg) {
			return;
		}
		toastEl.textContent = String(msg);
		toastEl.classList.add('is-visible');
		window.clearTimeout(toastEl._t);
		toastEl._t = window.setTimeout(function () {
			toastEl.classList.remove('is-visible');
		}, 3200);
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

	function clearEl(el) {
		while (el && el.firstChild) {
			el.removeChild(el.firstChild);
		}
	}

	function makeCell(text, isCode) {
		var td = document.createElement('td');
		if (isCode) {
			var code = document.createElement('code');
			code.textContent = String(text || '');
			td.appendChild(code);
		} else {
			td.textContent = String(text || '');
		}
		return td;
	}

	function makePill(text, cls) {
		var span = document.createElement('span');
		span.className = 'eosite-wcm-pill ' + cls;
		span.textContent = String(text || '');
		return span;
	}

	// Accessible ARIA tabs with arrow-key support.
	var tabs = Array.prototype.slice.call(document.querySelectorAll('.eosite-wcm-tab'));
	var panes = Array.prototype.slice.call(document.querySelectorAll('.eosite-wcm-tab-pane'));

	function activateTab(btn, focusBtn) {
		var tab = btn.getAttribute('data-tab');
		tabs.forEach(function (b) {
			var active = b === btn;
			b.classList.toggle('is-active', active);
			b.setAttribute('aria-selected', active ? 'true' : 'false');
			b.setAttribute('tabindex', active ? '0' : '-1');
		});
		panes.forEach(function (p) {
			var show = p.getAttribute('data-pane') === tab;
			p.classList.toggle('is-active', show);
			if (show) {
				p.removeAttribute('hidden');
			} else {
				p.setAttribute('hidden', 'hidden');
			}
		});
		if (focusBtn) {
			btn.focus();
		}
	}

	tabs.forEach(function (btn, idx) {
		btn.addEventListener('click', function () {
			activateTab(btn, false);
		});
		btn.addEventListener('keydown', function (ev) {
			var next = -1;
			if (ev.key === 'ArrowRight') { next = (idx + 1) % tabs.length; }
			if (ev.key === 'ArrowLeft') { next = (idx - 1 + tabs.length) % tabs.length; }
			if (ev.key === 'Home') { next = 0; }
			if (ev.key === 'End') { next = tabs.length - 1; }
			if (next >= 0) {
				ev.preventDefault();
				activateTab(tabs[next], true);
			}
		});
	});

	function renderWebhooks(list) {
		var tbody = document.getElementById('eosite-wcm-hooks-body');
		if (!tbody) {
			return;
		}
		clearEl(tbody);
		if (!Array.isArray(list) || list.length === 0) {
			var emptyRow = document.createElement('tr');
			var emptyTd = document.createElement('td');
			emptyTd.colSpan = 6;
			emptyTd.textContent = i18n.noWebhooks || 'No webhooks found.';
			emptyRow.appendChild(emptyTd);
			tbody.appendChild(emptyRow);
			return;
		}
		list.forEach(function (h) {
			var tr = document.createElement('tr');

			var tdCheck = document.createElement('td');
			var cb = document.createElement('input');
			cb.type = 'checkbox';
			cb.className = 'eosite-wcm-hook-check';
			cb.value = String(h.id || 0);
			cb.setAttribute('aria-label', 'Select webhook ' + String(h.id || 0));
			tdCheck.appendChild(cb);
			tr.appendChild(tdCheck);

			var tdName = document.createElement('td');
			var strong = document.createElement('strong');
			strong.textContent = '#' + String(h.id || 0) + ' ' + String(h.name || '');
			tdName.appendChild(strong);
			tr.appendChild(tdName);

			tr.appendChild(makeCell(h.topic || '', true));

			var tdUrl = document.createElement('td');
			var urlCode = document.createElement('code');
			urlCode.className = 'eosite-wcm-url';
			urlCode.textContent = String(h.delivery_url || '');
			tdUrl.appendChild(urlCode);
			tr.appendChild(tdUrl);

			var tdStatus = document.createElement('td');
			var st = String(h.status || 'disabled');
			tdStatus.appendChild(makePill(st.toUpperCase(), st === 'active' ? 'is-good' : 'is-crit'));
			var streak = document.createElement('span');
			streak.className = 'eosite-wcm-muted-inline';
			streak.textContent = String(h.failure_count || 0) + ' wc / ' + String(h.streak || 0) + ' streak';
			tdStatus.appendChild(streak);
			tr.appendChild(tdStatus);

			var tdAct = document.createElement('td');
			tdAct.className = 'eosite-wcm-row-actions';
			var pingBtn = document.createElement('button');
			pingBtn.type = 'button';
			pingBtn.className = 'eosite-wcm-btn-sm eosite-wcm-replay-btn';
			pingBtn.setAttribute('data-id', String(h.id || 0));
			pingBtn.textContent = i18n.testPing || 'Test Ping';
			tdAct.appendChild(pingBtn);

			if (st !== 'active' || (h.failure_count || 0) > 0 || (h.streak || 0) > 0) {
				var reBtn = document.createElement('button');
				reBtn.type = 'button';
				reBtn.className = 'eosite-wcm-btn-sm eosite-wcm-btn-warn eosite-wcm-reenable-btn';
				reBtn.setAttribute('data-id', String(h.id || 0));
				reBtn.textContent = i18n.reenableBtn || 'Re-enable & Reset';
				tdAct.appendChild(reBtn);
			}
			tr.appendChild(tdAct);
			tbody.appendChild(tr);
		});
	}

	function renderTopics(topics) {
		var tbody = document.getElementById('eosite-wcm-topics-body');
		if (!tbody) {
			return;
		}
		clearEl(tbody);
		if (!Array.isArray(topics) || topics.length === 0) {
			var emptyRow = document.createElement('tr');
			var emptyTd = document.createElement('td');
			emptyTd.colSpan = 5;
			emptyTd.textContent = i18n.noLogRows || 'No topic metrics yet.';
			emptyRow.appendChild(emptyTd);
			tbody.appendChild(emptyRow);
			return;
		}
		topics.forEach(function (tp) {
			var tr = document.createElement('tr');
			tr.appendChild(makeCell(tp.topic || 'unknown', true));
			tr.appendChild(makeCell(String(tp.total || 0), false));
			var tdTf = document.createElement('td');
			tdTf.appendChild(makePill(String(tp.transient || 0) + ' T', 'is-warn'));
			var sp = document.createTextNode(' ');
			tdTf.appendChild(sp);
			tdTf.appendChild(makePill(String(tp.fatal || 0) + ' F', 'is-crit'));
			tr.appendChild(tdTf);
			tr.appendChild(makeCell(Number(tp.failure_rate || 0).toFixed(1) + '%', false));
			tr.appendChild(makeCell(String(tp.p95_ms || 0) + ' ms', false));
			tbody.appendChild(tr);
		});
	}

	function renderLog(rows) {
		currentLog = Array.isArray(rows) ? rows : [];
		var tbody = document.getElementById('eosite-wcm-log-body');
		if (!tbody) {
			return;
		}
		clearEl(tbody);
		if (currentLog.length === 0) {
			var emptyRow = document.createElement('tr');
			var emptyTd = document.createElement('td');
			emptyTd.colSpan = 5;
			emptyTd.textContent = i18n.noLogRows || 'No deliveries captured yet.';
			emptyRow.appendChild(emptyTd);
			tbody.appendChild(emptyRow);
			return;
		}
		currentLog.forEach(function (row, idx) {
			var cls = String(row.error_class || (row.ok ? 'ok' : 'transient'));
			var pillCls = cls === 'ok' ? 'is-good' : (cls === 'fatal' ? 'is-crit' : 'is-warn');
			var label = row.ok ? (i18n.delivered || 'DELIVERED') : (cls === 'skipped' ? (i18n.skipped || 'SKIPPED') : String(row.error || i18n.failed || 'FAILED'));

			var tr = document.createElement('tr');
			tr.setAttribute('data-log-class', cls);
			tr.setAttribute('data-log-search', (String(row.topic || '') + ' ' + String(row.name || '') + ' ' + String(row.delivery_url || '') + ' ' + String(row.error || '')).toLowerCase());

			tr.appendChild(makeCell(row.time || '', true));

			var tdWh = document.createElement('td');
			var stId = document.createElement('strong');
			stId.textContent = '#' + String(row.webhook_id || 0) + ' ';
			tdWh.appendChild(stId);
			var cTopic = document.createElement('code');
			cTopic.textContent = String(row.topic || '');
			tdWh.appendChild(cTopic);
			tr.appendChild(tdWh);

			tr.appendChild(makeCell(String(row.http_code || 0) + ' · ' + String(row.duration_ms || 0) + ' ms · #' + String(row.attempt || 1), false));

			var tdOut = document.createElement('td');
			tdOut.appendChild(makePill(label, pillCls));
			tr.appendChild(tdOut);

			var tdIns = document.createElement('td');
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'eosite-wcm-btn-sm eosite-wcm-inspect-btn';
			btn.setAttribute('data-index', String(idx));
			btn.textContent = i18n.details || 'Details';
			tdIns.appendChild(btn);
			tr.appendChild(tdIns);
			tbody.appendChild(tr);
		});
		applyLogFilter();
	}

	function syncState(res) {
		if (!res) {
			return;
		}
		if (res.kpis) {
			var actEl = document.getElementById('eosite-wcm-kpi-active');
			var pausedSub = document.getElementById('eosite-wcm-kpi-paused-sub');
			var retEl = document.getElementById('eosite-wcm-kpi-retries');
			var failEl = document.getElementById('eosite-wcm-kpi-failures');
			if (actEl) {
				clearEl(actEl);
				actEl.appendChild(document.createTextNode(String(res.kpis.active || 0)));
				var sp = document.createElement('span');
				sp.textContent = '/' + String(res.kpis.total || 0);
				actEl.appendChild(sp);
			}
			if (pausedSub) {
				pausedSub.textContent = String(res.kpis.paused || 0) + ' paused / disabled';
			}
			if (retEl) { retEl.textContent = String(res.kpis.pending_retries || 0); }
			if (failEl) { failEl.textContent = String(res.kpis.failures || 0); }
		}
		if (res.analytics) {
			var p95El = document.getElementById('eosite-wcm-kpi-p95');
			if (p95El) {
				clearEl(p95El);
				p95El.appendChild(document.createTextNode(String(res.analytics.p95_latency_ms || 0)));
				var unit = document.createElement('span');
				unit.textContent = 'ms';
				p95El.appendChild(unit);
			}
			renderTopics(res.analytics.topics);
		}
		if (res.webhooks) {
			renderWebhooks(res.webhooks);
		}
		if (res.log) {
			renderLog(res.log);
		}
	}

	// Delegate clicks for dynamically re-rendered webhook & log rows.
	document.addEventListener('click', function (ev) {
		var target = ev.target;
		if (!target || !target.closest) {
			return;
		}
		var reBtn = target.closest('.eosite-wcm-reenable-btn');
		if (reBtn) {
			var rId = parseInt(reBtn.getAttribute('data-id'), 10);
			api('reenable', { webhook_id: rId }).then(function (res) {
				syncState(res);
				showToast(String(res.message || i18n.reactivated || ''));
			}).catch(function () { showToast(i18n.error); });
			return;
		}
		var pingBtn = target.closest('.eosite-wcm-replay-btn');
		if (pingBtn) {
			var pId = parseInt(pingBtn.getAttribute('data-id'), 10);
			showToast(i18n.replaying);
			api('replay', { webhook_id: pId }).then(function (res) {
				syncState(res);
				showToast(String(res.message || ''));
			}).catch(function () { showToast(i18n.error); });
			return;
		}
		var insBtn = target.closest('.eosite-wcm-inspect-btn');
		if (insBtn) {
			var idx = parseInt(insBtn.getAttribute('data-index'), 10);
			var row = currentLog[idx];
			var drawer = document.getElementById('eosite-wcm-detail-drawer');
			var pre = document.getElementById('eosite-wcm-detail-pre');
			var title = document.getElementById('eosite-wcm-detail-title');
			if (row && drawer && pre) {
				if (title) {
					title.textContent = '#' + String(row.webhook_id || 0) + ' ' + String(row.topic || '') + ' — ' + String(row.time || '');
				}
				pre.textContent = JSON.stringify(row, null, 2);
				drawer.removeAttribute('hidden');
			}
			return;
		}
		var resendBtn = target.closest('.eosite-wcm-resend-order-btn');
		if (resendBtn) {
			var whSelect = document.getElementById('eosite-wcm-missed-wh');
			var whId = whSelect ? parseInt(whSelect.value, 10) : 0;
			var orderId = parseInt(resendBtn.getAttribute('data-order-id'), 10);
			if (!whId) {
				showToast(i18n.chooseOrderWh);
				return;
			}
			if (resendBtn.getAttribute('data-armed') !== '1') {
				resendBtn.setAttribute('data-armed', '1');
				resendBtn.textContent = i18n.confirmSend || 'Click again to confirm';
				window.setTimeout(function () {
					if (resendBtn.getAttribute('data-armed') === '1') {
						resendBtn.setAttribute('data-armed', '0');
						resendBtn.textContent = i18n.resendOrder || 'Resend Order';
					}
				}, 4500);
				return;
			}
			resendBtn.setAttribute('data-armed', '0');
			resendBtn.textContent = i18n.resendOrder || 'Resend Order';
			api('replay-order', { webhook_id: whId, order_id: orderId }).then(function (res) {
				syncState(res);
				showToast(String(res.message || ''));
			}).catch(function () { showToast(i18n.error); });
		}
	});

	var closeDrawer = document.getElementById('eosite-wcm-detail-close');
	if (closeDrawer) {
		closeDrawer.addEventListener('click', function () {
			var drawer = document.getElementById('eosite-wcm-detail-drawer');
			if (drawer) { drawer.setAttribute('hidden', 'hidden'); }
		});
	}

	// Bulk checkboxes & actions.
	var checkAll = document.getElementById('eosite-wcm-check-all');
	if (checkAll) {
		checkAll.addEventListener('change', function () {
			document.querySelectorAll('.eosite-wcm-hook-check').forEach(function (cb) {
				cb.checked = !!checkAll.checked;
			});
		});
	}
	function getSelectedIds() {
		var ids = [];
		document.querySelectorAll('.eosite-wcm-hook-check:checked').forEach(function (cb) {
			var id = parseInt(cb.value, 10);
			if (id > 0) { ids.push(id); }
		});
		return ids;
	}
	var bulkPing = document.getElementById('eosite-wcm-bulk-ping-btn');
	if (bulkPing) {
		bulkPing.addEventListener('click', function () {
			var ids = getSelectedIds();
			if (!ids.length) { showToast(i18n.selectHook); return; }
			showToast(i18n.replaying);
			api('bulk', { action: 'replay', ids: ids }).then(function (res) {
				syncState(res);
				showToast(String(res.message || ''));
			}).catch(function () { showToast(i18n.error); });
		});
	}
	var bulkReenable = document.getElementById('eosite-wcm-bulk-reenable-btn');
	if (bulkReenable) {
		bulkReenable.addEventListener('click', function () {
			var ids = getSelectedIds();
			if (!ids.length) { showToast(i18n.selectHook); return; }
			api('bulk', { action: 'reenable', ids: ids }).then(function (res) {
				syncState(res);
				showToast(String(res.message || ''));
			}).catch(function () { showToast(i18n.error); });
		});
	}
	var retryFailedBtn = document.getElementById('eosite-wcm-retry-failed-btn');
	if (retryFailedBtn) {
		retryFailedBtn.addEventListener('click', function () {
			showToast(i18n.replaying);
			api('bulk', { action: 'retry_failed', ids: [] }).then(function (res) {
				syncState(res);
				showToast(String(res.message || ''));
			}).catch(function () { showToast(i18n.error); });
		});
	}

	// Delivery log search/filter & clear.
	var logSearch = document.getElementById('eosite-wcm-log-search');
	var logFilter = document.getElementById('eosite-wcm-log-filter');
	function applyLogFilter() {
		var q = logSearch ? logSearch.value.trim().toLowerCase() : '';
		var f = logFilter ? logFilter.value : 'all';
		document.querySelectorAll('#eosite-wcm-log-body tr[data-log-class]').forEach(function (tr) {
			var cls = tr.getAttribute('data-log-class') || '';
			var hay = tr.getAttribute('data-log-search') || '';
			var matchClass = (f === 'all' || cls === f);
			var matchText = (!q || hay.indexOf(q) !== -1);
			tr.style.display = (matchClass && matchText) ? '' : 'none';
		});
	}
	if (logSearch) { logSearch.addEventListener('input', applyLogFilter); }
	if (logFilter) { logFilter.addEventListener('change', applyLogFilter); }

	var clearLogBtn = document.getElementById('eosite-wcm-clear-log-btn');
	if (clearLogBtn) {
		clearLogBtn.addEventListener('click', function () {
			api('clear-log', {}).then(function (res) {
				syncState(res);
				var drawer = document.getElementById('eosite-wcm-detail-drawer');
				if (drawer) { drawer.setAttribute('hidden', 'hidden'); }
				showToast(i18n.logCleared);
			}).catch(function () { showToast(i18n.error); });
		});
	}

	// Missed Orders scanner.
	var scanBtn = document.getElementById('eosite-wcm-missed-scan-btn');
	var missedWh = document.getElementById('eosite-wcm-missed-wh');
	var missedHours = document.getElementById('eosite-wcm-missed-hours');
	var missedCsvLink = document.getElementById('eosite-wcm-missed-csv-link');
	function updateMissedCsvHref() {
		if (!missedCsvLink || !cfg.exportMissed) { return; }
		var w = missedWh ? encodeURIComponent(missedWh.value || '0') : '0';
		var h = missedHours ? encodeURIComponent(missedHours.value || '72') : '72';
		var sep = cfg.exportMissed.indexOf('?') === -1 ? '?' : '&';
		missedCsvLink.href = cfg.exportMissed + sep + 'webhook_id=' + w + '&hours=' + h;
	}
	if (missedWh) { missedWh.addEventListener('change', updateMissedCsvHref); }
	if (missedHours) { missedHours.addEventListener('change', updateMissedCsvHref); }

	if (scanBtn) {
		scanBtn.addEventListener('click', function () {
			updateMissedCsvHref();
			var w = missedWh ? encodeURIComponent(missedWh.value || '0') : '0';
			var h = missedHours ? encodeURIComponent(missedHours.value || '72') : '72';
			showToast(i18n.loading);
			api('missed-orders?webhook_id=' + w + '&hours=' + h, null, 'GET').then(function (res) {
				var tbody = document.getElementById('eosite-wcm-missed-body');
				if (!tbody) { return; }
				clearEl(tbody);
				var orders = (res && Array.isArray(res.orders)) ? res.orders : [];
				if (!orders.length) {
					var trEmpty = document.createElement('tr');
					var tdEmpty = document.createElement('td');
					tdEmpty.colSpan = 6;
					tdEmpty.textContent = i18n.noMissedOrders || 'No missed orders found.';
					trEmpty.appendChild(tdEmpty);
					tbody.appendChild(trEmpty);
					return;
				}
				orders.forEach(function (o) {
					var tr = document.createElement('tr');
					tr.appendChild(makeCell('#' + String(o.number || o.id || 0), false));
					var tdSt = document.createElement('td');
					tdSt.appendChild(makePill(String(o.status || '').toUpperCase(), o.status === 'completed' || o.status === 'processing' ? 'is-good' : 'is-warn'));
					tr.appendChild(tdSt);
					tr.appendChild(makeCell(String(o.total || '0.00') + ' ' + String(o.currency || ''), false));
					tr.appendChild(makeCell(o.customer_masked || '—', true));
					tr.appendChild(makeCell(o.date_gmt || '', true));
					var tdBtn = document.createElement('td');
					var b = document.createElement('button');
					b.type = 'button';
					b.className = 'eosite-wcm-btn-sm eosite-wcm-btn-warn eosite-wcm-resend-order-btn';
					b.setAttribute('data-order-id', String(o.id || 0));
					b.textContent = i18n.resendOrder || 'Resend Order';
					tdBtn.appendChild(b);
					tr.appendChild(tdBtn);
					tbody.appendChild(tr);
				});
			}).catch(function () { showToast(i18n.error); });
		});
	}

	// HMAC Workbench & receiver snippet switcher.
	function runHmac(dispatch) {
		var p = document.getElementById('eosite-wcm-hmac-payload');
		var s = document.getElementById('eosite-wcm-hmac-secret');
		var c = document.getElementById('eosite-wcm-hmac-candidate');
		var u = document.getElementById('eosite-wcm-hmac-url');
		var out = document.getElementById('eosite-wcm-hmac-output');

		api('hmac', {
			payload: p ? p.value : '{}',
			secret: s ? s.value : '',
			signature: c ? c.value : '',
			dispatch: !!dispatch,
			destination_url: u ? u.value.trim() : ''
		}).then(function (res) {
			var lines = ['X-WC-Webhook-Signature: ' + String(res.signature || '')];
			if (res.verified === true) {
				lines.push('Verification: ' + (i18n.match || 'VALID'));
			} else if (res.verified === false) {
				lines.push('Verification: ' + (i18n.mismatch || 'INVALID'));
			}
			if (res.delivery) {
				lines.push('Dispatch Result: ' + JSON.stringify(res.delivery, null, 2));
			}
			if (out) {
				out.textContent = lines.join('\n\n');
			}
			showToast(i18n.hmacDone);
		}).catch(function () { showToast(i18n.error); });
	}
	var signBtn = document.getElementById('eosite-wcm-hmac-sign-btn');
	if (signBtn) { signBtn.addEventListener('click', function () { runHmac(false); }); }
	var sendBtn = document.getElementById('eosite-wcm-hmac-send-btn');
	if (sendBtn) { sendBtn.addEventListener('click', function () { runHmac(true); }); }

	var snipTabs = Array.prototype.slice.call(document.querySelectorAll('.eosite-wcm-snip-tab'));
	var snipCode = document.getElementById('eosite-wcm-snip-code');
	var snippets = cfg.snippets || {};
	snipTabs.forEach(function (b) {
		b.addEventListener('click', function () {
			var lang = b.getAttribute('data-lang');
			snipTabs.forEach(function (x) { x.classList.toggle('is-active', x === b); });
			if (snipCode && snippets[lang]) {
				snipCode.textContent = String(snippets[lang]);
			}
		});
	});
	var copySnipBtn = document.getElementById('eosite-wcm-copy-snip-btn');
	if (copySnipBtn && snipCode) {
		copySnipBtn.addEventListener('click', function () {
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(snipCode.textContent || '').then(function () {
					showToast(i18n.copied);
				}).catch(function () { showToast(i18n.error); });
			}
		});
	}

	// Settings save / export / import.
	function applySettingsToForm(s) {
		if (!s) { return; }
		var map = {
			'eosite-wcm-email': 'alert_email',
			'eosite-wcm-webhook': 'alert_webhook_url',
			'eosite-wcm-tg-token': 'telegram_bot_token',
			'eosite-wcm-tg-chat': 'telegram_chat_id',
			'eosite-wcm-cooldown': 'cooldown_minutes',
			'eosite-wcm-threshold': 'alert_threshold',
			'eosite-wcm-max-retries': 'max_retries'
		};
		Object.keys(map).forEach(function (elId) {
			var el = document.getElementById(elId);
			var key = map[elId];
			if (el && typeof s[key] !== 'undefined') { el.value = String(s[key] || ''); }
		});
		var checks = {
			'eosite-wcm-auto-retry': 'auto_retry',
			'eosite-wcm-state-guard': 'order_state_guard',
			'eosite-wcm-alert-fail': 'alert_on_failure',
			'eosite-wcm-alert-recovery': 'alert_on_recovery',
			'eosite-wcm-log-ok': 'log_successes'
		};
		Object.keys(checks).forEach(function (elId) {
			var el = document.getElementById(elId);
			var key = checks[elId];
			if (el && typeof s[key] !== 'undefined') { el.checked = !!s[key]; }
		});
	}

	var saveBtn = document.getElementById('eosite-wcm-save-btn');
	if (saveBtn) {
		saveBtn.addEventListener('click', function () {
			function val(id) { var e = document.getElementById(id); return e ? e.value.trim() : ''; }
			function num(id, d) { var e = document.getElementById(id); return e ? parseInt(e.value, 10) : d; }
			function chk(id) { var e = document.getElementById(id); return e ? !!e.checked : false; }

			api('settings', {
				alert_email: val('eosite-wcm-email'),
				alert_webhook_url: val('eosite-wcm-webhook'),
				telegram_bot_token: val('eosite-wcm-tg-token'),
				telegram_chat_id: val('eosite-wcm-tg-chat'),
				cooldown_minutes: num('eosite-wcm-cooldown', 15),
				alert_threshold: num('eosite-wcm-threshold', 1),
				max_retries: num('eosite-wcm-max-retries', 3),
				auto_retry: chk('eosite-wcm-auto-retry'),
				order_state_guard: chk('eosite-wcm-state-guard'),
				alert_on_failure: chk('eosite-wcm-alert-fail'),
				alert_on_recovery: chk('eosite-wcm-alert-recovery'),
				log_successes: chk('eosite-wcm-log-ok')
			}).then(function (res) {
				if (res && res.settings) { applySettingsToForm(res.settings); }
				showToast(i18n.saved);
			}).catch(function () { showToast(i18n.error); });
		});
	}

	var exportBtn = document.getElementById('eosite-wcm-export-btn');
	if (exportBtn) {
		exportBtn.addEventListener('click', function () {
			var maskEl = document.getElementById('eosite-wcm-mask-export');
			var mask = maskEl ? (maskEl.checked ? '1' : '0') : '1';
			api('export-settings?mask=' + mask, null, 'GET').then(function (data) {
				var blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
				var url = window.URL.createObjectURL(blob);
				var a = document.createElement('a');
				a.href = url;
				a.download = 'eosite-webhook-monitor-settings-' + new Date().toISOString().slice(0, 10) + '.json';
				document.body.appendChild(a);
				a.click();
				document.body.removeChild(a);
				window.URL.revokeObjectURL(url);
				showToast(i18n.exported);
			}).catch(function () { showToast(i18n.error); });
		});
	}

	var importFile = document.getElementById('eosite-wcm-import-file');
	var importArea = document.getElementById('eosite-wcm-import-json');
	if (importFile && importArea) {
		importFile.addEventListener('change', function () {
			var f = importFile.files && importFile.files[0];
			if (!f) { return; }
			var reader = new FileReader();
			reader.onload = function (ev) {
				importArea.value = String((ev && ev.target && ev.target.result) || '');
			};
			reader.readAsText(f);
		});
	}

	var importBtn = document.getElementById('eosite-wcm-import-btn');
	if (importBtn) {
		importBtn.addEventListener('click', function () {
			var raw = importArea ? importArea.value.trim() : '';
			if (!raw) { showToast(i18n.invalidJson); return; }
			var parsed;
			try {
				parsed = JSON.parse(raw);
			} catch (e) {
				showToast(i18n.invalidJson);
				return;
			}
			api('import-settings', parsed, 'POST').then(function (res) {
				if (res && res.settings) { applySettingsToForm(res.settings); }
				showToast(i18n.imported);
			}).catch(function () { showToast(i18n.error); });
		});
	}

	var testAlertBtn = document.getElementById('eosite-wcm-test-alert-btn');
	if (testAlertBtn) {
		testAlertBtn.addEventListener('click', function () {
			api('test-alert', {}).then(function (res) {
				showToast(String(res.message || ''));
			}).catch(function () { showToast(i18n.error); });
		});
	}
})();
