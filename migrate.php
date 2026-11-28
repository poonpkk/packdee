<?php
/**
 * Upgrade the database after installing a newer version of PackDee.
 *
 *   1. Copy the new files over your install (keep your config.php and uploads/).
 *   2. Sign in as an admin.
 *   3. Open http://localhost/packdee/migrate.php once.
 *
 * All schema changes live in lib/migrations.php. This only applies the ones your
 * database doesn't have yet, so it is safe to open more than once. Admins only.
 */
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/migrations.php';
require_admin();
header('Content-Type: text/plain; charset=utf-8');

try {
    $log = run_migrations(db());
    $log[] = '';
    $log[] = t('migrate.uptodate');
} catch (Throwable $e) {
    http_response_code(500);
    $log = [t('migrate.error', ['msg' => $e->getMessage()])];
}

echo implode("\n", $log), "\n";
