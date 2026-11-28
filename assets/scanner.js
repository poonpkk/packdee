/* Camera barcode scanner shared by Pack (pack.js), Check (scan.js), Count (count.js) and the
 * History / Orders scan button (histscan.js).
 * Everything is self-hosted: no CDN is needed to scan.
 *
 * Here the camera runs at 1080p and only the box inside the viewfinder (plus a margin) is read,
 * at full camera resolution:
 *   - Android Chrome: the phone's built-in BarcodeDetector.
 *   - Everywhere else (all iPhones — Safari has no usable detector): zxing-wasm in a Web Worker
 *     (assets/scan-worker.js, self-hosted in assets/vendor/zxing).
 *   - If neither loads: the camera box says "Scanner didn’t load. Reload."
 * iPhone 13 Pro and later cannot focus the main lens closer than ~15 cm, so on iPhone the
 * "Dual Wide" camera is chosen when present (it switches to the close-up lens by itself) and a
 * 2× zoom is the default so the phone can be held further back. Zoom and torch buttons appear
 * only when the camera supports them; the choice is remembered on the phone.
 *
 * QP.scanner({ host, frame, onCode(text, format), onState(state, message) }) →
 *   { start() → Promise, pause(), resume(), stop() → Promise, info(), log(line, replaceLast) }
 *   host:  empty element inside the camera box (.pk-reader); the <video> goes in it.
 *   frame: the viewfinder element — what is inside it (plus a margin) gets decoded. Optional.
 *   state: 'starting' | 'on' | 'blocked'.
 * Add ?camdebug=1 to the page URL (remembered until ?camdebug=0) to show camera details, plus
 * the page's own log() lines — Pack writes what happened to each code it read.
 *
 * Sound: an iPhone on silent mutes web audio unless the page plays as "playback" (Safari 17+).
 * The beep matters more than other audio, so camera screens ask for playback: music on
 * the phone pauses while one is open.
 */
(function () {
  'use strict';
  var QP = window.QP = window.QP || {};
  var SELF = (document.currentScript && document.currentScript.src) || '';
  var WORKER_URL = SELF.replace(/scanner\.js(\?[^#]*)?$/, 'scan-worker.js$1');
  var IOS = /iPad|iPhone|iPod/.test(navigator.userAgent) ||
            (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

  // Shipping labels are Code 128 (some carriers Code 39); rack labels are QR. Leaving EAN/UPC
  // out means a product's retail barcode can never be taken for a parcel.
  var FORMATS = ['QRCode', 'Code128', 'Code39'];
  var NATIVE = { QRCode: 'qr_code', Code128: 'code_128', Code39: 'code_39' };
  // UI text: QP.t('js.scanner.<k>') when the page sent it, else the English given here.
  function T(k, en) { var s = QP.t ? QP.t('js.scanner.' + k) : ''; return s && s !== 'js.scanner.' + k ? s : en; }
  var MAX_SIDE = 1280;     // decode box is never bigger than this (px of camera image)
  var MIN_GAP = 50;        // ms between decodes: at most ~20 a second
  var MARGIN = 0.14;       // read a little outside the viewfinder too — aiming is never exact

  function store(k, v) {
    try {
      if (v === undefined) return localStorage.getItem(k);
      if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, String(v));
    } catch (e) {}
    return null;
  }
  var dbgParam = (location.search.match(/[?&]camdebug=?([01]?)/) || [])[1];
  if (dbgParam !== undefined) store('qp.camdebug', dbgParam === '0' ? null : '1');
  var DEBUG = store('qp.camdebug') === '1';

  // ---------- decoders (one per page, shared) ----------
  var decoderP = null;
  function getDecoder() {
    if (!decoderP) decoderP = nativeDecoder().then(function (d) { return d || workerDecoder(); });
    return decoderP;
  }

  function nativeDecoder() {
    // iOS: off by default, and broken even when switched on (WebKit bug 281848).
    if (IOS || !('BarcodeDetector' in window) || !window.BarcodeDetector.getSupportedFormats) return Promise.resolve(null);
    return window.BarcodeDetector.getSupportedFormats().then(function (have) {
      var want = FORMATS.map(function (f) { return NATIVE[f]; });
      if (want.some(function (f) { return have.indexOf(f) < 0; })) return null;
      var det = new window.BarcodeDetector({ formats: want });
      return {
        kind: 'native',
        decode: function (canvas) {
          return det.detect(canvas).then(function (r) {
            return r && r.length ? { text: r[0].rawValue, format: r[0].format } : null;
          });
        }
      };
    }).catch(function () { return null; });
  }

  function workerDecoder() {
    return new Promise(function (resolve, reject) {
      var w;
      try { w = new Worker(WORKER_URL); } catch (e) { reject(e); return; }
      var seq = 0, waiting = {};
      var timer = setTimeout(function () { reject(new Error('Scanner took too long to load.')); }, 25000);
      var api = {
        kind: 'zxing-wasm',
        decode: function (canvas, ctx) {
          var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
          return new Promise(function (res) {
            var id = ++seq;
            waiting[id] = res;
            w.postMessage({ id: id, w: img.width, h: img.height, buf: img.data.buffer, formats: FORMATS },
                          [img.data.buffer]);
          });
        }
      };
      w.onmessage = function (ev) {
        var m = ev.data || {};
        if (m.type === 'ready') { clearTimeout(timer); resolve(api); return; }
        if (m.type === 'error') { clearTimeout(timer); reject(new Error(m.message)); return; }
        var done = waiting[m.id];
        if (!done) return;
        delete waiting[m.id];
        done(m.text ? { text: m.text, format: m.format, ms: m.ms } : (m.err ? Promise.reject(new Error(m.err)) : null));
      };
      w.onerror = function (e) { clearTimeout(timer); reject(new Error((e && e.message) || 'Scanner failed to load.')); };
    });
  }

  function camMessage(e) {
    var n = e && e.name;
    if (n === 'NotAllowedError' || n === 'SecurityError') return T('allow', 'Allow camera access.');
    if (n === 'NotFoundError' || n === 'OverconstrainedError') return T('none', 'No camera found.');
    if (n === 'NotReadableError' || n === 'AbortError') return T('busy', 'Camera is busy. Close other apps.');
    return T('unavailable', 'Camera unavailable.');
  }

  // ---------- one scanner per camera box ----------
  QP.scanner = function (o) {
    var host = o.host, frame = o.frame || null, box = host.parentNode;
    var onCode = o.onCode || function () {}, onState = o.onState || function () {};

    var video = document.createElement('video');
    video.className = 'qs-video';
    video.setAttribute('playsinline', ''); video.setAttribute('muted', ''); video.setAttribute('autoplay', '');
    video.muted = true; video.playsInline = true;
    host.appendChild(video);

    var canvas = document.createElement('canvas');
    var ctx = canvas.getContext('2d', { willReadFrequently: true });

    var stream = null, track = null, dec = null;
    var wanted = false, paused = false, running = false, inflight = false, lastSent = 0, failures = 0;
    var zoomHw = false, zoomRange = null, zoom = 1, levels = [1], torchOn = false, torchOk = false;
    var ctl = null, zoomBtn = null, torchBtn = null, dbg = null;
    var stats = { n: 0, hits: 0, ms: 0, t0: 0, roi: '', err: '', started: 0, firstHit: 0, msSum: 0 };
    var notes = [];

    function state(s, msg) { try { onState(s, msg || ''); } catch (e) {} }
    function log(line, replaceLast) {             // ?camdebug=1 only; the last 6 lines
      if (!DEBUG) return;
      if (replaceLast && notes.length) notes[notes.length - 1] = String(line);
      else { notes.push(String(line)); if (notes.length > 6) notes.shift(); }
    }

    // ----- camera -----
    function getUM(deviceId) {
      var v = { width: { ideal: 1920 }, height: { ideal: 1080 }, frameRate: { ideal: 30 } };
      if (deviceId) v.deviceId = { exact: deviceId }; else v.facingMode = { ideal: 'environment' };
      return navigator.mediaDevices.getUserMedia({ audio: false, video: v });
    }
    function savedCam() { try { return JSON.parse(store('qp.cam') || 'null'); } catch (e) { return null; } }
    function remember(t, id) {
      var st = {}; try { st = t.getSettings(); } catch (e) {}
      store('qp.cam', JSON.stringify({ id: id || st.deviceId || '', label: t.label || '' }));
    }
    // iPhone Pro: prefer the virtual "Dual Wide" camera — it swaps to the ultra-wide lens for
    // close-ups. Labels are only known after permission, and are translated on non-English
    // phones; when nothing matches, the phone's default camera stays.
    function preferDualWide(s) {
      var cur = s.getVideoTracks()[0];
      return navigator.mediaDevices.enumerateDevices().then(function (list) {
        var pick = list.filter(function (d) { return d.kind === 'videoinput' && /dual wide/i.test(d.label); })[0];
        if (!pick || pick.label === cur.label) { remember(cur); return s; }
        s.getTracks().forEach(function (t) { t.stop(); });
        return getUM(pick.deviceId).then(function (s2) { remember(s2.getVideoTracks()[0], pick.deviceId); return s2; },
                                         function () { return getUM(null); });
      }).catch(function () { return s; });
    }
    function openCamera() {
      var saved = IOS ? savedCam() : null;
      var p = saved && saved.id ? getUM(saved.id).catch(function () { return getUM(null); }) : getUM(null);
      return IOS ? p.then(preferDualWide) : p;
    }
    function waitForFrames() {
      return new Promise(function (res) {
        if (video.videoWidth) { res(); return; }
        var done = function () { video.removeEventListener('loadedmetadata', done); res(); };
        video.addEventListener('loadedmetadata', done);
        setTimeout(done, 3000);
      });
    }

    function setupTrack() {
      track = stream.getVideoTracks()[0];
      var caps = {};
      try { caps = track.getCapabilities ? track.getCapabilities() : {}; } catch (e) {}
      if (caps.focusMode && caps.focusMode.indexOf('continuous') >= 0) {
        track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }).catch(function () {});
      }
      zoomHw = !!(caps.zoom && typeof caps.zoom.max === 'number' && caps.zoom.max >= 1.5);
      zoomRange = zoomHw ? caps.zoom : null;
      var lo = zoomHw ? Math.max(1, caps.zoom.min || 1) : 1, hi = zoomHw ? caps.zoom.max : 2;
      levels = [lo, Math.min(hi, Math.max(2, lo))].filter(function (z, i, a) { return a.indexOf(z) === i; });
      // Default 2× only where the camera really zooms (iPhone): more detail per bar, and the
      // phone is held beyond the lens's close-focus limit. Picture-only zoom adds no detail.
      var want = parseFloat(store('qp.zoom'));
      if (!(want > 0)) want = IOS && zoomHw ? 2 : 1;
      zoom = levels.reduce(function (best, z) { return Math.abs(z - want) < Math.abs(best - want) ? z : best; }, levels[0]);
      applyZoom(zoom);
      torchOk = caps.torch === true;
      track.addEventListener('ended', onEnded);
    }

    function applyZoom(z) {
      zoom = z;
      if (zoomHw && track) {
        track.applyConstraints({ advanced: [{ zoom: z }] }).catch(function () {});
        video.style.transform = '';
      } else {
        // No hardware zoom: enlarge the picture instead. The decode box follows what is shown.
        video.style.transform = z > 1 ? 'scale(' + z + ')' : '';
      }
      if (zoomBtn) zoomBtn.textContent = fmtZoom(z);
    }
    function fmtZoom(z) { return (Math.round(z * 10) / 10) + '×'; }

    function buildControls() {
      if (ctl) return;
      ctl = document.createElement('div');
      ctl.className = 'qs-ctl';
      if (levels.length > 1) {
        zoomBtn = document.createElement('button');
        zoomBtn.type = 'button'; zoomBtn.className = 'qs-btn'; zoomBtn.setAttribute('aria-label', T('zoom', 'Zoom'));
        zoomBtn.textContent = fmtZoom(zoom);
        zoomBtn.addEventListener('click', function () {
          var i = levels.indexOf(zoom), next = levels[(i + 1) % levels.length];
          store('qp.zoom', next); applyZoom(next);
        });
        ctl.appendChild(zoomBtn);
      }
      if (torchOk) {
        torchBtn = document.createElement('button');
        torchBtn.type = 'button'; torchBtn.className = 'qs-btn'; torchBtn.setAttribute('aria-label', T('light', 'Light'));
        torchBtn.setAttribute('aria-pressed', 'false');
        torchBtn.innerHTML = QP.icon ? QP.icon('flash') : '⚡';
        torchBtn.addEventListener('click', function () {
          torchOn = !torchOn;
          // iOS 18 reports the torch as off even when it is on, so trust our own flag.
          if (track) track.applyConstraints({ advanced: [{ torch: torchOn }] }).catch(function () { torchOn = false; paintTorch(); });
          paintTorch();
        });
        ctl.appendChild(torchBtn);
      }
      if (ctl.childNodes.length) box.appendChild(ctl);
      if (DEBUG) {
        dbg = document.createElement('div');
        dbg.className = 'qs-dbg';
        box.appendChild(dbg);
        setInterval(paintDebug, 500);
      }
    }
    function paintTorch() {
      if (!torchBtn) return;
      torchBtn.classList.toggle('on', torchOn);
      torchBtn.setAttribute('aria-pressed', torchOn ? 'true' : 'false');
    }

    function onEnded() {
      // iOS can end or freeze the camera after a call or in the home-screen app: reopen it.
      if (!wanted) return;
      running = false;
      setTimeout(function () { if (wanted) reopen(); }, 400);
    }
    function reopen() {
      releaseStream();
      return openCamera().then(attach).then(function () { if (!paused) run(); },
        function (e) { state('blocked', camMessage(e)); });
    }
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState !== 'visible' || !wanted) return;
      if (!track || track.readyState === 'ended') reopen();
      else if (!paused && video.paused) video.play().catch(function () {});
    });

    function attach(s) {
      stream = s;
      video.srcObject = s;
      return Promise.resolve(video.play()).catch(function () {}).then(waitForFrames).then(setupTrack);
    }
    function releaseStream() {
      if (track) track.removeEventListener('ended', onEnded);
      if (stream) stream.getTracks().forEach(function (t) { try { t.stop(); } catch (e) {} });
      stream = null; track = null;
      video.srcObject = null;
    }

    // ----- what to read: the viewfinder box, in camera pixels -----
    function region() {
      var vw = video.videoWidth, vh = video.videoHeight;
      if (!vw || !vh) return null;
      var vr = video.getBoundingClientRect();              // includes the CSS zoom, if any
      if (!vr.width || !vr.height) return null;
      var s = Math.max(vr.width / vw, vr.height / vh);     // object-fit: cover
      var ox = vr.left + (vr.width - vw * s) / 2, oy = vr.top + (vr.height - vh * s) / 2;
      var fr = (frame || host).getBoundingClientRect();
      var mx = fr.width * MARGIN, my = fr.height * MARGIN;
      if (!frame) { mx = -fr.width * 0.1; my = -fr.height * 0.1; }   // no viewfinder: middle 80%
      var x0 = Math.max(0, Math.floor((fr.left - mx - ox) / s)), y0 = Math.max(0, Math.floor((fr.top - my - oy) / s));
      var x1 = Math.min(vw, Math.ceil((fr.right + mx - ox) / s)), y1 = Math.min(vh, Math.ceil((fr.bottom + my - oy) / s));
      var sw = x1 - x0, sh = y1 - y0;
      if (sw < 32 || sh < 32) return null;
      var k = Math.min(1, MAX_SIDE / Math.max(sw, sh));
      return { sx: x0, sy: y0, sw: sw, sh: sh, dw: Math.round(sw * k), dh: Math.round(sh * k) };
    }

    // ----- decode loop: one frame in flight at a time -----
    function run() {
      if (running || !dec) return;
      running = true;
      stats.t0 = performance.now(); stats.n = 0; stats.hits = 0; stats.msSum = 0; stats.firstHit = 0;
      next();
    }
    function next() {
      if (!running) return;
      if (video.requestVideoFrameCallback) video.requestVideoFrameCallback(step);
      else requestAnimationFrame(step);
    }
    function step() {
      if (!running) return;
      var now = performance.now();
      if (!inflight && now - lastSent >= MIN_GAP && video.readyState >= 2) {
        var r = region();
        if (r) {
          if (canvas.width !== r.dw || canvas.height !== r.dh) { canvas.width = r.dw; canvas.height = r.dh; }
          ctx.drawImage(video, r.sx, r.sy, r.sw, r.sh, 0, 0, r.dw, r.dh);
          stats.roi = r.sw + '×' + r.sh + ' @' + r.sx + ',' + r.sy + (r.dw !== r.sw ? ' →' + r.dw + '×' + r.dh : '');
          inflight = true; lastSent = now;
          var t0 = performance.now();
          Promise.resolve().then(function () { return dec.decode(canvas, ctx); }).then(function (res) {
            inflight = false; failures = 0;
            stats.n++; stats.ms = res && res.ms != null ? res.ms : Math.round(performance.now() - t0); stats.msSum += stats.ms;
            if (res && res.text && running) {
              stats.hits++;
              if (!stats.firstHit) stats.firstHit = performance.now();
              onCode(String(res.text), res.format || '');
            }
          }, function (e) {
            inflight = false; stats.err = String((e && e.message) || e);
            if (++failures >= 8 && dec.kind === 'native') {          // a broken built-in detector: use our own
              failures = 0; decoderP = workerDecoder(); decoderP.then(function (d) { dec = d; }, noDecoder);
            }
          });
        }
      }
      next();
    }

    function paintDebug() {
      if (!dbg) return;
      var st = {}; try { st = track ? track.getSettings() : {}; } catch (e) {}
      var secs = Math.max(0.001, (performance.now() - stats.t0) / 1000);
      dbg.textContent = [
        'camera  ' + (track ? track.label || '?' : '—'),
        'stream  ' + (st.width || video.videoWidth) + '×' + (st.height || video.videoHeight) + (st.frameRate ? ' @' + Math.round(st.frameRate) : ''),
        'zoom    ' + fmtZoom(zoom) + (zoomHw ? ' (camera ' + zoomRange.min + '–' + zoomRange.max + ')' : ' (picture only)'),
        'torch   ' + (torchOk ? 'yes' : 'no'),
        'reader  ' + (dec ? dec.kind : 'loading…') + (stats.n ? ' · ' + stats.ms + ' ms · ' + (stats.n / secs).toFixed(1) + '/s' : ''),
        'box     ' + (stats.roi || '—'),
        'reads   ' + stats.hits + (stats.err ? ' · ' + stats.err.slice(0, 40) : '')
      ].concat(notes).join('\n');
    }

    // ----- no decoder at all (no WebAssembly, or the files didn't load) -----
    function noDecoder(err) {
      stats.err = String((err && err.message) || err || '');
      running = false;
      releaseStream();
      state('blocked', T('no_decoder', 'Scanner didn’t load. Reload.'));
    }

    // ----- public -----
    function start() {
      if (wanted) return Promise.resolve();
      wanted = true;
      try { if (navigator.audioSession) navigator.audioSession.type = 'playback'; } catch (e) {}   // beep on silent
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        wanted = false; state('blocked', T('https', 'Camera needs a secure https page.'));
        return Promise.reject(new Error('no getUserMedia'));
      }
      state('starting');
      stats.started = performance.now();
      if (!video.parentNode) host.appendChild(video);
      var decP = getDecoder();                       // the decoder loads while the camera opens
      return openCamera().then(attach).then(function () {
        buildControls();
        if (paused) video.pause();
        state('on');
        decP.then(function (d) { dec = d; if (wanted && !paused) run(); },
                  function (e) { if (wanted) noDecoder(e); });
      }, function (e) {
        wanted = false;
        state('blocked', camMessage(e));
        throw e;
      });
    }
    function pause() {
      paused = true; running = false;
      try { video.pause(); } catch (e) {}
    }
    function resume() {
      paused = false;
      if (!stream) return;
      Promise.resolve(video.play()).catch(function () {});
      run();
    }
    function stop() {
      wanted = false; running = false;
      if (torchOn) { torchOn = false; paintTorch(); }
      releaseStream();
      return Promise.resolve();
    }
    function info() {
      var secs = Math.max(0.001, (performance.now() - stats.t0) / 1000);
      return { backend: dec ? dec.kind : null, zoom: zoom, zoomHw: zoomHw,
               reads: stats.hits, decodes: stats.n, avgMs: stats.n ? Math.round(stats.msSum / stats.n) : null,
               perSec: +(stats.n / secs).toFixed(1), readsPerSec: +(stats.hits / secs).toFixed(1),
               readyMs: stats.t0 ? Math.round(stats.t0 - stats.started) : null,
               firstMs: stats.firstHit ? Math.round(stats.firstHit - stats.t0) : null,
               box: stats.roi, camera: track ? track.label : '', width: video.videoWidth, height: video.videoHeight,
               error: stats.err || null };
    }
    var api = { start: start, pause: pause, resume: resume, stop: stop, info: info, log: log };
    (QP._scanners = QP._scanners || []).push(api);
    return api;
  };
})();
