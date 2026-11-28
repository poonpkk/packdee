/* Barcode decoding for assets/scanner.js, off the main thread so taps stay instant.
 *
 * zxing-wasm (ZXing C++ compiled to WebAssembly, MIT / Apache-2.0) is self-hosted in
 * assets/vendor/zxing — pinned to 3.1.6, no CDN at run time. The worker is opened as
 * assets/scan-worker.js?v=<APP_VERSION>; the same ?v= goes on the files it loads so a
 * release never mixes old and new copies.
 *
 * Messages in:  { id, w, h, buf: ArrayBuffer (RGBA), formats: ['QRCode', 'Code128', …] }
 * Messages out: { type: 'ready' } once, or { type: 'error', message } if loading failed;
 *               then per frame { id, text, format, ms } (text '' when nothing was read).
 */
'use strict';
var BASE = self.location.href.replace(/[^/]*$/, '');                 // …/assets/
var VER = (self.location.search.match(/[?&]v=([^&#]*)/) || [])[1] || '';
var Q = VER ? '?v=' + VER : '';
var ready;

try {
  importScripts(BASE + 'vendor/zxing/zxing-reader.min.js' + Q);
  ready = Promise.resolve(self.ZXingWASM.prepareZXingModule({
    overrides: {
      locateFile: function (path, prefix) {
        return /\.wasm$/.test(path) ? BASE + 'vendor/zxing/' + path + Q : prefix + path;
      }
    },
    fireImmediately: true
  }));
} catch (e) {
  ready = Promise.reject(e);
}

ready.then(function () { self.postMessage({ type: 'ready' }); },
           function (e) { self.postMessage({ type: 'error', message: String((e && e.message) || e) }); });

// Labels are black on white and staff hold them roughly level, so: no inverted pass, but
// keep rotation (a parcel can be sideways) and the harder search. Stop at the first code.
var opts = null;

self.onmessage = function (ev) {
  var m = ev.data, t0 = performance.now();
  if (!opts) {
    opts = { formats: m.formats, tryHarder: true, tryRotate: true, tryInvert: false,
             tryDownscale: true, maxNumberOfSymbols: 1 };
  }
  ready.then(function () {
    return self.ZXingWASM.readBarcodes(new ImageData(new Uint8ClampedArray(m.buf), m.w, m.h), opts);
  }).then(function (found) {
    var hit = null;
    for (var i = 0; i < found.length; i++) if (found[i].isValid && found[i].text) { hit = found[i]; break; }
    self.postMessage({ id: m.id, text: hit ? hit.text : '', format: hit ? hit.format : '',
                       ms: Math.round(performance.now() - t0) });
  }, function (e) {
    self.postMessage({ id: m.id, text: '', format: '', ms: Math.round(performance.now() - t0),
                       err: String((e && e.message) || e) });
  });
};
