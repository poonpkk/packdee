<?php
/** Service worker, served as JS so APP_VERSION can be baked into the cache name.
 *  With no build step this is what makes a release roll the cache: the file's
 *  bytes change on every version bump, which is exactly the signal browsers use
 *  to install an updated worker.
 *
 *  Scope note: this must stay at the app root to control the whole app. */
require_once __DIR__ . '/lib/db.php';
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-cache');           // always re-check the worker itself

$dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$base = ($dir === '' ? '' : $dir) . '/';
$v = defined('APP_VERSION') ? APP_VERSION : '0';
?>
const V = '<?= $v ?>';
const BASE = '<?= $base ?>';
const CACHE = 'packdee-' + V;
const OFFLINE = BASE + 'offline.html';

// Only the shell: the offline page and the versioned static assets.
const PRECACHE = [OFFLINE, BASE + 'assets/app.css?v=' + V, BASE + 'assets/app.js?v=' + V];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;                       // never touch writes
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  // Stock data must always be live — API and uploaded photos bypass the cache.
  if (url.pathname.includes('/api/') || url.pathname.includes('/uploads/')) return;

  // Pages: always network. If the network is gone, show the offline page rather
  // than a stale screen that might show wrong stock numbers.
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => caches.match(OFFLINE)));
    return;
  }

  // Static assets: cache-first is safe because asset_url() versions every URL.
  if (url.pathname.includes('/assets/')) {
    e.respondWith(
      caches.match(req).then((hit) => hit || fetch(req).then((res) => {
        if (res && res.ok) {
          const copy = res.clone();
          caches.open(CACHE).then((c) => c.put(req, copy));
        }
        return res;
      }))
    );
  }
});
