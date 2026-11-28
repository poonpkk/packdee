<?php
/** Session, login state, CSRF, and small view helpers. */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';

function boot(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

function current_user(): ?array {
    boot();
    if (empty($_SESSION['uid'])) return null;
    static $u = null;
    if ($u === null) {
        $st = db()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
        $st->execute([$_SESSION['uid']]);
        $u = $st->fetch() ?: null;
    }
    return $u;
}

function require_login(): array {
    $u = current_user();
    if (!$u) { header('Location: ' . base_url('login.php')); exit; }
    return $u;
}

function require_admin(): array {
    $u = require_login();
    if ($u['role'] !== 'admin') { http_response_code(403); exit(t('common.err.admins_only')); }
    return $u;
}

// --- Login throttle: defend short numeric PINs against brute force. ---
// Counted per IP + username, so behind a tunnel or shop Wi-Fi (every phone shares one
// IP) one person's typos lock out only their own username. A looser per-IP cap still
// stops someone working through usernames from one address.
const LOGIN_MAX_FAILS    = 8;    // failures allowed per IP + username within the window
const LOGIN_MAX_FAILS_IP = 30;   // failures allowed per IP, all usernames together
const LOGIN_WINDOW_MIN   = 15;   // rolling window, in minutes

/** Best-effort client IP. */
function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/** Username as the throttle counts it: trimmed, lower-case, fits login_attempts.username. */
function login_throttle_name(?string $username): string {
    // login.php checks the lockout before it reads the form, so fall back to the POST.
    $u = trim((string)($username ?? ($_POST['username'] ?? '')));
    return mb_substr(mb_strtolower($u, 'UTF-8'), 0, 40, 'UTF-8');
}

/**
 * Is this IP + username currently locked out (or this IP, across all usernames)?
 * Degrades to "false" (no throttle) if the login_attempts table doesn't exist yet —
 * so an admin can still log in to run the migration that creates it.
 */
function login_blocked(string $ip, ?string $username = null): bool {
    $name = login_throttle_name($username);
    try {
        $st = db()->prepare('SELECT COUNT(*) AS ip_fails,
                                    COALESCE(SUM(LOWER(username) = ?), 0) AS user_fails
                             FROM login_attempts
                             WHERE ip = ? AND attempted_at > (NOW() - INTERVAL ' . LOGIN_WINDOW_MIN . ' MINUTE)');
        $st->execute([$name, $ip]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return (int)$r['user_fails'] >= LOGIN_MAX_FAILS || (int)$r['ip_fails'] >= LOGIN_MAX_FAILS_IP;
    } catch (PDOException $e) {
        return false;
    }
}

function record_login_failure(string $ip, ?string $username = null): void {
    try {
        db()->prepare('INSERT INTO login_attempts (ip, username) VALUES (?,?)')->execute([$ip, login_throttle_name($username)]);
        // Opportunistically prune old rows so the table stays small.
        db()->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
    } catch (PDOException $e) { /* table not migrated yet — skip */ }
}

/** After a good login: forget that username's failures only — others on the same IP keep theirs. */
function clear_login_failures(string $ip, ?string $username = null): void {
    try {
        db()->prepare('DELETE FROM login_attempts WHERE ip = ? AND LOWER(username) = ?')
            ->execute([$ip, login_throttle_name($username)]);
    } catch (PDOException $e) { /* table not migrated yet — skip */ }
}

/** CSRF token for forms + API POSTs. */
function csrf_token(): string {
    boot();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function check_csrf(?string $t): bool {
    boot();
    return !empty($t) && hash_equals($_SESSION['csrf'] ?? '', $t);
}

/** Asset URL with a version query so browsers refetch after each release. */
function asset_url(string $path): string {
    $v = defined('APP_VERSION') ? APP_VERSION : '1';
    return base_url($path) . '?v=' . $v;
}

/** Build a URL relative to the app root, so it works in any subfolder. */
function base_url(string $path = ''): string {
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    // Pages in /admin or /api are one level deep; normalise to app root.
    $dir = preg_replace('#/(admin|api)$#', '', $dir);
    return ($dir === '' ? '' : $dir) . '/' . ltrim($path, '/');
}

function e(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** Web URL for a stored item image, or null if none. */
function item_img_url(?string $path): ?string {
    return $path ? base_url($path) : null;
}

/** Log any stock change to the history. Skips no-op (delta 0). */
function record_movement(int $itemId, int $userId, string $userName, string $type, int $delta, int $qtyAfter, ?string $source = null, ?string $note = null, ?int $locationId = null, ?string $locationLabel = null): void {
    if ($delta === 0) return;
    db()->prepare('INSERT INTO movements (item_id,user_id,user_name,type,delta,qty_after,source,note,location_id,location_label) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$itemId, $userId, $userName, $type, $delta, $qtyAfter, $source, $note, $locationId, $locationLabel]);
}

/**
 * Split a scanned QR payload into SKU + optional location id.
 * The primary location's label carries just the SKU (all labels printed before
 * locations existed); additional locations get "SKU@<location_id>".
 */
/**
 * Is this payload one of our own rack labels?
 *
 * Rack QRs are printed by this app and ARE the SKU; tracking numbers come from a
 * courier. So when a code could be read as either, the rack always wins — and a
 * courier number that equals a SKU means the tracking data is wrong, not the label.
 * Used both to resolve a scan and to refuse storing a rack code as a tracking number.
 */
function is_rack_code(?string $code): bool {
    if ($code === null || $code === '') return false;
    $p = parse_qr_payload($code);
    if ($p['sku'] === null) return false;
    $st = db()->prepare('SELECT 1 FROM items WHERE sku = ? AND active = 1');
    $st->execute([$p['sku']]);
    return (bool)$st->fetchColumn();
}

function parse_qr_payload(string $code): array {
    // "LOC:<shelf>" is the shelf (mother) label — it names a place, not a SKU, so it
    // only makes sense for looking stock up, never for picking. SKUs must therefore
    // not start with "LOC:".
    if (preg_match('/^LOC:(.+)$/i', $code, $m)) {
        return ['sku' => null, 'location_id' => null, 'group' => trim($m[1])];
    }
    if (preg_match('/^(.+)@(\d+)$/', $code, $m)) {
        return ['sku' => $m[1], 'location_id' => (int)$m[2], 'group' => null];
    }
    return ['sku' => $code, 'location_id' => null, 'group' => null];
}

/** QR payload for a shelf/parent location. */
function group_qr_payload(string $name): string { return 'LOC:' . $name; }

/**
 * Everything sitting on a shelf: its floors and every SKU across them.
 * Accepts a parent name (rolls up its children) or a plain location label.
 * Returns null when the name matches nothing.
 */
function get_group_stock(string $name): ?array {
    $children = get_location_groups()[$name] ?? null;
    $labels   = $children ?: (in_array($name, get_location_labels(), true) ? [$name] : []);
    if (!$labels) return null;

    $in = implode(',', array_fill(0, count($labels), '?'));
    $st = db()->prepare("SELECT l.label, l.qty, i.id AS item_id, i.sku, i.name, i.unit, i.image_path
                         FROM item_locations l JOIN items i ON i.id = l.item_id
                         WHERE l.label IN ($in) AND l.active = 1 AND i.active = 1
                         ORDER BY i.name, l.label");
    $st->execute($labels);

    $floors = array_fill_keys($labels, ['units' => 0, 'skus' => 0]);
    $items  = [];
    foreach ($st as $r) {
        $q = (int)$r['qty'];
        $floors[$r['label']]['units'] += $q;
        if ($q > 0) $floors[$r['label']]['skus']++;
        $id = (int)$r['item_id'];
        if (!isset($items[$id])) {
            $items[$id] = ['sku' => $r['sku'], 'name' => $r['name'], 'unit' => $r['unit'],
                           'image_url' => item_img_url($r['image_path']), 'qty' => 0, 'where' => []];
        }
        $items[$id]['qty'] += $q;
        if ($q > 0) $items[$id]['where'][] = ['label' => $r['label'], 'qty' => $q];
    }
    // Empty SKUs last, then biggest first — the shelf reads as "what's here".
    uasort($items, fn($a, $b) => ($b['qty'] <=> $a['qty']) ?: strcasecmp($a['name'], $b['name']));

    return [
        'name'     => $name,
        'is_group' => (bool)$children,
        'units'    => array_sum(array_map(fn($f) => $f['units'], $floors)),
        'skus'     => count(array_filter($items, fn($i) => $i['qty'] > 0)),
        'floors'   => array_map(fn($l) => ['label' => $l] + $floors[$l], $labels),
        'items'    => array_values($items),
    ];
}

/** Locations of an item, primary first. */
function get_item_locations(int $itemId, bool $activeOnly = true): array {
    $sql = 'SELECT * FROM item_locations WHERE item_id = ? '
         . ($activeOnly ? 'AND active = 1 ' : '')
         . 'ORDER BY is_primary DESC, sort_order, id';
    $st = db()->prepare($sql);
    $st->execute([$itemId]);
    return $st->fetchAll();
}

/** QR payload for a location row (bare SKU for the primary, SKU@id otherwise). */
function location_qr_payload(string $sku, array $loc): string {
    return !empty($loc['is_primary']) ? $sku : $sku . '@' . (int)$loc['id'];
}

/**
 * Shop-wide preference. Degrades to the default if app_settings doesn't exist
 * yet, so a page still renders before the migration has been run.
 */
/** Shared store behind get_setting/set_setting, so a write is visible to later reads
 *  in the same request (a stale static here silently shows pre-save values). */
function &settings_cache(): array {
    static $cache = [];
    return $cache;
}

function get_setting(string $key, ?string $default = null): ?string {
    $cache =& settings_cache();
    if (array_key_exists($key, $cache)) return $cache[$key] ?? $default;
    try {
        $st = db()->prepare('SELECT v FROM app_settings WHERE k = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        $cache[$key] = $v === false ? null : $v;
    } catch (PDOException $e) {
        $cache[$key] = null;
    }
    return $cache[$key] ?? $default;
}

function set_setting(string $key, ?string $value): void {
    db()->prepare('INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute([$key, $value]);
    $cache =& settings_cache();
    $cache[$key] = $value;
}

/** Distinct location labels in use, for pickers/settings dropdowns. */
function get_location_labels(): array {
    return db()->query('SELECT DISTINCT l.label FROM item_locations l JOIN items i ON i.id = l.item_id
                        WHERE l.active = 1 AND i.active = 1 ORDER BY l.label')->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Per-user view preferences (list sorts, compact rows). Shop-wide settings go in
 * app_settings; these are personal, so one picker's choices never change another's.
 * Degrades to the default before migration #15 has run.
 */
function get_user_pref(string $key, ?string $default = null): ?string {
    static $cache = null;
    $u = current_user();
    if (!$u) return $default;
    if ($cache === null) {
        $cache = [];
        try {
            $st = db()->prepare('SELECT k, v FROM user_prefs WHERE user_id = ?');
            $st->execute([$u['id']]);
            foreach ($st as $r) $cache[$r['k']] = $r['v'];
        } catch (PDOException $e) { /* table not migrated yet */ }
    }
    return array_key_exists($key, $cache) && $cache[$key] !== null ? $cache[$key] : $default;
}

function set_user_pref(string $key, ?string $value): void {
    $u = current_user();
    if (!$u) return;
    try {
        if ($value === null) {
            db()->prepare('DELETE FROM user_prefs WHERE user_id = ? AND k = ?')->execute([$u['id'], $key]);
        } else {
            db()->prepare('INSERT INTO user_prefs (user_id, k, v) VALUES (?,?,?)
                           ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$u['id'], $key, $value]);
        }
    } catch (PDOException $e) { /* table not migrated yet — preference just won't stick */ }
}

/** Wipe this user's saved view choices (the "Reset my view" button). */
function reset_user_prefs(): void {
    $u = current_user();
    if (!$u) return;
    try { db()->prepare('DELETE FROM user_prefs WHERE user_id = ?')->execute([$u['id']]); }
    catch (PDOException $e) { /* nothing to reset */ }
}

/**
 * Read a view choice from the querystring, remember it as this user's default, and
 * return it. Anything not in $allowed is ignored, so these values can pick an ORDER BY
 * clause without ever reaching SQL as text.
 */
function view_choice(string $key, array $allowed, string $default): string {
    if (isset($_GET[$key])) {
        $v = (string)$_GET[$key];
        if (in_array($v, $allowed, true)) { set_user_pref($key, $v); return $v; }
    }
    $saved = (string)get_user_pref($key, $default);
    return in_array($saved, $allowed, true) ? $saved : $default;
}

/**
 * The names that actually appear in "Stock by location": a shelf stands in for its
 * floors, everything else speaks for itself. Pin/hide work on these, not on raw
 * labels — otherwise a grouped shelf could never be pinned.
 */
function get_display_locations(): array {
    $parents = get_location_parents();
    $names = [];
    foreach (get_location_labels() as $l) $names[$parents[$l] ?? $l] = true;
    $names = array_keys($names);
    sort($names, SORT_NATURAL | SORT_FLAG_CASE);
    return $names;
}

/** A stored JSON list of display names, minus any that no longer exist. */
function get_location_list_setting(string $key): array {
    $raw = get_setting($key);
    if ($raw === null || $raw === '') return [];
    $arr = json_decode($raw, true);
    if (!is_array($arr)) return [];
    $live = get_display_locations();
    return array_values(array_filter(array_map('strval', $arr), fn($s) => in_array($s, $live, true)));
}

/** Locations promoted to the top of the summary lists, in the order chosen. */
function get_pinned_locations(): array { return get_location_list_setting('loc_pinned'); }

/** Locations kept out of the summary lists (display-only — stock still counts). */
function get_hidden_locations(): array { return get_location_list_setting('loc_hidden'); }

function set_location_display(array $pinned, array $hidden): void {
    $clean = function (array $a) {
        return array_values(array_unique(array_filter(array_map('strval', $a), fn($s) => $s !== '')));
    };
    $pinned = $clean($pinned);
    $hidden = $clean($hidden);
    $hidden = array_values(array_diff($hidden, $pinned));   // pinned wins if both were sent
    set_setting('loc_pinned', $pinned ? json_encode($pinned, JSON_UNESCAPED_UNICODE) : null);
    set_setting('loc_hidden', $hidden ? json_encode($hidden, JSON_UNESCAPED_UNICODE) : null);
}

/** Custom title for the Home packing-bay card, or null to use the automatic one. */
function get_packing_bay_name(): ?string {
    $v = trim((string)get_setting('packing_bay_name'));
    return $v !== '' ? $v : null;
}

/** child label => parent name. Empty before migration #16 has run. */
function &location_parents_cache(): array {
    static $c = ['map' => null];
    return $c;
}

function get_location_parents(): array {
    $c =& location_parents_cache();
    if ($c['map'] !== null) return $c['map'];
    $map = [];
    try {
        foreach (db()->query('SELECT label, parent FROM location_parents ORDER BY sort_order, label') as $r) {
            $map[$r['label']] = $r['parent'];
        }
    } catch (PDOException $e) { /* table not migrated yet */ }
    $c['map'] = $map;
    return $map;
}

/** parent name => [child labels], in the order they were arranged. */
function get_location_groups(): array {
    $out = [];
    foreach (get_location_parents() as $label => $parent) $out[$parent][] = $label;
    return $out;
}

/** Replace the whole mapping in one go (Settings posts the full picture). */
function set_location_parents(array $map): void {
    $pdo = db();
    $pdo->exec('DELETE FROM location_parents');
    $ins = $pdo->prepare('INSERT INTO location_parents (label, parent, sort_order) VALUES (?,?,?)');
    $i = 0;
    foreach ($map as $label => $parent) {
        $label = trim((string)$label); $parent = trim((string)$parent);
        if ($label === '' || $parent === '' || $label === $parent) continue;
        $ins->execute([$label, $parent, $i++]);
    }
    $c =& location_parents_cache();
    $c['map'] = null;   // re-read, so the page rendered after saving shows the new grouping
}

/**
 * Units + distinct SKUs per location, with child locations rolled up under their
 * parent shelf. Built from one raw query rather than SQL GROUP BY so the SKU
 * counts stay exact at both levels — a SKU on two floors of a shelf is one SKU.
 */
function get_location_totals(): array {
    $parents = get_location_parents();
    $raw = db()->query('SELECT l.label, l.item_id, l.qty FROM item_locations l
                        JOIN items i ON i.id = l.item_id
                        WHERE l.active = 1 AND i.active = 1')->fetchAll();

    $agg = [];   // key => ['units'=>, 'items'=>[id=>true], 'kids'=>[label=>['units','items']]]
    foreach ($raw as $r) {
        $label  = $r['label'];
        $parent = $parents[$label] ?? null;
        $key    = $parent ?? $label;
        $qty    = (int)$r['qty'];

        $agg[$key]['units'] = ($agg[$key]['units'] ?? 0) + $qty;
        $agg[$key]['items'][(int)$r['item_id']] = true;
        if ($parent !== null) {
            $agg[$key]['kids'][$label]['units'] = ($agg[$key]['kids'][$label]['units'] ?? 0) + $qty;
            $agg[$key]['kids'][$label]['items'][(int)$r['item_id']] = true;
        }
    }

    $rows = [];
    foreach ($agg as $key => $a) {
        $children = [];
        foreach ($a['kids'] ?? [] as $label => $k) {
            $children[] = ['label' => $label, 'units' => (int)$k['units'], 'skus' => count($k['items'])];
        }
        // Floors read best in shelf order (Top, Mid, Base as arranged), not by size.
        $order = array_keys($parents, $key, true);
        usort($children, fn($x, $y) => array_search($x['label'], $order, true) <=> array_search($y['label'], $order, true));
        $rows[] = ['label' => $key, 'units' => (int)$a['units'], 'skus' => count($a['items']), 'children' => $children];
    }
    usort($rows, fn($a, $b) => ($b['units'] <=> $a['units']) ?: strcasecmp($a['label'], $b['label']));
    return $rows;
}

/**
 * Does this list row represent packing-bay stock? A rolled-up shelf counts when any
 * of its floors is part of the bay — otherwise grouping a shelf would silently drop
 * the tag that explains where the Home number comes from.
 */
function row_is_bay(array $row, array $bayLabels): bool {
    if (in_array($row['label'], $bayLabels, true)) return true;
    foreach ($row['children'] ?? [] as $k) {
        if (in_array($k['label'], $bayLabels, true)) return true;
    }
    return false;
}

/**
 * Decide what the "Stock by location" list shows and in what order — the single
 * place those rules live, so Home and Inventory can't drift apart.
 * Hidden rows are summarised rather than dropped, so the visible rows plus the
 * hidden total always reconcile with "Total units".
 */
function arrange_locations(array $rows, string $sort = 'units', ?array $pinned = null, ?array $hidden = null): array {
    $pinned = $pinned ?? get_pinned_locations();
    $hidden = $hidden ?? get_hidden_locations();

    $visible = $hiddenRows = [];
    foreach ($rows as $r) {
        if (in_array($r['label'], $hidden, true)) $hiddenRows[] = $r; else $visible[] = $r;
    }

    // "low" puts the nearly-empty shelves on top — that's the refill list.
    $cmp = [
        'name'  => fn($a, $b) => strcasecmp($a['label'], $b['label']),
        'low'   => fn($a, $b) => ((int)$a['units'] <=> (int)$b['units']) ?: strcasecmp($a['label'], $b['label']),
        'units' => fn($a, $b) => ((int)$b['units'] <=> (int)$a['units']) ?: strcasecmp($a['label'], $b['label']),
    ][$sort] ?? null;
    $cmp = $cmp ?? fn($a, $b) => ((int)$b['units'] <=> (int)$a['units']) ?: strcasecmp($a['label'], $b['label']);

    $head = $tail = [];
    foreach ($visible as $r) {
        if (in_array($r['label'], $pinned, true)) $head[] = $r; else $tail[] = $r;
    }
    // Pinned keep the order chosen in Settings; the rest follow the picked sort.
    usort($head, fn($a, $b) => array_search($a['label'], $pinned, true) <=> array_search($b['label'], $pinned, true));
    usort($tail, $cmp);

    return [
        'visible'      => array_merge($head, $tail),
        'pinned'       => $pinned,
        'hidden_count' => count($hiddenRows),
        'hidden_units' => array_sum(array_map(fn($r) => (int)$r['units'], $hiddenRows)),
    ];
}

/** A packing rack below this many units is low (Home, Refill, Inventory). */
const RACK_LOW = 10;

/**
 * Active items that are low: total at or under the item's low-stock level, or its
 * packing rack (the fullest one, if it has several) under RACK_LOW. id => true.
 */
function low_stock_item_ids(): array {
    $low = [];
    foreach (db()->query('SELECT id FROM items WHERE active = 1 AND qty <= min_qty') as $r) $low[(int)$r['id']] = true;
    $bay = get_packing_bay_labels();
    if ($bay) {
        $in = implode(',', array_fill(0, count($bay), '?'));
        $st = db()->prepare("SELECT l.item_id, MAX(l.qty) AS q FROM item_locations l JOIN items i ON i.id = l.item_id
                             WHERE l.active = 1 AND i.active = 1 AND l.label IN ($in) GROUP BY l.item_id");
        $st->execute($bay);
        foreach ($st->fetchAll() as $r) if ((int)$r['q'] < RACK_LOW) $low[(int)$r['item_id']] = true;
    }
    return $low;
}

/**
 * Which locations count as the packing bay. Stored as a JSON array so several
 * shelves (e.g. a rack's Top/Mid/Base) can be totalled as one working area.
 */
function get_packing_bay_labels(): array {
    $raw = get_setting('packing_bay_labels');
    if ($raw !== null && $raw !== '') {
        $arr = json_decode($raw, true);
        if (is_array($arr)) return array_values(array_filter(array_map('strval', $arr), fn($s) => $s !== ''));
    }
    // Falls back to the single-label key this setting used before it went multi-select.
    $one = get_setting('packing_bay_label');
    return ($one !== null && $one !== '') ? [$one] : [];
}

function set_packing_bay_labels(array $labels): void {
    $labels = array_values(array_unique(array_filter(array_map('strval', $labels), fn($s) => $s !== '')));
    set_setting('packing_bay_labels', $labels ? json_encode($labels, JSON_UNESCAPED_UNICODE) : null);
    set_setting('packing_bay_label', null);   // retire the legacy single-label key
}

/** Combined units + distinct SKUs across the given location labels. */
function get_bay_totals(array $labels): array {
    if (!$labels) return ['units' => 0, 'skus' => 0];
    $in = implode(',', array_fill(0, count($labels), '?'));
    $st = db()->prepare("SELECT COALESCE(SUM(l.qty),0) AS units, COUNT(DISTINCT l.item_id) AS skus
                         FROM item_locations l JOIN items i ON i.id = l.item_id
                         WHERE l.label IN ($in) AND l.active = 1 AND i.active = 1");
    $st->execute($labels);
    $r = $st->fetch();
    return ['units' => (int)$r['units'], 'skus' => (int)$r['skus']];
}

/** Every active location row, grouped by item id, primary first. */
function get_locations_by_item(): array {
    $out = [];
    $q = db()->query('SELECT item_id, label, qty, is_primary FROM item_locations
                      WHERE active = 1 ORDER BY is_primary DESC, sort_order, id');
    foreach ($q as $l) $out[(int)$l['item_id']][] = $l;
    return $out;
}

/** Active pick sources, ordered. */
function get_pick_sources(bool $activeOnly = true): array {
    $sql = 'SELECT * FROM pick_sources ' . ($activeOnly ? 'WHERE active = 1 ' : '') . 'ORDER BY sort_order, id';
    return db()->query($sql)->fetchAll();
}

function json_out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}
