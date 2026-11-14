/* Pack — Single orders and Group orders on one screen.
 *
 * Every code the camera reads, every typed tracking number and every test goes
 * through handleCode(). The rules, in the order they apply:
 *
 *   1. The same label still in front of the camera is not a new scan. The reader
 *      decodes ~10×/s; a repeat within the guard window is ignored and pushes the
 *      window out while the label stays in frame. After a FAILED pack the window is
 *      short (1.5s), so showing the same label again works without a 5s wait.
 *   2. While a sheet is open the camera is paused and nothing packs.
 *   3. A rack QR is refused with a sheet. It never changes the box — in Single
 *      orders a stray rack code would otherwise change every parcel after it.
 *   4. An empty box holds the label at the top of the camera until the contents are
 *      tapped and Pack is pressed. A second label replaces it, and says so.
 *   5. Otherwise the scan IS the confirm: the parcel packs straight away.
 *
 * The box always starts empty on page load (the camera is live as soon as it opens,
 * and a remembered recipe plus a label in view would be a parcel nobody meant).
 * Mode and source ARE remembered per phone.
 *
 * Sound and colour carry every result; iPhones ignore vibration.
 */
(function () {
  var app = document.getElementById('pkApp');
  if (!app) return;
  var D = JSON.parse(document.getElementById('pkData').textContent);
  var esc = QP.esc;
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
    mode: load('pk.mode', 'single') === 'group' ? 'group' : 'single',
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
        catch (e) { return { ok: false, error: 'Couldn’t pack. Try again.' }; }
      });
    });
  }

  // ---------- camera ----------
  var qr = null;
  function startCam() {
    if (!window.Html5Qrcode) { S.camera = 'blocked'; S.camErr = 'Scanner didn’t load. Reload.'; renderCam(); return; }
    try {
      qr = new Html5Qrcode('pkReader', { verbose: false, experimentalFeatures: { useBarCodeDetectorIfSupported: true } });
      qr.start({ facingMode: 'environment' }, { fps: 15 },
        function (text) { handleCode(text); }, function () {})
        .then(function () { S.camera = 'on'; if (S.sheet) pauseCam(); renderCam(); })
        .catch(function (e) { S.camera = 'blocked'; S.camErr = String((e && e.message) || e || ''); renderCam(); });
    } catch (e) { S.camera = 'blocked'; S.camErr = String(e); renderCam(); }
  }
  function pauseCam()  { try { if (qr && S.camera === 'on') qr.pause(true); } catch (e) {} }
  function resumeCam() { try { if (qr && S.camera === 'on') qr.resume(); } catch (e) {} }

  // ---------- the one entry point ----------
  var REPEAT_MS = 5000, AFTER_FAIL_MS = 1500;
  var lastCode = null, lastAt = 0, guardMs = REPEAT_MS;

  function handleCode(raw, opts) {
    opts = opts || {};
    var code = String(raw == null ? '' : raw).trim();
    if (!code) return 'empty';
    var now = Date.now();
    if (!opts.typed && code === lastCode && now - lastAt < guardMs) { lastAt = now; return 'repeat'; }
    if (S.sheet || S.busy) { if (code === lastCode) lastAt = now; return 'paused'; }
    if (!opts.typed) { lastCode = code; lastAt = now; guardMs = REPEAT_MS; }

    if (isRackCode(code)) { camFlag('miss'); QP.error(); openSheet({ type: 'rack' }); return 'rack'; }

    var ls = boxLines();
    if (!ls.length) {
      S.heldNote = (S.held && S.held !== code) ? 'Replaced ' + short(S.held) : null;
      S.held = code; S.heldSlip = opts.slip || null; S.heldForce = false;
      camFlag('hit'); QP.lock(); render();
      checkHeld(code);
      return 'held';
    }
    pack(code, ls, { slip: opts.slip || null });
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
      onSame: function () { S.sheet = null; lastAt = Date.now(); resumeCam(); if (onSame) onSame(); render(); },
      onDifferent: function () { S.sheet = null; lastAt = Date.now(); resumeCam(); if (onDifferent) onDifferent(); render(); }
    });
  }

  // A label held at the top (scanned before the contents were tapped) is checked
  // straight away — first against today's list on this phone (instant), then the
  // server, which knows every parcel ever packed.
  function checkHeld(code) {
    var mine = S.today.list.filter(function (p) { return p.tracking === code; })[0];
    if (mine) {
      heldIsDup(code, {
        tracking: code, status_label: 'Packed', when: mine.packed_at, who: mine.who, source: mine.source,
        summary: mine.lines.map(function (l) { return l.qty + ' × ' + l.name; }).join(', '),
        message: 'Packed today · Order #' + mine.order_id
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
      tracking: tracking, source: S.source, mode: S.mode, lines: ls,
      note: o.note || '', slip_image: o.slip || '', allow_duplicate: o.force ? 1 : 0
    }).then(function (d) {
      S.busy = false;
      if (d.ok) { packed(d); return d; }
      guardMs = AFTER_FAIL_MS;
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
      else { toast(d.error || 'Couldn’t pack.', { err: true }); render(); }
      return d;
    }).catch(function () {
      S.busy = false; guardMs = AFTER_FAIL_MS; camFlag('miss'); QP.error();
      toast('Offline. Nothing packed.', { err: true }); render();
    });
  }

  function packed(d) {
    guardMs = REPEAT_MS;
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
    if (S.mode === 'group') S.box = {};
    // The flash carries the running count, so the total is visible without looking down.
    S.flash = { text: linesText(rec.lines), trk: d.tracking || 'No label', n: S.today.parcels };
    clearTimeout(flashTimer);
    flashTimer = setTimeout(function () { S.flash = null; renderCam(); }, 900);   // a caption, not a cover: the next label can be scanned straight away
    QP.lock(); QP.success();
    render();
  }

  function undo(rec) {
    if (!rec || S.busy) return;
    S.busy = true;
    post(D.api.cancel, { order_id: rec.order_id, undo: 1 }).then(function (d) {
      S.busy = false;
      if (!d.ok) { QP.error(); toast(d.error || 'Couldn’t undo.', { err: true }); render(); return; }
      (d.returned || []).forEach(function (r) {
        var it = items[r.item_id];
        if (it && it.loc.id === r.location_id && r.left_here != null) it.loc.qty = r.left_here;
      });
      var i = S.today.list.indexOf(rec);
      if (i >= 0) S.today.list.splice(i, 1);
      S.today.parcels = Math.max(0, S.today.parcels - 1);
      S.today.units = Math.max(0, S.today.units - rec.lines.reduce(function (a, l) { return a + l.qty; }, 0));
      if (S.last === rec) S.last = null;
      QP.tick();
      toast('Undone · ' + linesText(rec.lines));
      if (S.sheet && S.sheet.type === 'today') renderSheet();
      render();
    }).catch(function () { S.busy = false; QP.error(); toast('Offline. Nothing changed.', { err: true }); render(); });
  }

  // ---------- sheets (the camera is paused while one is open) ----------
  function openSheet(sh) { S.sheet = sh; pauseCam(); renderSheet(); renderCam(); }
  function closeSheet() {
    S.sheet = null; sheetEl.innerHTML = '';
    // Whatever is still in front of the lens is the label we just dealt with: keep
    // it suppressed until it has been away for the guard window.
    lastAt = Date.now();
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
    var h = '', paused = '<span class="pk-paused">' + QP.icon('pause') + ' Camera paused</span>';
    if (sh.type === 'rack') {
      h = paused + '<div class="pk-band err"><span class="pk-badge">' + QP.icon('qr') + '</span><div><h2>Rack label</h2>' +
          '<p>Scan the shipping label instead.</p></div></div>' +
          '<div class="qp-acts"><button type="button" class="btn primary" data-act="close">Keep scanning</button></div>';
    } else if (sh.type === 'short') {
      var it = items[sh.s.item_id];
      h = paused + '<div class="pk-band warn"><span class="pk-badge">' + QP.icon('alert') + '</span><div><h2>' + esc(sh.s.label) + ' has ' + sh.s.have + ' left</h2>' +
          '<p>Needs ' + sh.s.need + '. Refill to pack this parcel.</p></div></div>';
      if (it && it.from.length) {
        h += '<div><div class="pk-lbl">Take from</div><div class="qp-chips">' + it.from.map(function (l) {
              return chip('sh-from', l.label, l.qty, l.id === sh.from, 'data-loc="' + l.id + '"', l.qty <= 0);
            }).join('') + '</div></div>' +
            '<div><div class="pk-lbl">How many</div><div class="qp-chips">' + [10, 20, 40].map(function (q) {   // 40 = a full rack
              return chip('sh-q', '+' + q, null, q === sh.q, 'data-q="' + q + '"', false);
            }).join('') + '</div></div>' +
            (function () {
              // The same before → after the Refill confirm shows, once a shelf is chosen.
              var f = it.from.filter(function (l) { return l.id === sh.from; })[0];
              if (!f) return '<p class="note">Choose where to take from.</p>';
              if (sh.q > f.qty) return '<p class="qp-err">' + 'Only ' + f.qty + ' at ' + esc(f.label) + '.</p>';
              return '<div class="rf-cf">' +
                '<div class="rf-cf-row"><span class="k">From</span><b>' + esc(f.label) + '</b><span class="n">' + f.qty + ' → <b>' + (f.qty - sh.q) + '</b></span></div>' +
                '<div class="rf-cf-arrow">' + QP.icon('down') + ' ' + sh.q + '</div>' +
                '<div class="rf-cf-row"><span class="k">To</span><b>' + esc(sh.s.label) + '</b><span class="n">' + sh.s.have + ' → <b>' + (sh.s.have + sh.q) + '</b></span></div></div>';
            })() +
            (sh.err ? '<p class="qp-err">' + esc(sh.err) + '</p>' : '') +
            '<div class="qp-acts"><button type="button" class="btn primary" data-act="sh-go"' + (sh.from ? '' : ' disabled') + '>' +
              'Move ' + sh.q + ' and pack</button>' +
            '<button type="button" class="btn" data-act="close">Skip</button></div>';
      } else {
        h += '<p class="note">No other stock to refill from.</p>' +
             '<div class="qp-acts"><button type="button" class="btn" data-act="close">Close</button></div>';
      }
    } else if (sh.type === 'stale') {
      h = '<div class="pk-band err"><span class="pk-badge">' + QP.icon('refresh') + '</span><div><h2>Something changed</h2><p>' + esc(sh.msg) + '</p></div></div>' +
          '<div class="qp-acts"><button type="button" class="btn primary" data-act="reload">Reload</button>' +
          '<button type="button" class="btn" data-act="close">Close</button></div>';
    } else if (sh.type === 'type') {
      h = '<h2>Label won’t scan?</h2>' +
          '<label class="qp-field">Tracking number' +
          '<input type="text" id="pkTyped" class="pk-mono" autocomplete="off" autocapitalize="characters" placeholder="JTTH…" value="' + esc(sh.val || '') + '"></label>' +
          '<button type="button" class="btn" data-act="photo">' + (sh.slip ? QP.icon('tick') + ' Photo added' : QP.icon('camera') + ' Add label photo') + '</button>' +
          (sh.err ? '<p class="qp-err">' + esc(sh.err) + '</p>' : '') +
          '<div class="qp-acts"><button type="button" class="btn primary" data-act="type-go">Use number</button>' +
          '<button type="button" class="btn" data-act="close">Cancel</button></div>';
    } else if (sh.type === 'nolabel') {
      var s = src();
      h = '<h2>Pack without a label</h2><p>' + esc(linesText(boxLines())) + ' · ' + esc(s.label) +
          '</p><p class="note">Count can’t verify it without a tracking number.</p>' +
          '<label class="qp-field">Note' +
          '<input type="text" id="pkNote" maxlength="120"' + (s.prompt_note ? ' required' : '') + ' placeholder="Walk-in, LINE order" value="' + esc(sh.val || '') + '"></label>' +
          (sh.err ? '<p class="qp-err">' + esc(sh.err) + '</p>' : '') +
          '<div class="qp-acts"><button type="button" class="btn primary" data-act="nolabel-go">Pack</button>' +
          '<button type="button" class="btn" data-act="close">Cancel</button></div>';
    } else if (sh.type === 'src') {
      h = '<h2>Source</h2><div class="pk-srclist">' + D.sources.map(function (s) {
            return '<button type="button" class="pk-srcrow' + (s.label === S.source ? ' on' : '') + '" data-act="src-pick" data-src="' + esc(s.label) + '">' +
                   srcMark(s) + '<b>' + esc(s.label) + '</b>' +
                   '<small>' + (s.require_tracking ? 'Label required' : 'Label optional') + '</small></button>';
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
      h = '<div class="pk-sheethead"><h2>Today · ' + S.today.parcels + ' parcels · ' + S.today.units + ' units</h2>' +
          '<button type="button" class="btn sm" data-act="close">Close</button></div>' + sum +
          '<div class="pk-list">' + (list.length ? list.map(function (p, i) {
            return '<div class="pk-li"><span class="t">' + esc(hhmm(p.packed_at)) + '</span>' +
                   '<span class="w"><b>' + esc(linesText(p.lines)) + '</b><code>' + esc(p.tracking || 'No label') + ' · ' + esc(p.source) +
                   (p.who ? ' · ' + esc(p.who) : '') + '</code></span>' +
                   '<button type="button" class="btn sm" data-act="undo-i" data-i="' + i + '">Undo</button></div>';
          }).join('') : '<p class="note">Nothing packed yet.</p>') + '</div>' +
          '<p class="note">Undo returns units to their rack. Customer returns: Orders → Returned.</p>';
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
    app.querySelector('.pk-src .t').textContent = s.label || 'Source';
    app.querySelector('.pk-src .sl').innerHTML = srcMark(s);
    app.querySelectorAll('.pk-seg button').forEach(function (b) {
      var on = b.dataset.mode === S.mode;
      b.classList.toggle('on', on); b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
  }

  function renderCam() {
    var ls = boxLines(), cam = $('pkCam');
    cam.classList.toggle('paused', !!S.sheet);
    cam.classList.toggle('off', S.camera === 'blocked');
    cam.setAttribute('aria-busy', S.busy ? 'true' : 'false');
    var say;
    if (S.camera === 'blocked') say = 'Camera is off<small>Allow camera access, or tap ? to type the number.</small>';
    else if (S.sheet) say = 'Camera paused';
    else if (S.busy) say = 'Packing…';
    else if (S.flash) say = QP.icon('tick') + ' Packed · ' + esc(S.flash.text);
    else if (S.held) say = '';
    else if (ls.length) say = 'Scan the shipping label<small>Packs ' + esc(linesText(ls)) + '</small>';
    else say = 'Scan the shipping label<small>' + (S.mode === 'single' ? 'Tap the item first' : 'Tap what’s in this box first') + '</small>';
    sayEl.innerHTML = say;
    sayEl.classList.toggle('ok', !!S.flash && !S.busy && !S.sheet && S.camera !== 'blocked');

    var over = '';
    if (S.held && !S.sheet) {
      over += '<div class="pk-held"><p>Label <code>' + esc(short(S.held)) + '</code> · tap what’s inside, then Pack' +
              (S.heldNote ? '<br><small>' + esc(S.heldNote) + '</small>' : '') + '</p>' +
              '<button type="button" class="btn primary" data-act="held-pack"' + (ls.length ? '' : ' disabled') + '>Pack</button>' +
              '<button type="button" class="btn" data-act="held-drop" aria-label="Drop this label">' + QP.icon('x') + '</button></div>';
    } else if (!src().require_tracking && !S.sheet && !S.busy) {
      over += '<button type="button" class="pk-nolabel" data-act="nolabel"' + (ls.length ? '' : ' disabled') + '>Pack without label</button>';
    }
    overEl.innerHTML = over;
  }

  function renderTiles() {
    $('pkTiles').innerHTML = order.map(function (id) {
      var it = items[id], q = S.box[id] || 0, low = it.loc.qty < D.low;
      var where = esc(it.loc.label);
      return '<div class="pk-tile' + (q ? ' sel' : '') + (low ? ' low' : '') + (!it.loc.is_bay ? ' offbay' : '') + '"' +
        (it.color ? ' style="--sc:' + esc(it.color) + '"' : '') + '>' +
        '<button type="button" class="main" data-act="tile" data-id="' + id + '" aria-label="' + esc(it.name) + (q ? ', ' + q + ' in the box' : '') + '">' +
          '<span class="nm">' + esc(it.name) + '</span><span class="rk">' + where + '</span>' +
          '<span class="pk-q">' + (+it.loc.qty || 0) + '<small>left</small></span></button>' +
        (q ? '<div class="step"><button type="button" data-act="sub" data-id="' + id + '" aria-label="Remove one">' + QP.icon('minus') + '</button>' +
             '<b>×' + q + '</b><button type="button" data-act="plus" data-id="' + id + '" aria-label="Add one">' + QP.icon('plus') + '</button></div>' : '') +
      '</div>';
    }).join('');
    var ls = boxLines();
    var sum = $('pkSum');
    sum.textContent = ls.length ? linesText(ls) : (S.mode === 'single' ? 'Tap an item' : 'Tap each item');
    sum.classList.toggle('empty', !ls.length);
    $('pkClear').hidden = !ls.length;
  }

  function renderStrip() {
    var l = S.last;
    $('pkLast').innerHTML = l
      ? '<span class="tick">' + QP.icon('tick') + '</span><span class="txt"><b>' + esc(linesText(l.lines)) + '</b><code>' + esc(l.tracking ? short(l.tracking) : 'No label') +
        ' · ' + esc(hhmm(l.packed_at)) + '</code></span><button type="button" class="btn sm" data-act="undo-last">Undo</button>'
      : '<span class="idle">No parcels yet</span>';
    $('pkToday').innerHTML = '<b>' + S.today.parcels + '</b><span>' + (S.today.parcels === 1 ? 'parcel' : 'parcels') + ' today</span>' + QP.icon('chevron');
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
      case 'mode':
        S.mode = el.dataset.mode; save('pk.mode', S.mode);
        if (S.mode === 'single') { var ls = boxLines(); if (ls.length > 1) { S.box = {}; S.box[ls[0].item_id] = ls[0].qty; } }
        QP.tick(); render(); break;
      case 'tile':
        if (S.mode === 'single') { if (!S.box[id]) { S.box = {}; S.box[id] = 1; } }
        else S.box[id] = (S.box[id] || 0) + 1;
        QP.tick(); render(); break;
      case 'plus': S.box[id] = (S.box[id] || 0) + 1; QP.tick(); render(); break;
      case 'sub': S.box[id] = Math.max(0, (S.box[id] || 0) - 1); if (!S.box[id]) delete S.box[id]; QP.tick(); render(); break;
      case 'clear': S.box = {}; render(); break;
      case 'src': openSheet({ type: 'src' }); break;
      case 'src-pick': S.source = el.dataset.src; save('pk.source', S.source); closeSheet(); render(); break;
      case 'type': openSheet({ type: 'type' }); break;
      case 'photo': $('pkSlipFile').click(); break;
      case 'type-go': {
        var v = ($('pkTyped').value || '').trim().toUpperCase();
        if (v.length < 6) { sh.val = v; sh.err = 'Enter the full tracking number.'; QP.error(); renderSheet(); break; }
        var slip = sh.slip || null;
        S.sheet = null; sheetEl.innerHTML = ''; resumeCam();
        handleCode(v, { typed: true, slip: slip });
        break;
      }
      case 'nolabel': openSheet({ type: 'nolabel' }); break;
      case 'nolabel-go': {
        var note = ($('pkNote').value || '').trim();
        if (src().prompt_note && !note) { sh.err = 'Add a note.'; sh.val = note; renderSheet(); break; }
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
          if (!r.ok) { sh.err = r.error || 'Couldn’t move stock.'; QP.error(); renderSheet(); return; }
          it.loc.qty = r.move.to.after;
          it.from.forEach(function (l) { if (l.id === r.move.from.id) l.qty = r.move.from.after; });
          var again = sh; closeSheet();
          toast('Moved ' + r.move.qty + ' to ' + r.move.to.label);
          pack(again.trk, again.ls, again.o);   // the same parcel, no rescan
        }).catch(function () { sh.err = 'Offline. Nothing moved.'; renderSheet(); });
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
      .then(function (d) { if (d.ok) sh.slip = d.path; else sh.err = d.error || 'Photo didn’t upload.'; if (S.sheet === sh) renderSheet(); })
      .catch(function () { sh.err = 'Photo didn’t upload.'; if (S.sheet === sh) renderSheet(); });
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
                        guard: function () { return { lastCode: lastCode, lastAt: lastAt, guardMs: guardMs }; } };
})();
