<?php
/**
 * database/migrate.php — YMDEP idempotent migration runner (CLI only).
 *
 * Applies every .sql file in database/migrations/ that has not been applied
 * yet, in filename order, and records it in the `schema_migrations` table so
 * each file runs exactly once. Every migration file MUST be idempotent
 * (safe to re-run) as a second safety net.
 *
 * Usage:
 *   php database/migrate.php
 *
 * On InfinityFree (no CLI) use phpMyAdmin → Import for the same files.
 * This script refuses to run from a browser on purpose.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/sql_split.php';   // shared with includes/schema_init.php

try {
    $pdo = db();
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `migration` VARCHAR(191) NOT NULL PRIMARY KEY,
            `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $files = glob(__DIR__ . '/migrations/*.sql') ?: [];
    sort($files, SORT_STRING);

    if (!$files) {
        echo "No migration files found in database/migrations/.\n";
        exit(0);
    }

    $applied = 0;
    $skipped = 0;
    foreach ($files as $file) {
        $name = basename($file);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE migration = ?');
        $stmt->execute([$name]);
        if ((int)$stmt->fetchColumn() > 0) {
            $skipped++;
            continue;
        }
        echo "Applying {$name} ... ";
        $sql = file_get_contents($file);
        if ($sql === false) {
            echo "FAILED (unreadable)\n";
            exit(1);
        }
        try {
            foreach (ymdepSplitSql($sql) as $statement) {
                ymdepSqlExec($pdo, $statement);
            }
            $pdo->prepare('INSERT INTO schema_migrations (migration) VALUES (?)')->execute([$name]);
            echo "OK\n";
            $applied++;
        } catch (PDOException $e) {
            echo "\nFAILED: " . $e->getMessage() . "\n";
            echo "Nothing was recorded for this file — fix and re-run.\n";
            exit(1);
        }
    }
    echo "Done. Applied: {$applied}, already applied: {$skipped}.\n";
    exit(0);
} catch (Throwable $e) {
    echo "Migration runner error: " . $e->getMessage() . "\n";
    exit(1);
}
