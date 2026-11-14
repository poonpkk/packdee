<?php
/**
 * PackDee settings — TEMPLATE.
 *
 * You normally don't need this file: open install.php in your browser and the
 * setup wizard writes config.php for you.
 *
 * To configure by hand instead: copy this file to "config.php" in the same folder,
 * fill in your database details, then open install.php to build the tables
 * (it uses these details as its defaults). config.php is git-ignored, so your
 * password never ends up in a commit.
 */

return [
    // --- MySQL / MariaDB ---
    // XAMPP (Windows or Mac): localhost, port 3306, user root, empty password.
    // MAMP (Mac): localhost, port 8889, user root, password root.
    'db_host'    => 'localhost',
    'db_port'    => 3306,
    'db_name'    => 'packdee',
    'db_user'    => 'root',
    'db_pass'    => '',
    'db_charset' => 'utf8mb4',

    // Shown in the header and the browser tab.
    'app_name'   => 'PackDee',

    // Your local time zone (https://www.php.net/manual/en/timezones.php),
    // e.g. 'Asia/Bangkok', 'Asia/Singapore', 'Europe/London'.
    'timezone'   => 'Asia/Bangkok',

    // install.php sets this to true when setup is done, and then refuses to run again.
    'installed'  => false,
];
