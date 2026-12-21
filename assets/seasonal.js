/* SG Neptun – Weihnachten & Silvester (Schnee, Weihnachtsmann, Countdown, Feuerwerk) */
(function () {
	'use strict';
	var cfg = window.sgnlSeason || {};
	var reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
	var now = new Date();
	var mo = now.getMonth(), da = now.getDate();
	var season = null;
	if (cfg.mode === 'xmas') { season = 'xmas'; }
	else if (cfg.mode === 'newyear') { season = 'newyear'; }
	else if (cfg.mode === 'auto') {
		if (mo === 11 && da <= 30) { season = 'xmas'; }
		else if (mo === 11 && da === 31) { season = 'eve'; }
		else if (mo === 0 && da <= 6) { season = 'newyear'; }
	}
	if (!season || !document.body) { return; }

	var year = mo === 11 ? now.getFullYear() + 1 : now.getFullYear(); // das (neue) Jahr
	var front = !!Number(cfg.front);
	var dpr = Math.min(window.devicePixelRatio || 1, 2);
	var offKey = 'sgnl-season-off-' + (season === 'xmas' ? 'xmas' : 'ny') + '-' + year;

	function ls(k, v) {
		try {
			if (v === undefined) { return window.localStorage.getItem(k); }
			if (v === null) { window.localStorage.removeItem(k); } else { window.localStorage.setItem(k, v); }
		} catch (e) { /* privater Modus */ }
		return null;
	}
	function ss(k, v) {
		try {
			if (v === undefined) { return window.sessionStorage.getItem(k); }
			window.sessionStorage.setItem(k, v);
		} catch (e) { /* privater Modus */ }
		return null;
	}
	function rnd(a, b) { return a + Math.random() * (b - a); }
	function el(tag, cls, html) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (html) { e.innerHTML = html; }
		return e;
	}
	function headerBottom() {
		var h = document.querySelector('.site-header');
		return h ? Math.max(0, h.getBoundingClientRect().bottom) : 0;
	}

	/* ---------- Vollbild-Leinwand ---------- */
	function Canvas(cls, parent) {
		var c = el('canvas', cls);
		c.setAttribute('aria-hidden', 'true');
		var ctx = c.getContext('2d');
		var self = { el: c, ctx: ctx, w: 0, h: 0 };
		function size() {
			var box = parent === document.body ? { width: window.innerWidth, height: window.innerHeight } : parent.getBoundingClientRect();
			self.w = Math.max(1, Math.round(box.width));
			self.h = Math.max(1, Math.round(box.height));
			c.width = Math.round(self.w * dpr);
			c.height = Math.round(self.h * dpr);
			c.style.width = self.w + 'px';
			c.style.height = self.h + 'px';
			ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
		}
		self.mount = function () { parent.appendChild(c); size(); window.addEventListener('resize', size); };
		self.unmount = function () { window.removeEventListener('resize', size); if (c.parentNode) { c.parentNode.removeChild(c); } };
		return self;
	}

	/* =====================================================================
	 * Weihnachten: Schnee + Weihnachtsmann
	 * ================================================================== */
	function Snow() {
		var cv = Canvas('sgnl-snow', document.body), flakes = [], sparks = [], raf = 0, t = 0;
		function flake(top) {
			var r = Math.random();
			return {
				x: Math.random() * cv.w,
				y: top ? rnd(-40, -5) : Math.random() * cv.h,
				r: 1 + r * r * 3.3,
				vy: rnd(0.35, 1.0),
				ph: rnd(0, 6.28),
				sw: rnd(0.3, 1.1),
				star: Math.random() < 0.14
			};
		}
		function fill() {
			var n = Math.round(Math.min(170, Math.max(45, cv.w * cv.h / 9000)));
			while (flakes.length < n) { flakes.push(flake(false)); }
			flakes.length = n;
		}
		function star(f) {
			var ctx = cv.ctx, s = f.r * 2.2, i, a;
			ctx.save();
			ctx.translate(f.x, f.y);
			ctx.rotate(t * 0.004 + f.ph);
			ctx.beginPath();
			for (i = 0; i < 6; i++) {
				a = i * Math.PI / 3;
				ctx.moveTo(0, 0);
				ctx.lineTo(Math.cos(a) * s, Math.sin(a) * s);
			}
			ctx.stroke();
			ctx.restore();
		}
		function frame() {
			var ctx = cv.ctx, i, f, p, wind = Math.sin(t * 0.0021) * 0.35;
			t++;
			ctx.clearRect(0, 0, cv.w, cv.h);
			ctx.fillStyle = 'rgba(255,255,255,.96)';
			ctx.strokeStyle = 'rgba(11,42,91,.22)';
			ctx.lineWidth = 0.8;
			ctx.beginPath();
			for (i = 0; i < flakes.length; i++) {
				f = flakes[i];
				f.y += f.vy * (0.55 + f.r * 0.22);
				f.x += Math.sin(t * 0.012 + f.ph) * f.sw * 0.45 + wind;
				if (f.y > cv.h + 8) { flakes[i] = f = flake(true); }
				if (f.x > cv.w + 8) { f.x = -8; } else if (f.x < -8) { f.x = cv.w + 8; }
				if (!(f.star && f.r > 2)) {
					ctx.moveTo(f.x + f.r, f.y);
					ctx.arc(f.x, f.y, f.r, 0, 6.2832);
				}
			}
			ctx.fill();
			ctx.stroke();
			ctx.strokeStyle = 'rgba(143,201,236,.95)';
			ctx.lineWidth = 1.3;
			ctx.lineCap = 'round';
			for (i = 0; i < flakes.length; i++) {
				if (flakes[i].star && flakes[i].r > 2) { star(flakes[i]); }
			}
			// Glitzer hinter dem Schlitten
			for (i = sparks.length - 1; i >= 0; i--) {
				p = sparks[i];
				p.x += p.vx; p.y += p.vy; p.vy += 0.03; p.life -= 0.018;
				if (p.life <= 0) { sparks.splice(i, 1); continue; }
				ctx.globalAlpha = p.life;
				ctx.fillStyle = p.c;
				ctx.beginPath();
				ctx.arc(p.x, p.y, p.r * p.life + 0.4, 0, 6.2832);
				ctx.fill();
			}
			ctx.globalAlpha = 1;
			raf = window.requestAnimationFrame(frame);
		}
		function onResize() { fill(); }
		return {
			start: function () { cv.mount(); fill(); window.addEventListener('resize', onResize); frame(); },
			stop: function () { window.cancelAnimationFrame(raf); window.removeEventListener('resize', onResize); cv.unmount(); sparks = []; },
			spark: function (x, y) {
				for (var k = 0; k < 2; k++) {
					sparks.push({ x: x + rnd(-6, 6), y: y + rnd(-3, 3), vx: rnd(-0.9, -0.2), vy: rnd(-0.4, 0.4), r: rnd(1.2, 2.6), life: 1, c: Math.random() < 0.6 ? '#FFD166' : '#FFFFFF' });
				}
			}
		};
	}

	// Eigene Zeichnung: Banner, Schlitten mit Weihnachtsmann, zwei Rentiere (fliegt nach rechts)
	function reindeer(x) {
		return '<g transform="translate(' + x + ' 0)">'
			+ '<g class="legs b"><path d="M24 66 L16 80 M32 68 L26 83" stroke="#6E4520" stroke-width="4" stroke-linecap="round"/></g>'
			+ '<g class="legs"><path d="M52 68 L60 82 M58 66 L68 78" stroke="#6E4520" stroke-width="4" stroke-linecap="round"/></g>'
			+ '<ellipse cx="41" cy="60" rx="26" ry="11" fill="#9A6332"/>'
			+ '<ellipse cx="38" cy="64" rx="15" ry="5" fill="#C99A6B" opacity=".55"/>'
			+ '<circle cx="15" cy="55" r="4.5" fill="#fff"/>'
			+ '<path d="M60 56 L73 39" stroke="#9A6332" stroke-width="9" stroke-linecap="round"/>'
			+ '<ellipse cx="79" cy="36" rx="11" ry="7.5" fill="#9A6332"/>'
			+ '<circle cx="89" cy="37.5" r="2.8" fill="#3B2412"/>'
			+ '<circle cx="79" cy="33" r="1.5" fill="#111"/>'
			+ '<path d="M73 30 L67 15 M69 21 L62 19 M78 29 L80 13 M79 19 L86 15" stroke="#D2AE74" stroke-width="2.6" stroke-linecap="round" fill="none"/>'
			+ '<path d="M70 44 Q72 50 66 54" stroke="#D7263D" stroke-width="3" fill="none"/>'
			+ '<circle cx="66" cy="55" r="2.4" fill="#FFD166"/>'
			+ '</g>';
	}
	var SANTA_SVG = '<svg viewBox="0 0 560 110" xmlns="http://www.w3.org/2000/svg" role="presentation">'
		// Banner
		+ '<g class="banner"><path d="M4 32 Q46 25 88 32 T172 32 L172 64 Q130 71 88 64 T4 64 Z" fill="#fff" stroke="#0B2A5B" stroke-width="2"/>'
		+ '<text x="88" y="53" text-anchor="middle" font-family="Lexend, system-ui, sans-serif" font-size="14.5" font-weight="700" fill="#0B2A5B">Frohe Weihnachten!</text></g>'
		+ '<path d="M172 36 L212 57 M172 60 L212 62" stroke="#8A6A3A" stroke-width="1.6"/>'
		// Geschenke + Sack
		+ '<path d="M219 54 Q213 30 233 22 Q253 30 249 54 Z" fill="#7A4E2D"/>'
		+ '<path d="M226 27 Q233 31 241 27" stroke="#D2AE74" stroke-width="2.5" fill="none"/>'
		+ '<rect x="240" y="40" width="15" height="15" rx="2" fill="#1F44B8"/><path d="M247.5 40v15M240 47.5h15" stroke="#FFD166" stroke-width="2.4"/>'
		// Weihnachtsmann
		+ '<path d="M262 61 Q261 35 279 33 Q297 35 296 61 Z" fill="#C81E33"/>'
		+ '<rect x="262" y="52" width="34" height="5" fill="#1B1B1B"/><rect x="276" y="51.5" width="7" height="6" rx="1" fill="#FFD166"/>'
		+ '<circle cx="279" cy="26" r="8.5" fill="#F6D2B8"/>'
		+ '<path d="M270.5 26 Q279 47 287.5 26 Q279 32 270.5 26 Z" fill="#fff"/>'
		+ '<circle cx="276" cy="24" r="1.2" fill="#222"/><circle cx="282.5" cy="24" r="1.2" fill="#222"/>'
		+ '<path d="M270 21 Q276 5 293 10 Q287 15 289 21 Z" fill="#C81E33"/>'
		+ '<rect x="268.5" y="19" width="22" height="4.5" rx="2.2" fill="#fff"/><circle cx="294" cy="10.5" r="3.4" fill="#fff"/>'
		+ '<path d="M289 42 L312 45" stroke="#C81E33" stroke-width="5.5" stroke-linecap="round"/><circle cx="313" cy="45" r="3" fill="#1B1B1B"/>'
		// Schlitten
		+ '<path d="M211 50 Q211 83 248 83 L300 83 Q318 83 323 63 L324 55 L301 60 L240 60 Q232 48 211 50 Z" fill="#D7263D"/>'
		+ '<path d="M214 56 Q218 77 248 78 L300 78" stroke="#FFD166" stroke-width="2" fill="none" opacity=".8"/>'
		+ '<path d="M232 83 L232 93 M292 83 L292 93" stroke="#E3B341" stroke-width="3"/>'
		+ '<path d="M204 93 L312 93 Q333 93 335 78" stroke="#E3B341" stroke-width="3.4" stroke-linecap="round" fill="none"/>'
		// Zügel
		+ '<path d="M313 45 Q355 50 394 61 M313 45 Q405 46 484 59" stroke="#8A6A3A" stroke-width="1.6" fill="none"/>'
		+ reindeer(352) + reindeer(442)
		+ '</svg>';

	function Santa(snow) {
		var box = el('div', 'sgnl-santa', SANTA_SVG), raf = 0, timer = 0, live = false;
		box.setAttribute('aria-hidden', 'true');
		function fly() {
			if (!live) { return; }
			document.body.appendChild(box);
			var w = box.offsetWidth, h = box.offsetHeight, vw = window.innerWidth;
			var base = headerBottom() + Math.min(80, window.innerHeight * 0.08);
			var dur = Math.max(8500, (vw + w) / 0.12), t0 = 0;
			function step(ts) {
				if (!live) { return; }
				if (!t0) { t0 = ts; }
				var p = (ts - t0) / dur;
				if (p >= 1) {
					if (box.parentNode) { box.parentNode.removeChild(box); }
					ss('sgnl-santa-flown', '1'); // nur einmal pro Besuch
					return;
				}
				var x = -w + p * (vw + w);
				var y = base + Math.sin(p * Math.PI * 2.5) * 16 - Math.sin(p * Math.PI) * 18;
				var rot = Math.cos(p * Math.PI * 2.5) * 3.5;
				box.style.transform = 'translate3d(' + x.toFixed(1) + 'px,' + y.toFixed(1) + 'px,0) rotate(' + rot.toFixed(2) + 'deg)';
				if (snow) { snow.spark(x + w * 0.37, y + h * 0.86); }
				raf = window.requestAnimationFrame(step);
			}
			raf = window.requestAnimationFrame(step);
		}
		return {
			start: function (delay) { live = true; timer = window.setTimeout(fly, delay || 2500); },
			stop: function () {
				live = false;
				window.clearTimeout(timer);
				window.cancelAnimationFrame(raf);
				if (box.parentNode) { box.parentNode.removeChild(box); }
			}
		};
	}

	/* =====================================================================
	 * Silvester / Neujahr: Feuerwerk
	 * ================================================================== */
	var FW_COLORS = ['#FFD166', '#FF5D73', '#8FC9EC', '#7CF29A', '#C59BFF', '#FFFFFF', '#FF9F1C', '#4CC9F0'];
	function Fireworks(cv) {
		var rockets = [], parts = [], raf = 0, running = false, every = 0, next = 0;
		function launch(x, ty) {
			x = x == null ? cv.w * rnd(0.12, 0.88) : x;
			ty = ty == null ? cv.h * rnd(0.1, 0.42) : ty;
			rockets.push({ x: x, y: cv.h + 4, tx: x + rnd(-0.08, 0.08) * cv.w, ty: ty, sp: rnd(7, 10) * Math.max(0.7, cv.h / 900), c: FW_COLORS[Math.floor(Math.random() * FW_COLORS.length)] });
			wake();
		}
		function explode(r) {
			var n = Math.round(rnd(70, 120)), type = Math.random(), i, a, s, c2 = FW_COLORS[Math.floor(Math.random() * FW_COLORS.length)];
			for (i = 0; i < n; i++) {
				a = type < 0.3 ? i / n * 6.2832 : Math.random() * 6.2832;
				s = type < 0.3 ? 3.6 : (type < 0.55 ? rnd(0.5, 2.6) : rnd(0.6, 4.4));
				s *= Math.max(0.75, cv.h / 900);
				parts.push({
					x: r.x, y: r.y, vx: Math.cos(a) * s, vy: Math.sin(a) * s,
					life: 1, decay: type >= 0.3 && type < 0.55 ? rnd(0.004, 0.008) : rnd(0.009, 0.017),
					c: Math.random() < 0.12 ? '#FFFFFF' : (Math.random() < 0.5 ? r.c : c2), size: rnd(1.2, 2.6),
					g: type >= 0.3 && type < 0.55 ? 0.02 : 0.045
				});
			}
		}
		function frame(ts) {
			var ctx = cv.ctx, i, r, p;
			ctx.globalCompositeOperation = 'destination-out';
			ctx.fillStyle = 'rgba(0,0,0,.2)';
			ctx.fillRect(0, 0, cv.w, cv.h);
			ctx.globalCompositeOperation = 'lighter';
			if (every && ts > next) {
				launch();
				if (Math.random() < 0.35) { launch(); }
				next = ts + every * rnd(0.6, 1.4);
			}
			for (i = rockets.length - 1; i >= 0; i--) {
				r = rockets[i];
				r.y -= r.sp;
				r.x += (r.tx - r.x) * 0.02;
				parts.push({ x: r.x + rnd(-1, 1), y: r.y + 4, vx: rnd(-0.3, 0.3), vy: rnd(0.5, 1.2), life: 0.7, decay: 0.05, c: '#FFD9A0', size: 1.4, g: 0 });
				if (r.y <= r.ty) { explode(r); rockets.splice(i, 1); }
			}
			for (i = parts.length - 1; i >= 0; i--) {
				p = parts[i];
				p.vx *= 0.986; p.vy = p.vy * 0.986 + p.g;
				p.x += p.vx; p.y += p.vy;
				p.life -= p.decay;
				if (p.life <= 0) { parts.splice(i, 1); continue; }
				ctx.globalAlpha = Math.min(1, p.life * 1.3);
				ctx.fillStyle = p.c;
				ctx.beginPath();
				ctx.arc(p.x, p.y, p.size, 0, 6.2832);
				ctx.fill();
			}
			ctx.globalAlpha = 1;
			if (running && (every || rockets.length || parts.length)) {
				raf = window.requestAnimationFrame(frame);
			} else {
				ctx.globalCompositeOperation = 'source-over';
				ctx.clearRect(0, 0, cv.w, cv.h);
				raf = 0;
			}
		}
		function wake() {
			running = true;
			if (!raf) { raf = window.requestAnimationFrame(frame); }
		}
		return {
			launch: launch,
			auto: function (ms) { every = ms; next = 0; if (ms) { wake(); } },
			burst: function (n, spread) {
				for (var i = 0; i < n; i++) { window.setTimeout(launch, i * (spread || 220) + rnd(0, 120)); }
			},
			stop: function () { running = false; every = 0; rockets = []; parts = []; window.cancelAnimationFrame(raf); raf = 0; }
		};
	}

	/* ---------- großes Fenster mit Feuerwerk ---------- */
	var show = null;
	function openShow(mode) { // mode: 'countdown' | 'happy'
		if (show) { show.set(mode); return; }
		var box = el('div', 'sgnl-ny');
		box.setAttribute('role', 'dialog');
		box.setAttribute('aria-label', 'Happy New Year ' + year);
		box.innerHTML = '<div class="sgnl-ny__text" aria-live="polite"></div>'
			+ '<button type="button" class="sgnl-ny__close" aria-label="Schließen">&times;</button>';
		document.body.appendChild(box);
		var cv = Canvas('sgnl-ny__fw', box);
		cv.mount();
		box.insertBefore(cv.el, box.firstChild);
		var fw = reduce ? null : Fireworks(cv);
		var text = box.querySelector('.sgnl-ny__text'), closeTimer = 0;
		function close() {
			window.clearTimeout(closeTimer);
			box.classList.add('is-out');
			window.setTimeout(function () {
				if (fw) { fw.stop(); }
				cv.unmount();
				if (box.parentNode) { box.parentNode.removeChild(box); }
			}, 600);
			document.removeEventListener('keydown', onKey);
			show = null;
		}
		function onKey(e) { if (e.key === 'Escape') { close(); } }
		box.addEventListener('click', close);
		document.addEventListener('keydown', onKey);
		show = {
			close: close,
			set: function (m) {
				window.clearTimeout(closeTimer);
				if (m === 'countdown') {
					text.innerHTML = '<span class="sgnl-ny__small">Gleich ist es so weit …</span><strong class="sgnl-ny__count">10</strong>';
					if (fw) { fw.auto(1600); }
				} else {
					text.innerHTML = '<span class="sgnl-ny__small">' + (cfg.name || 'SG Neptun') + ' wünscht</span>'
						+ '<strong class="sgnl-ny__big">Happy New Year</strong>'
						+ '<span class="sgnl-ny__year">' + year + '</span>'
						+ '<span class="sgnl-ny__sub">Frohes neues Jahr!</span>';
					text.classList.remove('is-pop');
					void text.offsetWidth; // Animation neu starten
					text.classList.add('is-pop');
					if (fw) { fw.burst(10, 180); fw.auto(520); }
					closeTimer = window.setTimeout(close, m === 'midnight' ? 30000 : 11000);
				}
			},
			count: function (s) {
				var c = text.querySelector('.sgnl-ny__count');
				if (c) {
					c.textContent = s;
					c.classList.remove('is-tick');
					void c.offsetWidth;
					c.classList.add('is-tick');
				}
			}
		};
		show.set(mode);
		window.requestAnimationFrame(function () { box.classList.add('is-in'); });
	}

	/* ---------- Leiste unter der Kopfzeile ---------- */
	var pill = null, tick = 0;
	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function makePill() {
		pill = el('button', 'sgnl-ny-pill');
		pill.type = 'button';
		pill.addEventListener('click', function () { openShow('happy'); });
		document.body.appendChild(pill);
		window.requestAnimationFrame(function () { if (pill) { pill.classList.add('is-in'); } });
	}
	function happyPill() {
		pill.innerHTML = '<span aria-hidden="true">🎆</span> Happy New Year ' + year + '!';
		pill.setAttribute('aria-label', 'Happy New Year ' + year + ' – Feuerwerk ansehen');
	}
	function startEve() {
		makePill();
		var target = new Date(year, 0, 1, 0, 0, 0).getTime();
		var shown10 = false;
		function update() {
			var left = Math.ceil((target - Date.now()) / 1000);
			if (left <= 0) {
				window.clearInterval(tick);
				happyPill();
				pill.classList.add('is-happy');
				openShow('midnight');
				return;
			}
			if (left <= 10) {
				if (!shown10) { shown10 = true; openShow('countdown'); }
				if (show) { show.count(left); }
			}
			var h = Math.floor(left / 3600), m = Math.floor(left % 3600 / 60), s = left % 60;
			pill.innerHTML = '<span aria-hidden="true">🥂</span> Guten Rutsch! Noch <b>' + pad(h) + ':' + pad(m) + ':' + pad(s) + '</b> bis ' + year;
			pill.setAttribute('aria-label', 'Countdown bis ' + year + ' – Feuerwerk ansehen');
		}
		update();
		tick = window.setInterval(update, 1000);
	}
	function startNewYear() {
		makePill();
		happyPill();
		pill.classList.add('is-happy');
		if (front && !ss('sgnl-ny-shown-' + year)) {
			ss('sgnl-ny-shown-' + year, '1');
			window.setTimeout(function () { openShow('happy'); }, 900);
		}
	}

	/* =====================================================================
	 * Ein- und Ausschalten
	 * ================================================================== */
	var parts = [];
	function start() {
		if (season === 'xmas') {
			document.body.classList.add('sgnl-xmas');
			var snow = reduce ? null : Snow();
			if (snow) { snow.start(); parts.push(snow); }
			if (front && !reduce && !ss('sgnl-santa-flown')) {
				var santa = Santa(snow);
				santa.start(2500);
				parts.push(santa);
			}
		} else if (season === 'eve') {
			startEve();
		} else {
			startNewYear();
		}
	}
	function stop() {
		document.body.classList.remove('sgnl-xmas');
		parts.forEach(function (p) { p.stop(); });
		parts = [];
		window.clearInterval(tick);
		if (pill && pill.parentNode) { pill.parentNode.removeChild(pill); }
		pill = null;
		if (show) { show.close(); }
	}

	var toggle = el('button', 'sgnl-season-toggle');
	toggle.type = 'button';
	function label(off) {
		toggle.innerHTML = season === 'xmas' ? '<span aria-hidden="true">❄</span>' : '<span aria-hidden="true">✨</span>';
		var what = season === 'xmas' ? 'Schnee und Weihnachtsmann' : 'Silvester-Effekte';
		toggle.setAttribute('aria-label', what + (off ? ' einschalten' : ' ausschalten'));
		toggle.title = toggle.getAttribute('aria-label');
		toggle.setAttribute('aria-pressed', off ? 'true' : 'false');
	}
	toggle.addEventListener('click', function () {
		var off = ls(offKey) === '1';
		if (off) { ls(offKey, null); start(); } else { ls(offKey, '1'); stop(); }
		label(!off);
	});
	var isOff = ls(offKey) === '1';
	label(isOff);
	document.body.appendChild(toggle);
	if (!isOff) { start(); }
})();
