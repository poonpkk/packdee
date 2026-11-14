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
      btn.setAttribute('aria-label', 'Scan label');
      say('');
    });
  }

  btn.onclick = function () {
    if (scanning) { close(); return; }

    box.classList.remove('hidden');
    btn.innerHTML = (window.QP && QP.icon) ? QP.icon('x') : 'Close';
    btn.setAttribute('aria-label', 'Close scanner');
    say('Point the camera at the label.');

    if (!qr) qr = new Html5Qrcode('histReader');
    qr.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 240, height: 160 } },
      function (text) {
        if (busy) return;
        busy = true;
        if (window.QP && QP.beep) QP.beep();
        var code = String(text).trim();
        // Searching is read-only, so the scan can go straight through: drop the code
        // into the same box you would have typed it into and submit.
        stop().then(function () {
          input.value = code;
          say('Searching…');
          form.submit();
        });
      },
      function () {})
      .then(function () { scanning = true; })
      .catch(function (e) {
        say('Camera unavailable. Allow camera access.');
      });
  };
})();
