/* SG Neptun – Mediathek-Ordner: Ordnerbaum, Filter, Drag & Drop, Uploads in den gewählten Ordner */
(function ($) {
	'use strict';
	if (!window.sgnlMF || !$) { return; }

	var C = window.sgnlMF, T = C.i18n || {};
	var hasMedia = !!(window.wp && wp.media && wp.media.view && wp.media.view.AttachmentsBrowser);

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function norm(v) {
		if (v === null || v === undefined || v === '' || v === 'all') { return null; }
		v = parseInt(v, 10);
		return isNaN(v) || v === 0 ? null : v;
	}
	var store = {
		get: function (k, d) { try { var v = window.localStorage.getItem('sgnlMF.' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
		set: function (k, v) { try { window.localStorage.setItem('sgnlMF.' + k, JSON.stringify(v)); } catch (e) {} }
	};
	function getOpen() { var o = store.get('open', {}); return o && typeof o === 'object' ? o : {}; }
	function setOpen(o) { store.set('open', o); }

	/* ------------------------------------------------------------------
	 * Daten (gemeinsam für alle Ordnerbäume und Auswahlfelder)
	 * ---------------------------------------------------------------- */
	var S = {
		tree: C.tree || { folders: [], total: 0, none: 0 },
		subs: [],
		ctxs: [],
		browsers: [],
		upload: 0,
		on: function (fn, el) { this.subs.push({ fn: fn, el: el, seen: false }); },
		emit: function () {
			this.subs = this.subs.filter(function (s) {
				var inDoc = !s.el || document.body.contains(s.el);
				if (inDoc) { s.seen = true; } else if (s.seen) { return false; }
				try { s.fn(); } catch (e) { if (window.console) { console.error(e); } }
				return true;
			});
		},
		set: function (tree) { if (tree && tree.folders) { this.tree = tree; this.index(); this.emit(); } },
		index: function () {
			var idx = {}, kids = {};
			this.tree.folders.forEach(function (f) { idx[f.id] = f; });
			this.tree.folders.forEach(function (f) {
				var p = f.parent && idx[f.parent] && f.parent !== f.id ? f.parent : 0;
				(kids[p] = kids[p] || []).push(f);
			});
			this.idx = idx;
			this.kids = kids;
		},
		byId: function (id) { return this.idx[+id] || null; },
		children: function (pid) { return this.kids[+pid || 0] || []; },
		ancestors: function (id) {
			var out = [], f = this.byId(id), guard = 0;
			while (f && f.parent && guard++ < 100) { out.push(f.parent); f = this.byId(f.parent); }
			return out;
		},
		descendants: function (id) {
			var out = [], queue = [+id];
			while (queue.length) {
				var p = queue.shift();
				this.children(p).forEach(function (c) { out.push(c.id); queue.push(c.id); });
			}
			return out;
		},
		isDescendant: function (id, of) { return this.ancestors(id).indexOf(+of) !== -1; },
		flat: function () {
			var out = [];
			(function walk(pid, d) {
				S.children(pid).forEach(function (f) { out.push({ f: f, depth: d }); if (d < 50) { walk(f.id, d + 1); } });
			})(0, 0);
			return out;
		},
		request: function (op, data, quiet) {
			return $.ajax({
				url: C.ajax, type: 'POST', dataType: 'json',
				data: $.extend({ action: 'sgnl_mf', op: op, nonce: C.nonce }, data || {})
			}).then(function (res) {
				if (res && res.data && res.data.tree) { S.set(res.data.tree); }
				if (!res || !res.success) {
					var msg = (res && res.data && res.data.message) || T.error;
					if (!quiet) { window.alert(msg); }
					return $.Deferred().reject(msg).promise();
				}
				return res.data;
			}, function () {
				if (!quiet) { window.alert(T.error); }
				return $.Deferred().reject(T.error).promise();
			});
		}
	};
	S.index();
	function syncUpload(v) { v = norm(v); S.upload = v && v > 0 ? v : 0; }
	function liveBrowsers() {
		return S.browsers.filter(function (b) { return b.el && document.body.contains(b.el); });
	}

	/** Ordner-Filter einer Medienansicht setzen (null = alle, -1 = ohne Ordner, ID). */
	function setFolder(props, v) {
		v = norm(v);
		if (v === null) {
			props.unset('ignore', { silent: true });
			props.set('sgnl_ordner', null);
		} else {
			// „ignore“ erzwingt eine frische Abfrage (keine zwischengespeicherte Liste)
			props.set({ sgnl_ordner: v, ignore: +new Date() });
		}
		syncUpload(v);
	}

	/* ------------------------------------------------------------------
	 * Hinweis unten („3 Dateien nach … verschoben“)
	 * ---------------------------------------------------------------- */
	var toastTimer;
	function toast(msg) {
		var $t = $('.sgnl-mf-toast');
		if (!$t.length) { $t = $('<div class="sgnl-mf-toast" role="status" aria-live="polite"></div>').appendTo('body'); }
		$t.text(msg).addClass('is-on');
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { $t.removeClass('is-on'); }, 2600);
	}
	function filesLabel(n) { return n === 1 ? T.oneFile : T.nFiles.replace('%d', n); }

	/* ------------------------------------------------------------------
	 * Ordnerbaum
	 * ---------------------------------------------------------------- */
	function Tree(ctx) {
		this.ctx = ctx;
		this.q = '';
		this.$el = $('<div class="sgnl-mf"></div>');
		this.$el.html(
			'<div class="sgnl-mf__head"><span class="sgnl-mf__title">' + esc(T.folders) + '</span>' +
			(C.canManage ? '<button type="button" class="button button-small sgnl-mf__new"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' + esc(T.newFolder) + '</button>' : '') +
			'</div>' +
			'<input type="search" class="sgnl-mf__search" placeholder="' + esc(T.search) + '" aria-label="' + esc(T.search) + '">' +
			'<ul class="sgnl-mf__list sgnl-mf__fixed" role="tree" aria-label="' + esc(T.folders) + '"></ul>' +
			'<ul class="sgnl-mf__list sgnl-mf__tree" role="tree" aria-label="' + esc(T.folders) + '"></ul>'
		);
		this.$fixed = this.$el.find('.sgnl-mf__fixed');
		this.$tree = this.$el.find('.sgnl-mf__tree');
		this.bind();
		this.render();
		var self = this;
		S.on(function () { self.render(); }, this.$el[0]);
		S.ctxs.push(ctx);
	}

	function fixedRow(key, label, count, icon) {
		return '<li role="none"><div class="sgnl-mf__row" role="treeitem" tabindex="-1" data-folder="' + key + '">' +
			'<span class="sgnl-mf__toggle"></span><span class="dashicons dashicons-' + icon + ' sgnl-mf__icon" aria-hidden="true"></span>' +
			'<span class="sgnl-mf__name">' + esc(label) + '</span><span class="sgnl-mf__count">' + (+count || 0) + '</span></div></li>';
	}
	function folderRow(f, d, hasKids, isOpen) {
		return '<div class="sgnl-mf__row" role="treeitem" tabindex="-1" data-folder="' + f.id + '" style="--d:' + d + '"' +
			(C.canManage ? ' draggable="true"' : '') + (hasKids ? ' aria-expanded="' + (isOpen ? 'true' : 'false') + '"' : '') + '>' +
			(hasKids ? '<button type="button" class="sgnl-mf__toggle" tabindex="-1" aria-label="' + esc(T.toggle) + '"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></button>' : '<span class="sgnl-mf__toggle"></span>') +
			'<span class="dashicons dashicons-category sgnl-mf__icon" aria-hidden="true"></span>' +
			'<span class="sgnl-mf__name">' + esc(f.name) + '</span><span class="sgnl-mf__count">' + (+f.count || 0) + '</span>' +
			(C.canManage ? '<button type="button" class="sgnl-mf__more" tabindex="-1" aria-label="' + esc(T.actions.replace('%s', f.name)) + '"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></button>' : '') +
			'</div>';
	}

	Tree.prototype.render = function () {
		var t = S.tree, q = this.q.toLowerCase(), open = getOpen(), match = null;
		this.$fixed.html(fixedRow('all', T.allFiles, t.total, 'admin-media') + fixedRow('none', T.noFolder, t.none, 'media-default'));
		if (q) {
			match = {};
			t.folders.forEach(function (f) {
				if (f.name.toLowerCase().indexOf(q) !== -1) {
					match[f.id] = 1;
					S.ancestors(f.id).forEach(function (a) { match[a] = 1; });
				}
			});
		}
		function build(pid, d) {
			var html = '';
			S.children(pid).forEach(function (f) {
				if (match && !match[f.id]) { return; }
				var kids = S.children(f.id).filter(function (k) { return !match || match[k.id]; });
				var hasKids = kids.length > 0, isOpen = hasKids && (!!match || !!open[f.id]);
				html += '<li class="sgnl-mf__item' + (isOpen ? ' is-open' : '') + '" data-id="' + f.id + '" role="none">' +
					folderRow(f, d, hasKids, isOpen) +
					(hasKids && d < 50 ? '<ul class="sgnl-mf__sub" role="group">' + build(f.id, d + 1) + '</ul>' : '') + '</li>';
			});
			return html;
		}
		var html = build(0, 0);
		this.$tree.html(html || '<li class="sgnl-mf__empty">' + esc(q ? T.noMatch : T.empty) + '</li>');
		this.mark();
	};

	Tree.prototype.activeKey = function () {
		var v = norm(this.ctx.get());
		return v === null ? 'all' : (v === -1 ? 'none' : String(v));
	};

	Tree.prototype.mark = function () {
		var key = this.activeKey();
		this.$el.find('.sgnl-mf__row').removeClass('is-active').attr({ tabindex: -1, 'aria-selected': 'false' });
		var $r = this.$el.find('.sgnl-mf__row[data-folder="' + key + '"]');
		if (!$r.length) { $r = this.$fixed.find('.sgnl-mf__row[data-folder="all"]'); }
		$r.addClass('is-active').attr({ tabindex: 0, 'aria-selected': 'true' });
		if (/^\d+$/.test(key)) {
			var open = getOpen(), self = this, changed = false;
			S.ancestors(+key).forEach(function (a) {
				if (!open[a]) { open[a] = 1; changed = true; }
				self.$tree.find('.sgnl-mf__item[data-id="' + a + '"]').addClass('is-open').children('.sgnl-mf__row').attr('aria-expanded', 'true');
			});
			if (changed) { setOpen(open); }
		}
	};

	Tree.prototype.choose = function (key) {
		var v = key === 'all' ? null : (key === 'none' ? -1 : norm(key));
		this.ctx.select(v);
		this.mark();
	};

	Tree.prototype.toggle = function ($item, force) {
		if (!$item.children('.sgnl-mf__sub').length) { return; }
		var id = +$item.data('id'), open = getOpen();
		var on = force === undefined ? !$item.hasClass('is-open') : !!force;
		$item.toggleClass('is-open', on).children('.sgnl-mf__row').attr('aria-expanded', on ? 'true' : 'false');
		if (on) { open[id] = 1; } else { delete open[id]; }
		setOpen(open);
	};

	Tree.prototype.bind = function () {
		var self = this, $el = this.$el;
		$el.on('click', '.sgnl-mf__toggle', function (e) {
			e.stopPropagation();
			self.toggle($(this).closest('.sgnl-mf__item'));
		});
		$el.on('click', '.sgnl-mf__more', function (e) {
			e.stopPropagation();
			var r = this.getBoundingClientRect();
			openMenu(self, +$(this).closest('.sgnl-mf__row').attr('data-folder'), r.left, r.bottom + 2, this);
		});
		$el.on('contextmenu', '.sgnl-mf__row', function (e) {
			var key = $(this).attr('data-folder');
			if (!C.canManage || !/^\d+$/.test(key)) { return; }
			e.preventDefault();
			openMenu(self, +key, e.clientX, e.clientY, this);
		});
		$el.on('click', '.sgnl-mf__row', function (e) {
			if ($(e.target).is('input') || !$(this).attr('data-folder')) { return; }
			self.choose($(this).attr('data-folder'));
		});
		$el.on('keydown', '.sgnl-mf__row', function (e) {
			if ($(e.target).is('input')) { return; }
			self.key(e, $(this));
		});
		$el.on('click', '.sgnl-mf__new', function () { self.create(0); });
		$el.on('input', '.sgnl-mf__search', function () { self.q = $.trim(this.value); self.render(); });
		$el.on('keydown', '.sgnl-mf__search', function (e) { e.stopPropagation(); });
	};

	Tree.prototype.key = function (e, $row) {
		var k = e.key, key = $row.attr('data-folder'), isF = /^\d+$/.test(key), $item = $row.parent();
		if (k === 'Enter' || k === ' ') {
			e.preventDefault(); this.choose(key);
		} else if (k === 'ArrowDown' || k === 'ArrowUp') {
			e.preventDefault();
			var $rows = this.$el.find('.sgnl-mf__row:visible'), i = $rows.index($row) + (k === 'ArrowDown' ? 1 : -1);
			if (i >= 0 && i < $rows.length) { $rows.eq(i).trigger('focus'); }
		} else if (k === 'ArrowRight' && isF && !$item.hasClass('is-open') && $item.children('.sgnl-mf__sub').length) {
			e.preventDefault(); this.toggle($item, true);
		} else if (k === 'ArrowLeft' && isF && $item.hasClass('is-open')) {
			e.preventDefault(); this.toggle($item, false);
		} else if (k === 'F2' && isF && C.canManage) {
			e.preventDefault(); this.rename(+key);
		} else if (k === 'Delete' && isF && C.canManage) {
			e.preventDefault(); this.remove(+key);
		}
	};

	function inlineEdit($row, value, onSave, onCancel) {
		var $name = $row.find('.sgnl-mf__name'), $hide = $row.find('.sgnl-mf__name, .sgnl-mf__count, .sgnl-mf__more');
		var $in = $('<input type="text" class="sgnl-mf__input" maxlength="190">').val(value).attr('placeholder', T.placeholder).attr('aria-label', T.placeholder);
		var drag = $row.attr('draggable');
		$row.attr('draggable', 'false');
		$hide.hide();
		$name.after($in);
		$in.trigger('focus').trigger('select');
		var done = false;
		function finish(save) {
			if (done) { return; }
			done = true;
			var v = $.trim($in.val());
			$in.remove();
			$hide.show();
			if (drag) { $row.attr('draggable', drag); }
			if (save && v && v !== value) { onSave(v); } else if (onCancel) { onCancel(); }
		}
		$in.on('keydown', function (e) {
			e.stopPropagation();
			if (e.key === 'Enter') { e.preventDefault(); finish(true); } else if (e.key === 'Escape') { e.preventDefault(); finish(false); }
		}).on('blur', function () { finish(true); })
			.on('click mousedown dblclick', function (e) { e.stopPropagation(); });
	}

	Tree.prototype.create = function (parent) {
		var self = this, $list, d = 0;
		parent = +parent || 0;
		if (this.q) { this.q = ''; this.$el.find('.sgnl-mf__search').val(''); this.render(); }
		if (parent) {
			var open = getOpen(); open[parent] = 1; setOpen(open);
			var $it = this.$tree.find('.sgnl-mf__item[data-id="' + parent + '"]');
			if (!$it.children('.sgnl-mf__sub').length) { $it.append('<ul class="sgnl-mf__sub" role="group"></ul>'); }
			$it.addClass('is-open');
			$list = $it.children('.sgnl-mf__sub');
			d = S.ancestors(parent).length + 1;
		} else {
			$list = this.$tree;
			$list.children('.sgnl-mf__empty').remove();
		}
		var $li = $('<li class="sgnl-mf__item is-new" role="none"><div class="sgnl-mf__row" style="--d:' + d + '"><span class="sgnl-mf__toggle"></span><span class="dashicons dashicons-category sgnl-mf__icon" aria-hidden="true"></span><span class="sgnl-mf__name"></span></div></li>').appendTo($list);
		$li[0].scrollIntoView({ block: 'nearest' });
		inlineEdit($li.children('.sgnl-mf__row'), '', function (name) {
			S.request('create', { name: name, parent: parent }).fail(function () { self.render(); });
		}, function () { self.render(); });
	};

	Tree.prototype.rename = function (id) {
		var f = S.byId(id), $row = this.$tree.find('.sgnl-mf__row[data-folder="' + id + '"]');
		if (!f || !$row.length) { return; }
		inlineEdit($row, f.name, function (name) { S.request('rename', { id: id, name: name }); });
	};

	Tree.prototype.remove = function (id) {
		var f = S.byId(id);
		if (!f || !window.confirm(T.confirmDelete.replace('%s', f.name))) { return; }
		var gone = [id].concat(S.descendants(id));
		S.request('delete', { id: id }).done(function () {
			S.ctxs.forEach(function (ctx) {
				if (gone.indexOf(norm(ctx.get())) !== -1) { ctx.select(null); }
			});
			S.emit();
		});
	};

	/* ------------------------------------------------------------------
	 * Menü „…“ / Rechtsklick
	 * ---------------------------------------------------------------- */
	var $menu = null;
	function closeMenu() {
		if ($menu) { $menu.remove(); $menu = null; }
		$(document).off('.sgnlmfmenu');
		$(window).off('.sgnlmfmenu');
	}
	function openMenu(tree, id, x, y, opener) {
		closeMenu();
		if (!C.canManage || !S.byId(id)) { return; }
		$menu = $('<ul class="sgnl-mf-menu" role="menu"></ul>');
		[['sub', 'plus-alt2', T.newSub], ['rename', 'edit', T.rename], ['delete', 'trash', T.del]].forEach(function (it) {
			$menu.append('<li role="none"><button type="button" role="menuitem" data-op="' + it[0] + '"' + (it[0] === 'delete' ? ' class="is-danger"' : '') + '>' +
				'<span class="dashicons dashicons-' + it[1] + '" aria-hidden="true"></span>' + esc(it[2]) + '</button></li>');
		});
		$('body').append($menu);
		var w = $menu.outerWidth(), h = $menu.outerHeight();
		$menu.css({ left: Math.max(4, Math.min(x, window.innerWidth - w - 4)), top: Math.max(4, Math.min(y, window.innerHeight - h - 4)) });
		$menu.find('button').first().trigger('focus');
		$menu.on('click', 'button', function () {
			var op = $(this).attr('data-op');
			closeMenu();
			if (op === 'sub') { tree.create(id); } else if (op === 'rename') { tree.rename(id); } else { tree.remove(id); }
		});
		$menu.on('keydown', function (e) {
			var $b = $menu.find('button'), i = $b.index(document.activeElement);
			if (e.key === 'Escape' || e.key === 'Tab') {
				e.preventDefault(); e.stopPropagation(); closeMenu();
				if (opener) { $(opener).closest('.sgnl-mf__row').trigger('focus'); }
			} else if (e.key === 'ArrowDown') {
				e.preventDefault(); $b.eq((i + 1) % $b.length).trigger('focus');
			} else if (e.key === 'ArrowUp') {
				e.preventDefault(); $b.eq((i - 1 + $b.length) % $b.length).trigger('focus');
			}
		});
		setTimeout(function () {
			$(document).on('mousedown.sgnlmfmenu', function (e) { if (!$(e.target).closest('.sgnl-mf-menu').length) { closeMenu(); } });
			$(window).on('resize.sgnlmfmenu blur.sgnlmfmenu', closeMenu);
		}, 0);
	}

	/* ------------------------------------------------------------------
	 * Drag & Drop
	 * Während eines eigenen Ziehvorgangs fangen wir die Drag-Ereignisse ganz oben ab, damit der
	 * WordPress-Uploader nicht „Dateien hier ablegen“ zeigt.
	 * ---------------------------------------------------------------- */
	var D = null, hover = { el: null, pos: null, timer: null }, ghostEl = null;

	function ghost(text) {
		if (!ghostEl) {
			ghostEl = document.createElement('div');
			ghostEl.className = 'sgnl-mf-ghost';
			document.body.appendChild(ghostEl);
		}
		ghostEl.textContent = text;
		return ghostEl;
	}
	function clearHover() {
		if (hover.el) { hover.el.classList.remove('is-drop', 'is-drop-before', 'is-drop-after'); }
		clearTimeout(hover.timer);
		hover = { el: null, pos: null, timer: null };
	}
	function endDrag() {
		D = null;
		clearHover();
		document.body.classList.remove('sgnl-mf-dragging');
	}
	function gridIds($li) {
		var id = +$li.attr('data-id');
		if ($li.hasClass('selected')) {
			var ids = $li.closest('.attachments').find('li.attachment.selected').map(function () { return +$(this).attr('data-id'); }).get();
			if (ids.indexOf(id) === -1) { ids.push(id); }
			return ids.filter(Boolean);
		}
		return id ? [id] : [];
	}
	function listIds($tr) {
		var id = +String($tr.attr('id') || '').replace('post-', '');
		if ($tr.find('input[name="media[]"]').prop('checked')) {
			return $('#the-list input[name="media[]"]:checked').map(function () { return +this.value; }).get().filter(Boolean);
		}
		return id ? [id] : [];
	}

	var FILE_SEL = '.sgnl-mf-dnd li.attachment, body.upload-php.sgnl-mf-page #the-list > tr';
	$(document).on('mouseover', FILE_SEL, function () {
		if (!this.hasAttribute('draggable')) { this.setAttribute('draggable', 'true'); }
	});
	$(document).on('dragstart', FILE_SEL, function (e) {
		var $t = $(this), ids = $t.is('tr') ? listIds($t) : gridIds($t);
		if (!ids.length) { return; }
		D = { kind: 'files', ids: ids };
		var dt = e.originalEvent.dataTransfer;
		dt.effectAllowed = 'move';
		try { dt.setData('text/plain', ''); } catch (x) {}
		try { dt.setDragImage(ghost(filesLabel(ids.length)), 14, 14); } catch (x) {}
		document.body.classList.add('sgnl-mf-dragging');
	});
	$(document).on('dragstart', '.sgnl-mf__row[draggable="true"]', function (e) {
		var key = $(this).attr('data-folder');
		if (!/^\d+$/.test(key)) { return; }
		e.stopPropagation();
		D = { kind: 'folder', id: +key };
		var dt = e.originalEvent.dataTransfer;
		dt.effectAllowed = 'move';
		try { dt.setData('text/plain', ''); } catch (x) {}
		try { dt.setDragImage(ghost((S.byId(key) || {}).name || ''), 14, 14); } catch (x) {}
		document.body.classList.add('sgnl-mf-dragging');
	});

	function dropInfo(e) {
		if (!D || !e.target || !e.target.closest) { return null; }
		var row = e.target.closest('.sgnl-mf__row[data-folder]');
		if (!row) { return null; }
		var key = row.getAttribute('data-folder');
		if (D.kind === 'files') {
			if (key === 'all') { return null; }
			return { row: row, pos: 'into', folder: key === 'none' ? 0 : +key };
		}
		if (key === 'none') { return null; }
		if (key === 'all') { return { row: row, pos: 'into', top: true }; }
		var id = +key;
		if (id === D.id || S.isDescendant(id, D.id)) { return null; }
		var r = row.getBoundingClientRect(), y = r.height ? (e.clientY - r.top) / r.height : 0.5;
		return { row: row, pos: y < 0.28 ? 'before' : (y > 0.72 ? 'after' : 'into'), target: id };
	}
	function onOver(e) {
		if (!D) { return; }
		// Datei vom Computer → normaler Upload
		if (e.dataTransfer && e.dataTransfer.types && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') !== -1) { endDrag(); return; }
		e.stopPropagation();
		var info = dropInfo(e);
		if (!info) {
			if (e.dataTransfer) { e.dataTransfer.dropEffect = 'none'; }
			clearHover();
			return;
		}
		e.preventDefault();
		if (e.dataTransfer) { e.dataTransfer.dropEffect = 'move'; }
		if (hover.el === info.row && hover.pos === info.pos) { return; }
		clearHover();
		hover.el = info.row;
		hover.pos = info.pos;
		info.row.classList.add(info.pos === 'into' ? 'is-drop' : 'is-drop-' + info.pos);
		var li = info.row.parentNode;
		if (info.pos === 'into' && li && li.classList.contains('sgnl-mf__item') && !li.classList.contains('is-open') && li.querySelector('.sgnl-mf__sub')) {
			hover.timer = setTimeout(function () {
				li.classList.add('is-open');
				var o = getOpen(); o[+li.getAttribute('data-id')] = 1; setOpen(o);
			}, 700);
		}
	}
	window.addEventListener('dragenter', onOver, true);
	window.addEventListener('dragover', onOver, true);
	window.addEventListener('dragleave', function (e) { if (D) { e.stopPropagation(); } }, true);
	window.addEventListener('drop', function (e) {
		if (!D) { return; }
		e.stopPropagation();
		e.preventDefault();
		var info = dropInfo(e), d = D;
		endDrag();
		if (!info) { return; }
		if (d.kind === 'files') { assign(d.ids, info.folder); } else { moveFolder(d.id, info); }
	}, true);
	window.addEventListener('dragend', function () { if (D) { endDrag(); } }, true);
	// Falls „dragend“ ausbleibt (Quelle wurde neu gezeichnet)
	window.addEventListener('mousedown', function () { if (D) { endDrag(); } }, true);

	function assign(ids, folder) {
		var f = folder ? S.byId(folder) : null;
		S.request('assign', { ids: ids, folder: folder }).done(function () {
			afterAssign(ids, folder, true);
			var what = filesLabel(ids.length);
			toast(folder ? T.movedTo.replace('%1$s', what).replace('%2$s', f ? f.name : '') : T.movedNone.replace('%s', what));
		});
	}

	/** Ansichten nach dem Verschieben anpassen (prune = aus gefilterten Ansichten entfernen). */
	function afterAssign(ids, folder, prune) {
		folder = +folder || 0;
		function stays(v) { return v === null || (v === -1 ? folder === 0 : v === folder); }
		if (hasMedia && wp.media.model && wp.media.model.Attachment) {
			var models = ids.map(function (id) { var m = wp.media.model.Attachment.get(id); m.set('sgnlOrdner', folder); return m; });
			if (prune) {
				liveBrowsers().forEach(function (b) {
					if (stays(norm(b.collection.props.get('sgnl_ordner')))) { return; }
					if (b.collection.mirroring) { b.collection.mirroring.remove(models); }
					b.collection.remove(models);
				});
			}
		}
		if (C.page === 'list') {
			ids.forEach(function (id) {
				var $tr = $('#post-' + id);
				$tr.find('input[name="media[]"]').prop('checked', false);
				if (prune && !stays(norm(C.current))) { $tr.fadeOut(200, function () { $tr.remove(); }); }
			});
			$('#cb-select-all-1, #cb-select-all-2').prop('checked', false);
		}
		ids.forEach(function (id) { $('select[name="attachments[' + id + '][sgnl_ordner]"]').val(String(folder)); });
	}

	function moveFolder(id, info) {
		var parent, order;
		var sibs = function (p) { return S.children(p).map(function (f) { return f.id; }).filter(function (x) { return x !== id; }); };
		if (info.top) {
			parent = 0; order = sibs(0); order.push(id);
		} else if (info.pos === 'into') {
			parent = info.target; order = sibs(parent); order.push(id);
		} else {
			var t = S.byId(info.target);
			if (!t) { return; }
			parent = t.parent && S.byId(t.parent) ? t.parent : 0;
			order = sibs(parent);
			var i = order.indexOf(info.target);
			order.splice(info.pos === 'after' ? i + 1 : i, 0, id);
		}
		if (parent) { var o = getOpen(); o[parent] = 1; setOpen(o); }
		S.request('move', { id: id, parent: parent, order: order });
	}

	// Ordner-Feld in den Datei-Details
	$(document).on('change', 'select.sgnl-mf-field', function () {
		var m = /attachments\[(\d+)\]/.exec(this.name);
		if (!m) { return; }
		var id = +m[1], f = +this.value || 0;
		S.request('assign', { ids: [id], folder: f }).done(function () { afterAssign([id], f, false); });
	});

	/* ------------------------------------------------------------------
	 * Medienansichten (Raster in der Mediathek + Medienauswahl)
	 * ---------------------------------------------------------------- */
	if (hasMedia) {
		var filterN = 0;
		var FolderFilter = wp.media.view.AttachmentFilters.extend({
			className: 'attachment-filters sgnl-mf-filter',
			id: function () { return 'sgnl-mf-filter-' + (++filterN); },
			initialize: function () {
				wp.media.view.AttachmentFilters.prototype.initialize.apply(this, arguments);
				var self = this;
				this.rebuild();
				S.on(function () { self.rebuild(); }, this.el);
			},
			createFilters: function () {
				var f = {
					all: { text: T.allFolders, props: { sgnl_ordner: null }, priority: 1 },
					none: { text: T.noFolder, props: { sgnl_ordner: -1 }, priority: 2 }
				};
				S.flat().forEach(function (x, i) {
					f['f' + x.f.id] = { text: new Array(x.depth + 1).join('— ') + x.f.name, props: { sgnl_ordner: x.f.id }, priority: 10 + i };
				});
				this.filters = f;
			},
			rebuild: function () {
				this.createFilters();
				var opts = [];
				_.each(this.filters, function (filter, value) { opts.push({ el: $('<option></option>').val(value).text(filter.text)[0], priority: filter.priority }); });
				this.$el.html(_.pluck(_.sortBy(opts, 'priority'), 'el'));
				this.select();
			},
			select: function () {
				var v = norm(this.model.get('sgnl_ordner'));
				var key = v === null ? 'all' : (v === -1 ? 'none' : 'f' + v);
				this.$el.val(this.filters[key] ? key : 'all');
			},
			change: function () {
				var filter = this.filters[this.el.value];
				if (filter) { store.set('modal', norm(filter.props.sgnl_ordner)); setFolder(this.model, filter.props.sgnl_ordner); }
			}
		});

		var Browser = wp.media.view.AttachmentsBrowser, origInit = Browser.prototype.initialize;
		Browser.prototype.initialize = function () {
			origInit.apply(this, arguments);
			try { attachBrowser(this); } catch (err) { if (window.console) { console.error(err); } }
		};

		var attachBrowser = function (b) {
			var props = b.collection && b.collection.props;
			if (!props || !props.get('query')) { return; } // z. B. „Galerie bearbeiten“: keine Mediathek-Abfrage
			var grid = b.controller && b.controller.isModeActive && b.controller.isModeActive('grid');
			b.$el.addClass('sgnl-mf-dnd');
			S.browsers.push(b);
			b.listenTo(props, 'change:sgnl_ordner', function () {
				syncUpload(props.get('sgnl_ordner'));
				S.ctxs.forEach(function (ctx) { if (ctx.browser === b && ctx.tree) { ctx.tree.mark(); } });
				if (grid && S.pageTree) { S.pageTree.mark(); }
			});
			if (grid) {
				S.gridBrowser = b;
				syncUpload(props.get('sgnl_ordner'));
				return;
			}
			// Auswahlfeld (schmale Fenster) + Ordnerbaum links (breite Fenster)
			if (b.toolbar) {
				var filter = new FolderFilter({ controller: b.controller, model: props, priority: -73 });
				b.toolbar.set('sgnlOrdnerLabel', new wp.media.view.Label({ value: T.filterLabel, className: 'media-view-label sgnl-mf-filter-label', attributes: { 'for': filter.el.id }, priority: -74 }).render());
				b.toolbar.set('sgnlOrdner', filter.render());
			}
			var ctx = {
				browser: b,
				get: function () { return props.get('sgnl_ordner'); },
				select: function (v) { store.set('modal', norm(v)); setFolder(props, v); }
			};
			ctx.tree = new Tree(ctx);
			ctx.tree.$el.addClass('sgnl-mf--modal');
			b.$el.addClass('sgnl-mf-has-tree');
			// Als echte Unteransicht einhängen – WordPress zeichnet die Unteransichten neu (per .html()),
			// ein nur per jQuery eingefügtes Element würde dabei wieder verschwinden.
			b.views.add(new wp.media.View({ el: ctx.tree.$el[0], controller: b.controller }), { at: 0 });
			// Zuletzt gewählten Ordner wieder öffnen
			var last = norm(store.get('modal', null));
			if (last !== null && (last === -1 || S.byId(last))) { setFolder(props, last); } else { syncUpload(null); }
		};

		// Uploads: Zielordner mitschicken, danach Ansichten und Zahlen aktualisieren
		if (wp.Uploader && wp.Uploader.prototype) {
			var upInit = wp.Uploader.prototype.init;
			wp.Uploader.prototype.init = function () {
				if (upInit) { upInit.apply(this, arguments); }
				var up = this.uploader;
				if (!up || up.sgnlMF) { return; }
				up.sgnlMF = true;
				up.bind('BeforeUpload', function (u) {
					u.settings.multipart_params = u.settings.multipart_params || {};
					if (S.upload > 0) { u.settings.multipart_params.sgnl_ordner = S.upload; } else { delete u.settings.multipart_params.sgnl_ordner; }
				});
				up.bind('UploadComplete', function () {
					S.request('tree', {}, true);
					liveBrowsers().forEach(function (b) {
						if (norm(b.collection.props.get('sgnl_ordner')) !== null) { b.collection.props.set({ ignore: +new Date() }); }
					});
				});
			};
		}
	}

	/* ------------------------------------------------------------------
	 * Mediathek (upload.php): Ordnerbaum links
	 * ---------------------------------------------------------------- */
	if (C.page === 'grid' || C.page === 'list') {
		var $wrap = $('#wpbody-content > .wrap').first();
		if ($wrap.length) {
			var ctx;
			$('body').addClass('sgnl-mf-page');
			if (C.page === 'grid') {
				var stored = norm(store.get('grid', null));
				if (stored !== null && stored !== -1 && !S.byId(stored)) { stored = null; }
				if (window._wpMediaGridSettings) {
					var qv = window._wpMediaGridSettings.queryVars;
					if (!qv || $.isArray(qv) || typeof qv !== 'object') { qv = {}; }
					if (stored !== null) { qv.sgnl_ordner = stored; }
					window._wpMediaGridSettings.queryVars = qv;
				}
				syncUpload(stored);
				ctx = {
					get: function () { return S.gridBrowser ? S.gridBrowser.collection.props.get('sgnl_ordner') : stored; },
					select: function (v) { store.set('grid', norm(v)); stored = norm(v); if (S.gridBrowser) { setFolder(S.gridBrowser.collection.props, v); } }
				};
			} else {
				ctx = {
					get: function () { return C.current; },
					select: function (v) {
						v = norm(v);
						var u = new URL(window.location.href);
						u.searchParams.delete('paged');
						u.searchParams.set('mode', 'list');
						if (v === null) { u.searchParams.delete('sgnl_ordner'); } else { u.searchParams.set('sgnl_ordner', v); }
						C.current = v;
						window.location.href = u.toString();
					}
				};
			}
			ctx.tree = S.pageTree = new Tree(ctx);
			var $layout = $('<div class="sgnl-mf-layout"></div>');
			var $side = $('<div class="sgnl-mf-side"></div>').append(ctx.tree.$el);
			$wrap.before($layout);
			$layout.append($side, $wrap);
		}
	}
})(window.jQuery);
