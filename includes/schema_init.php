<?php
/**
 * includes/schema_init.php — automatic, idempotent database initialisation.
 * ============================================================================
 * WHY THIS EXISTS
 *   Production had three HTTP 500 / blank-page failures because the database
 *   was missing tables or columns that the PHP code assumed were present:
 *     • Edit Course           → department join returned no row
 *     • Create Session        → live-session columns were absent
 *     • Join Session          → attendance / session schema was absent
 *   The per-feature ensure*() helpers fix their own columns, but nothing
 *   guaranteed that the BASE tables existed at all.
 *
 * SAFETY CONTRACT (non-negotiable)
 *   • Never DROP, TRUNCATE, RENAME or DELETE anything.
 *   • Never run INSERT / UPDATE / DELETE / REPLACE from the SQL files:
 *     seed rows and back-fills are deliberately skipped so production data is
 *     never modified by the bootstrap. (database/migrate.php still runs the
 *     complete files when an administrator chooses to.)
 *   • Only CREATE TABLE IF NOT EXISTS and the INFORMATION_SCHEMA-guarded
 *     SET/PREPARE/EXECUTE blocks are executed.
 *   • One marker in `settings` (`ymdep_schema_version`) makes the normal cost
 *     of a request a single indexed SELECT.
 *   • A MySQL advisory lock prevents two web requests from running the DDL at
 *     the same time. If GET_LOCK is unavailable, the statements are still
 *     individually idempotent.
 *   • On failure the marker becomes "0:<timestamp>" and is retried at most
 *     once an hour, so a host that refuses DDL cannot slow every page load.
 *   • Errors are written to the private PHP error log only. No SQL, credentials
 *     or stack traces are ever printed to a visitor.
 *
 * The status is exposed through ymdepSchemaHealth() so an administrator sees a
 * clear diagnostic banner instead of a blank page.
 */

if (!defined('APP_NAME')) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../database/sql_split.php';

if (!function_exists('ymdepSchemaVersion')) {
    /** Bump only when the bootstrap must re-run its idempotent checks. */
    function ymdepSchemaVersion(): string
    {
        return '2026.12.2';
    }
}

if (!function_exists('ymdepSchemaCoreTables')) {
    /**
     * Tables the application cannot render its core pages without.
     * If any of these is absent, the base schema file is imported (DDL only).
     *
     * @return string[]
     */
    function ymdepSchemaCoreTables(): array
    {
        return [
            'roles', 'departments', 'users', 'settings',
            'sessions', 'session_enrollments', 'attendance', 'courses',
            'course_modules', 'course_lessons', 'course_enrollments',
        ];
    }
}

if (!function_exists('ymdepSchemaTableExists')) {
    function ymdepSchemaTableExists(PDO $pdo, string $table): bool
    {
        // SHOW TABLES LIKE does not accept a bound placeholder on MariaDB
        // ("syntax error near '?'"), so the identifier is quoted instead. The
        // value always comes from an internal hard-coded list.
        try {
            $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table));
            return $stmt instanceof PDOStatement && (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            error_log('ymdepSchemaTableExists: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('ymdepSchemaMissingCoreTables')) {
    /** @return string[] */
    function ymdepSchemaMissingCoreTables(PDO $pdo): array
    {
        $missing = [];
        foreach (ymdepSchemaCoreTables() as $table) {
            if (!ymdepSchemaTableExists($pdo, $table)) {
                $missing[] = $table;
            }
        }
        return $missing;
    }
}

if (!function_exists('ymdepSchemaReadMarker')) {
    /** The stored bootstrap version, or null when it has never completed. */
    function ymdepSchemaReadMarker(PDO $pdo): ?string
    {
        if (!ymdepSchemaTableExists($pdo, 'settings')) {
            return null;
        }
        try {
            $stmt = $pdo->prepare('SELECT `value` FROM `settings` WHERE `key` = ? LIMIT 1');
            $stmt->execute(['ymdep_schema_version']);
            $value = $stmt->fetchColumn();
            return $value === false ? null : (string)$value;
        } catch (Throwable $e) {
            error_log('ymdepSchemaReadMarker: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('ymdepSchemaWriteMarker')) {
    function ymdepSchemaWriteMarker(PDO $pdo, string $value): bool
    {
        try {
            $pdo->prepare(
                'INSERT INTO `settings` (`key`, `value`) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE `value` = ?'
            )->execute(['ymdep_schema_version', $value, $value]);
            return true;
        } catch (Throwable $e) {
            error_log('ymdepSchemaWriteMarker: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('ymdepSchemaAcquireLock')) {
    /**
     * @return bool|null true = acquired, false = another request is running the
     *                   bootstrap, null = advisory locks unsupported (proceed,
     *                   every statement is idempotent on its own).
     */
    function ymdepSchemaAcquireLock(PDO $pdo): ?bool
    {
        try {
            $locked = $pdo->query("SELECT GET_LOCK('ymdep_schema_bootstrap', 5)")->fetchColumn();
            if ($locked === null) {
                return null;
            }
            return (int)$locked === 1;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('ymdepSchemaReleaseLock')) {
    function ymdepSchemaReleaseLock(PDO $pdo): void
    {
        try {
            $pdo->query("SELECT RELEASE_LOCK('ymdep_schema_bootstrap')");
        } catch (Throwable $e) {
            // Nothing useful to do; the lock is released with the connection.
        }
    }
}

if (!function_exists('ymdepSchemaIsDataStatement')) {
    /**
     * Statements the automatic bootstrap must NEVER execute:
     *   • anything that can change stored data (INSERT/UPDATE/DELETE/…)
     *   • standalone ALTER TABLE (the guarded SET/PREPARE blocks are kept)
     *   • CREATE DATABASE / USE — database/ymdep.sql hard-codes a local name
     *     (`ymdep_db`); running USE on InfinityFree would target the wrong
     *     database or fail.
     *   • SET SQL_MODE / SET time_zone — would leak a different session mode
     *     into the application queries that reuse this PDO connection.
     */
    function ymdepSchemaIsDataStatement(string $statement): bool
    {
        $statement = ltrim($statement);
        // Skip UTF-8 BOM if a file starts with one.
        $statement = preg_replace('/^\xEF\xBB\xBF/', '', $statement);

        if (preg_match('/^(INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|DROP|RENAME|GRANT|REVOKE|ALTER)\b/i', $statement)) {
            return true;
        }
        if (preg_match('/^CREATE\s+DATABASE\b/i', $statement)) {
            return true;
        }
        if (preg_match('/^USE\b/i', $statement)) {
            return true;
        }
        if (preg_match('/^SET\s+(SQL_MODE|time_zone)\b/i', $statement)) {
            return true;
        }
        return false;
    }
}

if (!function_exists('ymdepSchemaExec')) {
    /** Execute one statement, discarding any result set safely. */
    function ymdepSchemaExec(PDO $pdo, string $statement): void
    {
        ymdepSqlExec($pdo, $statement);
    }
}

if (!function_exists('ymdepSchemaApplySqlFile')) {
    /**
     * Apply one SQL file, statement by statement, DDL only.
     *
     * @param array<int,string> $errors Receives human-readable (private) errors.
     * @return array{applied:int,skipped:int}
     */
    function ymdepSchemaApplySqlFile(PDO $pdo, string $file, array &$errors): array
    {
        $applied = 0;
        $skipped = 0;
        $sql     = @file_get_contents($file);
        if ($sql === false || trim($sql) === '') {
            $errors[] = basename($file) . ': unreadable or empty';
            return ['applied' => 0, 'skipped' => 0];
        }

        foreach (ymdepSplitSql($sql) as $statement) {
            if (ymdepSchemaIsDataStatement($statement)) {
                $skipped++;
                continue;
            }
            try {
                ymdepSchemaExec($pdo, $statement);
                $applied++;
            } catch (Throwable $e) {
                $errors[] = basename($file) . ': ' . $e->getMessage();
                error_log('ymdep schema ' . basename($file) . ': ' . $e->getMessage());
            }
        }
        return ['applied' => $applied, 'skipped' => $skipped];
    }
}

if (!function_exists('ymdepSchemaMigrationRequirements')) {
    /**
     * Tables that must exist before a migration file is meaningful. When one is
     * absent the migration is skipped instead of producing a stream of errors.
     *
     * @return string[]
     */
    function ymdepSchemaMigrationRequirements(string $basename): array
    {
        if (str_starts_with($basename, '002_')) {
            return ['tests', 'test_questions', 'test_answer_options', 'test_attempts', 'test_responses'];
        }
        if (str_starts_with($basename, '003_')) {
            return ['users'];
        }
        if (str_starts_with($basename, '004_')) {
            return ['blog_posts'];
        }
        return [];
    }
}

if (!function_exists('ymdepSchemaBootstrap')) {
    /**
     * Run the idempotent bootstrap once per PHP request.
     *
     * @return array{ok:bool,action:string,missing:string[],error_count:int}
     */
    function ymdepSchemaBootstrap(bool $force = false): array
    {
        static $result = null;
        if ($result !== null && !$force) {
            return $result;
        }

        $result = ['ok' => false, 'action' => 'none', 'missing' => [], 'error_count' => 0];

        try {
            $pdo = db();

            // ── FAST PATH ────────────────────────────────────────────────────
            // One indexed SELECT. No SHOW TABLES, no DDL on a healthy install.
            $marker = ymdepSchemaReadMarker($pdo);
            if (!$force && $marker === ymdepSchemaVersion()) {
                $result['ok']     = true;
                $result['action'] = 'current';
                return $result;
            }
            if (!$force && $marker !== null && str_starts_with($marker, '0:')) {
                $failedAt = (int)substr($marker, 2);
                if ($failedAt > 0 && (time() - $failedAt) < 3600) {
                    $result['action'] = 'backoff';
                    return $result;
                }
            }

            // ── CONCURRENCY ──────────────────────────────────────────────────
            $lock = ymdepSchemaAcquireLock($pdo);
            if ($lock === false) {
                $result['action'] = 'busy';
                return $result;
            }

            try {
                // A second request may have finished while we waited for the lock.
                $marker = ymdepSchemaReadMarker($pdo);
                if (!$force && $marker === ymdepSchemaVersion()) {
                    $result['ok']     = true;
                    $result['action'] = 'current';
                    return $result;
                }

                $errors = [];

                // ── 1. BASE SCHEMA (DDL ONLY) ────────────────────────────────
                // CREATE TABLE IF NOT EXISTS for every missing table. The
                // seed INSERTs and the approval UPDATE are filtered out by
                // ymdepSchemaApplySqlFile(), so no stored data can change.
                $baseFile = __DIR__ . '/../database/ymdep.sql';
                if (is_file($baseFile)) {
                    ymdepSchemaApplySqlFile($pdo, $baseFile, $errors);
                } else {
                    $errors[] = 'database/ymdep.sql is missing';
                }

                $missing = ymdepSchemaMissingCoreTables($pdo);
                if ($missing) {
                    // Do not run module migrations against an incomplete base.
                    $errors[] = 'core tables still missing: ' . implode(',', $missing);
                    $result['missing'] = $missing;
                    $result['action']  = 'core_missing';
                    ymdepSchemaWriteMarker($pdo, '0:' . time());
                    $result['error_count'] = count($errors);
                    return $result;
                }

                // ── 2. FEATURE MIGRATIONS (DDL ONLY) ─────────────────────────
                // 001 is intentionally excluded: it updates user verification
                // flags. That is data, and this bootstrap never changes data.
                $files = glob(__DIR__ . '/../database/migrations/*.sql') ?: [];
                sort($files, SORT_STRING);
                foreach ($files as $file) {
                    $name = basename($file);
                    if (str_starts_with($name, '001_')) {
                        continue;
                    }
                    $required = ymdepSchemaMigrationRequirements($name);
                    $missingRequired = false;
                    foreach ($required as $table) {
                        if (!ymdepSchemaTableExists($pdo, $table)) {
                            $missingRequired = true;
                            break;
                        }
                    }
                    if ($missingRequired) {
                        continue;
                    }
                    ymdepSchemaApplySqlFile($pdo, $file, $errors);
                }

                // ── 3. VERIFY + RECORD ───────────────────────────────────────
                $missing = ymdepSchemaMissingCoreTables($pdo);
                $result['missing'] = $missing;

                if (!$missing && !$errors) {
                    if (ymdepSchemaWriteMarker($pdo, ymdepSchemaVersion())) {
                        $result['ok']     = true;
                        $result['action'] = 'initialized';
                    } else {
                        $result['action'] = 'marker_failed';
                        $result['error_count'] = 1;
                    }
                    return $result;
                }

                // Keep the detailed reasons private; expose only a count.
                foreach ($errors as $error) {
                    error_log('ymdep schema bootstrap: ' . $error);
                }
                ymdepSchemaWriteMarker($pdo, '0:' . time());
                $result['action']      = $missing ? 'core_missing' : 'ddl_failed';
                $result['error_count'] = count($errors);
                return $result;
            } finally {
                if ($lock === true) {
                    ymdepSchemaReleaseLock($pdo);
                }
            }
        } catch (Throwable $e) {
            // DB down or lock query failed. Never print details.
            error_log('ymdepSchemaBootstrap: ' . $e->getMessage());
            $result['action'] = 'unavailable';
            return $result;
        }
    }
}

if (!function_exists('ymdepSchemaHealth')) {
    /**
     * Compact status for the administrator diagnostic banner.
     *
     * @return array{ok:bool,action:string,missing:string[],upgrade_required:bool}
     */
    function ymdepSchemaHealth(): array
    {
        $r = ymdepSchemaBootstrap();
        return [
            'ok'               => (bool)$r['ok'],
            'action'           => (string)$r['action'],
            'missing'          => $r['missing'],
            'upgrade_required' => !$r['ok'],
        ];
    }
}

if (!function_exists('ymdepSchemaStatusLabel')) {
    /** Safe, non-technical message for an administrator. */
    function ymdepSchemaStatusLabel(array $health): string
    {
        if (!empty($health['ok'])) {
            return 'Database schema is up to date.';
        }
        if (($health['action'] ?? '') === 'busy') {
            return 'Database setup is already running in another request. Refresh this page in a moment.';
        }
        return 'The database could not finish its automatic setup. '
             . 'An administrator should run database/migrate.php from the command line, '
             . 'or import database/ymdep.sql and the files in database/migrations/ through phpMyAdmin. '
             . 'No existing data is deleted by that procedure.';
    }
}
