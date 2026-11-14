<?php
/** Confirm every ready unconfirmed order at once (Orders → Unconfirmed): the one place stock actually moves.
 *
 *  Packs every fully-scanned order that's still waiting. Each order is its own
 *  transaction with the same locking as api/order_pack.php, so one parcel being
 *  short doesn't roll back the rest — it's reported and the others still ship.
 *  Partly-scanned parcels are left alone, not silently packed. */
require_once __DIR__ . '/../lib/orders.php';
$u = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST only.'], 405);

$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
if (!check_csrf($body['csrf'] ?? null)) json_out(['ok' => false, 'error' => 'Session expired. Reload.'], 403);

$pdo = db();
$packed = [];
$failed = [];

foreach (get_session_orders() as $o) {
    if (!in_array($o['status'], ['open', 'packing'], true)) continue;

    $prog = order_progress($o);
    if (!$prog['done']) {
        $failed[] = ['id' => (int)$o['id'],
                     'reason' => order_ref($o) . ' is only ' . $prog['packed'] . '/' . $prog['total'] . ' scanned'];
        continue;
    }

    try {
        $pdo->beginTransaction();

        $os = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $os->execute([(int)$o['id']]);
        $order = $os->fetch();
        if (!$order || $order['status'] === 'packed' || $order['status'] === 'cancelled') {
            $pdo->rollBack();
            continue;                                   // someone else got there first
        }

        $ref = order_ref($order);
        $lines = $pdo->prepare('SELECT oi.item_id, oi.qty, oi.location_id, i.name
                                FROM order_items oi JOIN items i ON i.id = oi.item_id
                                WHERE oi.order_id = ? ORDER BY oi.item_id');
        $lines->execute([(int)$o['id']]);
        $rows = $lines->fetchAll();

        // First pass: lock everything and check, so a shortage aborts before any
        // row is written. Item row then its location, matching api/pick.php's
        // order — mixing the two would risk a deadlock against a live pick.
        $plan = [];
        $short = null;
        foreach ($rows as $ln) {
            $ik = $pdo->prepare('SELECT id, qty FROM items WHERE id = ? AND active = 1 FOR UPDATE');
            $ik->execute([(int)$ln['item_id']]);
            $item = $ik->fetch();
            if (!$item) { $short = $ln['name'] . ' no longer exists'; break; }

            if ((int)$ln['location_id'] > 0) {
                $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations
                                     WHERE id = ? AND item_id = ? AND active = 1 FOR UPDATE');
                $ls->execute([(int)$ln['location_id'], (int)$ln['item_id']]);
            } else {
                $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations
                                     WHERE item_id = ? AND active = 1
                                     ORDER BY is_primary DESC, sort_order, id LIMIT 1 FOR UPDATE');
                $ls->execute([(int)$ln['item_id']]);
            }
            $loc = $ls->fetch();
            if (!$loc) { $short = $ln['name'] . ' has no location'; break; }
            if ((int)$loc['qty'] < (int)$ln['qty']) {
                $short = $ln['name'] . ': need ' . (int)$ln['qty'] . ', ' . $loc['label']
                       . ' has ' . (int)$loc['qty'];
                break;
            }
            $plan[] = ['line' => $ln, 'item' => $item, 'loc' => $loc];
        }

        if ($short !== null) {
            $pdo->rollBack();
            $failed[] = ['id' => (int)$o['id'], 'reason' => $ref . ' — ' . $short];
            continue;
        }

        foreach ($plan as $p) {
            $newLoc  = (int)$p['loc']['qty']  - (int)$p['line']['qty'];
            $newItem = (int)$p['item']['qty'] - (int)$p['line']['qty'];
            $pdo->prepare('UPDATE item_locations SET qty = ? WHERE id = ?')->execute([$newLoc, $p['loc']['id']]);
            $pdo->prepare('UPDATE items SET qty = ? WHERE id = ?')->execute([$newItem, $p['item']['id']]);
            $pdo->prepare('INSERT INTO movements (item_id,user_id,user_name,type,delta,qty_after,source,note,tracking,slip_image,location_id,location_label,order_id)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([(int)$p['line']['item_id'], $u['id'], $u['name'], 'pick',
                           -(int)$p['line']['qty'], $newItem, $order['source'], $ref,
                           $order['tracking'], $order['slip_image'],
                           (int)$p['loc']['id'], $p['loc']['label'], (int)$o['id']]);
        }

        $pdo->prepare("UPDATE orders SET status = 'packed', packed_at = NOW() WHERE id = ?")
            ->execute([(int)$o['id']]);
        $pdo->commit();
        $packed[] = ['id' => (int)$o['id'], 'ref' => $ref, 'lines' => count($plan)];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('session_confirm order ' . (int)$o['id'] . ': ' . $e->getMessage());
        $failed[] = ['id' => (int)$o['id'], 'reason' => 'Order #' . (int)$o['id'] . ' — server error'];
    }
}

json_out(['ok' => true, 'packed' => $packed, 'failed' => $failed]);
