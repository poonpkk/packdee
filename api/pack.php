<?php
/**
 * Pack one parcel from the Pack screen. JSON in, JSON out.
 *
 *   {csrf, tracking|null, source,
 *    lines: [{item_id, qty, location_id}], note?, slip_image?, allow_duplicate?}
 *
 * A `mode` sent by a page cached from before 1.1 is ignored: pack_parcel() calls the
 * parcel Single or Group from its lines.
 *
 * All the rules live in pack_parcel() (lib/orders.php). Undo is
 * api/order_cancel.php with undo=1, which puts the units back on the shelf
 * they came off.
 */
require_once __DIR__ . '/../lib/orders.php';
$u = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => t('api.pack.post_only')], 405);
$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
if (!check_csrf($body['csrf'] ?? null)) json_out(['ok' => false, 'error' => t('api.pack.session_expired')], 403);

try {
    // {check: tracking} — has this label been packed before? Pack asks the moment a
    // label is scanned into an empty box, so the stop sign shows then, not only when
    // Pack is pressed. Same lookup pack_parcel() uses; writes nothing.
    if (isset($body['check'])) {
        $t = trim((string)$body['check']);
        json_out(['ok' => true, 'rack' => is_rack_code($t), 'dup' => $t === '' ? null : tracking_in_use($t)]);
    }

    [$code, $payload] = pack_parcel(db(), $u,
        isset($body['tracking']) ? (string)$body['tracking'] : null,
        is_array($body['lines'] ?? null) ? $body['lines'] : [],
        trim((string)($body['source'] ?? '')),
        ['note'            => (string)($body['note'] ?? ''),
         'slip_image'      => (string)($body['slip_image'] ?? ''),
         'allow_duplicate' => !empty($body['allow_duplicate'])]);
    json_out($payload, $code);
} catch (Throwable $e) {
    error_log('pack: ' . $e->getMessage());
    json_out(['ok' => false, 'error' => t('api.pack.server_error')], 500);
}
