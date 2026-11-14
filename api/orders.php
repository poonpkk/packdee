<?php
/** The current pack session as JSON: today's orders (plus anything still open
 *  from an earlier day) with their lines and verify progress. */
require_once __DIR__ . '/../lib/orders.php';
require_login();

$orders = array_map('order_json', get_session_orders());
json_out(['ok' => true, 'orders' => $orders]);
