<?php
/**
 * Moving stock between two locations of the same SKU: rack refills and any other
 * shelf-to-shelf move. The item total never changes — one place goes down, the
 * other goes up, in one transaction, logged as a pair of 'move' rows that share a
 * transfer_id (migration 20).
 *
 * This replaces two traps in Adjust stock: "Refill from main shelf", which added
 * to a rack without taking from anywhere, and the remove-then-add transfer that
 * took seven taps and logged its receiving half as a restock.
 */
require_once __DIR__ . '/auth.php';

/**
 * Move $qty of one SKU from location $fromId to location $toId.
 *
 * Lock order matches api/pick.php: the item row first (it serialises every
 * pick/adjust/move on this SKU), then the two location rows, lower id first.
 * Runs in its own transaction unless the caller already opened one.
 *
 * Returns what changed, for the "Moved 20 · S02-Mid 183→163 · Rack 02 7→27" line.
 * Throws RuntimeException with a message that can be shown as-is.
 */
function move_stock(PDO $pdo, int $itemId, int $fromId, int $toId, int $qty, array $user, ?string $note = null): array {
    if ($qty <= 0)        throw new RuntimeException(t('stock.err.qty'));
    if ($fromId <= 0 || $toId <= 0) throw new RuntimeException(t('stock.err.both'));
    if ($fromId === $toId) throw new RuntimeException(t('stock.err.same'));

    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, name, qty FROM items WHERE id = ? AND active = 1 FOR UPDATE');
        $st->execute([$itemId]);
        $it = $st->fetch();
        if (!$it) throw new RuntimeException(t('stock.err.item'));

        $lk = $pdo->prepare('SELECT id, label, qty FROM item_locations
                             WHERE id = ? AND item_id = ? AND active = 1 FOR UPDATE');
        $rows = [];
        foreach ([min($fromId, $toId), max($fromId, $toId)] as $lid) {
            $lk->execute([$lid, $itemId]);
            $rows[$lid] = $lk->fetch();
        }
        $from = $rows[$fromId];
        $to   = $rows[$toId];
        if (!$from || !$to) throw new RuntimeException(t('stock.err.loc_reload'));
        if ((int)$from['qty'] < $qty) {
            throw new RuntimeException(t('stock.err.only', ['n' => (int)$from['qty'], 'loc' => $from['label']]));
        }

        $pdo->prepare('UPDATE item_locations SET qty = qty - ? WHERE id = ?')->execute([$qty, $fromId]);
        $pdo->prepare('UPDATE item_locations SET qty = qty + ? WHERE id = ?')->execute([$qty, $toId]);

        // qty_after is the item TOTAL after each row. The out half reads T−q and the
        // in half T, so the running total is consistent row by row — the stock audit's
        // chain check and movement_edit.php's recompute_chain() both walk it that way.
        $total = (int)$it['qty'];
        $extra = ($note !== null && trim($note) !== '') ? ' · ' . trim($note) : '';
        $ins = $pdo->prepare('INSERT INTO movements
            (item_id, user_id, user_name, type, delta, qty_after, source, note, location_id, location_label, transfer_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $ins->execute([$itemId, (int)$user['id'], $user['name'], 'move', -$qty, $total - $qty, 'Moved',
                       mb_substr('→ ' . $to['label'] . $extra, 0, 160), $fromId, $from['label'], null]);
        $outId = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE movements SET transfer_id = ? WHERE id = ?')->execute([$outId, $outId]);
        $ins->execute([$itemId, (int)$user['id'], $user['name'], 'move', $qty, $total, 'Moved',
                       mb_substr('← ' . $from['label'] . $extra, 0, 160), $toId, $to['label'], $outId]);

        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    return [
        'transfer_id' => $outId,
        'item_id'     => $itemId,
        'name'        => $it['name'],
        'qty'         => $qty,
        'total'       => $total,
        'from'        => ['id' => $fromId, 'label' => $from['label'], 'before' => (int)$from['qty'], 'after' => (int)$from['qty'] - $qty],
        'to'          => ['id' => $toId,   'label' => $to['label'],   'before' => (int)$to['qty'],   'after' => (int)$to['qty'] + $qty],
    ];
}

/** Both halves of a move, out half first. Null if $transferId isn't a complete move. */
function get_move_pair(PDO $pdo, int $transferId): ?array {
    $st = $pdo->prepare("SELECT * FROM movements WHERE transfer_id = ? AND type = 'move' ORDER BY delta ASC");
    $st->execute([$transferId]);
    $rows = $st->fetchAll();
    if (count($rows) !== 2 || (int)$rows[0]['delta'] >= 0 || (int)$rows[1]['delta'] <= 0) return null;
    return ['out' => $rows[0], 'in' => $rows[1]];
}

/**
 * Undo a move by moving the same quantity back. A new pair is written rather than
 * the old one deleted: History shows both, and the totals were never wrong.
 */
function reverse_move(PDO $pdo, int $transferId, array $user): array {
    $pair = get_move_pair($pdo, $transferId);
    if (!$pair) throw new RuntimeException(t('stock.err.no_move'));
    // Reversing twice would move the stock back twice — a double tap or a second
    // look at the same History row must not do that.
    if (move_reversed_by($pdo, $transferId)) throw new RuntimeException(t('stock.err.undone'));
    if (!$pair['in']['location_id'] || !$pair['out']['location_id']) {
        throw new RuntimeException(t('stock.err.loc'));
    }
    return move_stock($pdo, (int)$pair['in']['item_id'], (int)$pair['in']['location_id'],
                      (int)$pair['out']['location_id'], (int)$pair['in']['delta'], $user, 'Undo of move #' . $transferId);
}

/** The transfer_id of the move that reversed $transferId, or null if it hasn't been. */
function move_reversed_by(PDO $pdo, int $transferId): ?int {
    // reverse_move() notes its pair "Undo of move #N" (the note ends there unless the
    // 160-char cut fell inside it, which "→ <label> · Undo of move #N" can't reach).
    $st = $pdo->prepare("SELECT transfer_id FROM movements
                         WHERE type = 'move' AND delta > 0 AND note LIKE ? ORDER BY id LIMIT 1");
    $st->execute(['%Undo of move #' . $transferId]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

/**
 * One card per item per packing-bay location, for the Refill racks screen.
 *
 * "To" is the bay location (Settings → packing bay). "From" lists every other
 * active location of that item, with its count. Nothing is pre-selected: the shelf
 * is chosen on purpose for every move, and every move is confirmed with its
 * before → after counts, so a one-tap misclick can't become a real move.
 *
 * Items with no bay location are returned separately, so the screen can say so.
 */
function refill_cards(): array {
    $bay   = get_packing_bay_labels();
    $items = db()->query('SELECT id, sku, name, min_qty FROM items WHERE active = 1 ORDER BY name')->fetchAll();
    $locs  = [];
    foreach (db()->query('SELECT id, item_id, label, qty, is_primary FROM item_locations WHERE active = 1
                          ORDER BY is_primary DESC, sort_order, id') as $l) {
        $locs[(int)$l['item_id']][] = ['id' => (int)$l['id'], 'label' => $l['label'], 'qty' => (int)$l['qty']];
    }

    $cards = []; $noBay = [];
    foreach ($items as $it) {
        $id   = (int)$it['id'];
        $all  = $locs[$id] ?? [];
        $bays = array_values(array_filter($all, fn($l) => in_array($l['label'], $bay, true)));
        if (!$bays) { $noBay[] = $it['name']; continue; }
        foreach ($bays as $b) {
            $from = array_values(array_filter($all, fn($l) => $l['id'] !== $b['id'] && !in_array($l['label'], $bay, true)));
            $cards[] = [
                'item_id' => $id, 'name' => $it['name'], 'sku' => $it['sku'],
                'to'      => $b, 'from' => $from, 'from_id' => 0,
            ];
        }
    }
    return ['cards' => $cards, 'no_bay' => $noBay, 'bay_labels' => $bay];
}

/** Every active location of every active item, for "Move between any two places". */
function move_any_options(): array {
    $out = [];
    foreach (db()->query('SELECT i.id AS item_id, i.name, l.id, l.label, l.qty
                          FROM items i JOIN item_locations l ON l.item_id = i.id
                          WHERE i.active = 1 AND l.active = 1
                          ORDER BY i.name, l.is_primary DESC, l.sort_order, l.id') as $r) {
        $iid = (int)$r['item_id'];
        $out[$iid]['name'] = $r['name'];
        $out[$iid]['locs'][] = ['id' => (int)$r['id'], 'label' => $r['label'], 'qty' => (int)$r['qty']];
    }
    return $out;
}
