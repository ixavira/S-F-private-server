(function () {
	'use strict';

	/* PRO menu shell. Routing (iframe + history), wallet refresh and postMessage
	   sync are the same contract as before; the shell now has a section rail,
	   per-section pills, a command palette and an auto-height content frame. */

	var shell = document.querySelector('[data-compact-menu]');
	var frame = document.getElementById('menuContentFrame');
	if (!shell || !frame) return;

	var stage = shell.querySelector('.menu-stage');
	var world = shell.getAttribute('data-world') || '';
	var currentRoute = window.location.pathname + window.location.search;
	var currentKey = routeKey(new URL(window.location.href));

	function menuUrl(input) { return new URL(input, window.location.href); }

	function routeParts(url) {
		var section = url.searchParams.get('s') || 'overview';
		return { section: section, shop: section === 'shop' ? (url.searchParams.get('p') || 'resources') : '' };
	}

	function routeKey(url) {
		var parts = routeParts(url);
		var extra = [];
		url.searchParams.forEach(function (value, key) {
			if (key !== 's' && key !== 'p' && key !== 'embed' && key !== 'page') extra.push(key + '=' + value);
		});
		extra.sort();
		return parts.section + '|' + parts.shop + '|' + extra.join('&');
	}

	function frameUrl(routeUrl) {
		var parts = routeParts(routeUrl);
		var target = new URL(parts.section === 'shop' ? '/shop/' : '/menu/content.php', window.location.origin);
		routeUrl.searchParams.forEach(function (value, key) {
			if (key !== 's' && key !== 'p' && key !== 'embed') target.searchParams.set(key, value);
		});
		if (parts.section === 'shop') {
			target.searchParams.set('embed', '1');
			target.searchParams.set('page', parts.shop);
		} else {
			target.searchParams.set('s', parts.section);
		}
		if (world) target.searchParams.set('sf_world', world);
		return target.href;
	}

	function each(selector, fn) { Array.prototype.forEach.call(shell.querySelectorAll(selector), fn); }
	function setText(selector, value) {
		var node = shell.querySelector(selector);
		if (node) node.textContent = value || '';
	}

	function activate(routeUrl) {
		var parts = routeParts(routeUrl);
		var activeCategory = 'home';
		var activeItem = null;

		each('[data-menu-route]', function (link) {
			var match = parts.section === 'shop'
				? link.getAttribute('data-shop') === parts.shop
				: link.getAttribute('data-section') === parts.section && !link.hasAttribute('data-shop');
			if (!link.hasAttribute('data-status-link')) {
				link.classList.toggle('on', match);
				if (match) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
			}
			if (match && link.hasAttribute('data-nav-item')) activeItem = activeItem || link;
			if (match && link.getAttribute('data-category')) activeCategory = link.getAttribute('data-category');
		});
		if (activeItem) activeCategory = activeItem.getAttribute('data-category') || activeCategory;

		each('[data-rail-category]', function (link) {
			link.classList.toggle('on', link.getAttribute('data-rail-category') === activeCategory);
		});
		each('[data-sub-category]', function (group) {
			group.hidden = group.getAttribute('data-sub-category') !== activeCategory;
		});
		setText('[data-crumb-group]', activeItem ? activeItem.getAttribute('data-group-title') : 'Overview');
		setText('[data-crumb-page]', activeItem ? activeItem.getAttribute('data-label') : 'Overview');
		if (activeItem) rememberRecent(parts);
	}

	function setFrame(routeUrl, historyMode) {
		if (stage) stage.classList.add('loading');
		currentRoute = routeUrl.pathname + routeUrl.search;
		currentKey = routeKey(routeUrl);
		activate(routeUrl);
		if (historyMode === 'push') history.pushState({}, '', currentRoute);
		if (historyMode === 'replace') history.replaceState({}, '', currentRoute);
		var target = frameUrl(routeUrl);
		if (historyMode === 'push') window.scrollTo(0, 0);
		frame.setAttribute('data-current-src', target);
		try {
			// Parent history is authoritative; replacing the frame location avoids a
			// second, iframe-only Back entry.
			frame.contentWindow.location.replace(target);
		} catch (error) {
			frame.src = target;
		}
	}

	function routeFromParts(parts) {
		var url = new URL('/menu/', window.location.origin);
		url.searchParams.set('s', parts.s);
		if (parts.p) url.searchParams.set('p', parts.p);
		if (world) url.searchParams.set('sf_world', world);
		return url;
	}

	/* ── Wallet ────────────────────────────────────────────────────────── */
	/* Mirrors menu_nf_short() in menu/config.php — keep the two in sync. */
	function shortNumber(n) {
		n = Number(n) || 0;
		var units = [[1e12, 'T'], [1e9, 'B'], [1e6, 'M'], [1e3, 'K']];
		for (var i = 0; i < units.length; i++) {
			if (Math.abs(n) >= units[i][0]) return String(Math.floor(n / units[i][0] * 10) / 10) + units[i][1];
		}
		return String(Math.trunc(n));
	}
	function fullNumber(n) {
		return String(Math.trunc(Number(n) || 0)).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
	}

	function refreshWallet(withStats) {
		var url = new URL('/menu/wallet.php', window.location.origin);
		if (world) url.searchParams.set('sf_world', world);
		if (withStats === true) url.searchParams.set('stats', '1');
		return fetch(url.href, {credentials: 'same-origin', headers: {'Accept': 'application/json'}})
			.then(function (response) { return response.ok ? response.json() : null; })
			.then(function (data) {
				if (!data || !data.ok) return;
				each('[data-wallet-key]', function (node) {
					var key = node.getAttribute('data-wallet-key');
					var holder = node.closest('[data-wallet-item]');
					if (data.raw && Object.prototype.hasOwnProperty.call(data.raw, key)) {
						var raw = Number(data.raw[key]) || 0;
						node.textContent = node.hasAttribute('data-wallet-full') ? fullNumber(raw) : shortNumber(raw);
						if (holder) {
							holder.title = (holder.getAttribute('data-wallet-name') || key) + ': ' + fullNumber(raw);
							holder.classList.toggle('is-zero', raw === 0);
						}
					} else if (data.wallet && Object.prototype.hasOwnProperty.call(data.wallet, key)) {
						node.textContent = data.wallet[key];
					}
				});
				var badge = shell.querySelector('[data-premium-badge]');
				if (badge) {
					badge.classList.toggle('is-premium', !!data.premium);
					badge.title = (data.name || '') + ' · ' + (data.premium_label || '');
				}
				var ptext = shell.querySelector('[data-premium-text]');
				if (ptext) ptext.textContent = data.premium ? 'Premium active' : 'Get Premium';
				if (data.stats) {
					Object.keys(data.stats).forEach(function (k) {
						var n = shell.querySelector('[data-stat="' + k + '"]');
						if (n) n.textContent = fullNumber(data.stats[k]);
					});
				}
				var initial = shell.querySelector('[data-player-initial]');
				if (initial && data.name) initial.textContent = String(data.name).charAt(0).toUpperCase();
			})
			.catch(function () {});
	}

	var walletToggle = shell.querySelector('[data-wallet-toggle]');
	var walletPop = document.getElementById('pxWalletAll');
	function closeWallet() {
		if (!walletPop || walletPop.hidden) return;
		walletPop.hidden = true;
		walletToggle.setAttribute('aria-expanded', 'false');
	}
	if (walletToggle && walletPop) {
		walletToggle.addEventListener('click', function (event) {
			event.stopPropagation();
			walletPop.hidden = !walletPop.hidden;
			walletToggle.setAttribute('aria-expanded', walletPop.hidden ? 'false' : 'true');
		});
		document.addEventListener('click', function (event) {
			if (!walletPop.contains(event.target)) closeWallet();
		});
	}

	/* ── Navigation clicks ─────────────────────────────────────────────── */
	shell.addEventListener('click', function (event) {
		var link = event.target && event.target.closest ? event.target.closest('[data-menu-route]') : null;
		if (!link || event.defaultPrevented || event.button > 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
		var url = menuUrl(link.href);
		if (url.origin !== window.location.origin || url.pathname !== '/menu/') return;
		event.preventDefault();
		setFrame(url, 'push');
	});

	/* ── Auto-height iframe ────────────────────────────────────────────── */
	var heightObserver = null;
	var heightTimer = 0;
	function frameDoc() {
		try { return frame.contentDocument || (frame.contentWindow && frame.contentWindow.document) || null; }
		catch (error) { return null; }
	}
	function fitFrame() {
		var doc = frameDoc();
		if (!doc || !doc.body) return;
		var h = Math.ceil(doc.body.getBoundingClientRect().height);
		if (h > 0) frame.style.height = Math.max(h, 360) + 'px';
	}
	function watchFrameHeight() {
		if (heightObserver) { heightObserver.disconnect(); heightObserver = null; }
		window.clearInterval(heightTimer);
		var doc = frameDoc();
		if (!doc || !doc.body) { frame.style.height = ''; return; }
		doc.documentElement.classList.add('in-menu-shell');
		var css = doc.createElement('style');
		css.textContent = 'html.in-menu-shell,html.in-menu-shell body{min-height:0!important;height:auto!important;overflow:hidden!important}'
			+ 'html.in-menu-shell body{background:transparent!important}'
			+ 'html.in-menu-shell .menu-content-main{min-height:0!important}'
			+ 'html.in-menu-shell .menu-content-main>h1:first-child,'
			+ 'html.in-menu-shell body.sfembed .content>h1:first-child{display:none}';
		doc.head.appendChild(css);
		fitFrame();
		var RO = frame.contentWindow && frame.contentWindow.ResizeObserver;
		if (RO) {
			heightObserver = new RO(fitFrame);
			heightObserver.observe(doc.body);
		}
		heightTimer = window.setInterval(fitFrame, 1000);
		try { doc.addEventListener('keydown', paletteHotkey); } catch (error) {}
	}

	frame.addEventListener('load', function () {
		if (stage) stage.classList.remove('loading');
		watchFrameHeight();
		refreshWallet();
	});

	window.addEventListener('message', function (event) {
		if (event.origin !== window.location.origin || !event.data) return;
		if (event.data.type === 'sf-open-palette') { openPalette(); return; }
		if (event.data.type !== 'sf-menu-route') return;
		var params = new URLSearchParams(String(event.data.query || ''));
		var route = new URL('/menu/', window.location.origin);
		if (event.data.kind === 'shop') {
			route.searchParams.set('s', 'shop');
			route.searchParams.set('p', params.get('page') || 'resources');
			params.forEach(function (value, key) {
				if (key !== 'embed' && key !== 'page' && key !== 'sf_world') route.searchParams.set(key, value);
			});
		} else {
			params.forEach(function (value, key) {
				if (key !== 'sf_world') route.searchParams.set(key, value);
			});
			if (!route.searchParams.has('s')) route.searchParams.set('s', 'overview');
		}
		if (world) route.searchParams.set('sf_world', world);
		var next = route.pathname + route.search;
		var nextKey = routeKey(route);
		if (nextKey !== currentKey) {
			currentRoute = next;
			currentKey = nextKey;
			history.pushState({}, '', next);
			activate(route);
		}
		refreshWallet();
	});

	window.addEventListener('popstate', function () {
		setFrame(menuUrl(window.location.href), 'none');
	});

	/* ── Recent pages (per-browser convenience, never required) ────────── */
	var RECENT_KEY = 'sf_menu_recent';
	function rememberRecent(parts) {
		var key = parts.section === 'shop' ? parts.shop : parts.section;
		if (!key || key === 'overview') return;
		try {
			var list = JSON.parse(window.localStorage.getItem(RECENT_KEY) || '[]');
			if (!Array.isArray(list)) list = [];
			list = list.filter(function (k) { return k !== key; });
			list.unshift(key);
			window.localStorage.setItem(RECENT_KEY, JSON.stringify(list.slice(0, 6)));
		} catch (error) {}
	}
	function readRecent() {
		try {
			var list = JSON.parse(window.localStorage.getItem(RECENT_KEY) || '[]');
			return Array.isArray(list) ? list : [];
		} catch (error) { return []; }
	}

	/* ── Command palette ───────────────────────────────────────────────── */
	var palette = shell.querySelector('[data-palette]');
	var palInput = shell.querySelector('[data-palette-input]');
	var palList = shell.querySelector('[data-palette-list]');
	var palCount = shell.querySelector('[data-palette-count]');
	var palData = { pages: [], actions: [] };
	try { palData = JSON.parse((shell.querySelector('[data-palette-data]') || {}).textContent || '{}'); } catch (error) {}
	var palRows = [];
	var palIndex = 0;
	var lastFocus = null;

	function routeKeyOf(r) { return r.p || r.s; }

	function renderPalette() {
		var q = palInput.value.trim().toLowerCase();
		var hit = function (row) { return !q || (row.t + ' ' + row.g).toLowerCase().indexOf(q) !== -1; };
		var sections = [];
		if (!q) {
			var byKey = {};
			palData.pages.forEach(function (p) { byKey[routeKeyOf(p.r)] = p; });
			var recent = readRecent().map(function (k) { return byKey[k]; }).filter(Boolean).slice(0, 4);
			if (recent.length) sections.push({ title: 'Recent', rows: recent, act: false });
			sections.push({ title: 'Quick actions', rows: palData.actions.slice(0, 5), act: true });
		} else {
			var pages = palData.pages.filter(hit).slice(0, 8);
			var acts = palData.actions.filter(hit);
			if (pages.length) sections.push({ title: 'Pages', rows: pages, act: false });
			if (acts.length) sections.push({ title: 'Quick actions', rows: acts, act: true });
		}
		palList.textContent = '';
		palRows = [];
		sections.forEach(function (sec) {
			var head = document.createElement('div');
			head.className = 'px-pal-sec';
			head.textContent = sec.title;
			palList.appendChild(head);
			sec.rows.forEach(function (row) {
				var el = document.createElement('div');
				el.className = 'px-pal-row';
				el.setAttribute('role', 'option');
				el.id = 'pxPal' + palRows.length;
				var ico = document.createElement('span'); ico.className = 'px-pal-ico';
				var img = document.createElement('img'); img.src = row.img; img.alt = ''; ico.appendChild(img);
				var txt = document.createElement('span'); txt.className = 'px-pal-txt';
				var b = document.createElement('b'); b.textContent = row.t;
				var s = document.createElement('span'); s.textContent = row.g;
				txt.appendChild(b); txt.appendChild(s);
				var hint = document.createElement('span');
				hint.className = 'px-pal-hint' + (sec.act ? ' act' : '');
				hint.textContent = sec.act ? 'Action' : 'Page';
				el.appendChild(ico); el.appendChild(txt); el.appendChild(hint);
				var idx = palRows.length;
				el.addEventListener('mousemove', function () { if (palIndex !== idx) selectRow(idx); });
				el.addEventListener('click', function () { openRow(idx); });
				palList.appendChild(el);
				palRows.push({ el: el, data: row });
			});
		});
		if (!palRows.length) {
			var empty = document.createElement('div');
			empty.className = 'px-pal-empty';
			empty.textContent = 'Nothing matches “' + palInput.value.trim() + '”. Try a page name like “gold” or “arena”.';
			palList.appendChild(empty);
		}
		if (palCount) palCount.textContent = palData.pages.length + ' pages · ' + palData.actions.length + ' quick actions';
		selectRow(0);
	}

	function selectRow(i) {
		if (!palRows.length) { palInput.removeAttribute('aria-activedescendant'); return; }
		palIndex = (i + palRows.length) % palRows.length;
		palRows.forEach(function (r, k) { r.el.setAttribute('aria-selected', k === palIndex ? 'true' : 'false'); });
		palInput.setAttribute('aria-activedescendant', palRows[palIndex].el.id);
		palRows[palIndex].el.scrollIntoView({ block: 'nearest' });
	}

	function openRow(i) {
		var row = palRows[i];
		if (!row) return;
		closePalette();
		setFrame(routeFromParts(row.data.r), 'push');
	}

	function openPalette() {
		if (!palette || !palette.hidden) return;
		lastFocus = document.activeElement;
		closeWallet();
		palette.hidden = false;
		palInput.value = '';
		renderPalette();
		palInput.focus();
	}
	function closePalette() {
		if (!palette || palette.hidden) return;
		palette.hidden = true;
		if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (error) {} }
	}

	function paletteHotkey(event) {
		var k = (event.key || '').toLowerCase();
		if ((event.ctrlKey || event.metaKey) && k === 'k') { event.preventDefault(); openPalette(); return; }
		if (k === '/' && !event.ctrlKey && !event.metaKey && !event.altKey) {
			var t = event.target;
			var typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
			if (!typing) { event.preventDefault(); openPalette(); }
		}
	}

	if (palette && palInput && palList) {
		document.addEventListener('keydown', paletteHotkey);
		each('[data-palette-open]', function (btn) { btn.addEventListener('click', openPalette); });
		palInput.addEventListener('input', renderPalette);
		palInput.addEventListener('keydown', function (event) {
			if (event.key === 'ArrowDown') { event.preventDefault(); selectRow(palIndex + 1); }
			else if (event.key === 'ArrowUp') { event.preventDefault(); selectRow(palIndex - 1); }
			else if (event.key === 'Enter') { event.preventDefault(); openRow(palIndex); }
			else if (event.key === 'Escape') { event.preventDefault(); closePalette(); }
		});
		palette.addEventListener('click', function (event) { if (event.target === palette) closePalette(); });
		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') { closePalette(); closeWallet(); }
		});
	}

	/* ── Sidebar: stats refresh · click sound · countdown ───────────────── */
	var statsBtn = shell.querySelector('[data-stats-refresh]');
	if (statsBtn) {
		statsBtn.addEventListener('click', function () {
			statsBtn.classList.add('spin');
			var done = function () { statsBtn.classList.remove('spin'); };
			var p = refreshWallet(true);
			if (p && p.then) p.then(done, done); else done();
		});
	}
	var soundBtn = shell.querySelector('[data-sound-toggle]');
	if (soundBtn) {
		var soundLabel = soundBtn.querySelector('[data-sound-label]');
		var paintSound = function () {
			var api = window.sfClickSound;
			var on = !!(api && api.isOn());
			soundBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
			if (soundLabel) soundLabel.textContent = api ? (on ? 'On click sounds' : 'Off click sounds') : 'Sounds unavailable';
			soundBtn.disabled = !api;
		};
		soundBtn.addEventListener('click', function () {
			if (!window.sfClickSound) return;
			window.sfClickSound.set(!window.sfClickSound.isOn());
			paintSound();
		});
		paintSound();
	}
	each('[data-countdown]', function (node) {
		var end = Number(node.getAttribute('data-countdown'));
		var tick = function () {
			var left = Math.max(0, Math.floor(end - Date.now() / 1000));
			var d = Math.floor(left / 86400), h = Math.floor(left % 86400 / 3600), m = Math.floor(left % 3600 / 60);
			node.textContent = d > 0 ? d + 'd ' + h + 'h' : (h > 0 ? h + 'h ' + m + 'm' : m + 'm');
		};
		tick(); window.setInterval(tick, 30000);
	});

	activate(menuUrl(window.location.href));
	refreshWallet();
})();
