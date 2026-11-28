<?php
/**
 * Orders: the pack-verify layer on top of the scan-to-pick inventory.
 *
 * An order is what goes in ONE box. Entering it reserves nothing — stock is
 * deducted in a single transaction at pack-confirm (api/order_pack.php), which
 * is the only place order code writes items.qty.
 */

require_once __DIR__ . '/auth.php';

/** Statuses that still need work at the pack table. */
const ORDER_LIVE_STATUSES = ['open', 'packing'];

/**
 * Next bin number for today's pack table. Bins restart each day and are never
 * reshuffled — a bin is a physical slot, so a stable number beats a compact one.
 */
function next_bin(): int {
    $n = db()->query("SELECT MAX(bin) FROM orders
                      WHERE DATE(created_at) = CURDATE() AND status <> 'cancelled'")->fetchColumn();
    return (int)$n + 1;
}

/** One order with its lines (item name/sku/image joined in). Null if not found. */
function get_order(int $id): ?array {
    $st = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $st->execute([$id]);
    $o = $st->fetch();
    if (!$o) return null;
    $o['lines'] = get_order_lines($id);
    return $o;
}

/** Lines of one order, ordered the way they're shown at the pack table. */
function get_order_lines(int $orderId): array {
    $st = db()->prepare('SELECT oi.*, i.sku, i.name, i.image_path, i.unit
                         FROM order_items oi JOIN items i ON i.id = oi.item_id
                         WHERE oi.order_id = ? ORDER BY i.name, oi.id');
    $st->execute([$orderId]);
    return $st->fetchAll();
}

/**
 * The current pack session: today's orders, plus any older order still open or
 * mid-pack so an interrupted evening never disappears at midnight.
 */
function get_session_orders(bool $withLines = true): array {
    $rows = db()->query("SELECT * FROM orders
                         WHERE DATE(created_at) = CURDATE()
                            OR status IN ('open','packing')
                         ORDER BY status = 'packed', bin, id")->fetchAll();
    if ($withLines && $rows) {
        $ids = array_column($rows, 'id');
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $st  = db()->prepare("SELECT oi.*, i.sku, i.name, i.image_path, i.unit
                              FROM order_items oi JOIN items i ON i.id = oi.item_id
                              WHERE oi.order_id IN ($in) ORDER BY i.name, oi.id");
        $st->execute($ids);
        $byOrder = [];
        foreach ($st->fetchAll() as $l) $byOrder[$l['order_id']][] = $l;
        foreach ($rows as &$o) $o['lines'] = $byOrder[$o['id']] ?? [];
        unset($o);
    } elseif ($withLines) {
        foreach ($rows as &$o) $o['lines'] = [];
        unset($o);
    }
    return $rows;
}

/** [packed, total, done?] across an order's lines. */
function order_progress(array $order): array {
    $packed = $total = 0;
    foreach ($order['lines'] ?? [] as $l) {
        $packed += (int)$l['packed_qty'];
        $total  += (int)$l['qty'];
    }
    return ['packed' => $packed, 'total' => $total, 'done' => $total > 0 && $packed >= $total];
}

/** Reference stored in movement notes (stays English: History parses it). On screen use t('ord.ref'). */
function order_ref(array $order): string {
    // Each parcel is scanned as it is packed, so there is no bin to refer to and
    // history shouldn't imply one.
    return 'Order #' . (int)$order['id'];
}

/**
 * One status the eye can use: packing (unconfirmed), packed, returned, cancelled.
 *
 * Courier status is not tracked — delivery is read in the marketplace app. The only
 * ship_status value written is 'returned', by api/order_return.php; any other value
 * in the column is ignored. The keys double as .ostatus classes.
 */
function order_display_status(array $o): string {
    if ($o['status'] === 'cancelled')                return 'cancelled';
    if (($o['ship_status'] ?? null) === 'returned')  return 'returned';
    return $o['status'] === 'packed' ? 'packed' : 'packing';
}

/** Labels for the display statuses. */
function order_status_labels(): array {
    return [
        'packing'   => t('ord.status.packing'),
        'packed'    => t('status.packed'),
        'returned'  => t('status.returned'),
        'cancelled' => t('status.cancelled'),
    ];
}

/** Shape one order for JSON (pack.js). Escaping happens client-side. */
function order_json(array $o): array {
    $p = order_progress($o);
    return [
        'id'       => (int)$o['id'],
        'bin'      => $o['bin'] !== null ? (int)$o['bin'] : null,
        'source'   => $o['source'],
        'tracking' => $o['tracking'],
        'status'   => $o['status'],
        'ship_status'    => $o['ship_status'] ?? null,
        'display_status' => order_display_status($o),
        'note'     => $o['note'],
        // Who sealed it and when — the first thing you want off a parcel in your
        // hand, and the difference between "already done" and "still to do".
        'packed_at'  => $o['packed_at'] ?? null,
        'created_at' => $o['created_at'] ?? null,
        'user_name'  => $o['user_name'] ?? null,
        'packed'   => $p['packed'],
        'total'    => $p['total'],
        'done'     => $p['done'],
        'lines'    => array_map(function ($l) {
            return [
                'item_id'    => (int)$l['item_id'],
                'sku'        => $l['sku'],
                'name'       => $l['name'],
                'unit'       => $l['unit'],
                'image_url'  => !empty($l['image_path']) ? base_url($l['image_path']) : null,
                'qty'        => (int)$l['qty'],
                'packed_qty' => (int)$l['packed_qty'],
            ];
        }, $o['lines'] ?? []),
    ];
}

/**
 * Has this shipping label already been scanned somewhere?
 *
 * Returns null when the label is new, otherwise a description of what already
 * carries it — enough for the scanner to say "that is Order #412, packed 14:32,
 * 2 × Blue Mug" and let the picker answer the only question that matters: is the
 * box in my hand that parcel, or a different one the courier gave the same
 * number to? The caller decides what to do with the answer; this only reports.
 *
 * A label can already live in two places, and an orders-only lookup misses half
 * of them:
 *   order    — the pack flows (Pack, order edit) mint one order per parcel.
 *   movement — a direct pick (api/pick.php) writes the label straight onto the stock movement
 *              without ever creating an order.
 * Cancelled orders don't count: cancelling releases the label deliberately, and
 * re-using it afterwards is the normal way to redo a parcel.
 *
 * $ignoreOrders skips the order half entirely. A direct pick groups its picks
 * into one order per tracking number, so from the second SKU of a parcel onward the
 * order it is joining would otherwise report itself as a duplicate of itself.
 *
 * $exceptOrderId skips the order being edited. $exceptMovementItem, when set,
 * limits the movement half to picks of that one SKU — a direct pick deliberately
 * carries one label across several SKUs of the same order, so only a repeat of
 * the SAME item is a genuine double deduction.
 */
function tracking_in_use(?string $tracking, int $exceptOrderId = 0, int $exceptMovementItem = 0,
                        bool $ignoreOrders = false): ?array {
    $tracking = trim((string)$tracking);
    if ($tracking === '') return null;

    if (!$ignoreOrders) {
        $st = db()->prepare("SELECT * FROM orders
                             WHERE tracking = ? AND status <> 'cancelled' AND id <> ?
                             ORDER BY id DESC LIMIT 1");
        $st->execute([$tracking, $exceptOrderId]);
        if ($o = $st->fetch()) {
            $o['lines'] = get_order_lines((int)$o['id']);
            $summary = implode(', ', array_map(
                fn($l) => (int)$l['qty'] . ' × ' . $l['name'], $o['lines']));
            $packed = $o['status'] === 'packed';
            return [
                'kind'     => 'order',
                'tracking' => $tracking,
                'order_id' => (int)$o['id'],
                'status'   => $o['status'],
                'status_label' => order_status_labels()[order_display_status($o)] ?? $o['status'],
                'when'     => $o['packed_at'] ?: $o['created_at'],
                'who'      => $o['user_name'],
                'source'   => $o['source'],
                'summary'  => $summary,
                // Whether the stock has actually moved changes what a repeat costs, so
                // the headline says it rather than leaving it to be worked out.
                'stock_moved' => $packed,
                'message'  => $packed
                    ? t('ord.dup.packed_as', ['id' => (int)$o['id']])
                    : t('ord.dup.in_order', ['id' => (int)$o['id']]),
            ];
        }
    }

    // No order — but a direct pick may still have deducted against this label.
    $sql = "SELECT m.*, i.name AS item_name FROM movements m
            JOIN items i ON i.id = m.item_id
            WHERE m.tracking = ? AND m.type = 'pick'";
    $args = [$tracking];
    // Movements belonging to an order are normally the order half's business, and
    // counting them here would report the same deduction twice. But when the order
    // half has been skipped there is nothing else looking at them — and since Scan
    // to Pick started attaching its picks to an order, skipping them here is what
    // let the same item be picked twice onto one label without a word.
    if (!$ignoreOrders) $sql .= ' AND m.order_id IS NULL';
    if ($exceptMovementItem > 0) { $sql .= ' AND m.item_id = ?'; $args[] = $exceptMovementItem; }
    $sql .= ' ORDER BY m.id DESC LIMIT 1';
    $ms = db()->prepare($sql);
    $ms->execute($args);
    if ($m = $ms->fetch()) {
        return [
            'kind'     => 'movement',
            'tracking' => $tracking,
            'order_id' => null,
            'status'   => 'picked',
            'status_label' => t('ord.status.picked'),
            'when'     => $m['created_at'],
            'who'      => $m['user_name'],
            'source'   => $m['source'],
            'summary'  => abs((int)$m['delta']) . ' × ' . $m['item_name'],
            'stock_moved' => true,
            'message'  => t('ord.dup.already'),
        ];
    }
    return null;
}

/**
 * Where each item is packed from: its packing-bay location (Settings), shown to the
 * packer and sent back with every parcel so the server deducts exactly that shelf.
 *
 *   1. the item's active location whose label is a bay label — fullest first when it
 *      sits on several, and bay_count says so, because then it was a guess;
 *   2. failing that, its primary location, with is_bay=false so the screen can say
 *      it is not the packing rack.
 * Returns item_id => ['id','label','qty','is_bay','bay_count'].
 */
function bay_location_for_items(): array {
    $bayLabels = get_packing_bay_labels();
    $rows = db()->query(
        'SELECT l.id, l.item_id, l.label, l.qty, l.is_primary
         FROM item_locations l JOIN items i ON i.id = l.item_id
         WHERE l.active = 1 AND i.active = 1
         ORDER BY l.item_id, l.is_primary DESC, l.sort_order, l.id')->fetchAll();

    $pick = []; $bayCount = [];
    foreach ($rows as $l) {
        $itemId = (int)$l['item_id'];
        $isBay  = in_array($l['label'], $bayLabels, true);
        if ($isBay) $bayCount[$itemId] = ($bayCount[$itemId] ?? 0) + 1;
        $cand = ['id' => (int)$l['id'], 'label' => $l['label'], 'qty' => (int)$l['qty'], 'is_bay' => $isBay];
        $cur  = $pick[$itemId] ?? null;
        if ($cur === null) { $pick[$itemId] = $cand; continue; }
        // A bay shelf beats a non-bay one; between bay shelves the fullest wins.
        if ($isBay && !$cur['is_bay'])                               $pick[$itemId] = $cand;
        elseif ($isBay && $cur['is_bay'] && $cand['qty'] > $cur['qty']) $pick[$itemId] = $cand;
    }
    foreach ($pick as $itemId => $p) $pick[$itemId]['bay_count'] = $bayCount[$itemId] ?? 0;
    return $pick;
}

/**
 * Pack one parcel (Pack screen): 1..n items, all-or-nothing.
 *
 * $lines = [['item_id'=>, 'qty'=>, 'location_id'=>], ...] — location_id is the shelf
 * the packer was SHOWN; it is verified, never re-guessed.
 *
 * Every parcel writes one `orders` row (status packed), its `order_items`, and one
 * pick movement per line carrying tracking/source/order_id — the record Count,
 * Check, Orders, Analytics and Undo all read. A label is required when the source
 * says so; a source that doesn't (Manual) may pack without one, and that order has
 * tracking NULL — the same shape a slip-photo-only parcel always had.
 *
 * Locking follows api/order_pack.php: every item row in id order, then every
 * location row, check every line, and only then write — so a Group order either
 * packs completely or not at all, and two packers can't deadlock.
 *
 * Returns [httpCode, payload]. Failures carry `reason`: rack, duplicate, short,
 * location, item, needs_label, source, empty.
 */
function pack_parcel(PDO $pdo, array $u, ?string $tracking, array $rawLines, string $source, array $opts = []): array {
    $fail = fn(int $code, string $reason, string $msg, array $extra = []) =>
        [$code, ['ok' => false, 'reason' => $reason, 'error' => $msg] + $extra];

    $tracking = trim((string)$tracking);
    $tracking = $tracking === '' ? null : $tracking;
    $note = trim((string)($opts['note'] ?? ''));
    $slip = trim((string)($opts['slip_image'] ?? ''));
    $slip = ($slip !== '' && strpos($slip, 'uploads/') === 0) ? $slip : null;

    // Merge repeated items into one line each; one item comes off one shelf.
    $lines = [];
    foreach ($rawLines as $l) {
        $iid = (int)($l['item_id'] ?? 0); $q = (int)($l['qty'] ?? 0); $lid = (int)($l['location_id'] ?? 0);
        if ($iid <= 0 || $q <= 0) return $fail(400, 'empty', t('ord.err.empty'));
        if ($lid <= 0)            return $fail(422, 'location', t('ord.err.no_location'));
        if (isset($lines[$iid]) && $lines[$iid]['location_id'] !== $lid) {
            return $fail(422, 'location', t('ord.err.one_location'));
        }
        $lines[$iid] = ['item_id' => $iid, 'qty' => ($lines[$iid]['qty'] ?? 0) + $q, 'location_id' => $lid];
    }
    if (!$lines) return $fail(400, 'empty', t('ord.err.empty'));
    ksort($lines);
    // Orders and History call a one-item parcel Single and a mixed one Group. Before 1.1
    // the screen's Single/Group switch said which; now there is one box, so the parcel does.
    $mode = count($lines) > 1 ? 'Group' : 'Single';

    $ss = $pdo->prepare('SELECT label, require_tracking FROM pick_sources WHERE label = ? AND active = 1');
    $ss->execute([$source]);
    $src = $ss->fetch();
    if (!$src) return $fail(422, 'source', t('ord.err.source'));

    if ($tracking === null && (int)$src['require_tracking'] === 1) {
        return $fail(422, 'needs_label', t('ord.err.needs_label', ['source' => $src['label']]));
    }
    if ($tracking !== null && mb_strlen($tracking) > 80) return $fail(422, 'rack', t('ord.err.not_label'));
    // A rack QR is not a parcel (see is_rack_code — one such mis-scan once made a rack unpickable).
    if ($tracking !== null && is_rack_code($tracking)) {
        return $fail(422, 'rack', t('ord.err.rack'));
    }

    $pdo->beginTransaction();
    try {
        if ($tracking !== null && empty($opts['allow_duplicate']) && ($dup = tracking_in_use($tracking))) {
            $pdo->rollBack();
            return $fail(409, 'duplicate', $dup['message'], ['dup' => $dup]);
        }

        // Pass 1: lock, then check every line before anything is written.
        $ik = $pdo->prepare('SELECT id, name, qty FROM items WHERE id = ? AND active = 1 FOR UPDATE');
        $items = [];
        foreach ($lines as $iid => $l) {
            $ik->execute([$iid]);
            if (!($items[$iid] = $ik->fetch())) {
                $pdo->rollBack();
                return $fail(404, 'item', t('ord.err.item_gone'));
            }
        }
        $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE id = ? AND item_id = ? AND active = 1 FOR UPDATE');
        $locs = [];
        foreach ($lines as $iid => $l) {
            $ls->execute([$l['location_id'], $iid]);
            $loc = $ls->fetch();
            if (!$loc) {
                $pdo->rollBack();
                return $fail(409, 'location', t('ord.err.moved', ['name' => $items[$iid]['name']]));
            }
            if ((int)$loc['qty'] < $l['qty']) {
                $pdo->rollBack();
                return $fail(409, 'short', t('ord.err.short', ['name' => $items[$iid]['name'], 'need' => $l['qty'], 'have' => (int)$loc['qty']]),
                             ['short' => ['item_id' => $iid, 'name' => $items[$iid]['name'], 'location_id' => (int)$loc['id'],
                                          'label' => $loc['label'], 'have' => (int)$loc['qty'], 'need' => $l['qty']]]);
            }
            $locs[$iid] = $loc;
        }

        // Pass 2: write. Packed on arrival — the box is sealed before its label is scanned.
        $orderNote = mb_substr('Pack (' . $mode . ')' . ($note !== '' ? ' · ' . $note : ''), 0, 160);
        $pdo->prepare("INSERT INTO orders (source, tracking, bin, status, note, user_id, user_name, slip_image, packed_at)
                       VALUES (?,?,NULL,'packed',?,?,?,?,NOW())")
            ->execute([$src['label'], $tracking, $orderNote, $u['id'], $u['name'], $slip]);
        $orderId = (int)$pdo->lastInsertId();

        $oi  = $pdo->prepare('INSERT INTO order_items (order_id, item_id, qty, packed_qty, location_id) VALUES (?,?,?,?,?)');
        $mv  = $pdo->prepare('INSERT INTO movements (item_id,user_id,user_name,type,delta,qty_after,source,note,tracking,slip_image,location_id,location_label,order_id)
                              VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $out = [];
        foreach ($lines as $iid => $l) {
            $loc = $locs[$iid];
            $newLoc  = (int)$loc['qty'] - $l['qty'];
            $newItem = (int)$items[$iid]['qty'] - $l['qty'];
            $oi->execute([$orderId, $iid, $l['qty'], $l['qty'], (int)$loc['id']]);
            $pdo->prepare('UPDATE item_locations SET qty = ? WHERE id = ?')->execute([$newLoc, (int)$loc['id']]);
            $pdo->prepare('UPDATE items SET qty = ? WHERE id = ?')->execute([$newItem, $iid]);
            $mv->execute([$iid, $u['id'], $u['name'], 'pick', -$l['qty'], $newItem, $src['label'],
                          mb_substr('Order #' . $orderId . ' (Pack)' . ($note !== '' ? ' · ' . $note : ''), 0, 160),
                          $tracking, $slip, (int)$loc['id'], $loc['label'], $orderId]);
            $out[] = ['item_id' => $iid, 'name' => $items[$iid]['name'], 'qty' => $l['qty'],
                      'location_id' => (int)$loc['id'], 'location' => $loc['label'],
                      'left_here' => $newLoc, 'left' => $newItem];
        }
        $pdo->commit();

        return [200, ['ok' => true, 'order_id' => $orderId, 'tracking' => $tracking, 'source' => $src['label'],
                      'lines' => $out, 'units' => array_sum(array_column($out, 'qty')),
                      'packed_at' => date('Y-m-d H:i:s')]];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Today's packed parcels (any packer), newest first, for Pack's "today" list. */
function todays_parcels(int $limit = 500): array {
    $rows = db()->query("SELECT id, source, tracking, note, user_name, packed_at FROM orders
                         WHERE status = 'packed' AND packed_at >= CURDATE() AND packed_at < CURDATE() + INTERVAL 1 DAY
                         ORDER BY packed_at DESC, id DESC LIMIT " . (int)$limit)->fetchAll();
    if (!$rows) return [];
    $ids = array_column($rows, 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $st  = db()->prepare("SELECT oi.order_id, oi.item_id, oi.qty, oi.location_id, i.name
                          FROM order_items oi JOIN items i ON i.id = oi.item_id
                          WHERE oi.order_id IN ($in) ORDER BY i.name");
    $st->execute($ids);
    $by = [];
    foreach ($st->fetchAll() as $l) {
        $by[(int)$l['order_id']][] = ['item_id' => (int)$l['item_id'], 'name' => $l['name'], 'qty' => (int)$l['qty'],
                                      'location_id' => $l['location_id'] !== null ? (int)$l['location_id'] : null];
    }
    return array_map(fn($o) => [
        'order_id' => (int)$o['id'], 'tracking' => $o['tracking'], 'source' => $o['source'],
        'who' => $o['user_name'], 'packed_at' => $o['packed_at'], 'lines' => $by[(int)$o['id']] ?? [],
    ], $rows);
}

/** Parcels and units packed today (all packers, cancelled excluded). */
function todays_pack_counts(): array {
    $r = db()->query("SELECT COUNT(DISTINCT o.id) AS parcels, COALESCE(SUM(oi.qty), 0) AS units
                      FROM orders o JOIN order_items oi ON oi.order_id = o.id
                      WHERE o.status = 'packed' AND o.packed_at >= CURDATE() AND o.packed_at < CURDATE() + INTERVAL 1 DAY")->fetch();
    return ['parcels' => (int)$r['parcels'], 'units' => (int)$r['units']];
}

/**
 * Units of a SKU sitting in orders that haven't been packed yet. Used by
 * api/item.php to warn on a manual pick so the same units don't get
 * deducted twice (once by hand, once at pack-confirm).
 */
function open_order_qty(int $itemId): int {
    $st = db()->prepare("SELECT COALESCE(SUM(oi.qty - oi.packed_qty), 0)
                         FROM order_items oi JOIN orders o ON o.id = oi.order_id
                         WHERE oi.item_id = ? AND o.status IN ('open','packing')");
    $st->execute([$itemId]);
    return (int)$st->fetchColumn();
}

/**
 * Stock-change reasons the app writes into movements.source ('Moved', 'Initial stock',
 * the Adjust stock reasons). Stored in English; shown in the shop's language.
 */
function stock_reason_keys(): array {
    return [
        'Moved' => 'moved', 'Initial stock' => 'initial', 'CSV import' => 'csv_import',
        'New stock arrived' => 'new_stock', 'Customer return' => 'customer_return', 'Returned from loan' => 'loan_back',
        'Miscount' => 'miscount', 'Other' => 'other', 'Damaged' => 'damaged', 'Expired' => 'expired',
        'Lost / missing' => 'lost', 'Sample / giveaway' => 'sample', 'Lent out' => 'lent',
    ];
}

/** A movement's source for display: order sources as they are, app reasons translated. */
function movement_source_label(?string $source): string {
    $k = stock_reason_keys()[(string)$source] ?? null;
    return $k ? t('ord.reason.' . $k) : (string)$source;
}

/** A movement type (pick, restock, adjust, move, refill, count) for display. */
function movement_type_label(?string $type): string {
    return in_array($type, ['pick', 'restock', 'adjust', 'move', 'refill', 'count'], true) ? t('ord.type.' . $type) : (string)$type;
}

/**
 * A stored order/movement note in the shop's language. Notes are written in English
 * ("Pack (Group)", "Order #12 cancelled — returned") and stay that way in the database;
 * only the app's own wording is translated here, anything typed by a person is kept.
 */
function order_note_label(?string $note): string {
    $n = note_label($note);   // "Pack (Group)" → "Group", "Order #12 (Pack)" → "Order #12"
    $n = preg_replace_callback('/^(Single|Group)(?= · |$)/', fn($m) => t('status.' . strtolower($m[1])), $n);
    $ref = fn($m) => t('ord.ref', ['id' => $m[1]]);
    $n = preg_replace_callback('/^Order #(\d+) cancelled — returned/', fn($m) => t('ord.note.cancelled', ['ref' => $ref($m)]), $n);
    $n = preg_replace_callback('/^Order #(\d+) undone — back on the shelf/', fn($m) => t('ord.note.undone', ['ref' => $ref($m)]), $n);
    $n = preg_replace_callback('/^Order #(\d+) returned — (sealed|damaged|used)/',
        fn($m) => t('ord.note.returned', ['ref' => $ref($m), 'cond' => t('orders.cond.' . $m[2])]), $n);
    $n = preg_replace_callback('/^Order #(\d+)(?= · |$)/', $ref, $n);
    return (string)$n;
}
