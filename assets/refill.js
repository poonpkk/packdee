/* Refill racks — one-tap moves from a shelf onto a packing rack.
   State lives in RF_DATA (rendered by refill.php); every move goes through
   api/move.php and the card is redrawn from the numbers the server returns. */
(function () {
  var root = document.getElementById('refill');
  if (!root) return;
  var API = root.dataset.api, CSRF = root.dataset.csrf, LOW = +root.dataset.low || 10;
  var data = window.RF_DATA || { cards: [], any: {} };
  var cardsEl = document.getElementById('rfCards');
  var sheetEl = document.getElementById('rfSheet');
  var toastEl = document.getElementById('rfToast');
  var esc = QP.esc, busy = false, toastTimer = null;

  // One place to keep every location's count, so a move shown on a card is also
  // right in the "any two places" sheet (and vice versa).
  function setQty(locId, qty) {
    data.cards.forEach(function (c) {
      if (c.to.id === locId) c.to.qty = qty;
      c.from.forEach(function (l) { if (l.id === locId) l.qty = qty; });
    });
    Object.keys(data.any).forEach(function (k) {
      data.any[k].locs.forEach(function (l) { if (l.id === locId) l.qty = qty; });
    });
  }
  function fromOf(c) { return c.from.filter(function (l) { return l.id === c.from_id; })[0] || null; }

  function renderCards() {
    cardsEl.innerHTML = data.cards.map(function (c, i) {
      var f = fromOf(c), low = c.to.qty < LOW;
      return '<div class="rf-card' + (low ? ' low' : '') + '" style="--sc:' + esc(c.sc || '#1F2228') + '">' +
        '<div class="rf-head"><i class="sc-dot"></i><span class="rf-name">' + esc(c.name) + '</span>' +
          (low ? '<span class="rf-lowtag">Low</span>' : '') +
          '<span class="rf-lvl"><b>' + c.to.qty + '</b><small>on ' + esc(c.to.label) + '</small></span></div>' +
        '<div class="rf-ctl">' +
          '<button type="button" class="rf-from' + (f ? '' : ' need') + '" data-act="from" data-i="' + i + '">' +
            (f ? '<small>From · ' + f.qty + '</small><b>' + esc(f.label) + '</b>'
               : '<small>From</small><b>Choose ' + QP.icon('down') + '</b>') + '</button>' +
          [10, 20, 40].map(function (q) {          // 40 = one full packing rack
            return '<button type="button" class="btn rf-q" data-act="q" data-i="' + i + '" data-q="' + q + '"' +
                   (f ? '' : ' disabled') + '>+' + q + '</button>';
          }).join('') +
          '<button type="button" class="btn rf-q" data-act="other" data-i="' + i + '"' + (f ? '' : ' disabled') +
            ' aria-label="Another amount">…</button>' +
        '</div></div>';
    }).join('');
  }

  // ---------- sheets ----------
  function closeSheet() { sheetEl.innerHTML = ''; }
  function openSheet(html) {
    sheetEl.innerHTML = '<div class="qp-scrim" data-act="close"><div class="qp-sheet" role="dialog" aria-modal="true">' +
      html + '</div></div>';
    var f = sheetEl.querySelector('input, select');
    if (f && f.type === 'number') f.focus();
  }
  function sheetFrom(i) {
    var c = data.cards[i];
    openSheet('<h2>Refill ' + esc(c.to.label) + ' from</h2>' +
      '<div class="qp-chips">' + c.from.map(function (l) {
        return '<button type="button" class="qp-chip' + (l.id === c.from_id ? ' on' : '') + '" data-act="pick-from" data-i="' + i +
               '" data-loc="' + l.id + '"' + (l.qty > 0 ? '' : ' disabled') + '>' + esc(l.label) +
               ' <small>' + l.qty + '</small></button>';
      }).join('') + '</div>' +
      '<button type="button" class="btn" data-act="close">Close</button>');
  }
  function sheetOther(i) {
    var c = data.cards[i], f = fromOf(c);
    openSheet('<h2>How many to ' + esc(c.to.label) + '?</h2>' +
      '<p class="note">From ' + esc(f.label) + ' · ' + f.qty + '</p>' +
      '<input type="number" id="rfOtherQty" min="1" max="' + f.qty + '" inputmode="numeric" placeholder="How many">' +
      '<div class="qp-acts"><button type="button" class="btn primary" data-act="other-go" data-i="' + i + '">Next</button>' +
      '<button type="button" class="btn" data-act="close">Cancel</button></div>');
  }

  /*
   * Every move is confirmed. A one-tap +40 next to an item would make a misclick
   * a real move, so tapping an amount only opens this: what, from where to where,
   * and each place's count before → after. Nothing moves until "Move N" is pressed.
   */
  var pending = null;   // {item_id, name, from, to, qty, card}
  function itemTotal(itemId) {
    var it = data.any[itemId] || data.any[String(itemId)];
    return it ? it.locs.reduce(function (a, l) { return a + l.qty; }, 0) : null;
  }
  function sheetConfirm(p) {
    pending = p;
    var short = p.qty > p.from.qty, total = itemTotal(p.item_id);
    if (short) {
      openSheet('<h2>Only ' + p.from.qty + ' on ' + esc(p.from.label) + '</h2>' +
        '<div class="qp-acts"><button type="button" class="btn" data-act="close">Back</button></div>');
      return;
    }
    openSheet('<h2>Move ' + p.qty + ' × ' + esc(p.name) + '?</h2>' +
      '<div class="rf-cf">' +
        '<div class="rf-cf-row"><span class="k">From</span><b>' + esc(p.from.label) + '</b>' +
          '<span class="n">' + p.from.qty + ' → <b>' + (p.from.qty - p.qty) + '</b></span></div>' +
        '<div class="rf-cf-arrow">' + QP.icon('down') + ' ' + p.qty + '</div>' +
        '<div class="rf-cf-row"><span class="k">To</span><b>' + esc(p.to.label) + '</b>' +
          '<span class="n">' + p.to.qty + ' → <b>' + (p.to.qty + p.qty) + '</b></span></div>' +
      '</div>' +
      '<div class="qp-acts"><button type="button" class="btn primary" data-act="confirm-go">Move ' + p.qty + '</button>' +
      '<button type="button" class="btn" data-act="close">Cancel</button></div>');
  }
  var anyState = { item: null, from: null, to: null };
  function sheetAny(msg) {
    var ids = Object.keys(data.any);
    if (!ids.length) return;
    if (!anyState.item || !data.any[anyState.item]) anyState.item = ids[0];
    var locs = data.any[anyState.item].locs;
    function opts(sel) {
      return locs.map(function (l) {
        return '<option value="' + l.id + '"' + (String(l.id) === String(sel) ? ' selected' : '') + '>' +
               esc(l.label) + ' (' + l.qty + ')</option>';
      }).join('');
    }
    var fromSel = anyState.from || (locs[locs.length - 1] || {}).id, toSel = anyState.to || (locs[0] || {}).id;
    openSheet('<h2>Move stock</h2>' +
      '<label class="qp-field">Item<select id="rfAnyItem">' + ids.map(function (id) {
        return '<option value="' + id + '"' + (id === String(anyState.item) ? ' selected' : '') + '>' + esc(data.any[id].name) + '</option>';
      }).join('') + '</select></label>' +
      '<div class="qp-2col"><label class="qp-field">From<select id="rfAnyFrom">' + opts(fromSel) + '</select></label>' +
      '<label class="qp-field">To<select id="rfAnyTo">' + opts(toSel) + '</select></label></div>' +
      '<label class="qp-field">How many<input type="number" id="rfAnyQty" min="1" inputmode="numeric" placeholder="How many"></label>' +
      (msg ? '<p class="' + (msg.ok ? 'qp-ok' : 'qp-err') + '">' + esc(msg.text) + '</p>' : '') +
      '<div class="qp-acts"><button type="button" class="btn primary" data-act="any-go">Next</button>' +
      '<button type="button" class="btn" data-act="close">Close</button></div>');
  }

  // ---------- toast ----------
  function toast(text, opts) {
    opts = opts || {};
    clearTimeout(toastTimer);
    toastEl.innerHTML = '<div class="qp-toast' + (opts.err ? ' err' : '') + '" role="status"><span>' + esc(text) + '</span>' +
      (opts.undo ? '<button type="button" data-act="undo" data-t="' + opts.undo + '">Undo</button>' : '') + '</div>';
    toastTimer = setTimeout(function () { toastEl.innerHTML = ''; }, opts.err ? 5000 : 7000);
  }

  // ---------- server ----------
  function post(body) {
    body.csrf = CSRF;
    return fetch(API, {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Check History.' }; }); });
  }
  function applyMove(m) { setQty(m.from.id, m.from.after); setQty(m.to.id, m.to.after); }
  function line(m) {
    return 'Moved ' + m.qty + ' · ' + m.from.label + ' ' + m.from.before + '→' + m.from.after +
           ' · ' + m.to.label + ' ' + m.to.before + '→' + m.to.after;
  }

  function move(body, after) {
    if (busy) return;
    busy = true;
    post(body).then(function (d) {
      busy = false;
      if (!d.ok) { QP.error(); toast(d.error || 'Couldn’t move stock.', { err: true }); if (after) after(d); return; }
      applyMove(d.move);
      QP.success();
      renderCards();
      toast(line(d.move), { undo: d.move.transfer_id });
      if (after) after(d);
    }).catch(function () {
      busy = false; QP.error(); toast('Offline. Nothing moved.', { err: true });
    });
  }

  // ---------- events ----------
  document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-act]');
    if (!el || el.disabled) return;
    if (el.dataset.act === 'close' && e.target !== el) return;   // clicks inside the sheet don't close it
    var i = +el.dataset.i, c = data.cards[i];
    switch (el.dataset.act) {
      case 'close': closeSheet(); break;
      case 'from': sheetFrom(i); break;
      case 'pick-from': c.from_id = +el.dataset.loc; closeSheet(); renderCards(); QP.tick(); break;
      case 'q': {
        var f = fromOf(c);
        sheetConfirm({ item_id: c.item_id, name: c.name, from: f, to: c.to, qty: +el.dataset.q, card: i });
        break;
      }
      case 'other': sheetOther(i); break;
      case 'other-go': {
        var q = +(document.getElementById('rfOtherQty') || {}).value;
        if (!(q > 0)) { QP.error(); return; }
        sheetConfirm({ item_id: c.item_id, name: c.name, from: fromOf(c), to: c.to, qty: q, card: i });
        break;
      }
      case 'any': anyState = { item: anyState.item, from: null, to: null }; sheetAny(); break;
      case 'any-go': {
        var it = document.getElementById('rfAnyItem').value;
        var from = +document.getElementById('rfAnyFrom').value, to = +document.getElementById('rfAnyTo').value;
        var qty = +document.getElementById('rfAnyQty').value;
        anyState = { item: it, from: from, to: to };
        if (from === to) { sheetAny({ ok: false, text: 'Choose two different locations.' }); return; }
        if (!(qty > 0)) { sheetAny({ ok: false, text: 'Enter a quantity.' }); return; }
        var locs = data.any[it].locs, lf = locs.filter(function (l) { return l.id === from; })[0], lt = locs.filter(function (l) { return l.id === to; })[0];
        sheetConfirm({ item_id: +it, name: data.any[it].name, from: lf, to: lt, qty: qty, card: null });
        break;
      }
      case 'confirm-go': {
        var p = pending;
        if (!p || busy) return;
        el.disabled = true;
        move({ item_id: p.item_id, from_id: p.from.id, to_id: p.to.id, qty: p.qty }, function (d) {
          closeSheet(); pending = null;
          // Back to "Choose" after every move, so the next one is a fresh, deliberate choice.
          if (d.ok && p.card !== null && data.cards[p.card]) { data.cards[p.card].from_id = 0; renderCards(); }
        });
        break;
      }
      case 'undo': {
        toastEl.innerHTML = '';
        move({ action: 'reverse', transfer_id: +el.dataset.t });
        break;
      }
    }
  });
  document.addEventListener('change', function (e) {
    if (e.target.id === 'rfAnyItem') { anyState = { item: e.target.value, from: null, to: null }; sheetAny(); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && sheetEl.innerHTML) closeSheet();
    // Enter only gets you to the confirm screen; the Move button there still needs a tap.
    if (e.key === 'Enter' && e.target.id === 'rfOtherQty') { e.preventDefault(); sheetEl.querySelector('[data-act="other-go"]').click(); }
    if (e.key === 'Enter' && e.target.id === 'rfAnyQty') { e.preventDefault(); sheetEl.querySelector('[data-act="any-go"]').click(); }
  });

  renderCards();
  window.__refillTest = { data: data, render: renderCards };
})();
