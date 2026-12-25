/* EHM WP Migrate admin script: runs export/import jobs step by step over AJAX. */
(function () {
	'use strict';

	if (typeof window.EMG === 'undefined') {
		return;
	}
	var EMG = window.EMG;
	var t = EMG.i18n;
	var running = false;
	var currentJob = null;
	var cancelled = false;

	// ------------------------------------------------------------ helpers

	function sleep(ms) {
		return new Promise(function (resolve) { setTimeout(resolve, ms); });
	}

	function post(action, data, file) {
		var fd = new FormData();
		fd.append('action', 'emg_' + action);
		fd.append('nonce', EMG.nonce);
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (v && typeof v === 'object' && !(v instanceof Blob)) {
				Object.keys(v).forEach(function (kk) { fd.append(k + '[' + kk + ']', v[kk]); });
			} else {
				fd.append(k, v);
			}
		});
		if (file) {
			fd.append('chunk', file, 'chunk.bin');
		}
		return fetch(EMG.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) {
				return r.text().then(function (text) {
					var json;
					try { json = JSON.parse(text); } catch (e) {
						var err = new Error('HTTP ' + r.status + (text ? ': ' + text.replace(/<[^>]+>/g, ' ').trim().slice(0, 200) : ''));
						err.network = r.status === 0 || r.status >= 500 || r.status === 429;
						throw err;
					}
					if (!json.success) {
						throw new Error((json.data && json.data.message) || t.failed);
					}
					return json.data;
				});
			}, function (e) {
				var err = new Error(e && e.message ? e.message : 'Network error');
				err.network = true;
				throw err;
			});
	}

	// Retry rule taken from the original's import script (import.min.js, run/confirm/start):
	// after the n-th failed request wait n × 1000 ms and try again. Capped at MAX_RETRIES.
	var RETRY_STEP_MS = 1000;
	var MAX_RETRIES = 10;
	function retryDelay(attempt) { return RETRY_STEP_MS * attempt; }

	// Retry temporary network/server problems before giving up.
	function postRetry(action, data, file) {
		var attempt = 0;
		function go() {
			return post(action, data, file).catch(function (e) {
				attempt++;
				if (e.network && attempt <= MAX_RETRIES && !cancelled) {
					setText(t.uploadRetry);
					return sleep(retryDelay(attempt)).then(go);
				}
				throw e;
			});
		}
		return go();
	}

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') { node.textContent = attrs[k]; } else if (k === 'class') { node.className = attrs[k]; } else { node.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { if (c) { node.appendChild(c); } });
		return node;
	}

	// -------------------------------------------------------------- modal

	var modal = document.getElementById('emg-modal');

	function openModal(title) {
		if (!modal) { return; }
		modal.hidden = false;
		modal.classList.remove('is-error', 'is-done');
		document.getElementById('emg-modal-title').textContent = title;
		document.getElementById('emg-modal-body').innerHTML = '';
		setProgress(0);
		setText(t.working);
		setActions([]);
	}

	function closeModal() {
		if (modal) { modal.hidden = true; }
	}

	function setProgress(p) {
		var bar = modal.querySelector('.emg-progress');
		bar.querySelector('span').style.width = Math.max(0, Math.min(100, p)) + '%';
		bar.setAttribute('aria-valuenow', String(p));
	}

	function setText(text) {
		if (modal) { document.getElementById('emg-modal-text').textContent = text || ''; }
	}

	function setBody(node) {
		var body = document.getElementById('emg-modal-body');
		body.innerHTML = '';
		if (node) { body.appendChild(node); }
	}

	function setActions(list) {
		var box = document.getElementById('emg-modal-actions');
		box.innerHTML = '';
		list.forEach(function (a) {
			var b;
			if (a.href) {
				b = el('a', { class: 'button' + (a.primary ? ' button-primary' : ''), href: a.href, text: a.label });
				if (a.target) { b.target = a.target; b.rel = 'noopener'; }
			} else {
				b = el('button', { type: 'button', class: 'button' + (a.primary ? ' button-primary' : ''), text: a.label });
				b.addEventListener('click', a.onClick);
				if (a.disabled) { b.disabled = true; }
				if (a.id) { b.id = a.id; }
			}
			box.appendChild(b);
		});
	}

	function cancelAction() {
		return {
			label: t.cancel,
			onClick: function () {
				if (!window.confirm(t.cancelAsk)) { return; }
				cancelled = true;
				if (currentJob) { post('cancel', { job: currentJob }).catch(function () {}); }
				running = false;
				closeModal();
			}
		};
	}

	function showError(message) {
		running = false;
		modal.classList.add('is-error');
		document.getElementById('emg-modal-title').textContent = t.failed;
		setText(message);
		setActions([{ label: t.close, onClick: closeModal }]);
	}

	function warningsNode(state) {
		if (!state.warnings || !state.warnings.length) { return null; }
		var d = el('details', { class: 'emg-warnings' }, [el('summary', { text: t.warnings + ' (' + state.warnings.length + ')' })]);
		var ul = el('ul');
		state.warnings.forEach(function (w) { ul.appendChild(el('li', { text: w })); });
		d.appendChild(ul);
		return d;
	}

	window.addEventListener('beforeunload', function (e) {
		if (running) { e.preventDefault(); e.returnValue = ''; }
	});

	// ---------------------------------------------------------- job runner

	function runJob(state) {
		running = true;
		cancelled = false;
		currentJob = state.job;
		var failures = 0;

		function render(s) {
			setProgress(s.progress || 0);
			if (s.message) { setText(s.message); }
		}

		function loop(s) {
			if (cancelled) { return; }
			render(s);
			if (s.error) { showError(s.error); return; }
			if (s.confirm) { showConfirm(s); return; }
			if (s.done) { showDone(s); return; }
			var wait = s.busy ? 1500 : (s.retry_in ? s.retry_in * 1000 : 30);
			sleep(wait).then(function () {
				return post('step', { job: s.job });
			}).then(function (next) {
				failures = 0;
				loop(next);
			}, function (e) {
				failures++;
				if (e.network && failures <= MAX_RETRIES) {
					setText(t.uploadRetry);
					sleep(retryDelay(failures)).then(function () { loop(Object.assign({}, s, { retry_in: 0, busy: false })); });
				} else {
					showError(e.message);
				}
			});
		}

		setActions([cancelAction()]);
		loop(state);
	}

	function showConfirm(s) {
		var c = s.confirm || {};
		running = false;
		document.getElementById('emg-modal-title').textContent = t.confirmTitle;
		setText(t.confirmText);
		var rows = [
			[t.from, c.from], [t.to, c.to], [t.created, c.created], [t.files, c.files], [t.size, c.size], [t.database, c.database ? t.yes : t.no]
		];
		var table = el('table', { class: 'emg-summary' });
		rows.forEach(function (r) {
			table.appendChild(el('tr', {}, [el('th', { text: r[0] }), el('td', { text: r[1] || '–' })]));
		});
		var check = el('input', { type: 'checkbox', id: 'emg-confirm-check' });
		var label = el('label', { class: 'emg-confirm-label', for: 'emg-confirm-check' }, [check, document.createTextNode(' ' + t.confirmCheck)]);
		setBody(el('div', {}, [table, label]));
		setActions([
			{
				label: t.importNow, primary: true, disabled: true, id: 'emg-import-now', onClick: function () {
					setBody(null);
					setActions([cancelAction()]);
					post('import_confirm', { job: s.job }).then(function (next) { runJob(next); }, function (e) { showError(e.message); });
				}
			},
			cancelAction()
		]);
		check.addEventListener('change', function () { document.getElementById('emg-import-now').disabled = !check.checked; });
	}

	function showDone(s) {
		running = false;
		var r = s.result || {};
		modal.classList.add('is-done');
		document.getElementById('emg-modal-title').textContent = t.done;
		setProgress(100);
		setText(s.message);
		var parts = [];
		var actions = [];
		if (s.type === 'import') {
			if (r.from && r.to && r.from !== r.to) {
				parts.push(el('p', { text: t.replaced.replace('%1$s', r.from).replace('%2$s', r.to) }));
			}
			if (r.relogin) {
				parts.push(el('p', { class: 'emg-notice', text: t.relogin }));
				actions.push({ label: t.login, primary: true, href: r.login_url });
			} else {
				actions.push({ label: t.close, primary: true, onClick: function () { window.location.reload(); } });
			}
		} else {
			if (r.name) { parts.push(el('p', { class: 'emg-file', text: r.name + (r.size ? ' · ' + r.size : '') })); }
			if (r.drive_link) { actions.push({ label: t.openDrive, primary: true, href: r.drive_link, target: '_blank' }); }
			if (r.download_url) {
				actions.push({ label: t.download, primary: !r.drive_link, href: r.download_url });
				if (s.type === 'export' && !r.drive_link) { window.location.href = r.download_url; }
			}
			actions.push({ label: t.allBackups, href: EMG.backups });
			actions.push({ label: t.close, onClick: closeModal });
		}
		var w = warningsNode(s);
		if (w) { parts.push(w); }
		setBody(el('div', {}, parts));
		setActions(actions);
	}

	// --------------------------------------------------------------- export

	var exportForm = document.getElementById('emg-export-form');
	if (exportForm) {
		exportForm.querySelectorAll('.emg-dest').forEach(function (btn) {
			btn.addEventListener('click', function () {
				if (btn.disabled || running) { return; }
				var options = {};
				exportForm.querySelectorAll('input[type=checkbox]').forEach(function (c) { if (c.checked) { options[c.name] = '1'; } });
				var dest = btn.getAttribute('data-destination');
				openModal(t.exportTitle);
				post('export_start', { destination: dest, options: options }).then(runJob, function (e) { showError(e.message); });
			});
		});
	}

	// --------------------------------------------------------------- import

	var drop = document.getElementById('emg-drop');
	var fileInput = document.getElementById('emg-file');

	function importFile(file) {
		if (!file || running) { return; }
		if (!/\.(zip|tar)$/i.test(file.name)) { window.alert(t.notBackup); return; }
		openModal(t.importTitle);
		running = true;
		cancelled = false;
		post('import_start', { filename: file.name, size: file.size }).then(function (state) {
			currentJob = state.job;
			setActions([cancelAction()]);
			var chunk = state.chunk || EMG.chunk;
			var offset = 0;
			function next() {
				if (cancelled) { return null; }
				if (offset >= file.size) { return null; }
				var piece = file.slice(offset, Math.min(file.size, offset + chunk));
				return postRetry('upload_chunk', { job: state.job, offset: offset }, piece).then(function (res) {
					if (res.busy) { return sleep(1500).then(next); }
					offset = res.received;
					setProgress(res.progress);
					setText(res.message);
					if (offset >= file.size) {
						return res;
					}
					return next();
				});
			}
			return next();
		}).then(function (last) {
			if (cancelled || !last) { return; }
			runJob(last);
		}, function (e) { showError(e.message); });
	}

	if (drop && fileInput) {
		fileInput.addEventListener('change', function () { importFile(fileInput.files[0]); fileInput.value = ''; });
		['dragenter', 'dragover'].forEach(function (ev) {
			drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
		});
		['dragleave', 'drop'].forEach(function (ev) {
			drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); });
		});
		drop.addEventListener('drop', function (e) {
			if (e.dataTransfer && e.dataTransfer.files.length) { importFile(e.dataTransfer.files[0]); }
		});
	}

	// -------------------------------------------------------------- backups

	document.querySelectorAll('.emg-act').forEach(function (btn) {
		btn.addEventListener('click', function () {
			if (running) { return; }
			var row = btn.closest('tr');
			var name = row ? row.getAttribute('data-name') : '';
			var act = btn.getAttribute('data-act');
			if (act === 'delete') {
				if (!window.confirm(t.deleteAsk)) { return; }
				post('delete_backup', { name: name }).then(function () { row.parentNode.removeChild(row); }, function (e) { window.alert(e.message); });
			} else if (act === 'drive') {
				openModal(t.uploadTitle);
				post('drive_upload', { name: name }).then(runJob, function (e) { showError(e.message); });
			} else if (act === 'restore') {
				if (!window.confirm(t.restoreAsk)) { return; }
				openModal(t.importTitle);
				post('import_backup', { name: name }).then(runJob, function (e) { showError(e.message); });
			}
		});
	});

	// ------------------------------------------------------------- settings

	document.querySelectorAll('.emg-copy-btn').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var input = document.querySelector(btn.getAttribute('data-copy'));
			if (!input) { return; }
			input.select();
			if (navigator.clipboard) { navigator.clipboard.writeText(input.value).catch(function () {}); } else { document.execCommand('copy'); }
			var old = btn.textContent;
			btn.textContent = '✓';
			setTimeout(function () { btn.textContent = old; }, 1200);
		});
	});
}());
