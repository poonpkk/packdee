<?php
/** Deduct (or restock) stock and record who did it. JSON in, JSON out. */
require_once __DIR__ . '/../lib/orders.php';
$u = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => t('api.pick.post_only')], 405);

$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
if (!check_csrf($body['csrf'] ?? null)) json_out(['ok' => false, 'error' => t('api.pick.expired')], 403);

$itemId = (int)($body['item_id'] ?? 0);
$locId  = (int)($body['location_id'] ?? 0);   // 0 = primary location
$qty    = (int)($body['qty'] ?? 0);
// NOTE: any logged-in user can send type=restock here. That's fine while everyone
// is an admin; once real pickers exist, gate restock with: if ($type==='restock') require_admin();
$type   = ($body['type'] ?? 'pick') === 'restock' ? 'restock' : 'pick';
$source   = trim((string)($body['source'] ?? ''));
$note     = trim((string)($body['note'] ?? '')) ?: null;
$tracking = trim((string)($body['tracking'] ?? '')) ?: null;
$slip     = trim((string)($body['slip_image'] ?? '')) ?: null;
// Only accept a slip path that we actually wrote (under uploads/).
if ($slip !== null && strpos($slip, 'uploads/') !== 0) $slip = null;

// A rack QR is not a shipping label. Storing one as a tracking number is what made
// a rack unpickable in the first place, so refuse it at the point of entry rather
// than leaving bad data behind for the lookup to trip over.
if (is_rack_code($tracking)) {
    json_out(['ok' => false, 'error' => t('api.pick.rack_code')], 422);
}


if ($itemId <= 0 || $qty <= 0) json_out(['ok' => false, 'error' => t('api.pick.invalid')], 400);
// Source is required for picks (so every pick is traceable).
if ($type === 'pick' && $source === '') json_out(['ok' => false, 'error' => t('api.pick.choose_source')], 422);

// If this source requires a tracking scan, enforce a tracking number or a slip photo.
if ($type === 'pick' && $source !== '') {
    $rt = db()->prepare('SELECT require_tracking FROM pick_sources WHERE label = ? AND active = 1');
    $rt->execute([$source]);
    if ((int)$rt->fetchColumn() === 1 && $tracking === null && $slip === null) {
        json_out(['ok' => false, 'error' => t('api.pick.needs_label')], 422);
    }
}

/*
 * Has this label already been picked against?
 *
 * The pack flows have checked this for a while; this one never did, so the same
 * parcel could be picked here twice — or picked here after being packed in
 * Pack — and the stock would come off twice with nothing to show for it.
 *
 * Two exemptions, or the check would cry wolf on normal use:
 *   same_order — a client may deliberately carry one label across the several
 *                SKUs of one order ("Same order? Use 1234"). The picker has already
 *                answered this exact question by tapping that button.
 *   restock    — putting stock back against the label of the parcel it came out
 *                of is the correct thing to do, not a duplicate.
 * A repeat of the SAME item on the same label is never exempt: that is a second
 * deduction of the same units however it got there.
 */
if ($type === 'pick' && $tracking !== null && empty($body['allow_duplicate'])) {
    $sameOrder = !empty($body['same_order']);
    // Continuing a parcel also means ignoring the order this pick is about to join,
    // which now exists from the first SKU onward and would flag itself.
    if ($dup = tracking_in_use($tracking, 0, $sameOrder ? $itemId : 0, $sameOrder)) {
        json_out(['ok' => false, 'reason' => 'duplicate', 'dup' => $dup,
                  'error' => $dup['message']], 409);
    }
}

$pdo = db();
try {
    $pdo->beginTransaction();

    // Lock the item row first so two pickers can't oversell the same SKU
    // (also serialises the location update below — no deadlocks).
    $st = $pdo->prepare('SELECT id, name, qty FROM items WHERE id = ? AND active = 1 FOR UPDATE');
    $st->execute([$itemId]);
    $item = $st->fetch();
    if (!$item) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.pick.item_not_found')], 404); }

    // Resolve + lock the location this pick hits (primary when none given).
    if ($locId > 0) {
        $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE id = ? AND item_id = ? AND active = 1 FOR UPDATE');
        $ls->execute([$locId, $itemId]);
    } else {
        $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE item_id = ? AND active = 1
                             ORDER BY is_primary DESC, sort_order, id LIMIT 1 FOR UPDATE');
        $ls->execute([$itemId]);
    }
    $loc = $ls->fetch();
    if (!$loc) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.pick.loc_not_found')], 404); }

    $delta = $type === 'pick' ? -$qty : $qty;
    $newLocQty = $loc['qty'] + $delta;
    if ($newLocQty < 0) {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => t('api.pick.only_left', ['n' => (int)$loc['qty'], 'loc' => $loc['label'], 'qty' => $qty]), 'qty' => (int)$loc['qty']], 409);
    }
    $newQty = $item['qty'] + $delta;   // item total across locations

    /*
     * Give the parcel an order, the same as every other way of packing one.
     *
     * Without one, a picked parcel would have no number to quote, would not appear in
     * Orders, and would have to be special-cased by everything that asks "what is
     * this parcel" (Count, the duplicate check).
     *
     * ONE order per tracking number, not one per pick. A parcel picked SKU by SKU
     * is several picks but one box, so the second item joins the order the first
     * one opened. Minting an order per pick would put three orders on one label and
     * trip the duplicate alarm this app raises for exactly that.
     *
     * No label and no slip photo means it is not a parcel — stock taken for a
     * sample or a refill is a movement and nothing more, and giving it an order
     * would fill the Orders page with things that were never shipped.
     */
    $orderId = null;
    if ($type === 'pick' && ($tracking !== null || $slip !== null)) {
        if ($tracking !== null) {
            $fo = $pdo->prepare("SELECT id FROM orders
                                 WHERE tracking = ? AND status <> 'cancelled'
                                 ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $fo->execute([$tracking]);
            $orderId = (int)$fo->fetchColumn() ?: null;
        }
        if ($orderId === null) {
            // Packed on arrival: there is no confirm step to wait
            // for, because the stock is coming off the shelf in this same transaction.
            $pdo->prepare("INSERT INTO orders (source, tracking, bin, status, note, user_id, user_name, slip_image, packed_at)
                           VALUES (?,?,NULL,'packed',?,?,?,?,NOW())")
                ->execute([($source !== '' ? $source : (string)($pdo->query('SELECT label FROM pick_sources WHERE require_tracking = 0 ORDER BY sort_order, id LIMIT 1')->fetchColumn() ?: 'Manual')), $tracking, mb_substr($note ?: 'Direct pick', 0, 160),
                           $u['id'], $u['name'], $slip]);
            $orderId = (int)$pdo->lastInsertId();
        }
        // Same item picked twice onto one label adds up rather than replacing.
        $pdo->prepare('INSERT INTO order_items (order_id, item_id, qty, packed_qty, location_id)
                       VALUES (?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty), packed_qty = packed_qty + VALUES(qty)')
            ->execute([$orderId, $itemId, $qty, $qty, (int)$loc['id']]);
    }

    $pdo->prepare('UPDATE item_locations SET qty = ? WHERE id = ?')->execute([$newLocQty, $loc['id']]);
    $pdo->prepare('UPDATE items SET qty = ? WHERE id = ?')->execute([$newQty, $itemId]);
    $pdo->prepare('INSERT INTO movements (item_id,user_id,user_name,type,delta,qty_after,source,note,tracking,slip_image,location_id,location_label,order_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$itemId, $u['id'], $u['name'], $type, $delta, $newQty, ($source ?: null), $note, $tracking, $slip, $loc['id'], $loc['label'], $orderId]);

    $pdo->commit();
    json_out(['ok' => true, 'qty' => $newLocQty, 'total_qty' => $newQty, 'location' => $loc['label'],
              'picked' => $qty, 'by' => $u['name'], 'type' => $type, 'tracking' => $tracking,
              'order_id' => $orderId]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_out(['ok' => false, 'error' => t('api.pick.server')], 500);
}
