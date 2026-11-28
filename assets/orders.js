(function () {
  var app = document.getElementById('ordApp');
  if (!app) return;

  var CSRF = app.dataset.csrf;
  var API = {
    pack: app.dataset.apiPack, cancel: app.dataset.apiCancel,
    confirm: app.dataset.apiConfirm
  };
  API.ret  = app.dataset.apiReturn;

  function post(url, body) {
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({ csrf: CSRF }, body))
    }).then(function (r) { return r.json(); });
  }
  function showErr(id, msg) {
    var e = document.getElementById('err' + id);
    if (!e) return;
    e.textContent = msg; e.classList.toggle('hidden', !msg);
  }

  document.querySelector('.orderlist').addEventListener('click', function (e) {
    var b = e.target.closest('.ord-act');
    if (!b) return;
    var id = +b.dataset.id, act = b.dataset.act;
    showErr(id, '');

    // Cancelling a packed order puts stock back, so it gets the same
    // tap-again guard the rest of the app uses for destructive actions.
    if (act === 'cancel' && b.dataset.armed !== '1') {
      b.dataset.armed = '1';
      b.dataset.orig = b.textContent;
      b.textContent = QP.t('js.app.tap_again');
      setTimeout(function () {
        b.dataset.armed = ''; b.textContent = b.dataset.orig;
      }, 4000);
      return;
    }

    b.disabled = true;
    var url = act === 'confirm' ? API.pack : API.cancel;

    post(url, { order_id: id }).then(function (d) {
      if (!d.ok) {
        b.disabled = false;
        if (b.dataset.orig) b.textContent = b.dataset.orig;
        QP.error();
        showErr(id, d.error || QP.t('js.orders.err_update'));
        return;
      }
      QP.success();
      location.reload();
    }).catch(function () {
      b.disabled = false;
      if (b.dataset.orig) b.textContent = b.dataset.orig;
      showErr(id, QP.t('js.orders.offline_nothing'));
    });
  });

  var bulk = document.getElementById('confirmReady');
  if (bulk) bulk.onclick = function () {
    var err = document.getElementById('bulkErr'), label = bulk.textContent;
    bulk.disabled = true; bulk.textContent = QP.t('js.orders.confirming');
    err.classList.add('hidden');
    post(API.confirm, {}).then(function (d) {
      bulk.disabled = false; bulk.textContent = label;
      if (!d.ok) { QP.error(); err.textContent = d.error || QP.t('js.orders.err_confirm'); err.classList.remove('hidden'); return; }
      QP.success();
      if ((d.failed || []).length) {
        // Skipped parcels are worth naming — they're the ones still needing work.
        sessionStorage.setItem('ordNote', d.failed.map(function (f) { return f.reason; }).join(' · '));
      }
      location.reload();
    }).catch(function () {
      bulk.disabled = false; bulk.textContent = label;
      err.textContent = QP.t('js.orders.offline_unconfirmed'); err.classList.remove('hidden');
    });
  };

  /* ---------- Returns: condition, then where it goes ---------- */
  document.querySelector('.orderlist').addEventListener('click', function (e) {
    var open = e.target.closest('.ord-ret');
    if (open) { document.getElementById('ret' + open.dataset.id).classList.toggle('hidden'); return; }

    var cond = e.target.closest('.ret-cond');
    if (cond) {
      var box = cond.closest('.ret-box');
      box.querySelectorAll('.ret-cond').forEach(function (b) { b.classList.remove('on'); });
      cond.classList.add('on');
      return;
    }

    var go = e.target.closest('.ret-go');
    if (!go) return;
    var id = +go.dataset.id, b2 = go.closest('.ret-box');
    var picked = b2.querySelector('.ret-cond.on');
    if (!picked) { QP.error(); showErr(id, QP.t('js.orders.choose_cond')); return; }
    go.disabled = true;
    post(API.ret, { order_id: id, condition: picked.dataset.cond,
                    location: b2.querySelector('.ret-loc').value }).then(function (d) {
      if (!d.ok) { go.disabled = false; QP.error(); showErr(id, d.error || QP.t('js.orders.err_return')); return; }
      QP.success(); location.reload();
    }).catch(function () { go.disabled = false; showErr(id, QP.t('js.orders.offline')); });
  });

  // Arriving from a scanned shipping label — put that parcel in front of you.
  var focus = +(app.dataset.focus || 0);
  if (focus) {
    var card = document.getElementById('order' + focus);
    if (card) {
      card.scrollIntoView({ block: 'center' });
      card.classList.add('focused');
    }
  }

  var note = sessionStorage.getItem('ordNote');
  if (note) {
    sessionStorage.removeItem('ordNote');
    var e = document.getElementById('bulkErr');
    if (e) { e.textContent = QP.t('js.orders.skipped', { list: note }); e.classList.remove('hidden'); }
  }
})();
