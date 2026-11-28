(function () {
  /* Filters sheet (History) */
  var fb = document.getElementById('hsFilterBtn'), scrim = document.getElementById('hsScrim');
  if (fb && scrim) {
    var shut = function () { scrim.classList.add('hidden'); fb.focus(); };
    fb.addEventListener('click', function () { scrim.classList.remove('hidden'); });
    scrim.addEventListener('click', function (e) { if (e.target === scrim) shut(); });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !scrim.classList.contains('hidden')) shut();
    });
  }

  var btn = document.getElementById('histScanBtn');
  if (!btn) return;

  var box    = document.getElementById('histReader'),
      input  = document.querySelector('.filters input[name="q"]'),
      form   = document.querySelector('form.filters'),
      note   = document.getElementById('histScanNote');

  var qr = null, scanning = false, busy = false;
  var origHtml = btn.innerHTML;
  function say(t) { if (note) note.textContent = t; }

  function stop() {
    if (!qr || !scanning) return Promise.resolve();
    return qr.stop().then(function () { scanning = false; }).catch(function () {});
  }

  function close() {
    stop().then(function () {
      box.classList.add('hidden');
      btn.innerHTML = origHtml;
      btn.setAttribute('aria-label', QP.t('js.histscan.scan_label'));
      say('');
    });
  }

  function onRead(text) {
    if (busy) return;
    busy = true;
    if (window.QP && QP.beep) QP.beep();
    var code = String(text).trim();
    // Searching is read-only, so the scan can go straight through: drop the code
    // into the same box you would have typed it into and submit.
    stop().then(function () {
      input.value = code;
      say(QP.t('js.histscan.searching'));
      form.submit();
    });
  }

  btn.onclick = function () {
    if (scanning) { close(); return; }

    box.classList.remove('hidden');
    btn.innerHTML = (window.QP && QP.icon) ? QP.icon('x') : QP.t('js.histscan.close');
    btn.setAttribute('aria-label', QP.t('js.histscan.close_scanner'));
    say(QP.t('js.histscan.point'));

    if (!qr) {
      if (!window.QP || !QP.scanner) { say(QP.t('js.histscan.no_scanner')); return; }
      qr = QP.scanner({ host: box, onCode: onRead });
    }
    qr.start()
      .then(function () { scanning = true; })
      .catch(function () { say(QP.t('js.histscan.no_camera')); });
  };
})();
