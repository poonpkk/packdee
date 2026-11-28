<?php
/**
 * Default rows every install gets, plus the optional demo shop.
 *
 * Used by install.php (the setup wizard) and tools/seed-demo.php (CLI). Everything
 * here writes through the PDO it is given — nothing calls config() or db() — so the
 * wizard can run it before config.php exists.
 *
 * The demo is a small online shop (tees, mugs, totes, phone cases, stickers) with
 * three weeks of history written the same way the app writes it: one `orders` row +
 * `order_items` + one pick movement per line for every packed parcel, paired 'move'
 * rows for rack refills, restocks and adjustments with their reasons. The history is
 * simulated forward in time from opening stock, so every movement's qty_after chain
 * is unbroken and items.qty = SUM(item_locations.qty) at the end.
 */

require_once __DIR__ . '/i18n.php';   // t() for the log lines shown by the setup wizard

/** The label of the no-label order source in a new shop, in the shop's language. */
function manual_source_label(?string $lang = null): string {
    return ($lang ?? current_lang()) === 'th' ? 'ขายเอง' : 'Manual';
}

/** Order channels every install starts with. Returns false if there were some already. */
function seed_pick_sources(PDO $pdo, ?string $lang = null): bool {
    if ((int)$pdo->query('SELECT COUNT(*) FROM pick_sources')->fetchColumn() > 0) return false;
    $ps = $pdo->prepare('INSERT INTO pick_sources (label, color, icon_path, prompt_note, require_tracking, is_default, sort_order)
                         VALUES (?,?,?,?,?,?,?)');
    $ps->execute(['TikTok', '#010101', 'assets/src-tiktok.png', 0, 1, 1, 1]);
    $ps->execute(['Shopee', '#EE4D2D', 'assets/src-shopee.png', 0, 1, 0, 2]);
    $ps->execute([manual_source_label($lang), '#4b5563', 'assets/src-manual.png', 1, 0, 0, 3]);
    return true;
}

/** Add a user and return its id. $pin must already be validated (4–8 digits). */
function create_app_user(PDO $pdo, string $name, string $username, string $pin, string $role = 'picker', ?string $createdAt = null): int {
    $role = $role === 'admin' ? 'admin' : 'picker';
    if ($createdAt !== null) {
        $pdo->prepare('INSERT INTO users (name, username, pin_hash, role, created_at) VALUES (?,?,?,?,?)')
            ->execute([$name, $username, password_hash($pin, PASSWORD_DEFAULT), $role, $createdAt]);
    } else {
        $pdo->prepare('INSERT INTO users (name, username, pin_hash, role) VALUES (?,?,?,?)')
            ->execute([$name, $username, password_hash($pin, PASSWORD_DEFAULT), $role]);
    }
    return (int)$pdo->lastInsertId();
}

/** The demo catalogue: [sku, name, category, colour, min_qty, presets, primary rack, [other location => opening qty], rack opening qty]. */
function demo_catalogue(): array {
    return [
        ['TEE-BLK-S',     'Black Tee S',    'T-shirts',    '#374151', 10, '1,2,3,5', 'Rack-A1', 18, ['Shelf-A-Top' => 20]],
        ['TEE-BLK-M',     'Black Tee M',    'T-shirts',    '#4b5563', 10, '1,2,3,5', 'Rack-A2', 24, ['Shelf-A-Top' => 30, 'Sealed-Box-1' => 40]],
        ['TEE-BLK-L',     'Black Tee L',    'T-shirts',    '#6b7280', 10, '1,2,3,5', 'Rack-A3', 20, ['Shelf-A-Mid' => 24]],
        ['TEE-WHT-M',     'White Tee M',    'T-shirts',    '#3a98d4', 10, '1,2,3,5', 'Rack-A4', 20, ['Shelf-A-Mid' => 18]],
        ['TEE-WHT-L',     'White Tee L',    'T-shirts',    '#5865d8', 10, '1,2,3,5', 'Rack-A5', 16, ['Shelf-A-Base' => 26]],
        ['MUG-WHT-11',    'White Mug',      'Mugs',        '#f29a3a',  6, '1,2,4,6', 'Rack-B1', 12, ['Shelf-B-Top' => 18, 'Sealed-Box-2' => 24]],
        ['MUG-ENM-BLU',   'Blue Camp Mug',  'Mugs',        '#2f7fc1',  6, '1,2,4,6', 'Rack-B2', 10, ['Shelf-B-Top' => 13]],
        ['TOTE-NAT',      'Natural Tote',   'Tote bags',   '#c9a227', 8, '1,2,5,10', 'Rack-B3', 20, ['Shelf-B-Base' => 25]],
        ['TOTE-BLK',      'Black Tote',     'Tote bags',   '#8a63d2', 8, '1,2,5,10', 'Rack-B4', 15, ['Shelf-B-Base' => 20]],
        ['CASE-IP15-CLR', 'Clear Case 15',  'Phone cases', '#3d9f78',  5, '1,2,3,5', 'Rack-C1', 14, []],
        ['CASE-IP15-BLK', 'Black Case 15',  'Phone cases', '#1f2937',  5, '1,2,3,5', 'Rack-C2', 22, []],
        ['STK-PACK-10',   'Sticker Pack',   'Stickers',    '#3FA3A6', 10, '1,3,5,10', 'Rack-C3', 40, []],
    ];
}

/**
 * Build the demo shop. Refuses (RuntimeException) if any items exist.
 *
 * $admin = ['id' => int, 'name' => string] — the person the admin-side history is
 * written as. A demo packer (staff / PIN 1111) is added unless that username is taken.
 * Returns human-readable summary lines.
 */
function seed_demo_data(PDO $pdo, array $admin): array {
    if ((int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn() > 0) {
        throw new RuntimeException(t('demo.err.has_items'));
    }

    // Timestamps are written as local wall-clock strings, so make the session read
    // them in PHP's timezone. TIMESTAMP columns store UTC, so the instants stay right
    // whatever timezone the app reads them in later.
    $pdo->exec("SET time_zone = " . $pdo->quote(date('P')));

    $DAYS  = 20;                          // history runs from 20 days ago to now
    $now   = time();
    $today = strtotime('today', $now);
    $at    = fn(int $daysAgo, int $minute): int => strtotime("-$daysAgo day", $today) + $minute * 60;
    $fmt   = fn(int $t): string => date('Y-m-d H:i:s', $t);
    $begin = $at($DAYS, 8 * 60);          // the shop "opens" at 08:00 on day one

    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $msgs = [];
        if (seed_pick_sources($pdo)) $msgs[] = t('demo.log.sources', ['manual' => manual_source_label()]);
        // The shop's own no-label source (found by require_tracking, so a renamed one still works).
        $manualSrc = (string)($pdo->query('SELECT label FROM pick_sources WHERE require_tracking = 0 AND active = 1
                                           ORDER BY sort_order, id LIMIT 1')->fetchColumn() ?: manual_source_label());

        // --- People -----------------------------------------------------------
        $pdo->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([$fmt($begin), (int)$admin['id']]);
        $adminU = ['id' => (int)$admin['id'], 'name' => (string)$admin['name']];
        $st = $pdo->prepare('SELECT id, name FROM users WHERE username = ?');
        $st->execute(['staff']);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $staffU = ['id' => (int)$row['id'], 'name' => $row['name']];
        } else {
            $staffU = ['id' => create_app_user($pdo, 'Sam', 'staff', '1111', 'picker', $fmt($begin)), 'name' => 'Sam'];
            $msgs[] = t('demo.log.packer');
        }

        // --- Items + locations (qty written at the end, from the simulation) ----
        $insItem = $pdo->prepare('INSERT INTO items (sku, name, category, unit, location, qty, min_qty, presets, color, created_at)
                                  VALUES (?,?,?,?,?,0,?,?,?,?)');
        $insLoc  = $pdo->prepare('INSERT INTO item_locations (item_id, label, qty, is_primary, sort_order, created_at)
                                  VALUES (?,?,0,?,?,?)');
        $S = [];          // sku => state
        $opening = [];    // [sku, label, qty]
        foreach (demo_catalogue() as [$sku, $name, $cat, $color, $min, $presets, $rack, $rackQty, $extra]) {
            $insItem->execute([$sku, $name, $cat, 'pcs', $rack, $min, $presets, $color, $fmt($begin)]);
            $id = (int)$pdo->lastInsertId();
            $S[$sku] = ['id' => $id, 'name' => $name, 'qty' => 0, 'rack' => $rack, 'extras' => array_keys($extra), 'locs' => []];
            $n = 0;
            foreach ([$rack => $rackQty] + $extra as $label => $q) {
                $insLoc->execute([$id, $label, $label === $rack ? 1 : 0, $n++, $fmt($begin)]);
                $S[$sku]['locs'][$label] = ['id' => (int)$pdo->lastInsertId(), 'qty' => 0];
                $opening[] = [$sku, $label, $q];
            }
        }

        // Shelves group their floors (Inventory / Check show "Shelf-A" with Top/Mid/Base).
        $par = $pdo->prepare('INSERT IGNORE INTO location_parents (label, parent, sort_order) VALUES (?,?,?)');
        foreach ([['Shelf-A-Top', 'Shelf-A', 0], ['Shelf-A-Mid', 'Shelf-A', 1], ['Shelf-A-Base', 'Shelf-A', 2],
                  ['Shelf-B-Top', 'Shelf-B', 3], ['Shelf-B-Base', 'Shelf-B', 4]] as $row) {
            $par->execute($row);
        }
        // Every SKU's primary rack is part of the packing bay (Home "Packing racks", Refill).
        $set = $pdo->prepare('INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
        $set->execute(['packing_bay_labels', json_encode(array_values(array_map(fn($s) => $s['rack'], $S)))]);
        // packing_bay_name stays unset: the screens then show the name in the shop's language.

        // --- Writers (the same row shapes the app writes) ---------------------
        $mv = $pdo->prepare('INSERT INTO movements
            (item_id, user_id, user_name, type, delta, qty_after, source, location_id, location_label, note, tracking, order_id, transfer_id, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $count = ['pick' => 0, 'restock' => 0, 'adjust' => 0, 'move' => 0];
        $lastT = 0;   // rows are written in time order, so id order = time order = the qty_after chain

        $log = function (string $sku, array $u, string $type, int $delta, string $label, ?string $source, ?string $note,
                         int $t, ?string $tracking = null, ?int $orderId = null, ?int $transferId = null) use (&$S, $mv, $fmt, &$count, &$lastT, $pdo): int {
            if ($t < $lastT) $t = $lastT;
            $lastT = $t;
            $S[$sku]['locs'][$label]['qty'] += $delta;
            $S[$sku]['qty'] += $delta;
            $mv->execute([$S[$sku]['id'], $u['id'], $u['name'], $type, $delta, $S[$sku]['qty'], $source,
                          $S[$sku]['locs'][$label]['id'], $label, $note, $tracking, $orderId, $transferId, $fmt($t)]);
            $count[$type]++;
            return (int)$pdo->lastInsertId();
        };

        $move = function (string $sku, string $from, string $to, int $q, array $u, int $t) use ($log, $pdo): void {
            $out = $log($sku, $u, 'move', -$q, $from, 'Moved', '→ ' . $to, $t);
            $pdo->prepare('UPDATE movements SET transfer_id = ? WHERE id = ?')->execute([$out, $out]);
            $log($sku, $u, 'move', $q, $to, 'Moved', '← ' . $from, $t, null, null, $out);
        };

        // Top a rack up from its shelves (sealed boxes last). Returns units moved.
        // The white L rack is a small one, so it runs low between refills.
        $rackSize = ['TEE-WHT-L' => 14];
        $refill = function (string $sku, int $target, array $u, int $t) use (&$S, $move, $rackSize): int {
            $target = min($target, $rackSize[$sku] ?? $target);
            $moved = 0;
            foreach ($S[$sku]['extras'] as $label) {
                $need = $target - $S[$sku]['locs'][$S[$sku]['rack']]['qty'];
                if ($need <= 0) break;
                $q = min($need, $S[$sku]['locs'][$label]['qty']);
                if ($q <= 0) continue;
                $move($sku, $label, $S[$sku]['rack'], $q, $u, $t);
                $moved += $q;
            }
            return $moved;
        };

        $insOrder = $pdo->prepare("INSERT INTO orders (source, tracking, bin, status, note, user_id, user_name, created_at, packed_at)
                                   VALUES (?,?,NULL,'packed',?,?,?,?,?)");
        $insLine  = $pdo->prepare('INSERT INTO order_items (order_id, item_id, qty, packed_qty, location_id) VALUES (?,?,?,?,?)');
        $orders = []; // id => ['source','tracking','lines'=>[[sku,qty,label]]]
        $pack = function (array $u, string $source, ?string $tracking, array $lines, string $note, int $t)
                use (&$S, &$orders, &$lastT, $insOrder, $insLine, $log, $pdo, $fmt): int {
            $t = max($t, $lastT);
            $mode = count($lines) > 1 ? 'Group' : 'Single';
            $insOrder->execute([$source, $tracking, 'Pack (' . $mode . ')' . ($note !== '' ? ' · ' . $note : ''),
                                $u['id'], $u['name'], $fmt($t), $fmt($t)]);
            $oid = (int)$pdo->lastInsertId();
            ksort($lines);
            foreach ($lines as $sku => $q) {
                $rack = $S[$sku]['rack'];
                $insLine->execute([$oid, $S[$sku]['id'], $q, $q, $S[$sku]['locs'][$rack]['id']]);
                $log($sku, $u, 'pick', -$q, $rack, $source, 'Order #' . $oid . ' (Pack)' . ($note !== '' ? ' · ' . $note : ''),
                     $t, $tracking, $oid);
            }
            $orders[$oid] = ['source' => $source, 'tracking' => $tracking, 'lines' => $lines];
            return $oid;
        };

        // --- Opening stock -----------------------------------------------------
        foreach ($opening as $i => [$sku, $label, $q]) {
            $log($sku, $adminU, 'adjust', $q, $label, 'Initial stock', null, $begin + $i * 20);
        }

        // --- Three weeks of trading ---------------------------------------------
        mt_srand(20261114);                // same shop every time
        $rnd = fn(): float => mt_rand() / mt_getrandmax();

        // Relative demand per SKU.
        $weight = ['TEE-BLK-S' => 3, 'TEE-BLK-M' => 6, 'TEE-BLK-L' => 4, 'TEE-WHT-M' => 4, 'TEE-WHT-L' => 3,
                   'MUG-WHT-11' => 3, 'MUG-ENM-BLU' => 2, 'TOTE-NAT' => 4, 'TOTE-BLK' => 3,
                   'CASE-IP15-CLR' => 3, 'CASE-IP15-BLK' => 3, 'STK-PACK-10' => 5];
        // Deliveries: [days ago, sku, location, qty]. The clear case and the camp mug
        // never get one, so they end the demo out of stock / low.
        $deliveries = [[14, 'TEE-WHT-M', 'Shelf-A-Mid', 20], [14, 'TEE-BLK-S', 'Shelf-A-Top', 20],
                       [10, 'STK-PACK-10', 'Rack-C3', 50], [10, 'CASE-IP15-BLK', 'Rack-C2', 20],
                       [6, 'TEE-BLK-L', 'Shelf-A-Mid', 24], [6, 'TOTE-NAT', 'Shelf-B-Base', 30],
                       [6, 'TOTE-BLK', 'Shelf-B-Base', 20]];
        // The white L rack isn't refilled for the last few days, so Refill has a job.
        $noRefill = fn(string $sku, int $d): bool => $sku === 'TEE-WHT-L' && $d <= 5;
        $RACK_TARGET = 24; $RACK_LOW = 10;

        $tracks = [];
        $mkTracking = function (string $source) use (&$tracks, $manualSrc): ?string {
            if ($source === $manualSrc) return null;
            do {
                $n = $source === 'TikTok' ? 'TTS' . mt_rand(100000, 999999) . mt_rand(100000, 999999)
                                          : 'SPX' . mt_rand(100000, 999999) . mt_rand(100000, 999999);
            } while (isset($tracks[$n]));
            $tracks[$n] = true;
            return $n;
        };
        $manualNotes = current_lang() === 'th'
            ? ['หน้าร้าน', 'ทักไอจี', 'สั่งทางโทรศัพท์', 'ออกบูธ']
            : ['Walk-in', 'Instagram DM', 'Phone order', 'Pop-up market'];

        $returnFrom = null; $cancelledOrder = null;

        // Each day is a queue of timed events run in time order; an event may queue
        // a later one (a parcel that gets cancelled 18 minutes after it was packed).
        $queue = []; $seq = 0;
        $schedule = function (int $t, callable $fn) use (&$queue, &$seq): void { $queue[] = [$t, $seq++, $fn]; };

        for ($d = $DAYS; $d >= 0; $d--) {
            $isToday = $d === 0;
            $dow = (int)date('N', $at($d, 0));     // 1 = Mon … 7 = Sun
            $parcels = $isToday ? 7 : ($dow === 7 ? mt_rand(5, 8) : ($dow === 6 ? mt_rand(11, 15) : mt_rand(8, 13)));
            if (!$isToday && $d < 8) $parcels += 2; // business picking up

            // Working window for the day: 09:00–18:30, or "so far" for today.
            if ($isToday) {
                $winEnd   = $now - 120;
                $winStart = max($today + 60, min($today + 9 * 3600, $now - 6 * 3600));
            } else {
                $winStart = $at($d, 9 * 60);
                $winEnd   = $at($d, 18 * 60 + 30);
            }
            $hasWindow = $winEnd - $winStart > 600;

            if (!$isToday) {
                // Morning: top up low racks before packing starts.
                $schedule($winStart - 15 * 60, function (int $t) use (&$S, $noRefill, $refill, $d, $RACK_LOW, $RACK_TARGET, $staffU) {
                    foreach ($S as $sku => $s) {
                        if ($noRefill($sku, $d) || !$s['extras']) continue;
                        if ($s['locs'][$s['rack']]['qty'] < $RACK_LOW) $refill($sku, $RACK_TARGET, $staffU, $t);
                    }
                });
                foreach ($deliveries as [$dd, $sku, $label, $q]) {
                    if ($dd !== $d) continue;
                    $schedule($at($d, 11 * 60 + 5), fn(int $t) =>
                        $log($sku, $adminU, 'restock', $q, $label, 'New stock arrived', 'Supplier delivery', $t));
                }
                if ($d === 9) $schedule($at($d, 17 * 60 + 50), fn(int $t) =>
                    $log('TEE-BLK-M', $adminU, 'adjust', -1, 'Rack-A2', 'Miscount', 'Cycle count', $t));
                if ($d === 3) $schedule($at($d, 10 * 60 + 20), fn(int $t) =>
                    $log('MUG-WHT-11', $staffU, 'adjust', -1, 'Rack-B1', 'Damaged', 'Chipped handle', $t));
                if ($d === 4) $schedule($at($d, 14 * 60 + 10), function (int $t) use (&$returnFrom, &$orders, &$S, $log, $adminU, $pdo, $fmt) {
                    if ($returnFrom === null) return;
                    $o = $orders[$returnFrom];
                    foreach ($o['lines'] as $sku => $q) {
                        $log($sku, $adminU, 'restock', $q, $S[$sku]['rack'], $o['source'],
                             'Order #' . $returnFrom . ' returned — sealed', $t, $o['tracking'], $returnFrom);
                    }
                    $pdo->prepare("UPDATE orders SET ship_status = 'returned', returned_at = ?, return_condition = 'sealed' WHERE id = ?")
                        ->execute([$fmt($t), $returnFrom]);
                });
            }

            // Parcels, spread over the day. What goes in each box is decided when it
            // is packed, from the stock on the racks at that moment.
            $times = [];
            for ($i = 0; $i < $parcels; $i++) $times[] = 0.02 + 0.96 * $rnd();
            sort($times);
            if ($hasWindow) foreach ($times as $pi => $f) {
                $schedule((int)($winStart + $f * ($winEnd - $winStart)), function (int $t) use (
                    $pi, $d, &$S, &$orders, &$returnFrom, &$cancelledOrder, $rnd, $weight, $noRefill, $refill, $pack, $log,
                    $schedule, $mkTracking, $manualNotes, $manualSrc, $staffU, $adminU, $RACK_TARGET, $pdo, $fmt) {
                    $r = $rnd();
                    $source = $r < 0.55 ? 'TikTok' : ($r < 0.9 ? 'Shopee' : $manualSrc);
                    $nLines = $rnd() < 0.75 ? 1 : 2;
                    $user   = $rnd() < 0.7 ? $staffU : $adminU;
                    $lines  = [];
                    for ($l = 0; $l < $nLines; $l++) {
                        $q = $rnd() < 0.85 ? 1 : 2;
                        // Only SKUs that can be packed right now (or after a quick refill).
                        $pool = [];
                        foreach ($weight as $sku => $w) {
                            if (isset($lines[$sku])) continue;
                            $s = $S[$sku];
                            $avail = $s['locs'][$s['rack']]['qty'];
                            if (!$noRefill($sku, $d)) foreach ($s['extras'] as $x) $avail += $s['locs'][$x]['qty'];
                            if ($avail >= $q) $pool[$sku] = $w;
                        }
                        if (!$pool) break;
                        $pick = $rnd() * array_sum($pool);
                        foreach ($pool as $sku => $w) { if (($pick -= $w) <= 0) break; }
                        $lines[$sku] = $q;
                    }
                    if (!$lines) return;

                    // A rack that can't cover the order gets refilled first, like on the floor.
                    foreach ($lines as $sku => $q) {
                        if ($S[$sku]['locs'][$S[$sku]['rack']]['qty'] < $q) $refill($sku, $RACK_TARGET, $user, $t - 90);
                    }
                    $note = $source === $manualSrc ? $manualNotes[mt_rand(0, count($manualNotes) - 1)] : '';
                    $oid = $pack($user, $source, $mkTracking($source), $lines, $note, $t);

                    // One parcel a customer sends back later, one order cancelled before it left.
                    if ($d === 12 && $returnFrom === null && $source !== $manualSrc) $returnFrom = $oid;
                    if ($d === 7 && $pi === 2 && $cancelledOrder === null) {
                        $cancelledOrder = $oid;
                        $schedule($t + 18 * 60, function (int $tc) use ($oid, $user, &$orders, &$S, $log, $pdo, $fmt) {
                            $o = $orders[$oid];
                            foreach ($o['lines'] as $sku => $q) {
                                $log($sku, $user, 'restock', $q, $S[$sku]['rack'], $o['source'],
                                     'Order #' . $oid . ' cancelled — returned', $tc, $o['tracking'], $oid);
                            }
                            $pdo->prepare('UPDATE order_items SET packed_qty = 0 WHERE order_id = ?')->execute([$oid]);
                            $pdo->prepare("UPDATE orders SET status = 'cancelled', cancelled_at = ? WHERE id = ?")->execute([$fmt($tc), $oid]);
                        });
                    }
                });
            }

            while ($queue) {
                usort($queue, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
                [$t, , $fn] = array_shift($queue);
                $fn($t);
            }
        }

        // --- Final stock: exactly what the movements add up to ---------------------
        $upLoc  = $pdo->prepare('UPDATE item_locations SET qty = ? WHERE id = ?');
        $upItem = $pdo->prepare('UPDATE items SET qty = ? WHERE id = ?');
        foreach ($S as $s) {
            foreach ($s['locs'] as $l) $upLoc->execute([$l['qty'], $l['id']]);
            $upItem->execute([$s['qty'], $s['id']]);
        }

        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $locCount = array_sum(array_map(fn($s) => count($s['locs']), $S));
    $msgs[] = t('demo.log.items', ['items' => count($S), 'locs' => $locCount]);
    $msgs[] = t('demo.log.history', ['days' => $DAYS + 1, 'parcels' => count($orders), 'picks' => $count['pick'],
                'restocks' => $count['restock'], 'moves' => intdiv((int)$count['move'], 2), 'adjust' => $count['adjust']]);
    return $msgs;
}
