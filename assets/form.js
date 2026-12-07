(function () {
	'use strict';

	if (!window.KDPPT) return;

	if (window.pdfjsLib) {
		window.pdfjsLib.GlobalWorkerOptions.workerSrc = KDPPT.workerSrc;
	}

	// Turn the PHP-style regex from settings ("/.../i") into a JS RegExp.
	function orderRegex() {
		var m = /^\/([\s\S]*)\/([a-z]*)$/.exec(KDPPT.orderRegex || '');
		if (!m) return null;
		try {
			return new RegExp(m[1], m[2].replace(/[^imsu]/g, ''));
		} catch (e) {
			return null;
		}
	}

	// Pull text out of a PDF, rebuilding lines from each text item's position.
	function pdfText(file) {
		return file.arrayBuffer().then(function (buf) {
			return window.pdfjsLib.getDocument({ data: buf }).promise;
		}).then(function (pdf) {
			var pages = [];
			for (var i = 1; i <= Math.min(pdf.numPages, 20); i++) {
				pages.push(pdf.getPage(i).then(function (page) {
					return page.getTextContent();
				}));
			}
			return Promise.all(pages);
		}).then(function (contents) {
			var out = [];
			contents.forEach(function (content) {
				var rows = [];
				content.items.forEach(function (item) {
					if (!item.str || !item.str.trim()) return;
					var y = item.transform[5];
					var x = item.transform[4];
					var row = null;
					for (var r = 0; r < rows.length; r++) {
						if (Math.abs(rows[r].y - y) < 3) { row = rows[r]; break; }
					}
					if (!row) { row = { y: y, items: [] }; rows.push(row); }
					row.items.push({ x: x, str: item.str });
				});
				rows.sort(function (a, b) { return b.y - a.y; });
				rows.forEach(function (row) {
					row.items.sort(function (a, b) { return a.x - b.x; });
					out.push(row.items.map(function (i) { return i.str; }).join(' ').replace(/\s+/g, ' ').trim());
				});
			});
			return out.join('\n');
		});
	}

	document.querySelectorAll('.kdppt-form').forEach(function (form) {
		var fileInput = form.querySelector('[name="receipt"]');
		var textInput = form.querySelector('[name="receipt_text"]');
		var orderInput = form.querySelector('[name="order_no"]');
		var msg = form.querySelector('.kdppt-message');
		var button = form.querySelector('.kdppt-submit');
		var reading = null;

		function show(text, type) {
			msg.hidden = !text;
			msg.className = 'kdppt-message' + (type ? ' kdppt-message--' + type : '');
			msg.textContent = text || '';
		}

		fileInput.addEventListener('change', function () {
			textInput.value = '';
			show('');
			var file = fileInput.files[0];
			if (!file) return;
			if (file.size > KDPPT.maxBytes) {
				show('That file is too big. Please upload a file under 8 MB.', 'error');
				return;
			}
			var isPdf = file.type === 'application/pdf' || /\.pdf$/i.test(file.name);
			if (!isPdf || !window.pdfjsLib) return;

			button.disabled = true;
			reading = pdfText(file).then(function (text) {
				textInput.value = text;
				var re = orderRegex();
				var m = re && re.exec(text);
				if (m && m[1] && !orderInput.value) orderInput.value = m[1];
			}).catch(function () {
				// Unreadable PDF: it still uploads and goes to manual review.
			}).then(function () {
				button.disabled = false;
				reading = null;
			});
		});

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (!form.reportValidity()) return;

			Promise.resolve(reading).then(function () {
				button.disabled = true;
				button.classList.add('is-loading');
				show('Checking your receipt...', 'info');

				return fetch(KDPPT.ajaxUrl, {
					method: 'POST',
					body: new FormData(form),
					credentials: 'same-origin'
				});
			}).then(function (res) {
				return res.json();
			}).then(function (json) {
				if (json && json.success && json.data.redirect) {
					window.location.href = json.data.redirect;
					return;
				}
				if (json && json.success) {
					var done = document.createElement('div');
					done.className = 'kdppt-done';
					done.innerHTML = json.data.html; // Built and escaped server side.
					var wrap = form.closest('.kdppt') || form;
					wrap.innerHTML = '';
					wrap.appendChild(done);
					window.scrollTo({ top: 0, behavior: 'smooth' });
					return;
				}
				show((json && json.data && json.data.message) || 'Something went wrong. Please try again.', 'error');
				msg.scrollIntoView({ behavior: 'smooth', block: 'center' });
				button.disabled = false;
				button.classList.remove('is-loading');
			}).catch(function () {
				show('Something went wrong. Please try again.', 'error');
				button.disabled = false;
				button.classList.remove('is-loading');
			});
		});
	});
})();
