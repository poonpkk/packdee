(function () {
  var app = document.getElementById('cnApp');
  if (!app) return;

  var API = app.dataset.apiLookup, ORDERS = app.dataset.orders;
  var T = QP.t, esc = QP.esc, beep = QP.beep, errorSound = QP.error,
      lockSound = QP.lock, successSound = QP.success;

  var icon = QP.icon;
  var cam = document.getElementById('cnCam'),
      sayEl = document.getElementById('cnSay'),
      flash = document.getElementById('cnFlash'),
      flashMsg = document.getElementById('cnFlashMsg');
  var PALETTE = [];
  try { PALETTE = JSON.parse(app.dataset.palette || '[]'); } catch (e) {}
  function sc(id) { return (PALETTE.length && id) ? PALETTE[(Math.max(1, id) - 1) % PALETTE.length] : ''; }

  // Keep the screen clear of the tab bar.
  function fitNav() {
    var nav = document.querySelector('.bottomnav');
    document.documentElement.style.setProperty('--pk-nav', (nav && nav.offsetHeight ? nav.offsetHeight : 62) + 'px');
  }
  fitNav();
  window.addEventListener('resize', fitNav);

  // Camera caption: a status line (msg) over a hint line.
  var hintText = '', msgText = '', msgCls = '';
  var hint = { set textContent(t) { hintText = t; paintSay(); } };
  function paintSay() {
    sayEl.innerHTML = msgText
      ? '<b class="cn-msg ' + msgCls + '">' + esc(msgText) + '</b><small>' + esc(hintText) + '</small>'
      : esc(hintText);
  }
  function flag(cls, ms) {
    cam.classList.remove('hit', 'miss');
    cam.classList.add(cls);
    setTimeout(function () { cam.classList.remove(cls); }, ms);
  }

  var qr = null, scanning = false, busy = false;
  var counted = {};      // tracking -> {state, units, lines[]}
  var totals  = {};      // item name -> units
  var ids     = {};      // item name -> item id (for its colour)
  var order   = [];      // scanned order, newest first
  var parcels = 0, units = 0, bad = 0;

  // Same repeat handling as Pack: the reader fires ~10x/sec at whatever is
  // in front of it, and a label lingers while you move the next box into place.
  var REPEAT_MS = 5000, lastCode = null, lastCodeAt = 0;
  function stillTheSameLabel(code) {
    var now = Date.now();
    if (code === lastCode && now - lastCodeAt < REPEAT_MS) { lastCodeAt = now; return true; }
    return false;
  }

  function say(text, cls) {
    msgText = text; msgCls = cls || '';
    paintSay();
    if (cls === 'ok') flag('hit', 700); else if (cls === 'err') flag('miss', 1000);
  }

  /** The full-screen stop sign, for a box that has no business shipping. */
  function stopSign(text) {
    flashMsg.textContent = text;
    flash.classList.remove('hidden');
    errorSound();                                  // buzz + vibrate (QP.error)
    if (navigator.vibrate) navigator.vibrate([120, 60, 120, 60, 220]);
    setTimeout(function () { flash.classList.add('hidden'); busy = false; }, 1600);
  }

  function startScan() {
    if (scanning) return;
    if (!window.QP || !QP.scanner) { cam.classList.add('off'); hint.textContent = T('js.count.no_scanner'); return; }
    if (!qr) qr = QP.scanner({ host: document.getElementById('cnReader'), frame: cam.querySelector('.pk-frame'),
                               onCode: function (text) { onScan(text); } });
    qr.start()
      .then(function () { scanning = true; cam.classList.remove('off', 'paused'); })
      .catch(function (e) { cam.classList.add('off'); hint.textContent = T('js.count.no_camera'); });
  }

  function stopScan() {
    if (!qr || !scanning) return Promise.resolve();
    return qr.stop().then(function () { scanning = false; }).catch(function () {});
  }

  function onScan(text) {
    if (busy) return;
    var code = String(text).trim();
    if (!code) return;
    if (stillTheSameLabel(code)) return;           // still under the lens — not a new box
    handleCode(code);
  }

  /** One label, scanned or typed: the same lookup, tally and stop signs. */
  function handleCode(code) {
    lastCode = code; lastCodeAt = Date.now();

    if (counted[code]) {                           // a box counted twice would inflate the tally
      busy = true;
      errorSound();
      say(T('js.count.already'), 'err');
      setTimeout(function () { busy = false; }, 1200);
      return;
    }

    busy = true;
    beep();
    hint.textContent = T('js.count.checking');

    fetch(API + '?code=' + encodeURIComponent(code), { credentials: 'same-origin' })
      .then(function (r) {
        return r.text().then(function (raw) {
          try { return JSON.parse(raw); }
          catch (e) {
            throw new Error(T('js.count.cant_check_retry'));
          }
        });
      })
      .then(function (d) {
        hint.textContent = T('js.count.idle');
        if (!d.ok) { busy = false; errorSound(); say(d.error || T('js.count.cant_check'), 'err'); return; }

        if (d.state === 'rack') {                  // wrong kind of QR, not a missing parcel
          busy = false; errorSound(); say(d.message, 'err'); return;
        }

        if (d.state === 'missing') {
          record(code, 'missing', null);
          stopSign(T('js.count.st_missing') + '\n' + code);
          return;
        }
        if (d.state === 'cancelled') {
          record(code, 'cancelled', d.order);
          stopSign(T('js.count.st_cancelled') + '\n' + code);
          return;
        }

        // Packed twice. Same full-screen treatment as a box with no record: both
        // mean the shelf and the pile disagree, and both need fixing before the
        // courier takes it.
        if (d.state === 'duplicate') {
          record(code, 'duplicate', d.order);
          stopSign(T('js.count.st_duplicate') + '\n' + (d.events || []).join(' + '));
          say(d.message, 'err');
          return;
        }

        record(code, d.state, d.order);
        if (d.state === 'unpacked') {
          errorSound();
          say(d.message, 'err');
        } else {
          lockSound(); successSound();
          // A direct-pick parcel has no order number to show, so name the route.
          var ref = d.order.id ? '#' + d.order.id : T('js.count.picked');
          say(ref + ' · ' + T('js.count.units', { n: d.order.total }), 'ok');
        }
        busy = false;
      })
      .catch(function (err) {
        busy = false; errorSound();
        say(err && err.message ? err.message : T('js.count.offline'), 'err');
      });
  }

  /**
   * Tally one parcel.
   *
   * Units count what is physically going out on the trolley — that is the number
   * this screen exists to check the system against. So a parcel adds its units
   * once if the stock really did leave the shelf: 'packed', 'picked' and
   * 'duplicate' all did.
   *
   * A duplicate still counts as a problem. The box is right and the books are
   * wrong, so leaving its units out would make the totals disagree with the pile
   * for a reason that has nothing to do with the pile.
   *
   * 'unpacked' stays out, because its stock has NOT moved — counting it would
   * claim units that are still sitting on the shelf.
   */
  function record(code, state, o) {
    var lines = (o && o.lines) || [];
    counted[code] = { state: state, order: o };
    order.unshift({ code: code, state: state, id: o ? o.id : null,
                    total: o ? o.total : 0 });
    parcels++;
    if (state === 'packed' || state === 'picked' || state === 'duplicate') {
      units += o.total;
      lines.forEach(function (l) { totals[l.name] = (totals[l.name] || 0) + l.qty; if (l.item_id) ids[l.name] = l.item_id; });
    }
    if (state !== 'packed' && state !== 'picked') bad++;
    render();
  }

  var STATUS = {
    packed:    [T('js.count.st_ok'), 'ok', 'tick'],
    picked:    [T('js.count.st_packed'), 'ok', 'tick'],
    duplicate: [T('js.count.st_duplicate'), 'bad', 'alert'],
    unpacked:  [T('js.count.st_unpacked'), 'warn', 'alert'],
    cancelled: [T('js.count.st_cancelled'), 'bad', 'x'],
    missing:   [T('js.count.st_missing'), 'bad', 'x']
  };

  function render() {
    document.getElementById('cnParcels').textContent = parcels;
    document.getElementById('cnUnits').textContent = units;
    document.getElementById('cnBad').textContent = bad;
    document.getElementById('cnBadCell').classList.toggle('bad', bad > 0);

    var names = Object.keys(totals).sort(function (a, b) { return totals[b] - totals[a]; });
    document.getElementById('cnTotals').innerHTML = names.length
      ? names.map(function (n) {
          var c = sc(ids[n]);
          return '<div class="ck-row cn-tot"' + (c ? ' style="--sc:' + c + '"' : '') + '><i class="sc-dot"></i>' +
                 '<span class="ck-main"><b>' + esc(n) + '</b></span><b class="ck-num">' + totals[n] + '</b></div>';
        }).join('')
      : '<p class="ck-empty">' + esc(T('js.count.empty')) + '</p>';

    document.getElementById('cnList').innerHTML = order.length
      ? order.slice(0, 20).map(function (p) {
          var st = STATUS[p.state] || STATUS.missing;
          var ref = p.id ? '<a href="' + ORDERS + '?focus=' + p.id + '">#' + p.id + '</a>' : esc(T('js.count.no_order'));
          var n = (p.state === 'missing' || p.state === 'cancelled' || p.state === 'unpacked') ? '' :
                  '<b class="ck-num">' + p.total + '</b>';
          return '<div class="ck-row cn-row cn-' + p.state + '"><span class="ck-ic ' + st[1] + '">' + icon(st[2]) + '</span>' +
                 '<span class="ck-main"><b>' + ref + '</b><small>' + esc(p.code) + '</small></span>' + n +
                 '<span class="cn-pill ' + st[1] + '">' + esc(st[0]) + '</span></div>';
        }).join('')
      : '<p class="ck-empty">' + esc(T('js.count.empty')) + '</p>';
  }

  document.getElementById('cnReset').onclick = function () {
    counted = {}; totals = {}; order = []; parcels = units = bad = 0;
    lastCode = null;
    msgText = ''; msgCls = ''; paintSay();
    render();
  };

  document.getElementById('cnStop').onclick = function () {
    var b = document.getElementById('cnStop');
    if (scanning) { stopScan().then(function () { b.textContent = T('js.count.scan_more'); cam.classList.add('off'); hint.textContent = T('js.count.stopped'); }); }
    else { startScan(); b.textContent = T('js.count.done'); hint.textContent = T('js.count.idle'); }
  };

  // ---------- Type a code ----------
  var sheet = null;
  function closeSheet() {
    if (sheet) { sheet.remove(); sheet = null; }
    busy = false;
  }
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && sheet) closeSheet(); });
  document.getElementById('cnType').addEventListener('click', function () {
    if (sheet || busy) return;
    busy = true;                                   // camera hits are ignored while typing
    var scrim = document.createElement('div');
    scrim.className = 'qp-scrim ck-scrim';
    scrim.innerHTML = '<div class="qp-sheet ck-sheet ck-typesheet" role="dialog" aria-modal="true">' +
      '<h2>' + esc(T('js.count.type_title')) + '</h2>' +
      '<form class="ck-form" autocomplete="off">' +
        '<input type="text" id="cnCode" placeholder="' + esc(T('js.count.type_ph')) + '" ' +
          'autocapitalize="characters" autocorrect="off" spellcheck="false" enterkeyhint="go">' +
        '<button type="submit" class="btn primary big">' + esc(T('js.count.type_go')) + '</button>' +
      '</form></div>';
    scrim.addEventListener('click', function (e) { if (e.target === scrim) closeSheet(); });
    document.body.appendChild(scrim);
    sheet = scrim;
    var input = scrim.querySelector('#cnCode');
    scrim.querySelector('form').addEventListener('submit', function (e) {
      e.preventDefault();
      var v = input.value.trim();
      if (!v) { errorSound(); input.focus(); return; }
      scrim.remove(); sheet = null; busy = false;
      lastCode = v; lastCodeAt = Date.now();
      handleCode(v);
    });
    setTimeout(function () { input.focus(); }, 120);
  });

  hint.textContent = T('js.count.idle');
  render();
  startScan();
})();
