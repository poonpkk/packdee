<?php
/**
 * Move stock between two locations of one SKU, or undo a move. JSON in, JSON out.
 *
 *   {csrf, item_id, from_id, to_id, qty, note?}   → move
 *   {csrf, action: "reverse", transfer_id}         → move it back
 *
 * The screens confirm every move (from → to, before → after) before calling this.
 */
require_once __DIR__ . '/../lib/stock.php';
$u = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST only.'], 405);
$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
if (!check_csrf($body['csrf'] ?? null)) json_out(['ok' => false, 'error' => 'Session expired. Reload.'], 403);

$pdo = db();
try {
    if (($body['action'] ?? '') === 'reverse') {
        $res = reverse_move($pdo, (int)($body['transfer_id'] ?? 0), $u);
        json_out(['ok' => true, 'move' => $res]);
    }

    $itemId = (int)($body['item_id'] ?? 0);
    $fromId = (int)($body['from_id'] ?? 0);
    $toId   = (int)($body['to_id'] ?? 0);
    $qty    = (int)($body['qty'] ?? 0);
    $note   = trim((string)($body['note'] ?? '')) ?: null;
    if ($itemId <= 0) json_out(['ok' => false, 'error' => 'Choose an item.'], 422);

    $res = move_stock($pdo, $itemId, $fromId, $toId, $qty, $u, $note);
    json_out(['ok' => true, 'move' => $res]);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('move: ' . $e->getMessage());
    json_out(['ok' => false, 'error' => 'Couldn’t move stock. Nothing changed.'], 500);
}
