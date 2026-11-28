<?php
/**
 * Count — look up what a scanned parcel is recorded as holding. READ ONLY.
 *
 * This is the pre-handover audit: the boxes are sealed and about to go to the
 * courier, and the question is whether the system agrees they exist. Nothing here
 * writes — no stock, no orders, no movements. A counting pass must never be able
 * to change what it is counting.
 *
 * The answers need different remedies, so they stay distinct:
 *   packed     — recorded and confirmed; its stock already left the shelf.
 *   picked     — no order, but a direct pick (api/pick.php) deducted it. Also fine: the stock moved
 *                and there is a record, just not an order. Reported as recorded
 *                rather than missing, which is what it used to get.
 *   duplicate  — the stock came off the shelf MORE THAN ONCE for this one box,
 *                whether as two orders or as an order plus a direct pick. Real
 *                stock is missing from the shelf until the surplus is cancelled.
 *   unpacked   — recorded but never confirmed. The box is real, the stock has NOT
 *                moved. Confirm it in Orders or the shelf count will be wrong.
 *   missing    — no record at all. This box would ship with nothing behind it.
 *   cancelled  — recorded, then cancelled and restocked. It should not be shipping.
 */
require_once __DIR__ . '/../lib/orders.php';
require_login();

$code = trim((string)($_GET['code'] ?? ''));
if ($code === '') json_out(['ok' => false, 'error' => t('api.count.no_code')], 400);

// A rack QR is not a parcel; say so plainly rather than reporting it as missing,
// which would send someone hunting for an order that was never meant to exist.
if (is_rack_code($code)) {
    json_out(['ok' => true, 'state' => 'rack',
              'message' => t('api.count.rack')]);
}

// Every record that claims this label, not just the newest one. `LIMIT 1` is what
// let a parcel packed twice read as a clean "ok": the second order existed and was
// simply never looked at.
$os = db()->prepare('SELECT * FROM orders WHERE tracking = ? ORDER BY id');
$os->execute([$code]);
$orders = $os->fetchAll();

$live   = array_values(array_filter($orders, fn($o) => $o['status'] !== 'cancelled'));
$packed = array_values(array_filter($live,   fn($o) => $o['status'] === 'packed'));

/*
 * A direct pick (api/pick.php) deducts stock without ever creating an order, so a parcel picked
 * that way exists only in movements. It has to be read here for two reasons:
 * it is a real packing when looking for duplicates, and until now a correctly
 * picked parcel was reported as having no record anywhere — the full red alert,
 * on stock that had been handled properly.
 *
 * One parcel picked SKU by SKU is several movements but ONE packing event, so
 * these are grouped, not counted. Movements carrying an order_id belong to an
 * order already in $orders and would otherwise be counted twice.
 */
$lm = db()->prepare("SELECT i.name, i.sku, SUM(-m.delta) AS qty,
                            MIN(m.created_at) AS first_at, MAX(m.user_name) AS who,
                            MAX(m.source) AS source
                     FROM movements m JOIN items i ON i.id = m.item_id
                     WHERE m.tracking = ? AND m.type = 'pick' AND m.order_id IS NULL
                     GROUP BY i.id, i.name, i.sku ORDER BY i.name");
$lm->execute([$code]);
$loose = $lm->fetchAll();
$looseUnits = array_sum(array_map(fn($r) => (int)$r['qty'], $loose));

/** A direct-pick parcel shaped like an order, so one screen can render both. */
function loose_parcel(string $code, array $loose, int $units): array {
    return [
        'id'        => null,
        'tracking'  => $code,
        'source'    => $loose[0]['source'] ?? null,
        'user_name' => $loose[0]['who'] ?? null,
        'packed_at' => $loose[0]['first_at'] ?? null,
        'total'     => $units,
        'packed'    => $units,
        'done'      => true,
        'status_label' => t('api.count.picked'),
        'lines'     => array_map(fn($r) => [
            'item_id' => null, 'sku' => $r['sku'], 'name' => $r['name'],
            'qty' => (int)$r['qty'], 'packed_qty' => (int)$r['qty'],
            'unit' => null, 'image_url' => null,
        ], $loose),
    ];
}

// A "packing" is one event that took this parcel's stock off the shelf. Two or
// more of them means the stock came off twice for one box.
$events = [];
foreach ($packed as $o) $events[] = t('api.count.event_order', ['id' => (int)$o['id']]);
if ($looseUnits > 0)    $events[] = t('api.count.event_loose');

if (count($events) > 1) {
    // The whole reason this screen exists is to catch a box whose paperwork is
    // wrong before it leaves. Packed twice is exactly that, and it costs real
    // stock: cancel the surplus record and the shelf count comes back.
    $shown = $packed ? $packed[count($packed) - 1] : null;
    $json  = $shown
        ? order_json(['lines' => get_order_lines((int)$shown['id'])] + $shown)
        : loose_parcel($code, $loose, $looseUnits);
    json_out(['ok' => true, 'state' => 'duplicate', 'tracking' => $code,
              'events' => $events,
              'message' => t('api.count.packed_times', ['n' => count($events)]),
              'order' => $json + ['status_label' => t('api.count.packed_twice')]]);
}

if (!$orders && !$loose) {
    json_out(['ok' => true, 'state' => 'missing', 'tracking' => $code,
              'message' => t('api.count.missing')]);
}

// No order at all, but the stock did leave: a direct-pick parcel.
if (!$orders) {
    json_out(['ok' => true, 'state' => 'picked', 'tracking' => $code,
              'message' => null,
              'order' => loose_parcel($code, $loose, $looseUnits)]);
}

// Newest live record if there is one, else the newest cancelled one, so a parcel
// that was cancelled and re-packed reports as packed rather than cancelled.
$order = $live ? $live[count($live) - 1] : $orders[count($orders) - 1];
$order['lines'] = get_order_lines((int)$order['id']);
$json = order_json($order);

$state = 'packed';
$message = null;
if ($order['status'] === 'cancelled') {
    $state = 'cancelled';
    $message = t('api.count.cancelled');
} elseif ($order['status'] !== 'packed') {
    $state = 'unpacked';
    $message = t('api.count.unpacked');
}

json_out(['ok' => true, 'state' => $state, 'message' => $message,
          'order' => $json + ['status_label' => order_status_labels()[order_display_status($order)] ?? $order['status']]]);
