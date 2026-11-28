<?php
/**
 * Load the demo shop into an installed but EMPTY PackDee, from the command line.
 *
 *   php tools/seed-demo.php
 *
 * (XAMPP on Windows: C:\xampp\php\php.exe tools\seed-demo.php)
 *
 * Use it if you unticked "Load demo data" in install.php and want it after all.
 * It refuses to touch a database that already has items. The demo is written as
 * the first admin; if there is no user yet it creates admin / PIN 1234.
 * Demo packer: staff / PIN 1111.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

if (!is_file(__DIR__ . '/../config.php')) {
    fwrite(STDERR, "No config.php yet. Open install.php in your browser first.\n");
    exit(1);
}

require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/auth.php';   // get_setting(): the demo follows the shop's language
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/demo.php';

$pdo = db();
foreach (run_migrations($pdo) as $m) echo $m, "\n";

if ((int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn() > 0) {
    fwrite(STDERR, "This database already has items, so nothing was changed.\n"
                 . "To start from scratch: delete config.php, drop the database, and run install.php again.\n");
    exit(1);
}

$pdo->beginTransaction();
try {
    $admin = $pdo->query("SELECT id, name FROM users WHERE role = 'admin' AND active = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$admin) {
        $admin = ['id' => create_app_user($pdo, 'Admin', 'admin', '1234', 'admin'), 'name' => 'Admin'];
        echo "Created admin: admin / PIN 1234 (change it in Users).\n";
    }
    $lines = seed_demo_data($pdo, $admin);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'Demo not added: ' . $e->getMessage() . "\n");
    exit(1);
}

foreach ($lines as $m) echo $m, "\n";
echo "Done. Sign in with your admin account, or as staff / PIN 1111.\n";
