/* Shared app-wide behaviour. Loaded (deferred) from the <head> so the QP helpers
   below exist before any per-page script runs. */

/* ---------- QP: helpers the page scripts share ---------- */
window.QP = (function () {
  // UI text for this page, from lib/i18n.php (header_html emits window.QP_I18N).
  // t('js.pack.units', {n: 3}) — "{n} unit|{n} units" picks by n; Thai has no plural.
  var I18N = window.QP_I18N || {};
  var dev = /^(localhost|127\.0\.0\.1|\[::1\])$/.test(location.hostname), warned = {};
  function t(key, vars) {
    var s = I18N[key];
    if (s == null) {
      if (dev && !warned[key] && window.console) { warned[key] = 1; console.warn('i18n missing: ' + key); }
      s = key;
    }
    s = String(s);
    if (vars) {
      if ('n' in vars && s.indexOf('|') >= 0) { var p = s.split('|'); s = (+vars.n === 1) ? p[0] : p.slice(1).join('|'); }
      s = s.replace(/\{(\w+)\}/g, function (m, k) { return k in vars ? String(vars[k]) : m; });
    }
    return s;
  }

  // Escape any DB- or scan-derived text before it goes into innerHTML.
  // (Item names, source labels, and especially scanned values are untrusted —
  // a crafted QR must never be able to inject markup.)
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // --- Scan feedback: Web Audio tones + a little vibration on phones ---
  var AC = window.AudioContext || window.webkitAudioContext;
  var actx = AC ? new AC() : null;
  function unlockAudio() { if (actx && actx.state === 'suspended') actx.resume(); }
  // Mobile browsers need a user gesture before audio can play — unlock on first tap.
  document.addEventListener('touchend', unlockAudio, { once: true });
  document.addEventListener('click', unlockAudio, { once: true });

  /** One shaped tone. o = {type, from, to, peak, dur, at} */
  function tone(o) {
    if (!actx) return;
    try {
      unlockAudio();
      var osc = actx.createOscillator(), gain = actx.createGain();
      var t = actx.currentTime + (o.at || 0);
      osc.type = o.type || 'sine';
      osc.frequency.setValueAtTime(o.from, t);
      if (o.to) osc.frequency.exponentialRampToValueAtTime(o.to, t + (o.dur || 0.15));
      gain.gain.setValueAtTime(0.0001, t);
      gain.gain.exponentialRampToValueAtTime(o.peak || 0.25, t + 0.012);
      gain.gain.exponentialRampToValueAtTime(0.0001, t + (o.dur || 0.15));
      osc.connect(gain); gain.connect(actx.destination);
      osc.start(t); osc.stop(t + (o.dur || 0.15) + 0.02);
    } catch (e) {}
  }

  function vibrate(p) { if (navigator.vibrate) navigator.vibrate(p); }

  // SVG icon from the page's sprite (lib/icons.php). Names are fixed strings, never data.
  function icon(name, cls) {
    return '<svg class="i' + (cls ? ' ' + cls : '') + '" aria-hidden="true"><use href="#i-' + name + '"/></svg>';
  }

  /**
   * This shipping label has been scanned before — stop and ask whose parcel it is.
   *
   * Two things can be true and they need opposite answers, which is why this asks
   * rather than simply refusing. Either the box in your hand IS the one already on
   * file, and packing it again would deduct the same units twice; or the courier
   * has re-used a number on a genuinely different parcel, and refusing outright
   * would leave you unable to pack it at all.
   *
   * So it shows what the label already is — order, when, who, what was in it —
   * and offers the two answers. Dismissing is the safe default: it does nothing.
   * `opts.onDifferent` is the escape hatch, and callers pass the same request back
   * with allow_duplicate set.
   */
  function dupAlert(dup, opts) {
    opts = opts || {};
    var prev = document.getElementById('qpDupAlert');
    if (prev) prev.remove();

    var d = dup || {};
    var when = d.when ? String(d.when).slice(0, 16) : '';
    var bits = [];
    if (d.status_label) bits.push(d.status_label);
    if (when)           bits.push(when);
    if (d.who)          bits.push(d.who);
    if (d.source)       bits.push(d.source);

    var el = document.createElement('div');
    el.id = 'qpDupAlert';
    el.className = 'dup-alert';
    el.setAttribute('role', 'alertdialog');
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('aria-labelledby', 'qpDupH');
    el.innerHTML =
      '<div class="dup-box">' +
        '<div class="dup-x">' + icon('alert') + '</div>' +
        '<div class="dup-h" id="qpDupH">' + esc(t('js.app.dup_title')) + '</div>' +
        '<div class="dup-track">' + esc(d.tracking || '') + '</div>' +
        '<div class="dup-msg">' + esc(d.message || t('js.app.dup_msg')) + '</div>' +
        (bits.length ? '<div class="dup-meta">' + esc(bits.join(' · ')) + '</div>' : '') +
        (d.summary ? '<div class="dup-lines">' + esc(d.summary) + '</div>' : '') +
        '<div class="dup-q">' + esc(t('js.app.dup_q')) + '</div>' +
        '<button type="button" class="btn primary big" id="qpDupSame">' +
          esc(t('js.app.dup_same')) + '</button>' +
        '<button type="button" class="btn ghost" id="qpDupDiff">' +
          esc(t('js.app.dup_diff')) + '</button>' +
      '</div>';
    document.body.appendChild(el);

    // Loud on purpose: in a forty-box run this is the one thing that must not
    // scroll past. Same buzz pattern as Count's stop sign.
    vibrate([120, 60, 120, 60, 220]);
    tone({ type: 'sawtooth', from: 160, peak: 0.28, dur: 0.32 });

    function close() { el.remove(); }
    document.getElementById('qpDupSame').onclick = function () {
      close(); if (opts.onSame) opts.onSame();
    };
    var diff = document.getElementById('qpDupDiff');
    // Arm-then-confirm, like every other irreversible button in the app: this one
    // ends in stock actually moving twice.
    diff.onclick = function () {
      if (diff.dataset.armed !== '1') {
        diff.dataset.armed = '1';
        diff.textContent = t('js.app.dup_arm');
        setTimeout(function () {
          diff.dataset.armed = '';
          diff.textContent = t('js.app.dup_diff');
        }, 4000);
        return;
      }
      close(); if (opts.onDifferent) opts.onDifferent();
    };
  }

  return {
    t: t, lang: document.documentElement.lang || 'th',
    esc: esc, icon: icon, tone: tone, vibrate: vibrate, unlockAudio: unlockAudio, dupAlert: dupAlert,
    beep:    function () { vibrate(60);  tone({ type: 'square',   from: 880, peak: 0.25, dur: 0.16 }); },
    error:   function () { vibrate(180); tone({ type: 'sawtooth', from: 160, peak: 0.28, dur: 0.32 }); },
    tick:    function () { tone({ type: 'triangle', from: 420, to: 180, peak: 0.22, dur: 0.06 }); },
    lock:    function () { tone({ type: 'square',   from: 1040, peak: 0.2, dur: 0.09 }); },
    success: function () {
      vibrate([40, 50, 40]);
      tone({ type: 'sine', from: 660, peak: 0.3, dur: 0.18 });
      tone({ type: 'sine', from: 990, peak: 0.3, dur: 0.18, at: 0.12 });
    }
  };
})();

/* ---------- Reliable in-page confirm for destructive actions ----------
   Native confirm() popups can be blocked on some mobile browsers,
   which silently stops the form submitting. Instead: first tap arms the button
   ("Tap again to confirm"), second tap within 4s actually submits. */
(function () {
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || !form.hasAttribute || !form.hasAttribute('data-confirm')) return;
    if (form.dataset.armed === '1') return;            // second tap -> let it submit

    e.preventDefault();
    var btn = form.querySelector('button[type="submit"], button:not([type])');
    if (!btn) { form.dataset.armed = '1'; form.submit(); return; }

    if (!btn.dataset.orig) btn.dataset.orig = btn.textContent;
    // "delete-…" forms say what the second tap does.
    btn.textContent = QP.t(/^delete/.test(form.getAttribute('data-confirm') || '') ? 'js.app.tap_delete' : 'js.app.tap_again');
    btn.classList.add('arming');
    form.dataset.armed = '1';

    clearTimeout(form._armTimer);
    form._armTimer = setTimeout(function () {
      form.dataset.armed = '';
      btn.textContent = btn.dataset.orig;
      btn.classList.remove('arming');
    }, 4000);
  }, true);
})();

/* ---------- Pull to refresh ----------
   Only when installed to the home screen. In a normal browser tab Chrome Android
   already has native pull-to-refresh and iOS Safari has its own reload, so a
   custom one there would either double-fire or fight the rubber-band scroll.
   Pages that own the camera opt out with data-no-ptr — a stray downward swipe
   mid-scan must never reload and lose the session. */
(function () {
  var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
                   || navigator.standalone === true;
  if (!standalone) return;
  // This file runs in the <head>, before the body exists: look for the opt-out per gesture.
  function optedOut() { return !!document.querySelector('[data-no-ptr]'); }

  var THRESHOLD = 70, MAX = 110;
  var startY = null, pulled = 0, armed = false, firing = false, bar = null;

  function el() {
    if (!bar) {
      bar = document.createElement('div');
      bar.className = 'ptr';
      bar.innerHTML = '<i></i>';
      document.body.appendChild(bar);
    }
    return bar;
  }
  function height(px) { el().style.height = px + 'px'; }

  document.addEventListener('touchstart', function (e) {
    if (firing || e.touches.length !== 1 || optedOut()) { startY = null; return; }
    var top = (document.scrollingElement || document.documentElement).scrollTop;
    startY = top <= 0 ? e.touches[0].clientY : null;
    pulled = 0; armed = false;
  }, { passive: true });

  document.addEventListener('touchmove', function (e) {
    if (startY === null || firing) return;
    var dy = e.touches[0].clientY - startY;
    if (dy <= 0) { if (armed) { armed = false; height(0); } return; }
    // Only take over the gesture once it's clearly a downward pull at the top.
    if (dy > 8) {
      armed = true;
      if (e.cancelable) e.preventDefault();     // suppress rubber-banding
      pulled = Math.min(MAX, dy * 0.5);          // resistance
      height(pulled);
      el().classList.toggle('spin', pulled >= THRESHOLD);
    }
  }, { passive: false });

  function end() {
    if (startY === null || firing) { startY = null; return; }
    startY = null;
    if (armed && pulled >= THRESHOLD) {
      firing = true;
      el().classList.add('spin');
      height(56);
      location.reload();
    } else {
      height(0);
    }
    armed = false;
  }
  document.addEventListener('touchend', end, { passive: true });
  document.addEventListener('touchcancel', end, { passive: true });
})();

/* ---------- Service worker ----------
   App-shell only: it caches static assets and an offline page. Stock changes must
   always hit the server, so API calls and every POST stay uncached. */
(function () {
  if (!('serviceWorker' in navigator)) return;
  window.addEventListener('load', function () {
    // Read on load: in the <head> there is no body yet, and '/' would miss a subfolder install.
    var base = document.body.dataset.base || '/';
    navigator.serviceWorker.register(base + 'sw.php', { scope: base }).catch(function () {});
  });
})();

/* ---------- Language for offline.html ----------
   The offline page is static; it reads the shop's language from here. */
try { localStorage.setItem('pd_lang', document.documentElement.lang || 'th'); } catch (e) {}
