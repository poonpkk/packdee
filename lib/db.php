<?php
/** PDO connection — shared by every page. */

// Bump this when you ship changes; shown in the sidebar + changelog page.
const APP_VERSION = '1.1.0';

// Default time zone until config.php says otherwise ('timezone' key).
date_default_timezone_set('Asia/Bangkok');

/**
 * Settings from config.php. Loaded lazily (never at include time) so install.php can
 * include this file before config.php exists. Not installed yet → the browser is sent
 * to install.php instead of hitting a fatal error.
 */
function config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/../config.php';
        $loaded = is_file($file) ? require $file : null;
        if (!is_array($loaded) || empty($loaded['installed'])) {
            if (defined('PACKDEE_INSTALLER')) return [];
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "Not installed yet. Open install.php in a browser first.\n");
                exit(1);
            }
            $root = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
            $root = preg_replace('#/(admin|api|tools)$#', '', $root);
            header('Location: ' . $root . '/install.php', true, 302);
            exit;
        }
        $cfg = $loaded + ['app_name' => 'PackDee', 'db_charset' => 'utf8mb4'];
        if (trim((string)$cfg['app_name']) === '') $cfg['app_name'] = 'PackDee';
        if (!empty($cfg['timezone']) && in_array($cfg['timezone'], timezone_identifiers_list(), true)) {
            date_default_timezone_set($cfg['timezone']);
        }
    }
    return $cfg;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $c = config();
        $port = !empty($c['db_port']) ? ';port=' . (int)$c['db_port'] : '';
        $dsn = "mysql:host={$c['db_host']}{$port};dbname={$c['db_name']};charset={$c['db_charset']}";
        // MySQL session uses the same UTC offset as PHP, so NOW() and date() agree.
        $offset = (new DateTime())->format('P');
        try {
            $pdo = new PDO($dsn, $c['db_user'], $c['db_pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '$offset'",
            ]);
        } catch (PDOException $e) {
            // Log the real reason for the operator; never expose DB/host details to visitors.
            error_log('PackDee DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            // The language setting lives in this database, so say it in both languages.
            // PACKDEE_DB_DOWN makes current_lang() skip get_setting() (no recursion into db()).
            if (!defined('PACKDEE_DB_DOWN')) define('PACKDEE_DB_DOWN', true);
            require_once __DIR__ . '/i18n.php';
            header('Content-Type: text/plain; charset=utf-8');
            exit(t('db.down') . "
" . (i18n_dict('en')['db.down'] ?? ''));
        }
    }
    return $pdo;
}
