<?php
/** Every dashboard dataset for one date range, in a single JSON payload.
 *  One request rather than a dozen: at this shop's volume the whole thing is a
 *  handful of index range scans, and one round trip keeps the page simple. */
require_once __DIR__ . '/../lib/analytics.php';
require_admin();

/** Accept only a real Y-m-d date; anything else falls back. */
function an_date(?string $v, string $fallback): string {
    if (!$v) return $fallback;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : $fallback;
}

// Default range is today, matching analytics.php — the page always sends explicit
// from/to, so this only covers a direct hit on the endpoint.
$to   = an_date($_GET['to']   ?? null, date('Y-m-d'));
$from = an_date($_GET['from'] ?? null, date('Y-m-d'));
if (strtotime($from) > strtotime($to)) [$from, $to] = [$to, $from];

// Source must be one that exists, so it can't become an arbitrary filter value.
$src = trim((string)($_GET['src'] ?? ''));
if ($src !== '') {
    $known = array_map(fn($s) => $s['label'], get_pick_sources(false));
    if (!in_array($src, $known, true)) $src = '';
}

try {
    json_out(['ok' => true] + an_dashboard($from, $to, $src ?: null));
} catch (Throwable $e) {
    error_log('analytics: ' . $e->getMessage());
    json_out(['ok' => false, 'error' => 'Couldn’t load. Try again.'], 500);
}
