<?php
/**
 * Single source of truth for the database schema.
 *
 * Both install.php (fresh setup) and migrate.php (upgrading an existing database)
 * call run_migrations(). Each step is idempotent and recorded in `schema_migrations`,
 * so running it twice is safe and a half-applied upgrade can simply be re-run.
 *
 * To change the schema: add a new numbered step at the END of schema_steps().
 * Never edit or renumber a step that may already have been applied somewhere —
 * people upgrade by copying the new files over and opening migrate.php.
 *
 * Only takes a PDO, so the installer can run it before config.php exists.
 */

require_once __DIR__ . '/i18n.php';   // t() for the log lines

function col_exists(PDO $pdo, string $table, string $col): bool {
    $s = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
    );
    $s->execute([$table, $col]);
    return (bool) $s->fetchColumn();
}

function index_exists(PDO $pdo, string $table, string $index): bool {
    $s = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
    );
    $s->execute([$table, $index]);
    return (bool) $s->fetchColumn();
}

/**
 * The ordered list of schema steps. Key = version number, value = [label, fn].
 * Step 1 is the complete schema. Later steps patch databases created before them.
 */
function schema_steps(): array {
    return [
        1 => ['Create the PackDee schema', function (PDO $pdo) {
            // People who sign in with a username + 4–8 digit PIN.
            $pdo->exec("CREATE TABLE IF NOT EXISTS users (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                name       VARCHAR(80)  NOT NULL,
                username   VARCHAR(40)  NOT NULL UNIQUE,
                pin_hash   VARCHAR(255) NOT NULL,
                role       ENUM('admin','picker') NOT NULL DEFAULT 'picker',
                active     TINYINT(1)   NOT NULL DEFAULT 1,
                created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // One row per SKU. The rack QR *is* the SKU. qty is always the total
            // across item_locations; location mirrors the primary location's label.
            $pdo->exec("CREATE TABLE IF NOT EXISTS items (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                sku        VARCHAR(60)  NOT NULL UNIQUE,
                name       VARCHAR(160) NOT NULL,
                category   VARCHAR(80)  NULL,
                unit       VARCHAR(20)  NOT NULL DEFAULT 'pcs',
                location   VARCHAR(60)  NULL,
                qty        INT          NOT NULL DEFAULT 0,
                min_qty    INT          NOT NULL DEFAULT 0,
                presets    VARCHAR(120) NOT NULL DEFAULT '1,5,10,25',
                image_path VARCHAR(255) NULL,
                color      VARCHAR(7)   NULL,
                active     TINYINT(1)   NOT NULL DEFAULT 1,
                created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // Where a SKU's stock sits. Exactly one is_primary row per item: it answers
            // to the bare-SKU QR; other locations answer to "SKU@<id>".
            $pdo->exec("CREATE TABLE IF NOT EXISTS item_locations (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                item_id    INT NOT NULL,
                label      VARCHAR(60) NOT NULL,
                qty        INT NOT NULL DEFAULT 0,
                is_primary TINYINT(1) NOT NULL DEFAULT 0,
                active     TINYINT(1) NOT NULL DEFAULT 1,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (item_id),
                FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // Order channels shown at Pack (TikTok, Shopee, Manual, …).
            $pdo->exec("CREATE TABLE IF NOT EXISTS pick_sources (
                id               INT AUTO_INCREMENT PRIMARY KEY,
                label            VARCHAR(60)  NOT NULL,
                color            VARCHAR(7)   NOT NULL DEFAULT '#4b5563',
                icon_path        VARCHAR(255) NULL,
                prompt_note      TINYINT(1)   NOT NULL DEFAULT 0,
                require_tracking TINYINT(1)   NOT NULL DEFAULT 0,
                is_default       TINYINT(1)   NOT NULL DEFAULT 0,
                sort_order       INT          NOT NULL DEFAULT 0,
                active           TINYINT(1)   NOT NULL DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // One parcel. Stock is deducted when it is packed, never when it is entered.
            // status is the packing lifecycle; ship_status is only ever 'returned' (or NULL).
            $pdo->exec("CREATE TABLE IF NOT EXISTS orders (
                id               INT AUTO_INCREMENT PRIMARY KEY,
                source           VARCHAR(60) NOT NULL,
                tracking         VARCHAR(80) NULL,
                bin              INT NULL,
                status           ENUM('open','packing','packed','cancelled') NOT NULL DEFAULT 'open',
                ship_status      VARCHAR(20) NULL,
                note             VARCHAR(160) NULL,
                user_id          INT NULL,
                user_name        VARCHAR(80) NULL,
                slip_image       VARCHAR(255) NULL,
                created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                packed_at        TIMESTAMP NULL,
                cancelled_at     TIMESTAMP NULL,
                returned_at      DATETIME NULL,
                return_condition VARCHAR(12) NULL,
                INDEX (tracking), INDEX (status), INDEX (ship_status), INDEX (created_at),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // packed_qty lives in the DB (not the browser) so a reload mid-pack loses nothing.
            $pdo->exec("CREATE TABLE IF NOT EXISTS order_items (
                id          INT AUTO_INCREMENT PRIMARY KEY,
                order_id    INT NOT NULL,
                item_id     INT NOT NULL,
                qty         INT NOT NULL,
                packed_qty  INT NOT NULL DEFAULT 0,
                location_id INT NULL,
                UNIQUE KEY uniq_order_item (order_id, item_id),
                INDEX (item_id),
                FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
                FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
                FOREIGN KEY (location_id) REFERENCES item_locations(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // The full audit log: every stock change, who, what, when, where.
            // user_name / location_label are snapshots that survive deletion.
            // qty_after is the item TOTAL after the row. A move is two rows sharing
            // transfer_id (the id of the outgoing half); the item total never changes.
            $pdo->exec("CREATE TABLE IF NOT EXISTS movements (
                id             INT AUTO_INCREMENT PRIMARY KEY,
                item_id        INT NOT NULL,
                user_id        INT NULL,
                user_name      VARCHAR(80) NULL,
                type           ENUM('pick','restock','adjust','move') NOT NULL DEFAULT 'pick',
                delta          INT NOT NULL,
                qty_after      INT NOT NULL,
                source         VARCHAR(60) NULL,
                location_id    INT NULL,
                location_label VARCHAR(60) NULL,
                note           VARCHAR(160) NULL,
                tracking       VARCHAR(80) NULL,
                slip_image     VARCHAR(255) NULL,
                order_id       INT NULL,
                transfer_id    INT NULL,
                created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                edited_by      INT NULL,
                edited_at      TIMESTAMP NULL,
                INDEX (item_id), INDEX (user_id), INDEX (created_at), INDEX (tracking),
                INDEX (order_id), INDEX idx_transfer (transfer_id),
                FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
                CONSTRAINT fk_mv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_mv_location FOREIGN KEY (location_id) REFERENCES item_locations(id) ON DELETE SET NULL,
                CONSTRAINT fk_mv_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // Per-IP login throttle (8 fails / 15 min).
            $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                ip           VARCHAR(45)  NOT NULL,
                username     VARCHAR(40)  NULL,
                attempted_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (ip, attempted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // Shop-wide preferences (packing bay, returns location, pinned locations…).
            $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
                k          VARCHAR(60) PRIMARY KEY,
                v          TEXT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // Per-person view choices (list sorts, compact rows).
            $pdo->exec("CREATE TABLE IF NOT EXISTS user_prefs (
                user_id    INT NOT NULL,
                k          VARCHAR(60) NOT NULL,
                v          TEXT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, k),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // Shelf grouping: child location label -> parent shelf name (e.g.
            // Shelf-A-Top -> Shelf-A). Deliberately not a FK: item_locations.label
            // isn't unique (one row per item per label).
            $pdo->exec("CREATE TABLE IF NOT EXISTS location_parents (
                label      VARCHAR(60) NOT NULL PRIMARY KEY,
                parent     VARCHAR(60) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                INDEX (parent)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }],

        // Add new steps here: 2 => ['What it does', function (PDO $pdo) { ... }],
        // Guard each change (col_exists / index_exists / IF NOT EXISTS) so it can re-run.
    ];
}

/**
 * Apply every step that hasn't been recorded yet. Idempotent and re-runnable.
 * Returns a list of human-readable log lines describing what it did.
 */
function run_migrations(PDO $pdo): array {
    $log = [];
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version    INT PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $done = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $done = array_map('intval', $done);
    $stamp = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');

    foreach (schema_steps() as $version => [$label, $fn]) {
        if (in_array($version, $done, true)) continue;
        $fn($pdo);
        $stamp->execute([$version]);
        $log[] = t('migrate.applied', ['v' => $version, 'label' => $label]);
    }
    if (!$log) $log[] = t('migrate.uptodate_schema');
    return $log;
}
