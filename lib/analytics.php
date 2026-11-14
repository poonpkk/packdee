<?php
/**
 * Analytics aggregations.
 *
 * Two sources, deliberately kept apart:
 *  - UNITS come from `movements` where type='pick' (delta is negative, so units =
 *    SUM(-delta)). This is the full history, including picks made before the order
 *    flow existed and one-off picks that never belonged to an order.
 *  - BASKETS come from `orders`/`order_items`, which only cover parcels packed
 *    through the order flow. Anything about "what was bought together" is labelled
 *    accordingly.
 *
 * Every query range-scans an indexed created_at with `>= ? AND < ?` (the same idiom
 * index.php uses) rather than DATE(created_at) = ?, so the index still applies. At
 * this shop's volume — a few tens of thousands of movement rows a year — these are
 * single index range scans and need no rollup tables.
 */

require_once __DIR__ . '/auth.php';

/** Exclusive end bound: callers pass an inclusive date, SQL wants < next-day. */
function an_end_bound(string $to): string {
    return date('Y-m-d', strtotime($to . ' +1 day'));
}

/** The equally-long window immediately before [$from,$to], for "vs previous". */
function an_previous_window(string $from, string $to): array {
    $days = max(1, (int)round((strtotime($to) - strtotime($from)) / 86400) + 1);
    return [date('Y-m-d', strtotime($from . " -{$days} day")),
            date('Y-m-d', strtotime($from . ' -1 day'))];
}

/** Optional source filter, shared by the movement queries. */
function an_src_clause(?string $src, array &$args): string {
    if ($src === null || $src === '') return '';
    $args[] = $src;
    return ' AND m.source = ?';
}

/** Headline totals for a window: units picked, orders, avg basket, busiest weekday. */
function an_totals(string $from, string $to, ?string $src = null): array {
    $end = an_end_bound($to);

    $args = [$from, $end];
    $sql = "SELECT COALESCE(SUM(-m.delta),0) units, COUNT(*) picks
            FROM movements m
            WHERE m.type='pick' AND m.created_at >= ? AND m.created_at < ?"
         . an_src_clause($src, $args);
    $st = db()->prepare($sql); $st->execute($args);
    $r = $st->fetch();

    $oargs = [$from, $end];
    $osql = "SELECT COUNT(*) orders FROM orders o
             WHERE o.status <> 'cancelled' AND o.created_at >= ? AND o.created_at < ?";
    if ($src) { $osql .= ' AND o.source = ?'; $oargs[] = $src; }
    $ost = db()->prepare($osql); $ost->execute($oargs);
    $orders = (int)$ost->fetchColumn();

    // Busiest weekday by units, so it reflects volume rather than order count.
    $wargs = [$from, $end];
    $wsql = "SELECT WEEKDAY(m.created_at) wd, SUM(-m.delta) units
             FROM movements m
             WHERE m.type='pick' AND m.created_at >= ? AND m.created_at < ?"
          . an_src_clause($src, $wargs)
          . ' GROUP BY wd ORDER BY units DESC LIMIT 1';
    $wst = db()->prepare($wsql); $wst->execute($wargs);
    $wd = $wst->fetch();

    $units = (int)$r['units'];
    return [
        'units'   => $units,
        'picks'   => (int)$r['picks'],
        'orders'  => $orders,
        'basket'  => $orders > 0 ? round($units / $orders, 1) : 0.0,
        'busiest' => $wd ? (int)$wd['wd'] : null,
    ];
}

/** Units + picks per day, split by source; plus orders per day. */
function an_daily(string $from, string $to, ?string $src = null): array {
    $end = an_end_bound($to);
    $args = [$from, $end];
    $sql = "SELECT DATE(m.created_at) d, COALESCE(m.source,'—') src, SUM(-m.delta) units
            FROM movements m
            WHERE m.type='pick' AND m.created_at >= ? AND m.created_at < ?"
         . an_src_clause($src, $args)
         . ' GROUP BY d, src ORDER BY d';
    $st = db()->prepare($sql); $st->execute($args);

    $days = [];
    foreach ($st as $r) {
        $d = $r['d'];
        $days[$d]['units'] = ($days[$d]['units'] ?? 0) + (int)$r['units'];
        $days[$d]['by_src'][$r['src']] = (int)$r['units'];
    }

    $oargs = [$from, $end];
    $osql = "SELECT DATE(created_at) d, COUNT(*) n FROM orders
             WHERE status <> 'cancelled' AND created_at >= ? AND created_at < ?";
    if ($src) { $osql .= ' AND source = ?'; $oargs[] = $src; }
    $osql .= ' GROUP BY d';
    $ost = db()->prepare($osql); $ost->execute($oargs);
    foreach ($ost as $r) $days[$r['d']]['orders'] = (int)$r['n'];

    // Fill the gaps so the chart has a continuous x-axis (a day with no picks is
    // information, not a missing point).
    $out = [];
    for ($t = strtotime($from); $t < strtotime($end); $t = strtotime('+1 day', $t)) {
        $d = date('Y-m-d', $t);
        $out[] = [
            'date'   => $d,
            'units'  => (int)($days[$d]['units'] ?? 0),
            'orders' => (int)($days[$d]['orders'] ?? 0),
            'by_src' => $days[$d]['by_src'] ?? [],
        ];
    }

    // A "spike" day is worth marking because it usually has a cause someone remembers
    // (a sale day, a livestream). Median of the non-zero days, doubled.
    $nz = array_values(array_filter(array_map(fn($r) => $r['units'], $out), fn($u) => $u > 0));
    sort($nz);
    $median = $nz ? (float)$nz[intdiv(count($nz), 2)] : 0.0;
    foreach ($out as &$row) $row['spike'] = $median > 0 && $row['units'] > 2 * $median;
    unset($row);

    return ['days' => $out, 'median' => $median];
}

/** Units per item per weekday (0=Mon … 6=Sun) — the heatmap. */
function an_item_weekday(string $from, string $to, ?string $src = null, int $topN = 12): array {
    $end = an_end_bound($to);
    $args = [$from, $end];
    $sql = "SELECT m.item_id, i.name, WEEKDAY(m.created_at) wd, SUM(-m.delta) units
            FROM movements m JOIN items i ON i.id = m.item_id
            WHERE m.type='pick' AND m.created_at >= ? AND m.created_at < ?"
         . an_src_clause($src, $args)
         . ' GROUP BY m.item_id, i.name, wd';
    $st = db()->prepare($sql); $st->execute($args);

    $rows = [];
    foreach ($st as $r) {
        $id = (int)$r['item_id'];
        $rows[$id]['name'] = $r['name'];
        $rows[$id]['wd'][(int)$r['wd']] = (int)$r['units'];
        $rows[$id]['total'] = ($rows[$id]['total'] ?? 0) + (int)$r['units'];
    }
    uasort($rows, fn($a, $b) => $b['total'] <=> $a['total']);
    $rows = array_slice($rows, 0, $topN, true);

    $out = [];
    foreach ($rows as $id => $r) {
        $cells = [];
        for ($w = 0; $w < 7; $w++) $cells[] = (int)($r['wd'][$w] ?? 0);
        $out[] = ['item_id' => $id, 'name' => $r['name'], 'cells' => $cells, 'total' => (int)$r['total']];
    }
    return $out;
}

/**
 * Which items ship together, grouped by TRACKING NUMBER rather than by order row.
 *
 * The tracking number is the parcel — it is what physically went in one box. Two
 * separate order rows that carry the same tracking number are one shipment to one
 * customer, and grouping by order would count them as unrelated. It also reaches
 * further: a pick made with a label scan but no order still carries
 * `movements.tracking`, so it is included too.
 *
 * Picks belonging to a cancelled order are excluded (the stock went back); picks
 * with no order at all are kept, since those are the pre-order-flow history.
 */
function an_pairs(string $from, string $to, int $limit = 12): array {
    $end = an_end_bound($to);

    // One row per (parcel, item): a SKU picked twice onto the same label is still
    // one appearance in that parcel.
    $sql = "SELECT DISTINCT m.tracking, m.item_id
            FROM movements m
            LEFT JOIN orders o ON o.id = m.order_id
            WHERE m.type = 'pick'
              AND m.tracking IS NOT NULL AND m.tracking <> ''
              AND (o.id IS NULL OR o.status <> 'cancelled')
              AND m.created_at >= ? AND m.created_at < ?";
    $st = db()->prepare($sql);
    $st->execute([$from, $end]);

    $parcels = [];                     // tracking => [item_id, …]
    foreach ($st as $r) $parcels[$r['tracking']][] = (int)$r['item_id'];

    // Pair up inside each parcel. Parcels hold a handful of SKUs, so the pairwise
    // walk is trivial and keeps the "same parcel" rule obvious.
    $pairCount = [];
    $itemParcels = [];
    foreach ($parcels as $items) {
        $items = array_values(array_unique($items));
        foreach ($items as $it) $itemParcels[$it] = ($itemParcels[$it] ?? 0) + 1;
        sort($items);
        for ($x = 0; $x < count($items); $x++) {
            for ($y = $x + 1; $y < count($items); $y++) {
                $key = $items[$x] . ':' . $items[$y];
                $pairCount[$key] = ($pairCount[$key] ?? 0) + 1;
            }
        }
    }
    if (!$pairCount) return [];

    arsort($pairCount);
    $pairCount = array_slice($pairCount, 0, $limit, true);

    $names = [];
    foreach (db()->query('SELECT id, name FROM items') as $r) $names[(int)$r['id']] = $r['name'];

    $out = [];
    foreach ($pairCount as $key => $n) {
        [$a, $b] = array_map('intval', explode(':', $key));
        // Share of the rarer of the two: "when you sell A, how often is B with it".
        $base = max(1, min($itemParcels[$a] ?? 1, $itemParcels[$b] ?? 1));
        $out[] = [
            'a' => $names[$a] ?? ('#' . $a),
            'b' => $names[$b] ?? ('#' . $b),
            'together' => $n,
            'share' => (int)round($n / $base * 100),
        ];
    }
    return $out;
}

/** Units per item this window vs the one before — the movers table. */
function an_velocity(string $from, string $to, ?string $src = null): array {
    [$pFrom, $pTo] = an_previous_window($from, $to);

    $q = function (string $f, string $t) use ($src) {
        $args = [$f, an_end_bound($t)];
        $sql = "SELECT m.item_id, i.name, i.sku, SUM(-m.delta) units
                FROM movements m JOIN items i ON i.id = m.item_id
                WHERE m.type='pick' AND m.created_at >= ? AND m.created_at < ?"
             . an_src_clause($src, $args)
             . ' GROUP BY m.item_id, i.name, i.sku';
        $st = db()->prepare($sql); $st->execute($args);
        $o = [];
        foreach ($st as $r) $o[(int)$r['item_id']] = $r;
        return $o;
    };

    $now = $q($from, $to);
    $prev = $q($pFrom, $pTo);

    $out = [];
    foreach ($now as $id => $r) {
        $u = (int)$r['units'];
        $p = (int)($prev[$id]['units'] ?? 0);
        $out[] = [
            'name' => $r['name'], 'sku' => $r['sku'], 'units' => $u, 'prev' => $p,
            // No previous sales means "new", not "+infinity%".
            'delta_pct' => $p > 0 ? (int)round(($u - $p) / $p * 100) : null,
        ];
    }
    usort($out, fn($a, $b) => $b['units'] <=> $a['units']);
    return $out;
}

/**
 * Will we run out? 28-day rolling velocity against stock on hand.
 * Independent of the selected range on purpose — "days of stock left" is a fact
 * about now, not about whatever window you happen to be looking at.
 */
function an_stock_risk(int $windowDays = 28): array {
    $st = db()->prepare(
        "SELECT m.item_id, SUM(-m.delta) units
         FROM movements m
         WHERE m.type='pick' AND m.created_at >= (NOW() - INTERVAL ? DAY)
         GROUP BY m.item_id");
    $st->execute([$windowDays]);
    $vel = [];
    foreach ($st as $r) $vel[(int)$r['item_id']] = (int)$r['units'] / $windowDays;

    $last = db()->query(
        "SELECT item_id, MAX(created_at) last_pick FROM movements
         WHERE type='pick' GROUP BY item_id")->fetchAll(PDO::FETCH_KEY_PAIR);

    $items = db()->query('SELECT id, name, sku, qty, min_qty FROM items WHERE active = 1')->fetchAll();

    $risk = $dead = [];
    foreach ($items as $it) {
        $id = (int)$it['id'];
        $v  = $vel[$id] ?? 0.0;
        $qty = (int)$it['qty'];
        $days = $v > 0 ? (int)floor($qty / $v) : null;
        $row = [
            'name' => $it['name'], 'sku' => $it['sku'], 'qty' => $qty,
            'min_qty' => (int)$it['min_qty'],
            'per_day' => round($v, 2),
            'days_left' => $days,
            'week_need' => (int)ceil($v * 7),
            'low' => $qty <= (int)$it['min_qty'],
        ];
        if ($v > 0) {
            $risk[] = $row;
        } else {
            // Nothing sold in the velocity window — dead unless it's simply new.
            $row['last_pick'] = $last[$id] ?? null;
            $dead[] = $row;
        }
    }
    // Soonest to run out first — that's the reorder queue.
    usort($risk, fn($a, $b) => ($a['days_left'] ?? PHP_INT_MAX) <=> ($b['days_left'] ?? PHP_INT_MAX));
    usort($dead, fn($a, $b) => strcmp((string)($a['last_pick'] ?? ''), (string)($b['last_pick'] ?? '')));
    return ['risk' => $risk, 'dead' => $dead, 'window' => $windowDays];
}

/** How many units were in each order — basket size distribution. */
function an_basket_sizes(string $from, string $to): array {
    $st = db()->prepare(
        "SELECT units, COUNT(*) n FROM (
            SELECT o.id, SUM(oi.qty) units
            FROM orders o JOIN order_items oi ON oi.order_id = o.id
            WHERE o.status <> 'cancelled' AND o.created_at >= ? AND o.created_at < ?
            GROUP BY o.id
         ) t GROUP BY units ORDER BY units");
    $st->execute([$from, an_end_bound($to)]);
    return $st->fetchAll();
}

/** When packing actually happens: weekday × hour counts. */
function an_pack_rhythm(string $from, string $to): array {
    $st = db()->prepare(
        "SELECT WEEKDAY(packed_at) wd, HOUR(packed_at) h, COUNT(*) n
         FROM orders
         WHERE status = 'packed' AND packed_at >= ? AND packed_at < ?
         GROUP BY wd, h");
    $st->execute([$from, an_end_bound($to)]);
    $grid = [];
    foreach ($st as $r) $grid[(int)$r['wd']][(int)$r['h']] = (int)$r['n'];
    return $grid;
}

/** Orders by status and source — cancellation rate and channel mix. */
function an_order_health(string $from, string $to): array {
    $st = db()->prepare(
        "SELECT source, status, COUNT(*) n FROM orders
         WHERE created_at >= ? AND created_at < ? GROUP BY source, status");
    $st->execute([$from, an_end_bound($to)]);
    $by = []; $total = 0; $cancelled = 0;
    foreach ($st as $r) {
        $by[$r['source']]['total'] = ($by[$r['source']]['total'] ?? 0) + (int)$r['n'];
        if ($r['status'] === 'cancelled') {
            $by[$r['source']]['cancelled'] = ($by[$r['source']]['cancelled'] ?? 0) + (int)$r['n'];
            $cancelled += (int)$r['n'];
        }
        $total += (int)$r['n'];
    }
    $out = [];
    foreach ($by as $src => $v) {
        $out[] = ['source' => $src, 'total' => (int)$v['total'],
                  'cancelled' => (int)($v['cancelled'] ?? 0)];
    }
    usort($out, fn($a, $b) => $b['total'] <=> $a['total']);
    return ['by_source' => $out, 'total' => $total, 'cancelled' => $cancelled,
            'rate' => $total > 0 ? round($cancelled / $total * 100, 1) : 0.0];
}

/** Picks vs restocks per week — is stock going out faster than it comes in? */
function an_flow(string $from, string $to): array {
    $st = db()->prepare(
        "SELECT YEARWEEK(created_at, 3) wk, MIN(DATE(created_at)) wk_start,
                COALESCE(SUM(CASE WHEN type='pick' THEN -delta ELSE 0 END),0) picked,
                COALESCE(SUM(CASE WHEN type='restock' THEN delta ELSE 0 END),0) restocked
         FROM movements
         WHERE created_at >= ? AND created_at < ?
         GROUP BY wk ORDER BY wk");
    $st->execute([$from, an_end_bound($to)]);
    return $st->fetchAll();
}

/** Everything the dashboard needs, in one payload. */
function an_dashboard(string $from, string $to, ?string $src = null): array {
    [$pFrom, $pTo] = an_previous_window($from, $to);
    return [
        'range'      => ['from' => $from, 'to' => $to, 'src' => $src,
                         'prev_from' => $pFrom, 'prev_to' => $pTo],
        'totals'     => an_totals($from, $to, $src),
        'prev'       => an_totals($pFrom, $pTo, $src),
        'daily'      => an_daily($from, $to, $src),
        'heatmap'    => an_item_weekday($from, $to, $src),
        'pairs'      => an_pairs($from, $to),
        'velocity'   => an_velocity($from, $to, $src),
        'stock'      => an_stock_risk(),
        'baskets'    => an_basket_sizes($from, $to),
        'rhythm'     => an_pack_rhythm($from, $to),
        'health'     => an_order_health($from, $to),
        'flow'       => an_flow($from, $to),
        'sources'    => array_map(fn($s) => ['label' => $s['label'], 'color' => $s['color']],
                                  get_pick_sources(false)),
        'generated'  => date('Y-m-d H:i'),
    ];
}
