<?php
/**
 * database/sql_split.php — shared, dependency-free SQL statement splitter.
 *
 * Used by database/migrate.php (CLI) AND by includes/schema_init.php (web
 * bootstrap), so the exact same parsing rules apply to both paths.
 *
 * It understands:
 *   • single-quoted strings (including '' and backslash escapes)
 *   • double-quoted strings
 *   • backtick identifiers
 *   • -- line comments (only when followed by whitespace, as MySQL requires)
 *   • # line comments
 *   • slash-star block comments
 *   • semicolons used as statement separators
 *
 * It does NOT execute anything. Statements are returned trimmed, in order,
 * without a trailing semicolon and without empty entries.
 */

if (!function_exists('ymdepSplitSql')) {
    /**
     * @return string[]
     */
    function ymdepSplitSql(string $sql): array
    {
        $statements = [];
        $buf        = '';
        $len        = strlen($sql);
        $i          = 0;
        $quote      = null; // ', " or `

        while ($i < $len) {
            $ch = $sql[$i];

            if ($quote !== null) {
                $buf .= $ch;
                if ($ch === '\\' && $i + 1 < $len && ($quote === "'" || $quote === '"')) {
                    $buf .= $sql[$i + 1];
                    $i   += 2;
                    continue;
                }
                if ($ch === $quote) {
                    // '' or "" inside a literal escapes the quote
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $buf .= $sql[$i + 1];
                        $i   += 2;
                        continue;
                    }
                    $quote = null;
                }
                $i++;
                continue;
            }

            // -- comment (MySQL requires whitespace/control char after --)
            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-'
                && ($i + 2 >= $len || preg_match('/\s/', $sql[$i + 2]))) {
                while ($i < $len && $sql[$i] !== "\n") { $i++; }
                continue;
            }

            // # comment
            if ($ch === '#') {
                while ($i < $len && $sql[$i] !== "\n") { $i++; }
                continue;
            }

            // /* block comment */
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i   = $end === false ? $len : $end + 2;
                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $buf  .= $ch;
                $i++;
                continue;
            }

            if ($ch === ';') {
                $stmt = trim($buf);
                if ($stmt !== '') { $statements[] = $stmt; }
                $buf = '';
                $i++;
                continue;
            }

            $buf .= $ch;
            $i++;
        }

        $tail = trim($buf);
        if ($tail !== '') { $statements[] = $tail; }

        return $statements;
    }
}

if (!function_exists('ymdepSqlExec')) {
    /**
     * Execute ONE parsed statement safely.
     *
     * `EXECUTE st` can run either an ALTER or a `SELECT 1` fallback. PDO::exec()
     * on a statement that returns rows leaves an unbuffered result set behind
     * and the NEXT statement then fails with "Cannot execute queries while other
     * unbuffered queries are active". Statements that can return rows therefore
     * go through query() + closeCursor().
     */
    function ymdepSqlExec(PDO $pdo, string $statement): void
    {
        if (preg_match('/^(SELECT|SHOW|EXECUTE|DESCRIBE|DESC|EXPLAIN|CALL)\b/i', ltrim($statement))) {
            $stmt = $pdo->query($statement);
            if ($stmt instanceof PDOStatement) {
                $stmt->closeCursor();
            }
            return;
        }
        $pdo->exec($statement);
    }
}
