/* Pack — one box for every parcel.
 *
 * Tap what is in the box — any mix of items, + / − for more than one of an item — then
 * scan its label. A tap always adds one.
 *
 * Every code the camera reads, every typed tracking number and every test goes
 * through handleCode(). The rules, in the order they apply:
 *
 *   1. The same label still in front of the camera is not a new scan: the reader sees
 *      it ~15×/s, and reads with no gap between them are one scan. Once the label has
 *      been out of view for 0.8 s it counts again — so a label that was held, failed,
 *      undone or left in view under a sheet works just by moving the phone away and
 *      back. Only a label that was PACKED needs 5 s away, so a wobble can't pack
 *      the same parcel twice.
 *   2. While a sheet is open the camera is paused and nothing is packed.
 *   3. A rack QR is refused with a sheet. It never changes the box — the box stays
 *      for every label, so a stray rack code would otherwise change every parcel after it.
 *   4. An empty box holds the label at the top of the camera until the contents are
 *      tapped and Pack is pressed. A second label replaces it, and says so.
 *   5. Otherwise the scan IS the confirm: the parcel is packed straight away.
 *
 * What is tapped stays in the box after each parcel until Clear — a run of identical
 * parcels is scan, scan, scan; a different parcel is Clear, then its items. The box
 * always starts empty on page load (the camera is live as soon as it opens, and a
 * remembered recipe plus a label in view would be a parcel nobody meant).
 * The source IS remembered per phone.
 *
 * Sound and colour carry every result; iPhones ignore vibration.
 */
(function () {
  var app = document.getElementById('pkApp');
  if (!app) return;
  var D = JSON.parse(document.getElementById('pkData').textContent);
  var esc = QP.esc, T = QP.t;
  function $(id) { return document.getElementById(id); }
  var sheetEl = $('pkSheet'), toastEl = $('pkToast'), overEl = $('pkCamOver'), sayEl = $('pkSay');

  function load(k, d) { try { var v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } }
  function save(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  var items = {};
  D.items.forEach(function (it) { items[it.id] = it; });
  var order = D.items.map(function (it) { return it.id; });
  var skus = {};
  D.items.forEach(function (it) { skus[it.sku] = true; });

  function sourceBy(label) { return D.sources.filter(function (s) { return s.label === label; })[0] || null; }
  var defSrc = D.sources.filter(function (s) { return s.is_default; })[0] || D.sources[0] || { label: '' };

  var S = {
    source: (sourceBy(load('pk.source', '')) || defSrc).label,
    box: {},                 // item_id -> qty. Never persisted.
    held: null, heldNote: null, heldSlip: null,
    sheet: null,             // while set, the camera is paused
    flash: null, busy: false,
    camera: 'starting', camErr: '',
    today: D.today,          // {parcels, units, list}
    last: null               // the last parcel packed on this screen, for the strip's Undo
  };

  // ---------- helpers ----------
  var hitTimer = null;
  function camFlag(kind) {            // 'hit' (400ms) | 'miss' (600ms) on the viewfinder
    var cam = $('pkCam');
    clearTimeout(hitTimer);
    cam.classList.remove('hit', 'miss'); void cam.offsetWidth; cam.classList.add(kind);
    hitTimer = setTimeout(function () { cam.classList.remove('hit', 'miss'); }, kind === 'hit' ? 400 : 600);
  }
  function boxLines() {
    return order.filter(function (id) { return S.box[id] > 0; }).map(function (id) {
      return { item_id: id, qty: S.box[id], location_id: items[id].loc.id };
    });
  }
  function linesText(ls) {
    return ls.map(function (l) { return (items[l.item_id] ? items[l.item_id].name : l.name) + ' ×' + l.qty; }).join(' + ');
  }
  function short(t) { t = String(t || ''); return t.length > 11 ? t.slice(0, 6) + '…' + t.slice(-4) : t; }
  function hhmm(ts) { return ts ? String(ts).slice(11, 16) : ''; }
  function pulse(el) { el.classList.remove('new'); void el.offsetWidth; el.classList.add('new'); }

  // Scan history: a minute with no scans ends a scan session. Today's list is
  // newest first and comes from every phone, so the breaks are read off the times alone.
  var SESSION_GAP_S = 60;
  function daySecs(ts) {
    var m = String(ts || '').match(/(\d\d):(\d\d):(\d\d)/);
    return m ? +m[1] * 3600 + +m[2] * 60 + +m[3] : 0;
  }
  function sessions(list) {
    var out = [], g = null, newer = 0;
    list.forEach(function (p, i) {
      var t = daySecs(p.packed_at);
      if (!g || newer - t > SESSION_GAP_S) { g = { rows: [], to: p.packed_at }; out.push(g); }
      g.rows.push({ p: p, i: i }); g.from = p.packed_at; newer = t;
    });
    out.forEach(function (g) { var a = hhmm(g.from), b = hhmm(g.to); g.span = a === b ? a : a + '–' + b; });
    return out;
  }
  function isRackCode(code) {
    if (/^LOC:/i.test(code)) return true;
    return !!(skus[code] || skus[code.replace(/@\d+$/, '')]);
  }
  function src() { return sourceBy(S.source) || defSrc; }

  // ---------- server ----------
  function post(url, body) {
    body.csrf = D.csrf;
    return fetch(url, {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) {
      return r.text().then(function (raw) {
        try { return JSON.parse(raw); }
        catch (e) { return { ok: false, error: T('js.pack.err_pack_retry') }; }
      });
    });
  }

  // ---------- camera (assets/scanner.js) ----------
  var qr = null;
  function startCam() {
    if (!QP.scanner) { S.camera = 'blocked'; S.camErr = T('js.pack.err_scanner_load'); renderCam(); return; }
    qr = QP.scanner({
      host: $('pkReader'), frame: document.querySelector('#pkCam .pk-frame'),
      onCode: function (text) { handleCode(text); },
      onState: function (st, msg) {
        if (st === 'on') { S.camera = 'on'; if (S.sheet) pauseCam(); }
        else if (st === 'blocked') { S.camera = 'blocked'; S.camErr = msg; }
        renderCam();
      }
    });
    qr.start().catch(function () {});
  }
  function pauseCam()  { if (qr) qr.pause(); }
  function resumeCam() { if (qr) qr.resume(); }

  // ?camdebug=1 lists what happened to the last few codes read ("…4567 repeat ×12"), so a
  // label that "did nothing" can be explained from a screenshot. A no-op otherwise.
  var tr = { key: '', n: 0 };
  function trace(code, what) {
    if (!qr || !qr.log || !code) return;
    var again = tr.key === code + '|' + what;
    tr.key = code + '|' + what; tr.n = again ? tr.n + 1 : 1;
    qr.log(new Date().toTimeString().slice(0, 8) + ' ' + short(code) + ' ' + what + (tr.n > 1 ? ' ×' + tr.n : ''), again);
  }

  // ---------- the one entry point ----------
  var REPEAT_MS = 5000, GAP_MS = 800;
  var lastCode = null, lastSeen = 0, lastDone = false;   // lastDone: lastCode was packed

  /** Same code, and it hasn't been out of view long enough to count as a new scan. */
  function isRepeat(code, now) {
    if (code !== lastCode) return false;
    var gap = now - lastSeen;
    lastSeen = now;
    return gap < (lastDone ? REPEAT_MS : GAP_MS);
  }

  function handleCode(raw, opts) {
    var r = handle(raw, opts);
    trace(String(raw == null ? '' : raw).trim(), r);
    return r;
  }
  function handle(raw, opts) {
    opts = opts || {};
    var code = String(raw == null ? '' : raw).trim();
    if (!code) return 'empty';
    var now = Date.now();
    if (!opts.typed && isRepeat(code, now)) return 'repeat';
    if (S.sheet || S.busy) { if (code === lastCode) lastSeen = now; return 'paused'; }
    if (!opts.typed) { lastCode = code; lastSeen = now; lastDone = false; }

    if (isRackCode(code)) { camFlag('miss'); QP.error(); openSheet({ type: 'rack' }); return 'rack'; }

    var ls = boxLines();
    if (!ls.length) {
      if (S.held === code) { camFlag('hit'); return 'held'; }      // still waiting for its contents
      S.heldNote = (S.held && S.held !== code) ? 'Replaced ' + short(S.held) : null;
      S.held = code; S.heldSlip = opts.slip || null; S.heldForce = false;
      camFlag('hit'); QP.lock(); render();
      checkHeld(code);
      return 'held';
    }
    // Scanning the held label again once its contents are tapped is the same as pressing Pack.
    pack(code, ls, S.held === code ? { slip: S.heldSlip, force: S.heldForce } : { slip: opts.slip || null });
    return 'packing';
  }

  /*
   * Already packed? The shared full-screen stop sign
   * (QP.dupAlert: long buzz, loud tone, "Is this the same parcel?"), plus a shake,
   * because iPhones ignore vibration. The camera is paused while it is up.
   * onDifferent runs only after the second, confirming tap.
   */
  function dupStop(dup, onDifferent, onSame) {
    camFlag('miss');
    S.sheet = { type: 'dupalert' }; sheetEl.innerHTML = '';
    pauseCam(); renderCam();
    QP.dupAlert(dup, {
      onSame: function () { S.sheet = null; lastSeen = Date.now(); lastDone = true; resumeCam(); if (onSame) onSame(); render(); },
      onDifferent: function () { S.sheet = null; lastSeen = Date.now(); resumeCam(); if (onDifferent) onDifferent(); render(); }
    });
  }

  // A label held at the top (scanned before the contents were tapped) is checked
  // straight away — first against today's list on this phone (instant), then the
  // server, which knows every parcel ever packed.
  function checkHeld(code) {
    var mine = S.today.list.filter(function (p) { return p.tracking === code; })[0];
    if (mine) {
      heldIsDup(code, {
        tracking: code, status_label: T('status.packed'), when: mine.packed_at, who: mine.who, source: mine.source,
        summary: mine.lines.map(function (l) { return l.qty + ' × ' + l.name; }).join(', '),
        message: T('js.pack.dup_today', { id: mine.order_id })
      });
      return;
    }
    post(D.api.pack, { check: code }).then(function (d) {
      if (d && d.ok && d.dup && S.held === code) heldIsDup(code, d.dup);
    }).catch(function () {});           // the server checks again when Pack is pressed
  }
  function heldIsDup(code, dup) {
    if (S.held !== code || (S.sheet && S.sheet.type === 'dupalert')) return;
    dupStop(dup,
      function () { if (S.held === code) S.heldForce = true; },                       // different parcel: keep it
      function () { if (S.held === code) { S.held = null; S.heldNote = null; S.heldSlip = null; } });  // same parcel: drop it
  }

  // ---------- packing ----------
  var flashTimer = null;
  function pack(tracking, ls, o) {
    o = o || {};
    if (S.busy) return Promise.resolve({ ok: false, reason: 'busy' });   // one parcel in flight at a time
    S.busy = true; QP.beep(); renderCam();
    return post(D.api.pack, {
      tracking: tracking, source: S.source, lines: ls,     // the server calls it Single or Group from the lines
      note: o.note || '', slip_image: o.slip || '', allow_duplicate: o.force ? 1 : 0
    }).then(function (d) {
      S.busy = false;
      trace(tracking || 'no label', d.ok ? 'packed' : (d.reason || 'error'));
      if (d.ok) { packed(d); return d; }
      camFlag('miss');
      if (d.reason !== 'duplicate') QP.error();             // the stop sign has its own, louder sound
      if (d.reason === 'duplicate' && d.dup) {
        dupStop(d.dup, function () { pack(tracking, ls, { slip: o.slip, note: o.note, force: true }); });
      }
      else if (d.reason === 'rack') openSheet({ type: 'rack' });
      else if (d.reason === 'short' && d.short) {
        var it = items[d.short.item_id], gap = d.short.need - d.short.have;
        if (it) it.loc.qty = d.short.have;               // the server's number is the true one
        openSheet({ type: 'short', trk: tracking, ls: ls, o: o, s: d.short,
                    from: 0, q: gap > 20 ? 40 : 20, err: null });     // no shelf pre-picked: chosen on purpose
      }
      else if (d.reason === 'location' || d.reason === 'item') openSheet({ type: 'stale', msg: d.error });
      else { toast(d.error || T('js.pack.err_pack'), { err: true }); render(); }
      return d;
    }).catch(function () {
      S.busy = false; camFlag('miss'); QP.error(); trace(tracking || 'no label', 'offline');
      toast(T('js.pack.offline_pack'), { err: true }); render();
    });
  }

  function packed(d) {
    if (d.tracking && d.tracking === lastCode) { lastDone = true; lastSeen = Date.now(); }
    d.lines.forEach(function (l) {
      var it = items[l.item_id];
      if (it && it.loc.id === l.location_id) it.loc.qty = l.left_here;
    });
    var rec = { order_id: d.order_id, tracking: d.tracking, source: d.source, who: D.me, packed_at: d.packed_at,
                lines: d.lines.map(function (l) { return { item_id: l.item_id, name: l.name, qty: l.qty, location_id: l.location_id }; }) };
    S.today.list.unshift(rec);
    S.today.parcels += 1; S.today.units += d.units;
    S.last = rec;
    camFlag('hit');
    S.held = null; S.heldNote = null; S.heldSlip = null;
    // The flash carries the running count, so the total is visible without looking down.
    S.flash = { text: linesText(rec.lines), trk: d.tracking || T('js.pack.no_label'), n: S.today.parcels };
    clearTimeout(flashTimer);
    flashTimer = setTimeout(function () { S.flash = null; renderCam(); }, 900);   // a caption, not a cover: the next label can be scanned straight away
    QP.lock(); QP.success();
    render();
    pulse($('pkLast'));     // Last scanned keeps the confirmation after the caption has gone
  }

  function undo(rec) {
    if (!rec || S.busy) return;
    S.busy = true;
    post(D.api.cancel, { order_id: rec.order_id, undo: 1 }).then(function (d) {
      S.busy = false;
      if (!d.ok) { QP.error(); toast(d.error || T('js.pack.err_undo'), { err: true }); render(); return; }
      (d.returned || []).forEach(function (r) {
        var it = items[r.item_id];
        if (it && it.loc.id === r.location_id && r.left_here != null) it.loc.qty = r.left_here;
      });
      var i = S.today.list.indexOf(rec);
      if (i >= 0) S.today.list.splice(i, 1);
      S.today.parcels = Math.max(0, S.today.parcels - 1);
      S.today.units = Math.max(0, S.today.units - rec.lines.reduce(function (a, l) { return a + l.qty; }, 0));
      if (S.last === rec) S.last = null;
      if (rec.tracking && rec.tracking === lastCode) lastDone = false;   // scanning it again is allowed now
      QP.tick();
      toast(T('js.pack.undone', { what: linesText(rec.lines) }));
      if (S.sheet && S.sheet.type === 'today') renderSheet();
      render();
    }).catch(function () { S.busy = false; QP.error(); toast(T('js.pack.offline_undo'), { err: true }); render(); });
  }

  // ---------- sheets (the camera is paused while one is open) ----------
  function openSheet(sh) { S.sheet = sh; pauseCam(); renderSheet(); renderCam(); }
  function closeSheet() {
    S.sheet = null; sheetEl.innerHTML = '';
    // Whatever is still in front of the lens is the label we just dealt with: keep
    // it suppressed until it has been away for the guard window.
    lastSeen = Date.now();
    resumeCam(); renderCam();
  }

  function chip(act, label, qty, on, attrs, disabled) {
    return '<button type="button" class="qp-chip' + (on ? ' on' : '') + '" data-act="' + act + '" ' + attrs +
           (disabled ? ' disabled' : '') + '>' + esc(label) + (qty != null ? ' <small>' + qty + '</small>' : '') + '</button>';
  }

  function renderSheet() {
    var sh = S.sheet;
    if (!sh) { sheetEl.innerHTML = ''; return; }
    if (sh.type === 'dupalert') { sheetEl.innerHTML = ''; return; }   // QP.dupAlert draws its own full screen
    var h = '', paused = '<span class="pk-paused">' + QP.icon('pause') + ' ' + esc(T('js.pack.cam_paused')) + '</span>';
    if (sh.type === 'rack') {
      h = paused + '<div class="pk-band err"><span class="pk-badge">' + QP.icon('qr') + '</span><div><h2>' + esc(T('js.pack.rack_h')) + '</h2>' +
          '<p>' + esc(T('js.pack.rack_p')) + '</p></div></div>' +
          '<div class="qp-acts"><button type="button" class="btn primary" data-act="close">' + esc(T('js.pack.keep_scanning')) + '</button></div>';
    } else if (sh.type === 'short') {
      var it = items[sh.s.item_id];
      h = paused + '<div class="pk-band warn"><span class="pk-badge">' + QP.icon('alert') + '</span><div><h2>' + esc(T('js.pack.short_h', { loc: sh.s.label, n: sh.s.have })) + '</h2>' +
          '<p>' + esc(T('js.pack.short_p', { n: sh.s.need })) + '</p></div></div>';
      if (it && it.from.length) {
        h += '<div><div class="pk-lbl">' + esc(T('js.pack.take_from')) + '</div><div class="qp-chips">' + it.from.map(function (l) {
              return chip('sh-from', l.label, l.qty, l.id === sh.from, 'data-loc="' + l.id + '"', l.qty <= 0);
            }).join('') + '</div></div>' +
            '<div><div class="pk-lbl">' + esc(T('js.pack.how_many')) + '</div><div class="qp-chips">' + [10, 20, 40].map(function (q) {   // 40 = a full rack
              return chip('sh-q', '+' + q, null, q === sh.q, 'data-q="' + q + '"', false);
            }).join('') + '</div></div>' +
            (function () {
              // The same before → after the Refill confirm shows, once a shelf is chosen.
              var f = it.from.filter(function (l) { return l.id === sh.from; })[0];
              if (!f) return '<p class="note">' + esc(T('js.pack.choose_from')) + '</p>';
              if (sh.q > f.qty) return '<p class="qp-err">' + esc(T('js.pack.only_at', { n: f.qty, loc: f.label })) + '</p>';
              return '<div class="rf-cf">' +
                '<div class="rf-cf-row"><span class="k">' + esc(T('js.pack.from')) + '</span><b>' + esc(f.label) + '</b><span class="n">' + f.qty + ' → <b>' + (f.qty - sh.q) + '</b></span></div>' +
                '<div class="rf-cf-arrow">' + QP.icon('down') + ' ' + sh.q + '</div>' +
                '<div class="rf-cf-row"><span class="k">' + esc(T('js.pack.to')) + '</span><b>' + esc(sh.s.label) + '</b><span class="n">' + sh.s.have + ' → <b>' + (sh.s.have + sh.q) + '</b></span></div></div>';
            })() +
            (sh.err ? '<p class="qp-err">' + esc(sh.err) + '</p>' : '') +
            '<div class="qp-acts"><button type="button" class="btn primary" data-act="sh-go"' + (sh.from ? '' : ' disabled') + '>' +
              esc(T('js.pack.move_pack', { n: sh.q })) + '</button>' +
            '<button type="button" class="btn" data-act="close">' + esc(T('js.pack.skip')) + '</button></div>';
      } else {
        h += '<p class="note">' + esc(T('js.pack.no_other_stock')) + '</p>' +
             '<div class="qp-acts"><button type="button" class="btn" data-act="close">' + esc(T('common.close')) + '</button></div>';
      }
    } else if (sh.type === 'stale') {
      h = '<div class="pk-band err"><span class="pk-badge">' + QP.icon('refresh') + '</span><div><h2>' + esc(T('js.pack.stale_h')) + '</h2><p>' + esc(sh.msg) + '</p></div></div>' +
          '<div class="qp-acts"><button type="button" class="btn primary" data-act="reload">' + esc(T('js.pack.reload')) + '</button>' +
          '<button type="button" class="btn" data-act="close">' + esc(T('common.close')) + '</button></div>';
    } else if (sh.type === 'type') {
      h = '<h2>' + esc(T('js.pack.type_h')) + '</h2>' +
          '<label class="qp-field">' + esc(T('js.pack.tracking')) +
          '<input type="text" id="pkTyped" class="pk-mono" autocomplete="off" autocapitalize="characters" placeholder="JTTH…" value="' + esc(sh.val || '') + '"></label>' +
          '<button type="button" class="btn" data-act="photo">' + (sh.slip ? QP.icon('tick') + ' ' + esc(T('js.pack.photo_added')) : QP.icon('camera') + ' ' + esc(T('js.pack.add_photo'))) + '</button>' +
          (sh.err ? '<p class="qp-err">' + esc(sh.err) + '</p>' : '') +
          '<div class="qp-acts"><button type="button" class="btn primary" data-act="type-go">' + esc(T('js.pack.use_number')) + '</button>' +
          '<button type="button" class="btn" data-act="rescan">' + QP.icon('scan') + ' ' + esc(T('common.scan')) + '</button></div>';
    } else if (sh.type === 'nolabel') {
      var s = src();
      h = '<h2>' + esc(T('js.pack.nolabel_h')) + '</h2><p>' + esc(linesText(boxLines())) + ' · ' + esc(s.label) +
          '</p><p class="note">' + esc(T('js.pack.nolabel_note')) + '</p>' +
          '<label class="qp-field">' + esc(T('common.note')) +
          '<input type="text" id="pkNote" maxlength="120"' + (s.prompt_note ? ' required' : '') + ' placeholder="' + esc(T('js.pack.note_ph')) + '" value="' + esc(sh.val || '') + '"></label>' +
          (sh.err ? '<p class="qp-err">' + esc(sh.err) + '</p>' : '') +
          '<div class="qp-acts"><button type="button" class="btn primary" data-act="nolabel-go">' + esc(T('js.pack.pack')) + '</button>' +
          '<button type="button" class="btn" data-act="close">' + esc(T('common.cancel')) + '</button></div>';
    } else if (sh.type === 'src') {
      h = '<h2>' + esc(T('common.source')) + '</h2><div class="pk-srclist">' + D.sources.map(function (s) {
            return '<button type="button" class="pk-srcrow' + (s.label === S.source ? ' on' : '') + '" data-act="src-pick" data-src="' + esc(s.label) + '">' +
                   srcMark(s) + '<b>' + esc(s.label) + '</b>' +
                   '<small>' + esc(T(s.require_tracking ? 'js.pack.label_required' : 'js.pack.label_optional')) + '</small></button>';
          }).join('') + '</div>';
    } else if (sh.type === 'today') {
      var list = S.today.list, tot = {}, order = [];
      list.forEach(function (p) { p.lines.forEach(function (l) {
        if (!(l.item_id in tot)) { tot[l.item_id] = 0; order.push(l); }
        tot[l.item_id] += l.qty;
      }); });
      order.sort(function (a, b) { return tot[b.item_id] - tot[a.item_id]; });
      var top = order.length ? tot[order[0].item_id] : 1;
      var sum = order.length ? '<ul class="pk-sum">' + order.map(function (l) {
            var it = items[l.item_id] || {}, n = tot[l.item_id];
            return '<li style="--sc:' + esc(it.color || '#1F2228') + '"><span class="n"><span class="sc-dot"></span>' + esc(it.name || l.name) + '</span>' +
                   '<span class="bar"><i style="width:' + Math.max(4, Math.round(n / top * 100)) + '%"></i></span><b>' + n + '</b></li>';
          }).join('') + '</ul>' : '';
      var row = function (p, i) {
        return '<div class="pk-li"><span class="t">' + esc(hhmm(p.packed_at)) + '</span>' +
               '<span class="w"><b>' + esc(linesText(p.lines)) + '</b><code>' + esc(p.tracking || T('js.pack.no_label')) + ' · ' + esc(p.source) +
               (p.who ? ' · ' + esc(p.who) : '') + '</code></span>' +
               '<button type="button" class="btn sm" data-act="undo-i" data-i="' + i + '">' + esc(T('common.undo')) + '</button></div>';
      };
      h = '<div class="pk-sheethead"><h2>' + esc(T('js.pack.history')) + '<small>' + esc(T('common.today')) + ' · ' + esc(T('common.parcels', { n: S.today.parcels })) +
          ' · ' + esc(T('common.units', { n: S.today.units })) + '</small></h2>' +
          '<button type="button" class="btn sm" data-act="close">' + esc(T('common.close')) + '</button></div>' + sum +
          '<div class="pk-list">' + (list.length ? sessions(list).map(function (g) {
            return '<div class="pk-sess">' + esc(g.span) + ' · ' + esc(T('common.parcels', { n: g.rows.length })) + '</div>' +
                   g.rows.map(function (r) { return row(r.p, r.i); }).join('');
          }).join('') : '<p class="note">' + esc(T('js.pack.nothing_yet')) + '</p>') + '</div>' +
          '<p class="note">' + esc(T('js.pack.history_note')) + '</p>';
    }
    sheetEl.innerHTML = '<div class="qp-scrim" data-act="scrim"><div class="qp-sheet" role="dialog" aria-modal="true">' + h + '</div></div>';
    var f = sheetEl.querySelector('#pkTyped, #pkNote');
    if (f) setTimeout(function () { f.focus(); }, 30);
  }

  // ---------- toast ----------
  var toastTimer = null;
  function toast(text, o) {
    o = o || {};
    clearTimeout(toastTimer);
    toastEl.innerHTML = '<div class="qp-toast pk-toast' + (o.err ? ' err' : '') + '" role="status"><span>' + esc(text) + '</span></div>';
    toastTimer = setTimeout(function () { toastEl.innerHTML = ''; }, o.err ? 5000 : 3500);
  }

  // ---------- rendering ----------
  function srcMark(s) {
    return s.icon ? '<img class="sl-i" src="' + esc(s.icon) + '" alt="">'
                  : '<span class="dot" style="background:' + esc(s.color || '#999') + '"></span>';
  }
  function renderTop() {
    var s = src();
    app.querySelector('.pk-src .t').textContent = s.label || T('common.source');
    app.querySelector('.pk-src .sl').innerHTML = srcMark(s);
  }

  function renderCam() {
    var ls = boxLines(), cam = $('pkCam');
    cam.classList.toggle('paused', !!S.sheet);
    cam.classList.toggle('off', S.camera === 'blocked');
    cam.setAttribute('aria-busy', S.busy ? 'true' : 'false');
    var say;
    if (S.camera === 'blocked') say = esc(T('js.pack.cam_off')) + '<small>' + esc(T('js.pack.cam_off_hint')) + '</small>';
    else if (S.sheet) say = esc(T('js.pack.cam_paused'));
    else if (S.busy) say = esc(T('js.pack.packing'));
    else if (S.flash) say = QP.icon('tick') + ' ' + esc(T('js.pack.packed_caption', { what: S.flash.text }));
    else if (S.held) say = '';
    else if (ls.length) say = esc(T('js.pack.scan_label')) + '<small>' + esc(T('js.pack.packs', { what: linesText(ls) })) + '</small>';
    else if (!order.length) say = esc(T('js.pack.no_items'));
    else say = esc(T('js.pack.scan_label')) + '<small>' + esc(T('js.pack.tap_first')) + '</small>';
    sayEl.innerHTML = say;
    sayEl.classList.toggle('ok', !!S.flash && !S.busy && !S.sheet && S.camera !== 'blocked');

    var over = '';
    if (S.held && !S.sheet) {
      over += '<div class="pk-held"><p>' + esc(T('js.pack.held_label')) + ' <code>' + esc(short(S.held)) + '</code> · ' + esc(T('js.pack.held_hint')) +
              (S.heldNote ? '<br><small>' + esc(S.heldNote) + '</small>' : '') + '</p>' +
              '<button type="button" class="btn primary" data-act="held-pack"' + (ls.length ? '' : ' disabled') + '>' + esc(T('js.pack.pack')) + '</button>' +
              '<button type="button" class="btn" data-act="held-drop" aria-label="' + esc(T('js.pack.drop_label')) + '">' + QP.icon('x') + '</button></div>';
    } else if (!src().require_tracking && !S.sheet && !S.busy) {
      over += '<button type="button" class="pk-nolabel" data-act="nolabel"' + (ls.length ? '' : ' disabled') + '>' + esc(T('js.pack.nolabel_btn')) + '</button>';
    }
    overEl.innerHTML = over;
  }

  function renderTiles() {
    $('pkTiles').innerHTML = order.map(function (id) {
      var it = items[id], q = S.box[id] || 0, low = it.loc.qty < D.low;
      var where = esc(it.loc.label);
      return '<div class="pk-tile' + (q ? ' sel' : '') + (low ? ' low' : '') + (!it.loc.is_bay ? ' offbay' : '') + '"' +
        (it.color ? ' style="--sc:' + esc(it.color) + '"' : '') + '>' +
        '<button type="button" class="main" data-act="tile" data-id="' + id + '" aria-label="' + esc(it.name) + (q ? ', ' + esc(T('js.pack.in_box_n', { n: q })) : '') + '">' +
          '<span class="nm">' + esc(it.name) + '</span><span class="rk">' + where + '</span>' +
          '<span class="pk-q">' + (+it.loc.qty || 0) + '<small>' + esc(T('js.pack.left')) + '</small></span></button>' +
        (q ? '<div class="step"><button type="button" data-act="sub" data-id="' + id + '" aria-label="' + esc(T('js.pack.remove_one')) + '">' + QP.icon('minus') + '</button>' +
             '<b>×' + q + '</b><button type="button" data-act="plus" data-id="' + id + '" aria-label="' + esc(T('js.pack.add_one')) + '">' + QP.icon('plus') + '</button></div>' : '') +
      '</div>';
    }).join('');
    var ls = boxLines();
    var sum = $('pkSum');
    sum.textContent = ls.length ? linesText(ls) : T('js.pack.tap_each');
    sum.classList.toggle('empty', !ls.length);
    $('pkClear').hidden = !ls.length;
  }

  // Last scanned: the parcel this screen just packed (Undo right here) or, after a reload, the
  // newest one this person packed today — shown without Undo; Scan history has that.
  function lastMine() {
    for (var i = 0; i < S.today.list.length; i++) if (S.today.list[i].who === D.me) return S.today.list[i];
    return null;
  }
  function renderStrip() {
    var l = S.last || lastMine();
    $('pkLast').innerHTML = '<span class="txt"><span class="pk-lbl">' + esc(T('js.pack.last')) + '</span>' + (l
        ? '<b>' + esc(linesText(l.lines)) + '</b><code>' + esc(l.tracking ? short(l.tracking) : T('js.pack.no_label')) + ' · ' + esc(hhmm(l.packed_at)) + '</code>'
        : '<span class="idle">' + esc(T('js.pack.nothing_yet_short')) + '</span>') + '</span>' +
      (S.last ? '<button type="button" class="btn sm" data-act="undo-last">' + esc(T('common.undo')) + '</button>' : '');
    $('pkToday').innerHTML = '<span class="pk-lbl">' + esc(T('js.pack.history')) + '</span><span class="n">' + esc(T('js.pack.today_n', { n: '\u0000' })).replace('\u0000', '<b>' + S.today.parcels + '</b>') + '</span>' + QP.icon('chevron');
  }

  function render() { renderTop(); renderCam(); renderTiles(); renderStrip(); }

  // ---------- events ----------
  // The camera overlay sits inside #pkApp, so the app listener covers it — a
  // second listener there ran every overlay tap twice (two packs of one parcel).
  app.addEventListener('click', onClick);
  sheetEl.addEventListener('click', onClick);
  function onClick(e) {
    var el = e.target.closest('[data-act]');
    if (!el || el.disabled) return;
    var act = el.dataset.act, id = +el.dataset.id, sh = S.sheet;
    if (act === 'scrim') { if (e.target === el) closeSheet(); return; }
    switch (act) {
      case 'tile':                                       // any mix: a tap always adds one
      case 'plus': S.box[id] = (S.box[id] || 0) + 1; QP.tick(); render(); break;
      case 'sub': S.box[id] = Math.max(0, (S.box[id] || 0) - 1); if (!S.box[id]) delete S.box[id]; QP.tick(); render(); break;
      case 'clear': S.box = {}; render(); break;
      case 'src': openSheet({ type: 'src' }); break;
      case 'src-pick': S.source = el.dataset.src; save('pk.source', S.source); closeSheet(); render(); break;
      case 'type': openSheet({ type: 'type' }); break;
      case 'rescan':
        // Back to the live camera, ready for the label still in view: a code that wasn't
        // packed reads at once. A packed one keeps its 5 s guard, so it can't ring the stop sign.
        closeSheet();
        if (!lastDone) lastCode = null;
        break;
      case 'photo': $('pkSlipFile').click(); break;
      case 'type-go': {
        var v = ($('pkTyped').value || '').trim().toUpperCase();
        if (v.length < 6) { sh.val = v; sh.err = T('js.pack.err_full_tracking'); QP.error(); renderSheet(); break; }
        var slip = sh.slip || null;
        S.sheet = null; sheetEl.innerHTML = ''; resumeCam();
        handleCode(v, { typed: true, slip: slip });
        break;
      }
      case 'nolabel': openSheet({ type: 'nolabel' }); break;
      case 'nolabel-go': {
        var note = ($('pkNote').value || '').trim();
        if (src().prompt_note && !note) { sh.err = T('js.pack.err_note'); sh.val = note; renderSheet(); break; }
        var lsn = boxLines();
        closeSheet();
        if (lsn.length) pack(null, lsn, { note: note });
        break;
      }
      case 'held-pack': { var lh = boxLines(); if (S.held && lh.length) pack(S.held, lh, { slip: S.heldSlip, force: S.heldForce }); break; }
      case 'held-drop': S.held = null; S.heldNote = null; S.heldSlip = null; render(); break;
      case 'undo-last': undo(S.last); break;
      case 'today': openSheet({ type: 'today' }); break;
      case 'undo-i': undo(S.today.list[+el.dataset.i]); break;
      case 'close': closeSheet(); break;
      case 'reload': location.reload(); break;
      case 'sh-from': sh.from = +el.dataset.loc; sh.err = null; renderSheet(); break;
      case 'sh-q': sh.q = +el.dataset.q; sh.err = null; renderSheet(); break;
      case 'sh-go': {
        var it = items[sh.s.item_id];
        el.disabled = true;
        post(D.api.move, { item_id: it.id, from_id: sh.from, to_id: sh.s.location_id, qty: sh.q }).then(function (r) {
          if (!r.ok) { sh.err = r.error || T('js.pack.err_move'); QP.error(); renderSheet(); return; }
          it.loc.qty = r.move.to.after;
          it.from.forEach(function (l) { if (l.id === r.move.from.id) l.qty = r.move.from.after; });
          var again = sh; closeSheet();
          toast(T('js.pack.moved', { n: r.move.qty, loc: r.move.to.label }));
          pack(again.trk, again.ls, again.o);   // the same parcel, no rescan
        }).catch(function () { sh.err = T('js.pack.offline_move'); renderSheet(); });
        break;
      }
    }
  }

  $('pkSlipFile').addEventListener('change', function () {
    var f = this.files && this.files[0];
    if (!f || !S.sheet || S.sheet.type !== 'type') return;
    var sh = S.sheet;
    sh.val = ($('pkTyped') || {}).value || sh.val || '';
    var fd = new FormData(); fd.append('csrf', D.csrf); fd.append('slip', f);
    fetch(D.api.slip, { method: 'POST', credentials: 'same-origin', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d.ok) sh.slip = d.path; else sh.err = d.error || T('js.pack.err_photo'); if (S.sheet === sh) renderSheet(); })
      .catch(function () { sh.err = T('js.pack.err_photo'); if (S.sheet === sh) renderSheet(); });
    this.value = '';
  });

  document.addEventListener('keydown', function (e) {
    if (S.sheet && S.sheet.type === 'dupalert') return;               // only its two buttons close it
    if (e.key === 'Escape' && S.sheet) { closeSheet(); return; }
    if (e.key !== 'Enter') return;
    if (e.target.id === 'pkTyped') { e.preventDefault(); sheetEl.querySelector('[data-act="type-go"]').click(); }
    if (e.target.id === 'pkNote') { e.preventDefault(); sheetEl.querySelector('[data-act="nolabel-go"]').click(); }
  });

  // The pack area sits above the tab bar; size it to the bar actually rendered.
  // This script runs before footer_html() has printed the bar, so measure once the
  // page has finished parsing (and again on rotate / resize).
  function fitToNav() {
    var nav = document.querySelector('.bottomnav');
    if (!nav) return;                                  // keep the CSS fallback
    var h = getComputedStyle(nav).display !== 'none' ? nav.getBoundingClientRect().height : 0;
    document.documentElement.style.setProperty('--pk-nav', h + 'px');
  }
  window.addEventListener('resize', fitToNav);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fitToNav);
  else fitToNav();

  render();
  startCam();

  // Test hook: drive camera reads (including rapid repeats) without a camera.
  window.__packTest = { handleCode: handleCode, state: S, items: items, render: render,
                        guard: function () { return { lastCode: lastCode, lastSeen: lastSeen, lastDone: lastDone }; } };
})();
