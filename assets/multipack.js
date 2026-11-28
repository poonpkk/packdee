(function () {
  var app = document.getElementById('mpApp');
  if (!app) return;

  var T = QP.t, esc = QP.esc, beep = QP.beep, errorSound = QP.error,
      lockSound = QP.lock, successSound = QP.success;

  var API = {
    list: app.dataset.apiList, save: app.dataset.apiSave, cancel: app.dataset.apiCancel,
    pack: app.dataset.apiPack, slip: app.dataset.apiSlip
  };
  var CSRF = app.dataset.csrf;
  var ORDERS_URL = app.dataset.orders;

  // --- Session state -------------------------------------------------------
  var tracking = null, slip = null, source = null, lines = {};
  var order = null;            // the parcel being built, as returned by the API
  var editingId = 0;           // set when the items step is editing an existing order
  var lastLines = null;        // to offer "same as last parcel"
  var parcelNo = 1;
  var busy = false, lastScan = '', lastScanAt = 0;

  function $(id) { return document.getElementById(id); }
  function show(step) {
    ['stepScan', 'stepItems', 'stepDone'].forEach(function (s) {
      $(s).classList.toggle('hidden', s !== step);
    });
    window.scrollTo(0, 0);
  }
  function err(el, msg) {
    var e = $(el);
    e.textContent = msg; e.classList.toggle('hidden', !msg);
  }
  function post(url, body) {
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({ csrf: CSRF }, body))
    }).then(function (r) { return r.json(); });
  }

  // --- Camera --------------------------------------------------------------
  // One reader, one step: the shipping label. The units are not scanned — they
  // were picked off the shelf before this screen was opened.
  // Same camera reader as Pack (assets/scanner.js).
  var qrLabel = null;
  var running = false;

  function startCam(onText, hintEl) {
    stopCam().then(function () {
      if (!window.QP || !QP.scanner) { $(hintEl).textContent = T('js.multipack.err_scanner'); return; }
      if (!qrLabel) qrLabel = QP.scanner({ host: $('reader'), onCode: function (t) { onText(t); } });
      qrLabel.start().then(function () { running = true; })
       .catch(function () {
         $(hintEl).textContent = T('js.multipack.err_camera');
       });
    });
  }
  function stopCam() {
    if (!running || !qrLabel) return Promise.resolve();
    running = false;
    return qrLabel.stop().catch(function () {});
  }
  /** The reader sees the same label many times a second; ignore a repeat within 1.2s. */
  function fresh(text) {
    var now = Date.now();
    if (text === lastScan && now - lastScanAt < 1200) return false;
    lastScan = text; lastScanAt = now;
    return true;
  }

  // --- Step 1: the shipping label -----------------------------------------
  // The page only opens as ?edit=N now (packing moved to pack.php), so every road
  // back to the label camera leads to Orders instead.
  function toScan() {
    if (/[?&]edit=\d/.test(location.search)) {
      stopCam();
      location.href = ORDERS_URL;
      return;
    }
    tracking = null; slip = null; lines = {}; order = null; target = null; editingId = 0;
    $('trackManual').value = '';
    err('scanErr', '');
    $('mpStep').textContent = T('js.multipack.parcel_n', { n: parcelNo });
    refreshWaiting();
    show('stepScan');
    startCam(onLabel, 'scanHint');
  }

  function onLabel(text) {
    if (busy || !fresh(text)) return;
    busy = true; beep();
    stopCam().then(function () { busy = false; useTracking(text.trim()); });
  }

  function useTracking(t) {
    if (!t) { err('scanErr', T('js.multipack.err_empty')); return; }
    tracking = t;
    toItems();
  }

  $('trackUse').onclick = function () {
    var v = $('trackManual').value.trim();
    if (!v) { err('scanErr', T('js.multipack.err_tracking')); return; }
    stopCam().then(function () { useTracking(v); });
  };
  $('trackManual').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); $('trackUse').click(); }
  });

  // Photo of the label, for when the QR is damaged or missing.
  $('slipFile').onchange = function () {
    var f = this.files && this.files[0];
    if (!f) return;
    err('scanErr', T('js.multipack.uploading'));
    var fd = new FormData();
    fd.append('slip', f); fd.append('csrf', CSRF);
    fetch(API.slip, { method: 'POST', credentials: 'same-origin', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { err('scanErr', d.error || T('js.multipack.err_upload')); return; }
        slip = d.path; err('scanErr', '');
        stopCam().then(function () { tracking = null; toItems(); });
      })
      .catch(function () { err('scanErr', T('js.multipack.offline_upload')); });
  };

  // --- Step 2: what's in the box ------------------------------------------
  function toItems() {
    err('itemsErr', '');
    $('itemsTrack').innerHTML = tracking
      ? '<span class="mp-chip">' + QP.icon('scan') + ' ' + esc(tracking) + '</span>'
      : '<span class="mp-chip">' + QP.icon('image') + ' ' + esc(T('js.multipack.label_photo')) + '</span>';
    $('sameAsLast').classList.toggle('hidden', !lastLines);
    renderTiles();
    show('stepItems');
  }

  function renderTiles() {
    document.querySelectorAll('#itemGrid .itile').forEach(function (t) {
      var n = lines[t.dataset.id] || 0;
      t.classList.toggle('on', n > 0);
      var b = t.querySelector('.qbadge'), m = t.querySelector('.minus');
      b.textContent = n; b.classList.toggle('hidden', n === 0);
      m.classList.toggle('hidden', n === 0);
    });
  }

  document.getElementById('itemGrid').addEventListener('click', function (e) {
    var tile = e.target.closest('.itile');
    if (!tile) return;
    var id = tile.dataset.id, stock = +tile.dataset.stock;
    if (e.target.closest('.minus')) {
      lines[id] = Math.max(0, (lines[id] || 0) - 1);
      if (!lines[id]) delete lines[id];
    } else {
      var n = (lines[id] || 0) + 1;
      if (n > stock) { errorSound(); err('itemsErr', T('js.multipack.only_stock', { n: stock, name: tile.dataset.name })); return; }
      lines[id] = n;
    }
    err('itemsErr', '');
    lockSound();
    renderTiles();
  });

  var srcBtns = document.querySelectorAll('#sources .src-btn');
  srcBtns.forEach(function (b) {
    b.onclick = function () {
      srcBtns.forEach(function (x) { x.classList.remove('sel'); });
      b.classList.add('sel'); source = b.dataset.label; err('itemsErr', '');
    };
    if (b.dataset.default === '1' && !source) b.click();
  });

  $('sameAsLast').onclick = function () {
    if (!lastLines) return;
    lines = Object.assign({}, lastLines);
    renderTiles(); lockSound();
  };

  $('itemsBack').onclick = function () { toScan(); };

  $('saveParcel').onclick = function () { saveParcel(false); };

  function saveParcel(allowDuplicate) {
    if (!source) { errorSound(); err('itemsErr', T('js.multipack.err_source')); return; }
    var payload = Object.keys(lines).map(function (id) {
      return { item_id: +id, qty: lines[id] };
    });
    if (!payload.length) { errorSound(); err('itemsErr', T('js.multipack.err_item')); return; }

    $('saveParcel').disabled = true;
    post(API.save, {
      order_id: editingId, source: source, tracking: tracking, slip_image: slip,
      note: $('noteInput').value.trim() || null, lines: payload,
      allow_duplicate: allowDuplicate ? 1 : 0
    }).then(function (d) {
      $('saveParcel').disabled = false;
      if (!d.ok) {
        // The label is already on file. Ask whose parcel it is rather than either
        // silently packing it twice or refusing a courier's re-used number.
        if (d.reason === 'duplicate' && d.dup) {
          QP.dupAlert(d.dup, { onDifferent: function () { saveParcel(true); } });
          return;
        }
        errorSound(); err('itemsErr', d.error || T('js.multipack.err_save'));
        return;
      }
      lastLines = Object.assign({}, lines);
      editingId = 0;
      $('noteInput').value = '';
      order = d.order;
      toDone();                        // no unit scan — the box is already filled
    }).catch(function () {
      $('saveParcel').disabled = false;
      err('itemsErr', T('js.multipack.offline_save'));
    });
  }

  // --- Step 3: saved, awaiting confirmation ------------------------------
  function toDone() {
    successSound();
    stopCam();
    err('doneErr', '');
    $('doneMsg').textContent = T('js.multipack.ready')
      + (order.tracking ? ' \u00b7 ' + order.tracking : '');
    $('doneLines').innerHTML = (order.lines || []).map(function (l) {
      return '<div class="mp-line done"><span>' + QP.icon('tick') + ' ' + esc(l.name) + '</span><b>' + l.qty + '</b></div>';
    }).join('');
    refreshWaiting();
    show('stepDone');
  }

  /** Commit this parcel, then go straight back to the camera for the next one.
      Confirming per parcel is deliberate: a "next parcel" button here is exactly
      how a stack of unconfirmed orders builds up. */
  $('confirmParcel').onclick = function () {
    var b = $('confirmParcel');
    b.disabled = true; b.textContent = T('js.multipack.confirming');
    err('doneErr', '');
    post(API.pack, { order_id: order.id }).then(function (d) {
      b.disabled = false; b.textContent = T('js.multipack.confirm');
      if (!d.ok) { errorSound(); err('doneErr', d.error || T('js.multipack.err_confirm')); return; }
      successSound();
      parcelNo++;
      toScan();
    }).catch(function () {
      b.disabled = false; b.textContent = T('js.multipack.confirm');
      err('doneErr', T('js.multipack.offline_confirm'));
    });
  };

  /** Put an existing order back on the item grid. Saving it again overwrites the
      lines wholesale, so there is nothing to clear first. */
  function loadForEdit() {
    editingId = order.id;
    tracking = order.tracking;
    lines = {};
    (order.lines || []).forEach(function (l) { lines[l.item_id] = l.qty; });
    var btn = [].slice.call(document.querySelectorAll('#sources .src-btn'))
      .filter(function (x) { return x.dataset.label === order.source; })[0];
    if (btn) btn.click();
    toItems();
  }

  // Straight back to the grid — nothing on the server needs resetting, since
  // the lines are written complete and re-saving replaces them outright.
  $('editParcel').onclick = function () { loadForEdit(); };

  $('cancelParcel').onclick = function () {
    var b = $('cancelParcel');
    if (b.dataset.armed !== '1') {          // same tap-again pattern as the rest of the app
      b.dataset.armed = '1'; b.textContent = T('js.multipack.tap_cancel');
      setTimeout(function () { b.dataset.armed = ''; b.textContent = T('js.multipack.cancel_order'); }, 4000);
      return;
    }
    b.dataset.armed = ''; b.textContent = T('js.multipack.cancel_order'); b.disabled = true;
    post(API.cancel, { order_id: order.id }).then(function (d) {
      b.disabled = false;
      if (!d.ok) { err('doneErr', d.error || T('js.multipack.err_cancel')); return; }
      toScan();
    }).catch(function () { b.disabled = false; err('doneErr', T('js.multipack.offline')); });
  };

  // Managing the queue (edit / cancel / re-scan / browse) lives on the Orders
  // page. This screen stays a scanner: parcel in hand, scan it, confirm it.
  $('mpStrip').onclick = function () { location.href = ORDERS_URL; };

  /** "3 waiting to confirm" in the strip, so the stack is never a mystery. */
  function refreshWaiting() {
    fetch(API.list, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var n = (d.orders || []).filter(function (o) {
          return o.status !== 'packed' && o.status !== 'cancelled';
        }).length;
        $('mpStrip').classList.toggle('has-pending', n > 0);
        $('mpWaiting').innerHTML = esc(n ? T('js.multipack.waiting', { n: n }) : T('js.multipack.orders')) + ' ' + QP.icon('chevron');
      }).catch(function () {});
  }

  // Carry an interrupted session over: if something is already waiting, offer the
  // summary rather than silently starting a fresh parcel on top of it.
  // Arriving from the Orders page: ?resume=N reopens the parcel's confirm screen,
  // ?edit=N reopens its contents on the item grid.
  var q = new URLSearchParams(location.search);
  var resumeId = +(q.get('resume') || 0), editId = +(q.get('edit') || 0);
  if (resumeId || editId) {
    var want = resumeId || editId;
    fetch(API.list, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        order = (d.orders || []).filter(function (o) { return o.id === want; })[0];
        if (!order) { toScan(); return; }
        tracking = order.tracking;
        refreshWaiting();
        if (editId) { loadForEdit(); return; }
        toDone();
      })
      .catch(function () { toScan(); });
  } else {
    // Always start on the camera. Anything waiting is one tap away via the strip.
    toScan();
  }
})();
