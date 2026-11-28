<?php
/** Cancel an order. The record is always KEPT — status goes to 'cancelled', the bin,
 *  the lines and the history all stay readable. Nothing is ever deleted.
 *
 *  Before pack-confirm nothing was deducted, so cancelling is stock-neutral.
 *  After pack-confirm the units are in a made-up parcel, so cancelling puts them
 *  back as stock — into the returns location if one is set (they're sitting in a
 *  sealed box, not loose on the rack), otherwise back where they were picked from.
 *  Pass return_stock=0 to cancel without returning it (parcel still out with the
 *  courier); the stock can be put back later with Adjust Stock. */
require_once __DIR__ . '/../lib/orders.php';
$u = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => t('api.order.post_only')], 405);

$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
if (!check_csrf($body['csrf'] ?? null)) json_out(['ok' => false, 'error' => t('api.order.session')], 403);

$orderId = (int)($body['order_id'] ?? 0);
if ($orderId <= 0) json_out(['ok' => false, 'error' => t('api.order.invalid')], 400);
// Default is to return the stock — the common case is a cancellation before the
// parcel leaves. Only an explicit 0 keeps it deducted.
$returnStock = !isset($body['return_stock']) || (string)$body['return_stock'] !== '0';
// undo=1 is Pack's Undo: the box was never sealed and sent, the units
// go straight back on the shelf they came off. Without it they went to the returns
// location while the screen added them back to the rack, so the two disagreed.
$undo = !empty($body['undo']);

$pdo = db();
try {
    $pdo->beginTransaction();
    $st = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.order.not_found')], 404); }
    if ($order['status'] === 'cancelled') { $pdo->rollBack(); json_out(['ok' => true, 'already' => true]); }

    // A returned parcel's stock is already back on a shelf; cancelling would add it
    // a second time. Enforced here, not just by hiding the button.
    if (($order['ship_status'] ?? null) === 'returned') {
        $pdo->rollBack();
        json_out(['ok' => false, 'reason' => 'returned',
                  'error' => t('api.order.already_returned')], 409);
    }

    $wasPacked = ($order['status'] === 'packed');
    $returned  = [];

    if ($wasPacked && $returnStock) {
        $ref = order_ref($order);
        // Where returned units land. They come back as a sealed, made-up parcel,
        // so a dedicated location keeps them visible as "already packed" stock
        // instead of pretending they're loose on the pick rack.
        $returnsLabel = $undo ? '' : trim((string)get_setting('returns_location'));

        $lines = $pdo->prepare('SELECT oi.item_id, oi.qty, oi.location_id, i.name
                                FROM order_items oi JOIN items i ON i.id = oi.item_id
                                WHERE oi.order_id = ? ORDER BY oi.item_id');
        $lines->execute([$orderId]);
        foreach ($lines->fetchAll() as $ln) {
            $qty = (int)$ln['qty'];
            if ($qty <= 0) continue;

            // Lock the item first, then its location — same order as api/pick.php,
            // so a concurrent pick can't deadlock against this.
            $ik = $pdo->prepare('SELECT qty FROM items WHERE id = ? FOR UPDATE');
            $ik->execute([$ln['item_id']]);
            $itemQty = $ik->fetchColumn();
            if ($itemQty === false) continue;   // item deleted since; skip, don't fail the cancel

            $loc = null;
            if ($returnsLabel !== '') {
                $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations
                                     WHERE item_id = ? AND label = ? AND active = 1 FOR UPDATE');
                $ls->execute([$ln['item_id'], $returnsLabel]);
                $loc = $ls->fetch() ?: null;
                if (!$loc) {
                    // First return of this SKU — give it a row at the returns location.
                    $pdo->prepare('INSERT INTO item_locations (item_id, label, qty, is_primary, sort_order)
                                   VALUES (?,?,0,0,99)')->execute([$ln['item_id'], $returnsLabel]);
                    $newId = (int)$pdo->lastInsertId();
                    $ls2 = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE id = ? FOR UPDATE');
                    $ls2->execute([$newId]);
                    $loc = $ls2->fetch() ?: null;
                }
            }
            if (!$loc) {
                // No returns location configured — put it back where it was picked from.
                if ((int)$ln['location_id'] > 0) {
                    $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE id = ? AND item_id = ? FOR UPDATE');
                    $ls->execute([(int)$ln['location_id'], $ln['item_id']]);
                } else {
                    $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE item_id = ? AND active = 1
                                         ORDER BY is_primary DESC, sort_order, id LIMIT 1 FOR UPDATE');
                    $ls->execute([$ln['item_id']]);
                }
                $loc = $ls->fetch() ?: null;
            }
            if (!$loc) continue;

            $newLoc  = (int)$loc['qty'] + $qty;
            $newItem = (int)$itemQty + $qty;
            $pdo->prepare('UPDATE item_locations SET qty = ? WHERE id = ?')->execute([$newLoc, $loc['id']]);
            $pdo->prepare('UPDATE items SET qty = ? WHERE id = ?')->execute([$newItem, $ln['item_id']]);
            $pdo->prepare('INSERT INTO movements (item_id,user_id,user_name,type,delta,qty_after,source,note,tracking,location_id,location_label,order_id)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$ln['item_id'], $u['id'], $u['name'], 'restock', $qty, $newItem,
                           $order['source'], $ref . ($undo ? ' undone — back on the shelf' : ' cancelled — returned'), $order['tracking'],
                           $loc['id'], $loc['label'], $orderId]);
            $returned[] = ['item_id' => (int)$ln['item_id'], 'name' => $ln['name'], 'qty' => $qty,
                           'location_id' => (int)$loc['id'], 'location' => $loc['label'], 'left_here' => $newLoc];
        }
    }

    // Clear verify progress so a re-entered order starts clean.
    $pdo->prepare('UPDATE order_items SET packed_qty = 0 WHERE order_id = ?')->execute([$orderId]);
    $pdo->prepare("UPDATE orders SET status = 'cancelled', cancelled_at = NOW() WHERE id = ?")->execute([$orderId]);
    $pdo->commit();

    json_out(['ok' => true, 'was_packed' => $wasPacked, 'returned' => $returned,
              'stock_returned' => $wasPacked && $returnStock]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_out(['ok' => false, 'error' => t('common.err.generic')], 500);
}
