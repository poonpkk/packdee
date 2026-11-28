(function () {
  var app = document.getElementById('scanApp');
  if (!app) return;

  var t = QP.t, esc = QP.esc, beep = QP.beep, errorSound = QP.error, successSound = QP.success, icon = QP.icon;

  var API_ITEM = app.dataset.apiItem;
  var ORDERS_URL = app.dataset.orders || 'orders.php';
  var PALETTE = [];
  try { PALETTE = JSON.parse(app.dataset.palette || '[]'); } catch (e) {}
  var COLORS = {};
  try { COLORS = JSON.parse(app.dataset.colors || '{}'); } catch (e) {}

  var cam = document.getElementById('ckCam');
  var sayEl = document.getElementById('ckSay');
  var recentWrap = document.getElementById('ckRecentWrap');
  var recentEl = document.getElementById('ckRecent');
  var IDLE = t('js.check.idle');

  var qr = null, camOn = false, paused = false, busy = false;
  var sheet = null, sheetKey = null;
  var recent = [];                                   // this session only, newest first

  function sc(id) {                                  // same palette as item_color() in PHP
    if (id && COLORS[id]) return COLORS[id];          // Item edit → Colour wins
    if (!PALETTE.length || !id) return '';
    return PALETTE[(Math.max(1, id) - 1) % PALETTE.length];
  }
  function scStyle(id) { var c = sc(id); return c ? ' style="--sc:' + c + '"' : ''; }

  // ---------- keep the camera box clear of the tab bar ----------
  function fitNav() {
    var nav = document.querySelector('.bottomnav');
    var h = nav && nav.offsetHeight ? nav.offsetHeight : 62;
    document.documentElement.style.setProperty('--pk-nav', h + 'px');
  }
  fitNav();
  window.addEventListener('resize', fitNav);

  // ---------- camera caption + corner colours ----------
  function say(text, sub) {
    sayEl.innerHTML = esc(text) + (sub ? '<small>' + esc(sub) + '</small>' : '');
  }
  function flag(cls, ms) {
    cam.classList.remove('hit', 'miss');
    cam.classList.add(cls);
    setTimeout(function () { cam.classList.remove(cls); }, ms || 700);
  }

  function startCam() {
    if (!window.QP || !QP.scanner) { cam.classList.add('off'); say(t('js.check.no_scanner')); return; }
    qr = QP.scanner({ host: document.getElementById('ckReader'), frame: cam.querySelector('.pk-frame'),
                      onCode: function (text) { onScan(text); } });
    qr.start().then(function () { camOn = true; cam.classList.remove('off'); say(IDLE); })
      .catch(function () { cam.classList.add('off'); say(t('js.check.no_camera')); });
  }
  function pauseCam() {
    if (!camOn || paused) return;
    qr.pause(); paused = true; cam.classList.add('paused');
  }
  function resumeCam() {
    if (!camOn || !paused) return;
    qr.resume();
    paused = false; cam.classList.remove('paused');
  }

  // ---------- lookup (same request as before) ----------
  function onScan(text) {
    if (busy) return;
    var val = String(text).trim();
    if (!val) return;
    beep();
    lookup(val);
  }

  function lookup(code) {
    busy = true;
    pauseCam();
    say(t('js.check.checking'));
    fetch(API_ITEM + '?code=' + encodeURIComponent(code), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { miss(d.error || t('js.check.not_found')); return; }
        flag('hit', 600);
        if (d.order) { remember('order', d.order); showOrder(d.order); return; }
        if (d.group) { remember('group', d.group); showGroup(d.group); return; }
        remember('item', d.item);
        showItem(d.item);
      })
      .catch(function () { miss(t('js.check.offline')); });
  }

  function miss(msg) {
    errorSound();
    flag('miss', 1200);
    say(msg);
    setTimeout(function () { busy = false; say(IDLE); resumeCam(); }, 1300);
  }

  // ---------- sheet ----------
  function openSheet(html, cls) {
    closeSheet(true);
    pauseCam();
    busy = true;
    say(IDLE);
    var scrim = document.createElement('div');
    scrim.className = 'qp-scrim ck-scrim';
    scrim.innerHTML = '<div class="qp-sheet ck-sheet ' + (cls || '') + '" role="dialog" aria-modal="true">' + html + '</div>';
    scrim.addEventListener('click', function (e) { if (e.target === scrim) closeSheet(); });
    document.body.appendChild(scrim);
    sheet = scrim;
    var again = scrim.querySelector('[data-again]');
    if (again) again.addEventListener('click', function () { closeSheet(); });
    return scrim;
  }

  function closeSheet(keepPaused) {
    if (sheet) { sheet.remove(); sheet = null; }
    if (keepPaused === true) return;
    busy = false;
    say(IDLE);
    resumeCam();
  }

  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && sheet) closeSheet(); });

  // ---------- Type a code ----------
  document.getElementById('ckType').addEventListener('click', function () {
    var s = openSheet(
      '<h2>' + esc(t('js.check.type_title')) + '</h2>' +
      '<form class="ck-form" autocomplete="off">' +
        '<input type="text" id="ckCode" placeholder="' + esc(t('js.check.type_ph')) + '" ' +
          'autocapitalize="characters" autocorrect="off" spellcheck="false" enterkeyhint="go">' +
        '<button type="submit" class="btn primary big">' + esc(t('js.check.type_go')) + '</button>' +
      '</form>', 'ck-typesheet');
    var input = s.querySelector('#ckCode');
    s.querySelector('form').addEventListener('submit', function (e) {
      e.preventDefault();
      var v = input.value.trim();
      if (!v) { errorSound(); input.focus(); return; }
      closeSheet(true);
      lookup(v);
    });
    setTimeout(function () { input.focus(); }, 120);
  });

  // ---------- recent ----------
  function remember(kind, data) {
    var key, title, sub, right = '', id = 0;
    if (kind === 'item') {
      key = 'i' + data.id + '@' + (data.location_id || 0);
      title = data.name; sub = data.sku; right = String(data.total_qty != null ? data.total_qty : data.qty); id = data.id;
    } else if (kind === 'group') {
      key = 'g' + data.name; title = data.name; sub = (data.is_group ? t('js.check.shelf') : t('js.check.location')); right = String(data.units);
    } else {
      key = 'o' + data.id; title = '#' + data.id + ' · ' + data.source; sub = data.tracking || ''; right = data.status_label || data.status;
    }
    recent = recent.filter(function (r) { return r.key !== key; });
    recent.unshift({ key: key, kind: kind, data: data, title: title, sub: sub, right: right, id: id });
    recent = recent.slice(0, 8);
    renderRecent();
  }

  var recentLbl = recentWrap.querySelector('.ck-lbl');
  function guideRow(ic, k) {
    return '<div class="ck-g"><span class="ck-ic">' + icon(ic) + '</span><span class="ck-main"><b>' + esc(t(k + '_t')) + '</b><small>' + esc(t(k + '_s')) + '</small></span></div>';
  }
  var GUIDE = guideRow('box', 'js.check.g_item') +
              guideRow('pin', 'js.check.g_loc') +
              guideRow('orders', 'js.check.g_label');

  function renderRecent() {
    recentLbl.textContent = recent.length ? t('js.check.recent') : t('js.check.scan');
    recentEl.className = recent.length ? 'ck-list' : 'ck-guide';
    recentEl.innerHTML = !recent.length ? GUIDE : recent.map(function (r, i) {
      var chip = r.kind === 'item'
        ? '<span class="ck-ic sc"' + scStyle(r.id) + '>' + icon('box') + '</span>'
        : '<span class="ck-ic">' + icon(r.kind === 'group' ? 'pin' : 'orders') + '</span>';
      var right = r.kind === 'order'
        ? '<span class="ostatus ' + esc(r.data.display_status || r.data.status) + '">' + esc(r.right) + '</span>'
        : '<b class="ck-num">' + esc(r.right) + '</b>';
      return '<button type="button" class="ck-row" data-i="' + i + '">' + chip +
             '<span class="ck-main"><b>' + esc(r.title) + '</b><small>' + esc(r.sub) + '</small></span>' +
             right + '</button>';
    }).join('');
  }

  recentEl.addEventListener('click', function (e) {
    var b = e.target.closest('.ck-row');
    if (!b) return;
    var r = recent[+b.dataset.i];
    if (!r) return;
    if (r.kind === 'item') showItem(r.data);
    else if (r.kind === 'group') showGroup(r.data);
    else showOrder(r.data);
  });

  // ---------- result sheets ----------
  var AGAIN = '<button type="button" class="btn primary big ck-again" data-again>' + esc(t('js.check.again')) + '</button>';

  function showItem(it) {
    var locs = (it.locations && it.locations.length) ? it.locations
             : [{ id: it.location_id, label: it.location || '—', qty: it.qty, is_primary: 1 }];
    var total = it.total_qty != null ? it.total_qty : it.qty;
    var low = total <= it.min_qty;
    var multi = locs.length > 1;
    var rows = locs.map(function (l) {
      var pct = total > 0 ? Math.round(l.qty / total * 100) : 0;
      var here = multi && it.location_id && l.id === it.location_id;
      return '<div class="ck-loc' + (l.qty ? '' : ' zero') + '">' +
               '<span class="ck-loc-name">' + esc(l.label) +
                 (l.is_primary ? ' <em>' + esc(t('js.check.primary')) + '</em>' : '') + (here ? ' <em class="here">' + esc(t('js.check.scanned')) + '</em>' : '') + '</span>' +
               '<b class="ck-num">' + l.qty + '</b>' +
               '<i class="ck-bar"><u style="width:' + pct + '%"></u></i>' +
             '</div>';
    }).join('');
    var img = it.image_url ? '<img class="ck-img" src="' + esc(it.image_url) + '" alt="">' : '';
    var open = it.open_order_qty > 0
      ? '<div class="ck-note">' + icon('orders') + '<span>' + esc(t('js.check.open_orders', { n: it.open_order_qty })) + '</span></div>' : '';
    openSheet(
      '<div class="ck-head"' + scStyle(it.id) + '>' + img +
        '<div class="ck-ht"><div class="ck-cat"><i class="sc-dot"></i>' + esc(it.category || t('js.check.item')) + '</div>' +
        '<h2>' + esc(it.name) + '</h2><code class="ck-sku">' + esc(it.sku) + '</code></div></div>' +
      '<div class="ck-total"' + scStyle(it.id) + '><b>' + total + '</b><span>' + esc(t('js.check.units_word', { n: total })) + '</span>' +
        (low ? '<em class="ck-low">' + esc(t('js.check.low')) + '</em>' : '') + '</div>' +
      '<div class="ck-locs"' + scStyle(it.id) + '>' + rows + '</div>' + open + AGAIN, 'ck-item');
  }

  function showGroup(g) {
    var floors = (g.floors.length > 1 ? g.floors : []).map(function (f) {
      return '<span class="ck-fl">' + esc(f.label) + ' <b>' + f.units + '</b></span>';
    }).join('');
    var items = g.items.length
      ? g.items.map(function (it) {
          var where = (g.floors.length > 1 ? it.where : []).map(function (w) {
            return '<span class="ck-fl">' + esc(w.label) + ' <b>' + w.qty + '</b></span>';
          }).join('');
          return '<div class="ck-gi' + (it.qty ? '' : ' zero') + '"><span class="ck-gi-name">' + esc(it.name) + '</span>' +
                 '<b class="ck-num">' + it.qty + '</b>' +
                 (where ? '<span class="ck-gi-where">' + where + '</span>' : '') + '</div>';
        }).join('')
      : '<p class="ck-empty">' + esc(t('js.check.empty')) + '</p>';
    openSheet(
      '<div class="ck-head"><span class="ck-ic big">' + icon('pin') + '</span><div class="ck-ht">' +
        '<div class="ck-cat">' + esc(g.is_group ? t('js.check.shelf') : t('js.check.location')) + '</div><h2>' + esc(g.name) + '</h2></div></div>' +
      '<div class="ck-total"><b>' + g.units + '</b><span>' + esc(t('js.check.units_items', { n: g.units, skus: g.skus })) + '</span></div>' +
      (floors ? '<div class="ck-fls">' + floors + '</div>' : '') +
      '<div class="ck-gis">' + items + '</div>' + AGAIN, 'ck-group');
  }

  function showOrder(o) {
    var when = (o.packed_at || '').slice(0, 16).replace('T', ' ');
    var stateCls, state;
    if (o.status === 'cancelled') { stateCls = 'bad'; state = t('js.check.st_cancelled'); }
    else if (o.status === 'packed') { stateCls = 'good'; state = t('js.check.st_packed'); }
    else { stateCls = 'warn'; state = t('js.check.st_open', { packed: o.packed, total: o.total }); }

    var isPacked = o.status === 'packed' || o.status === 'cancelled';
    var lines = (o.lines || []).map(function (l) {
      var right = isPacked ? l.qty : (l.packed_qty + ' / ' + l.qty);
      var short = (!isPacked && l.packed_qty < l.qty) ? ' short' : '';
      return '<div class="ck-line' + short + '"' + scStyle(l.item_id) + '><i class="sc-dot"></i>' +
             '<span class="ck-line-name">' + esc(l.name) + '</span><b class="ck-num">' + esc(String(right)) + '</b></div>';
    }).join('');

    var facts = '';
    if (when && o.status !== 'cancelled') facts += '<div class="ck-fact"><span>' + esc(t('js.check.f_when')) + '</span><b>' + esc(when) + '</b></div>';
    if (o.user_name && o.status !== 'cancelled') facts += '<div class="ck-fact"><span>' + esc(t('js.check.f_by')) + '</span><b>' + esc(o.user_name) + '</b></div>';
    facts += '<div class="ck-fact"><span>' + esc(t('js.check.f_units')) + '</span><b>' + o.total + '</b></div>';

    openSheet(
      '<div class="ck-head"><span class="ck-ic big">' + icon('orders') + '</span><div class="ck-ht">' +
        '<div class="ck-cat">' + esc(t('js.check.label')) + '</div><h2>#' + o.id + ' · ' + esc(o.source) + '</h2>' +
        '<code class="ck-sku">' + esc(o.tracking || '') + '</code></div>' +
        '<span class="ostatus ' + esc(o.display_status || o.status) + '">' + esc(o.status_label || o.status) + '</span></div>' +
      (o.status === 'packed' ? '' : '<p class="ck-state ' + stateCls + '">' + esc(state) + '</p>') +
      '<div class="ck-facts">' + facts + '</div>' +
      '<div class="ck-lines">' + lines + '</div>' +
      '<a class="btn big ck-open" href="' + esc(ORDERS_URL + '?focus=' + o.id) + '">' + esc(t('js.check.open_order')) + ' ' + icon('chevron') + '</a>' + AGAIN,
      'ck-order');
  }

  say(IDLE);
  renderRecent();
  startCam();
})();
