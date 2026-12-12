<?php
/**
 * includes/ai/indexer.php — YEI public knowledge index (RAG-lite)
 * ==============================================================
 * Indexes:
 *   • Public website pages (rendered over HTTPS, with a safe local fallback)
 *   • Published database content (articles, resources, opportunities,
 *     sessions, courses, departments, leadership, admin knowledge)
 *   • Public DOCX / PDF / TXT documents found in the website repository
 *
 * Each source is cleaned, chunked, hashed and stored in small MySQL tables
 * (ai_index_sources / ai_index_chunks / ai_index_runs). Unchanged documents
 * are not re-extracted. Corrupt or unsupported files are recorded as failed
 * without breaking the rest of the index.
 *
 * Only PUBLIC content is ever indexed. Private drafts, pending approvals,
 * protected course material, participant records and user data are excluded
 * by the source queries below.
 */

if (!defined('APP_FULL_NAME')) {
    require_once __DIR__ . '/../../includes/helpers.php';
}
require_once __DIR__ . '/knowledge.php';

/* ─────────────────────────────────────────────────────────────
 * Schema
 * ───────────────────────────────────────────────────────────── */
function yeiAiEnsureIndexSchema(): bool {
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $pdo = db();

        $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_index_sources` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `source_key` CHAR(64) NOT NULL,
            `source_type` VARCHAR(30) NOT NULL DEFAULT 'page',
            `title` VARCHAR(255) NOT NULL DEFAULT '',
            `url` VARCHAR(1000) NOT NULL DEFAULT '',
            `file_path` VARCHAR(1000) NOT NULL DEFAULT '',
            `content_type` VARCHAR(80) NOT NULL DEFAULT 'text/plain',
            `content_hash` CHAR(64) NOT NULL DEFAULT '',
            `content_version` VARCHAR(64) NOT NULL DEFAULT '',
            `content_length` INT UNSIGNED NOT NULL DEFAULT 0,
            `chunk_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `is_public` TINYINT(1) NOT NULL DEFAULT 1,
            `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
            `error_message` VARCHAR(500) NOT NULL DEFAULT '',
            `last_indexed_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_ai_index_source_key` (`source_key`),
            KEY `idx_ai_index_type_status` (`source_type`, `status`),
            KEY `idx_ai_index_last` (`last_indexed_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_index_chunks` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `source_id` INT UNSIGNED NOT NULL,
            `chunk_index` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `content` MEDIUMTEXT NOT NULL,
            `char_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `content_hash` CHAR(64) NOT NULL DEFAULT '',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_ai_chunk_source` (`source_id`, `chunk_index`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_index_runs` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `run_type` VARCHAR(60) NOT NULL DEFAULT 'all',
            `status` VARCHAR(30) NOT NULL DEFAULT 'running',
            `sources_total` INT UNSIGNED NOT NULL DEFAULT 0,
            `indexed_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `skipped_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `message` VARCHAR(500) NOT NULL DEFAULT '',
            `created_by` INT UNSIGNED NULL DEFAULT NULL,
            `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `finished_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_ai_run_started` (`started_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Older installs created this column as VARCHAR(20), which cannot
        // hold the "completed_with_errors" status. Widen it safely.
        try {
            $statusLen = $pdo->query("SELECT `CHARACTER_MAXIMUM_LENGTH` FROM information_schema.`COLUMNS`
                WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'ai_index_runs' AND `COLUMN_NAME` = 'status'")->fetchColumn();
            if ($statusLen !== false && $statusLen !== null && (int)$statusLen < 30) {
                $pdo->exec("ALTER TABLE `ai_index_runs` MODIFY `status` VARCHAR(30) NOT NULL DEFAULT 'running'");
            }
        } catch (Throwable $e) {
            error_log('YEI AI index run status migration: ' . $e->getMessage());
        }

        $ready = true;
        return true;
    } catch (Throwable $e) {
        error_log('YEI AI index schema error: ' . $e->getMessage());
        $ready = false;
        return false;
    }
}

function yeiAiIndexHasColumn(string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $cache[$key] = false;
    try {
        foreach (db()->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            if (strcasecmp((string)($col['Field'] ?? ''), $column) === 0) {
                $cache[$key] = true;
                break;
            }
        }
    } catch (Throwable $e) {
        // Table or column unavailable on this installation.
    }
    return $cache[$key];
}

/* ─────────────────────────────────────────────────────────────
 * Text cleaning and chunking
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexNormalizeText(string $text): string {
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
    $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
    $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
    return trim($text);
}

function yeiAiIndexHtmlToText(string $html, bool $stripChrome = true): string {
    if (trim($html) === '') {
        return '';
    }

    if (class_exists('DOMDocument')) {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML(
            '<?xml encoding="utf-8" ?><html><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded) {
            if ($stripChrome) {
                $remove = ['script', 'style', 'noscript', 'svg', 'header', 'footer', 'nav', 'iframe', 'form', 'button', 'input', 'select', 'textarea'];
                foreach ($remove as $tag) {
                    $nodes = $dom->getElementsByTagName($tag);
                    for ($i = $nodes->length - 1; $i >= 0; $i--) {
                        $node = $nodes->item($i);
                        if ($node && $node->parentNode) {
                            $node->parentNode->removeChild($node);
                        }
                    }
                }
            }
            $body = $dom->getElementsByTagName('body')->item(0);
            $text = $body ? $body->textContent : $dom->textContent;
            return yeiAiIndexNormalizeText(html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }

    $plain = strip_tags($html);
    return yeiAiIndexNormalizeText(html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/**
 * Split text into overlapping chunks that never exceed the configured size.
 *
 * @return string[]
 */
function yeiAiIndexChunkText(string $text): array {
    $text = yeiAiIndexNormalizeText($text);
    if ($text === '') {
        return [];
    }

    $max = defined('AI_INDEX_CHUNK_CHARS') ? (int)AI_INDEX_CHUNK_CHARS : 1200;
    $max = max(400, min(4000, $max));
    $overlap = defined('AI_INDEX_CHUNK_OVERLAP') ? (int)AI_INDEX_CHUNK_OVERLAP : 150;
    $overlap = max(0, min((int)floor($max / 3), $overlap));

    $units = [];
    foreach (preg_split('/\n{2,}/u', $text) ?: [$text] as $paragraph) {
        $paragraph = trim($paragraph);
        if ($paragraph === '') {
            continue;
        }
        if (mb_strlen($paragraph) <= $max) {
            $units[] = $paragraph;
            continue;
        }
        $sentences = preg_split('/(?<=[.!?])\s+/u', $paragraph) ?: [$paragraph];
        $buffer = '';
        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '') {
                continue;
            }
            if (mb_strlen($sentence) > $max) {
                if ($buffer !== '') {
                    $units[] = $buffer;
                    $buffer = '';
                }
                $len = mb_strlen($sentence);
                for ($pos = 0; $pos < $len; $pos += $max) {
                    $units[] = mb_substr($sentence, $pos, $max);
                }
                continue;
            }
            $candidate = $buffer === '' ? $sentence : $buffer . ' ' . $sentence;
            if (mb_strlen($candidate) > $max) {
                if ($buffer !== '') {
                    $units[] = $buffer;
                }
                $buffer = $sentence;
            } else {
                $buffer = $candidate;
            }
        }
        if ($buffer !== '') {
            $units[] = $buffer;
        }
    }

    $chunks = [];
    $current = '';
    foreach ($units as $unit) {
        $candidate = $current === '' ? $unit : $current . "\n\n" . $unit;
        if ($current !== '' && mb_strlen($candidate) > $max) {
            $chunks[] = trim($current);
            $tail = $overlap > 0 ? mb_substr($current, -$overlap) : '';
            $current = trim($tail . "\n\n" . $unit);
            if (mb_strlen($current) > $max) {
                $current = mb_substr($current, 0, $max);
            }
        } else {
            $current = $candidate;
        }
    }
    if (trim($current) !== '') {
        $chunks[] = trim($current);
    }

    $out = [];
    $seen = [];
    foreach ($chunks as $chunk) {
        $chunk = trim($chunk);
        if (mb_strlen($chunk) < 20 || isset($seen[$chunk])) {
            continue;
        }
        $seen[$chunk] = true;
        $out[] = $chunk;
        if (count($out) >= 500) {
            break;
        }
    }
    return $out;
}

/* ─────────────────────────────────────────────────────────────
 * DOCX extraction (ZipArchive when available, pure-PHP ZIP fallback)
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexZipEntry(string $path, string $entryName): ?string {
    $data = @file_get_contents($path, false, null, 0, defined('AI_INDEX_MAX_FILE_BYTES') ? (int)AI_INDEX_MAX_FILE_BYTES : 26214400);
    if (!is_string($data) || $data === '') {
        return null;
    }

    $eocdPos = strrpos($data, "\x50\x4b\x05\x06");
    if ($eocdPos === false || strlen($data) < $eocdPos + 22) {
        return null;
    }
    $eocd = unpack('vdisk/vcdDisk/vdiskEntries/vtotalEntries/VcdSize/VcdOffset/vcommentLen', substr($data, $eocdPos + 4, 18));
    if (!is_array($eocd)) {
        return null;
    }
    $offset = (int)$eocd['cdOffset'];
    $total  = (int)$eocd['totalEntries'];
    if ($offset <= 0 || $total <= 0 || $total > 10000) {
        return null;
    }

    for ($i = 0; $i < $total; $i++) {
        if ($offset + 46 > strlen($data) || substr($data, $offset, 4) !== "\x50\x4b\x01\x02") {
            break;
        }
        $h = unpack(
            'vverMade/vverNeed/vflags/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vinternal/Vexternal/VlocalOffset',
            substr($data, $offset + 4, 42)
        );
        if (!is_array($h)) {
            break;
        }
        $nameLen    = (int)$h['nameLen'];
        $extraLen   = (int)$h['extraLen'];
        $commentLen = (int)$h['commentLen'];
        $name       = substr($data, $offset + 46, $nameLen);

        if ($name === $entryName) {
            $localOffset = (int)$h['localOffset'];
            if ($localOffset <= 0 || $localOffset + 30 > strlen($data) || substr($data, $localOffset, 4) !== "\x50\x4b\x03\x04") {
                return null;
            }
            $lh = unpack(
                'vverNeed/vflags/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen',
                substr($data, $localOffset + 4, 26)
            );
            if (!is_array($lh)) {
                return null;
            }
            $dataStart = $localOffset + 30 + (int)$lh['nameLen'] + (int)$lh['extraLen'];
            $compSize  = (int)$h['compSize'];
            if ($compSize <= 0) {
                $compSize = (int)$lh['compSize'];
            }
            if ($compSize <= 0 || $dataStart + $compSize > strlen($data)) {
                return null;
            }
            $compressed = substr($data, $dataStart, $compSize);
            $method     = (int)$h['method'];

            if ($method === 0) {
                return $compressed;
            }
            if ($method === 8) {
                $inflated = @gzinflate($compressed);
                return is_string($inflated) ? $inflated : null;
            }
            return null;
        }

        $offset += 46 + $nameLen + $extraLen + $commentLen;
    }

    return null;
}

function yeiAiIndexDocxText(string $path): array {
    $xml = null;

    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($path) === true) {
            $xml = $zip->getFromName('word/document.xml');
            if ($xml === false) {
                $xml = null;
            }
            $zip->close();
        }
    }

    if ($xml === null) {
        $xml = yeiAiIndexZipEntry($path, 'word/document.xml');
    }

    if (!is_string($xml) || trim($xml) === '') {
        return ['ok' => false, 'text' => '', 'error' => 'This DOCX file has no readable word/document.xml content.'];
    }
    if (strlen($xml) > 30 * 1024 * 1024) {
        return ['ok' => false, 'text' => '', 'error' => 'The DOCX document is too large to index safely.'];
    }

    $xml = preg_replace('/<w:tab[^>]*\/>/i', "\t", $xml) ?? $xml;
    $xml = preg_replace('/<w:br[^>]*\/>/i', "\n", $xml) ?? $xml;
    $xml = preg_replace('/<\/w:p>/i', "\n\n", $xml) ?? $xml;
    $xml = preg_replace('/<\/w:tc>/i', "\t", $xml) ?? $xml;
    $xml = preg_replace('/<\/w:tr>/i', "\n", $xml) ?? $xml;

    $text = strip_tags($xml);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $text = yeiAiIndexNormalizeText($text);

    if (mb_strlen($text) < 20) {
        return ['ok' => false, 'text' => '', 'error' => 'The DOCX document contains no extractable text.'];
    }
    return ['ok' => true, 'text' => $text, 'error' => ''];
}

/* ─────────────────────────────────────────────────────────────
 * PDF extraction (text-based PDFs only; scanned PDFs fail gracefully)
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexPdfTextFromStream(string $stream): string {
    $text = '';
    if (preg_match_all('/\((?:\\\\.|[^\\\\)])*\)/s', $stream, $matches)) {
        foreach ($matches[0] as $literal) {
            $value = substr($literal, 1, -1);
            $value = preg_replace_callback('/\\\\([nrtbf()\\\\]|[0-7]{1,3})/', static function (array $m): string {
                $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", '(' => '(', ')' => ')', '\\' => '\\'];
                if (isset($map[$m[1]])) {
                    return $map[$m[1]];
                }
                return chr(octdec($m[1]) & 0xFF);
            }, $value) ?? $value;
            $text .= $value . ' ';
        }
    }

    if ($text === '') {
        return '';
    }

    // Insert line breaks at common text-positioning operators.
    $text = preg_replace('/(?:Td|TD|T\*|ET)\s/', "\n", $text) ?? $text;
    $text = yeiAiIndexNormalizeText($text);

    $length = mb_strlen($text);
    if ($length < 20) {
        return '';
    }
    $printable = preg_match_all('/[\p{L}\p{N}\p{P}\p{Zs}\n]/u', $text);
    if ($printable === false || ($printable / max(1, $length)) < 0.55) {
        return '';
    }
    return $text;
}

function yeiAiIndexPdfText(string $path): array {
    $maxBytes = defined('AI_INDEX_MAX_FILE_BYTES') ? (int)AI_INDEX_MAX_FILE_BYTES : 26214400;
    $raw = @file_get_contents($path, false, null, 0, $maxBytes);
    if (!is_string($raw) || $raw === '') {
        return ['ok' => false, 'text' => '', 'error' => 'The PDF file could not be read.'];
    }
    if (strncmp($raw, '%PDF', 4) !== 0) {
        return ['ok' => false, 'text' => '', 'error' => 'This file is not a valid PDF document.'];
    }

    $text = '';
    if (preg_match_all('/stream\r?\n(.*?)endstream/s', $raw, $matches)) {
        foreach ($matches[1] as $stream) {
            $stream = rtrim((string)$stream, "\r\n");
            if ($stream === '') {
                continue;
            }
            $decoded = @gzinflate($stream);
            if ($decoded === false) {
                $decoded = @gzuncompress($stream);
            }
            $chunk = is_string($decoded) ? $decoded : $stream;
            $text .= "\n" . yeiAiIndexPdfTextFromStream($chunk);
        }
    }

    $text = yeiAiIndexNormalizeText($text);
    if (mb_strlen($text) < 60) {
        return [
            'ok' => false,
            'text' => '',
            'error' => 'No extractable text was found in this PDF (it may be scanned or image-only).',
        ];
    }
    return ['ok' => true, 'text' => $text, 'error' => ''];
}

/* ─────────────────────────────────────────────────────────────
 * Plain text / page extraction
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexTxtText(string $path): array {
    $maxBytes = defined('AI_INDEX_MAX_FILE_BYTES') ? (int)AI_INDEX_MAX_FILE_BYTES : 26214400;
    $raw = @file_get_contents($path, false, null, 0, $maxBytes);
    if (!is_string($raw) || trim($raw) === '') {
        return ['ok' => false, 'text' => '', 'error' => 'The text file is empty or unreadable.'];
    }
    $raw = str_replace("\0", '', $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        if (is_string($converted) && $converted !== '') {
            $raw = $converted;
        }
    }
    $text = yeiAiIndexNormalizeText($raw);
    if (mb_strlen($text) < 20) {
        return ['ok' => false, 'text' => '', 'error' => 'The text file contains no useful text.'];
    }
    return ['ok' => true, 'text' => $text, 'error' => ''];
}

function yeiAiIndexFetchUrl(string $url): ?string {
    if (!preg_match('~^https?://~i', $url)) {
        return null;
    }
    $timeout = defined('AI_INDEX_FETCH_TIMEOUT') ? max(2, (int)AI_INDEX_FETCH_TIMEOUT) : 6;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 2,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => 'YEI-AI-Indexer/1.0 (+PHP)',
            CURLOPT_ENCODING       => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $options);
        $raw  = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (is_string($raw) && $http >= 200 && $http < 300 && strlen($raw) > 200) {
            return $raw;
        }
    }

    if (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        $context = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => $timeout,
                'ignore_errors' => true,
                'user_agent'    => 'YEI-AI-Indexer/1.0 (+PHP)',
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $context, 0, 3 * 1024 * 1024);
        if (is_string($raw) && strlen($raw) > 200) {
            return $raw;
        }
    }

    return null;
}

function yeiAiIndexLocalPageText(string $absolutePath): string {
    $raw = @file_get_contents($absolutePath);
    if (!is_string($raw) || $raw === '') {
        return '';
    }
    // Fallback only: keep static HTML, drop server-side PHP blocks.
    $raw = preg_replace('/<\?(?:php|=)?.*?\?>/s', ' ', $raw) ?? $raw;
    $raw = preg_replace('/<!--.*?-->/s', ' ', $raw) ?? $raw;
    return yeiAiIndexHtmlToText($raw, true);
}

/* ─────────────────────────────────────────────────────────────
 * Public website page definitions
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexPageDefinitions(): array {
    return [
        ['path' => 'index.php', 'route' => '/', 'title' => 'YEI Home Page'],
        ['path' => 'pages/about.php', 'route' => '/pages/about.php', 'title' => 'About YEI — Vision, Mission & Leadership'],
        ['path' => 'pages/programs/digital-literacy.php', 'route' => '/pages/programs/digital-literacy.php', 'title' => 'Digital Literacy Program'],
        ['path' => 'pages/programs/mental-health.php', 'route' => '/pages/programs/mental-health.php', 'title' => 'Mental Health Literacy Program'],
        ['path' => 'pages/programs/financial-literacy.php', 'route' => '/pages/programs/financial-literacy.php', 'title' => 'Financial Literacy Program'],
        ['path' => 'pages/programs/youth-in-action.php', 'route' => '/pages/programs/youth-in-action.php', 'title' => 'Youth in Action Program'],
        ['path' => 'pages/resources.php', 'route' => '/pages/resources.php', 'title' => 'YEI Learning Resources'],
        ['path' => 'pages/opportunities.php', 'route' => '/pages/opportunities.php', 'title' => 'Youth Opportunities'],
        ['path' => 'pages/blog/index.php', 'route' => '/pages/blog/index.php', 'title' => 'YEI Articles & Announcements'],
        ['path' => 'pages/get-involved.php', 'route' => '/pages/get-involved.php', 'title' => 'Get Involved with YEI'],
        ['path' => 'pages/impact.php', 'route' => '/pages/impact.php', 'title' => 'YEI Impact'],
        ['path' => 'pages/contact.php', 'route' => '/pages/contact.php', 'title' => 'Contact YEI'],
        ['path' => 'pages/privacy.php', 'route' => '/pages/privacy.php', 'title' => 'YEI Privacy Policy'],
        ['path' => 'pages/terms.php', 'route' => '/pages/terms.php', 'title' => 'YEI Terms of Use'],
    ];
}

function yeiAiIndexPageSources(): array {
    $root = dirname(__DIR__, 2);
    $sources = [];

    foreach (yeiAiIndexPageDefinitions() as $page) {
        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $page['path']);
        if (!is_file($absolute)) {
            continue;
        }

        $url = pageUrl($page['route']);
        $content = '';
        $html = yeiAiIndexFetchUrl($url);
        if (is_string($html) && $html !== '') {
            $content = yeiAiIndexHtmlToText($html, true);
        }
        if (mb_strlen($content) < 200) {
            $content = yeiAiIndexLocalPageText($absolute);
        }
        if (mb_strlen($content) < 80) {
            continue;
        }

        $sources[] = [
            'source_type'  => 'page',
            'source_key'   => 'page:' . $page['path'],
            'title'        => $page['title'],
            'url'          => $url,
            'file_path'    => $page['path'],
            'content_type' => 'text/html',
            'content'      => $content,
        ];
    }

    return $sources;
}

/* ─────────────────────────────────────────────────────────────
 * Published database content
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexDbSources(): array {
    $sources = [];
    try {
        $pdo = db();
    } catch (Throwable $e) {
        return $sources;
    }

    $push = static function (array &$sources, string $type, string $key, string $title, string $url, string $content): void {
        $content = yeiAiIndexNormalizeText($content);
        if ($title === '' || mb_strlen($content) < 20) {
            return;
        }
        $sources[] = [
            'source_type'  => $type,
            'source_key'   => $type . ':' . $key,
            'title'        => mb_substr($title, 0, 240),
            'url'          => $url,
            'file_path'    => '',
            'content_type' => 'text/plain',
            'content'      => $content,
        ];
    };

    /* Published articles / announcements */
    try {
        $where = ["`status` = 'published'"];
        if (yeiAiIndexHasColumn('blog_posts', 'approval_status')) {
            $where[] = "(`approval_status` = 'approved' OR `approval_status` IS NULL)";
        }
        $rows = $pdo->query("SELECT `id`,`title`,`excerpt`,`content`,`pillar`,`slug`,`published_at` FROM `blog_posts` WHERE " . implode(' AND ', $where) . " ORDER BY `id` DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $body = trim(strip_tags((string)($row['excerpt'] ?? '')) . "\n\n" . strip_tags((string)($row['content'] ?? '')));
            $push(
                $sources,
                'article',
                (string)$row['id'],
                'Article: ' . (string)$row['title'],
                pageUrl('pages/blog/index.php?slug=' . urlencode((string)$row['slug'])),
                'Title: ' . $row['title'] . "\nPillar: " . ($row['pillar'] ?? 'general') . "\nPublished: " . ($row['published_at'] ?? '') . "\n\n" . mb_substr($body, 0, 20000)
            );
        }
    } catch (Throwable $e) {
        // Table missing or blocked; skip this source family.
    }

    /* Public approved resources (metadata only; file bodies are indexed separately) */
    try {
        $where = ['`is_public` = 1'];
        if (yeiAiIndexHasColumn('resources', 'approval_status')) {
            $where[] = "(`approval_status` = 'approved' OR `approval_status` IS NULL)";
        }
        if (yeiAiIndexHasColumn('resources', 'is_protected')) {
            $where[] = '(`is_protected` = 0 OR `is_protected` IS NULL)';
        }
        $rows = $pdo->query("SELECT `id`,`title`,`description`,`pillar`,`resource_type`,`file_path` FROM `resources` WHERE " . implode(' AND ', $where) . " ORDER BY `id` DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $push(
                $sources,
                'resource',
                (string)$row['id'],
                'Resource: ' . (string)$row['title'],
                pageUrl('api/resource.php?action=download&id=' . (int)$row['id']),
                'Resource title: ' . $row['title'] . "\nType: " . strtoupper((string)$row['resource_type']) . "\nPillar: " . ($row['pillar'] ?? 'general') . "\nDescription: " . strip_tags((string)($row['description'] ?? ''))
            );
        }
    } catch (Throwable $e) {
    }

    /* Published opportunities */
    try {
        $rows = $pdo->query("SELECT `id`,`title`,`organization`,`category`,`description`,`eligibility`,`benefits`,`requirements`,`application_instructions`,`application_link`,`deadline`,`location` FROM `opportunities` WHERE `is_published` = 1 ORDER BY `id` DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $body = 'Opportunity: ' . $row['title'] . "\nOrganisation: " . $row['organization'] . "\nCategory: " . $row['category'] . "\nDeadline: " . ($row['deadline'] ?? '') . "\nLocation: " . ($row['location'] ?? '') . "\n\n" . strip_tags((string)$row['description']) . "\n\nEligibility: " . strip_tags((string)($row['eligibility'] ?? '')) . "\nBenefits: " . strip_tags((string)($row['benefits'] ?? '')) . "\nRequirements: " . strip_tags((string)($row['requirements'] ?? '')) . "\nHow to apply: " . strip_tags((string)($row['application_instructions'] ?? '')) . "\nApplication link: " . ($row['application_link'] ?? '');
            $push($sources, 'opportunity', (string)$row['id'], 'Opportunity: ' . (string)$row['title'], pageUrl('pages/opportunity-detail.php?id=' . (int)$row['id']), $body);
        }
    } catch (Throwable $e) {
    }

    /* Published sessions */
    try {
        $where = [];
        if (yeiAiIndexHasColumn('sessions', 'publication_status')) {
            $where[] = "(`publication_status` = 'published' OR `publication_status` IS NULL)";
        }
        $sqlWhere = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
        $rows = $pdo->query("SELECT `id`,`title`,`description`,`pillar`,`session_date`,`start_time`,`end_time`,`meeting_type`,`location`,`status` FROM `sessions`{$sqlWhere} ORDER BY `session_date` DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $body = 'YEI session: ' . $row['title'] . "\nPillar: " . $row['pillar'] . "\nDate: " . ($row['session_date'] ?? '') . "\nTime: " . substr((string)($row['start_time'] ?? ''), 0, 5) . ' – ' . substr((string)($row['end_time'] ?? ''), 0, 5) . "\nFormat: " . $row['meeting_type'] . "\nLocation: " . ($row['location'] ?? '') . "\nStatus: " . ($row['status'] ?? '') . "\n\n" . strip_tags((string)($row['description'] ?? ''));
            $push($sources, 'session', (string)$row['id'], 'Session: ' . (string)$row['title'], pageUrl('modules/sessions/view.php?id=' . (int)$row['id']), $body);
        }
    } catch (Throwable $e) {
    }

    /* Published courses — title/description only; course content is restricted material */
    try {
        $rows = $pdo->query("SELECT c.`id`,c.`title`,c.`description`,c.`pillar`,d.`name` AS department_name FROM `courses` c LEFT JOIN `departments` d ON d.`id` = c.`department_id` WHERE c.`is_published` = 1 ORDER BY c.`id` DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $body = 'Published YEI course: ' . $row['title'] . "\nPillar: " . $row['pillar'] . "\nDepartment: " . ($row['department_name'] ?? '') . "\n\n" . strip_tags((string)($row['description'] ?? ''));
            $push($sources, 'course', (string)$row['id'], 'Course: ' . (string)$row['title'], pageUrl('modules/courses/view.php?id=' . (int)$row['id']), $body);
        }
    } catch (Throwable $e) {
    }

    /* Departments */
    try {
        $rows = $pdo->query("SELECT `name`,`description`,`pillar` FROM `departments` ORDER BY `id` ASC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $push($sources, 'department', (string)$row['name'], 'Department: ' . (string)$row['name'], pageUrl('pages/about.php'), 'Department: ' . $row['name'] . "\nPillar: " . ($row['pillar'] ?? 'general') . "\n\n" . strip_tags((string)($row['description'] ?? '')));
        }
    } catch (Throwable $e) {
    }

    /* Published leadership / board members */
    try {
        $where = '';
        if (yeiAiIndexHasColumn('yei_board_members', 'is_published')) {
            $where = ' WHERE `is_published` = 1';
        }
        $rows = $pdo->query("SELECT `name`,`position`,`biography`,`is_vacant` FROM `yei_board_members`{$where} ORDER BY `hierarchy_level` ASC, `display_order` ASC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $label = !empty($row['is_vacant']) ? ('Position vacant: ' . $row['position']) : ($row['name'] . ' — ' . $row['position']);
            $push($sources, 'leadership', md5($label), 'YEI Leadership: ' . $label, pageUrl('pages/about.php#yei-board'), 'YEI leadership: ' . $label . "\n\n" . strip_tags((string)($row['biography'] ?? '')));
        }
    } catch (Throwable $e) {
    }

    /* Admin-maintained knowledge entries */
    try {
        $rows = $pdo->query("SELECT `id`,`title`,`content`,`category`,`pillar`,`source_url` FROM `ai_knowledge` WHERE `is_active` = 1 ORDER BY `id` DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $url = trim((string)($row['source_url'] ?? ''));
            $push($sources, 'knowledge', (string)$row['id'], 'YEI Knowledge: ' . (string)$row['title'], $url !== '' ? $url : pageUrl('pages/resources.php'), 'Title: ' . $row['title'] . "\nCategory: " . ($row['category'] ?? '') . "\n\n" . strip_tags((string)$row['content']));
        }
    } catch (Throwable $e) {
    }

    /* Published youth activities */
    try {
        $rows = $pdo->query("SELECT `id`,`title`,`description`,`location`,`activity_date` FROM `youth_activities` WHERE `is_published` = 1 ORDER BY `id` DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $push($sources, 'activity', (string)$row['id'], 'Activity: ' . (string)$row['title'], pageUrl('pages/social.php'), 'YEI activity: ' . $row['title'] . "\nDate: " . ($row['activity_date'] ?? '') . "\nLocation: " . ($row['location'] ?? '') . "\n\n" . strip_tags((string)($row['description'] ?? '')));
        }
    } catch (Throwable $e) {
    }

    return $sources;
}

/* ─────────────────────────────────────────────────────────────
 * Public document discovery
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexPublicUrlForPath(string $relativePath): string {
    $segments = array_map('rawurlencode', explode('/', str_replace('\\', '/', $relativePath)));
    return APP_URL . '/' . implode('/', $segments);
}

function yeiAiIndexResourceDocumentMap(): array {
    $map = [];
    try {
        $where = ['`is_public` = 1'];
        if (yeiAiIndexHasColumn('resources', 'approval_status')) {
            $where[] = "(`approval_status` = 'approved' OR `approval_status` IS NULL)";
        }
        if (yeiAiIndexHasColumn('resources', 'is_protected')) {
            $where[] = '(`is_protected` = 0 OR `is_protected` IS NULL)';
        }
        $where[] = "`file_path` IS NOT NULL AND `file_path` <> ''";
        $rows = db()->query("SELECT `id`,`title`,`description`,`file_path`,`resource_type` FROM `resources` WHERE " . implode(' AND ', $where))->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $ext = strtolower((string)pathinfo((string)$row['file_path'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['docx', 'pdf', 'txt'], true)) {
                continue;
            }
            $basename = strtolower(basename(str_replace('\\', '/', (string)$row['file_path'])));
            $map[$basename] = [
                'id'          => (int)$row['id'],
                'title'       => (string)$row['title'],
                'description' => (string)($row['description'] ?? ''),
                'url'         => pageUrl('api/resource.php?action=download&id=' . (int)$row['id']),
            ];
        }
    } catch (Throwable $e) {
    }
    return $map;
}

function yeiAiIndexDocumentSources(): array {
    $root = dirname(__DIR__, 2);
    $sources = [];
    $resourceMap = yeiAiIndexResourceDocumentMap();
    $seenPaths = [];
    $maxBytes = defined('AI_INDEX_MAX_FILE_BYTES') ? (int)AI_INDEX_MAX_FILE_BYTES : 26214400;

    $addFile = static function (string $absolutePath, bool $requireResourceRow) use (&$sources, &$seenPaths, $resourceMap, $root, $maxBytes): void {
        $absolutePath = str_replace('/', DIRECTORY_SEPARATOR, $absolutePath);
        $real = @realpath($absolutePath);
        if ($real === false || !is_file($real)) {
            return;
        }
        $realKey = strtolower(str_replace('\\', '/', $real));
        if (isset($seenPaths[$realKey])) {
            return;
        }

        $ext = strtolower((string)pathinfo($real, PATHINFO_EXTENSION));
        if (!in_array($ext, ['docx', 'pdf', 'txt'], true)) {
            return;
        }
        $basename = basename($real);
        if (str_starts_with($basename, '.') || preg_match('/^(readme|license|licence|changelog|copy)\b/i', $basename)) {
            return;
        }
        if (preg_match('/^(robots|sitemap|ads|humans)\.(txt|xml)$/i', $basename)) {
            return;
        }
        $stem = (string)pathinfo($basename, PATHINFO_FILENAME);
        if (preg_match('/\s-\s*copy$/i', $stem)) {
            return;
        }

        // Credential documents must never enter the AI knowledge index.
        // They are still recorded as a failed source so the administrator can
        // see why they were deliberately excluded.
        $sensitive = (bool)preg_match('/(paypack|credential|password|secret|api[\s_-]?key|token)/i', $basename);

        $size = (int)@filesize($real);
        if ($size <= 0 || $size > $maxBytes) {
            return;
        }

        $relative = str_replace('\\', '/', substr($real, strlen(str_replace('\\', '/', (string)realpath($root))) + 1));
        if ($relative === '' || str_starts_with($relative, '..')) {
            return;
        }
        $relativeLower = strtolower($relative);
        foreach (['config/', 'logs/', 'database/', 'vendor/', 'phpmailer-master/', 'node_modules/'] as $skipPrefix) {
            if (str_starts_with($relativeLower, $skipPrefix)) {
                return;
            }
        }

        $meta = $resourceMap[strtolower($basename)] ?? null;
        if ($requireResourceRow && $meta === null) {
            return;
        }
        // A protected/private resource is never in the map, so it is never indexed.
        $seenPaths[$realKey] = true;

        $title = $meta !== null && $meta['title'] !== ''
            ? 'Document: ' . $meta['title']
            : 'Document: ' . $stem;
        $url = $meta !== null && $meta['url'] !== ''
            ? $meta['url']
            : yeiAiIndexPublicUrlForPath($relative);
        $contentType = match ($ext) {
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'pdf'  => 'application/pdf',
            'txt'  => 'text/plain',
            default => 'application/octet-stream',
        };
        $content = '';
        if ($meta !== null) {
            $content = trim((string)$meta['description']);
        }

        $sources[] = [
            'source_type'  => 'document',
            'source_key'   => 'document:' . $relative,
            'title'        => $title,
            'url'          => $url,
            'file_path'    => $relative,
            'absolute_path' => $real,
            'content_type' => $contentType,
            'content'      => $content, // may be empty; body extracted lazily
            'sensitive'    => $sensitive,
        ];
    };

    // Root-level public documents (e.g. YMDEP Paypack.docx, YMDEP Schedule).
    foreach (['docx', 'pdf', 'txt'] as $ext) {
        foreach (glob($root . DIRECTORY_SEPARATOR . '*.' . $ext) ?: [] as $file) {
            $addFile($file, false);
        }
    }

    // Resource library documents: only approved, public, non-protected rows.
    $resourceDir = $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'resources';
    if (is_dir($resourceDir)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resourceDir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $fileInfo) {
            if ($fileInfo instanceof SplFileInfo && $fileInfo->isFile()) {
                $addFile($fileInfo->getPathname(), true);
            }
        }
    }

    return $sources;
}

/* ─────────────────────────────────────────────────────────────
 * Store one source (idempotent; skips unchanged content)
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexExtractByPath(string $absolutePath): array {
    $ext = strtolower((string)pathinfo($absolutePath, PATHINFO_EXTENSION));
    return match ($ext) {
        'docx' => yeiAiIndexDocxText($absolutePath),
        'pdf'  => yeiAiIndexPdfText($absolutePath),
        'txt'  => yeiAiIndexTxtText($absolutePath),
        default => ['ok' => false, 'text' => '', 'error' => 'Unsupported document type.'],
    };
}

/**
 * Detect document text that contains live credentials. Such documents are
 * never stored in the index, even if their filename looks harmless.
 */
function yeiAiIndexLooksSensitive(string $text): bool {
    $patterns = [
        '/application\s+secrets?\s*:?\s*[A-Za-z0-9_\-\/+=]{16,}/i',
        '/api[\s_-]*key\s*:?\s*[A-Za-z0-9_\-\/+=]{16,}/i',
        '/client\s+secret\s*:?\s*[A-Za-z0-9_\-\/+=]{16,}/i',
        '/private\s+key\s*:?/i',
        '/password\s*:?\s*[^\s]{12,}/i',
        '/bearer\s+[A-Za-z0-9_\-.=]{20,}/i',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $text)) {
            return true;
        }
    }
    return false;
}

function yeiAiIndexStoreSource(array $source): array {
    if (!yeiAiEnsureIndexSchema()) {
        return ['status' => 'failed', 'title' => (string)($source['title'] ?? ''), 'error' => 'Index tables are unavailable.'];
    }

    $type    = substr((string)($source['source_type'] ?? 'page'), 0, 30);
    $keyRaw  = (string)($source['source_key'] ?? '');
    $title   = mb_substr(trim((string)($source['title'] ?? '')), 0, 255);
    $url     = mb_substr(trim((string)($source['url'] ?? '')), 0, 1000);
    $relPath = mb_substr(trim((string)($source['file_path'] ?? '')), 0, 1000);
    $ctype   = mb_substr(trim((string)($source['content_type'] ?? 'text/plain')), 0, 80);
    $absPath = (string)($source['absolute_path'] ?? '');
    $key     = hash('sha256', $type . '|' . ($keyRaw !== '' ? $keyRaw : $title . '|' . $url));

    if ($title === '' || $keyRaw === '') {
        return ['status' => 'failed', 'title' => $title, 'error' => 'Source title or key is missing.'];
    }

    $pdo = db();
    $existing = null;
    try {
        $stmt = $pdo->prepare("SELECT * FROM `ai_index_sources` WHERE `source_key` = ? LIMIT 1");
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return ['status' => 'failed', 'title' => $title, 'error' => 'Could not read the index table.'];
    }

    $version = '';
    if ($absPath !== '' && is_file($absPath)) {
        $version = (string)@hash_file('sha256', $absPath);
    }

    if (!empty($source['sensitive'])) {
        $error = 'Sensitive credential document excluded from AI indexing by security policy.';
        yeiAiIndexMarkFailed($pdo, $key, $type, $title, $url, $relPath, $ctype, $version, $error);
        return ['status' => 'failed', 'title' => $title, 'error' => $error];
    }

    // Unchanged document: skip extraction entirely.
    if ($existing && $version !== ''
        && (string)($existing['content_version'] ?? '') === $version
        && (string)($existing['status'] ?? '') === 'indexed'
        && (int)($existing['chunk_count'] ?? 0) > 0) {
        try {
            $pdo->prepare("UPDATE `ai_index_sources` SET `title` = ?, `url` = ?, `file_path` = ?, `content_type` = ?, `error_message` = '' WHERE `id` = ?")
                ->execute([$title, $url, $relPath, $ctype, (int)$existing['id']]);
        } catch (Throwable $e) {
        }
        return ['status' => 'skipped', 'title' => $title, 'error' => '', 'source_id' => (int)$existing['id']];
    }

    $content = (string)($source['content'] ?? '');
    if ($absPath !== '' && ($content === '' || mb_strlen($content) < 20)) {
        $extracted = yeiAiIndexExtractByPath($absPath);
        if (empty($extracted['ok'])) {
            $error = mb_substr((string)($extracted['error'] ?? 'The document could not be extracted.'), 0, 480);
            yeiAiIndexMarkFailed($pdo, $key, $type, $title, $url, $relPath, $ctype, $version, $error);
            return ['status' => 'failed', 'title' => $title, 'error' => $error];
        }
        $content = (string)$extracted['text'];
        if ($source['content_type'] === 'text/plain' && $version === '') {
            $ctype = 'text/plain';
        }
    }

    $content = yeiAiIndexNormalizeText($content);
    if (yeiAiIndexLooksSensitive($content)) {
        $error = 'Sensitive credential content detected and excluded from AI indexing by security policy.';
        yeiAiIndexMarkFailed($pdo, $key, $type, $title, $url, $relPath, $ctype, $version, $error);
        return ['status' => 'failed', 'title' => $title, 'error' => $error];
    }
    if (mb_strlen($content) < 20) {
        $error = 'No useful text was found in this source.';
        yeiAiIndexMarkFailed($pdo, $key, $type, $title, $url, $relPath, $ctype, $version, $error);
        return ['status' => 'failed', 'title' => $title, 'error' => $error];
    }
    if (mb_strlen($content) > (defined('AI_INDEX_MAX_SOURCE_CHARS') ? (int)AI_INDEX_MAX_SOURCE_CHARS : 600000)) {
        $content = mb_substr($content, 0, (int)AI_INDEX_MAX_SOURCE_CHARS);
    }

    $contentHash = hash('sha256', $content);
    if ($version === '') {
        $version = $contentHash;
    }

    // Same extracted text: refresh metadata only.
    if ($existing && (string)($existing['content_hash'] ?? '') === $contentHash
        && (int)($existing['chunk_count'] ?? 0) > 0
        && (string)($existing['status'] ?? '') === 'indexed') {
        try {
            $pdo->prepare("UPDATE `ai_index_sources` SET `title` = ?, `url` = ?, `file_path` = ?, `content_type` = ?, `content_version` = ?, `error_message` = '' WHERE `id` = ?")
                ->execute([$title, $url, $relPath, $ctype, $version, (int)$existing['id']]);
        } catch (Throwable $e) {
        }
        return ['status' => 'skipped', 'title' => $title, 'error' => '', 'source_id' => (int)$existing['id']];
    }

    $chunks = yeiAiIndexChunkText($content);
    if (!$chunks) {
        $error = 'The extracted text could not be chunked.';
        yeiAiIndexMarkFailed($pdo, $key, $type, $title, $url, $relPath, $ctype, $version, $error);
        return ['status' => 'failed', 'title' => $title, 'error' => $error];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("INSERT INTO `ai_index_sources`
            (`source_key`,`source_type`,`title`,`url`,`file_path`,`content_type`,`content_hash`,`content_version`,`content_length`,`chunk_count`,`is_public`,`status`,`error_message`,`last_indexed_at`)
            VALUES (?,?,?,?,?,?,?,?,?,?,1,'indexed','',NOW())
            ON DUPLICATE KEY UPDATE
                `title` = VALUES(`title`),
                `url` = VALUES(`url`),
                `file_path` = VALUES(`file_path`),
                `content_type` = VALUES(`content_type`),
                `content_hash` = VALUES(`content_hash`),
                `content_version` = VALUES(`content_version`),
                `content_length` = VALUES(`content_length`),
                `chunk_count` = VALUES(`chunk_count`),
                `is_public` = 1,
                `status` = 'indexed',
                `error_message` = '',
                `last_indexed_at` = NOW()");
        $stmt->execute([
            $key, $type, $title, $url, $relPath, $ctype, $contentHash, $version,
            mb_strlen($content), count($chunks),
        ]);

        $idStmt = $pdo->prepare("SELECT `id` FROM `ai_index_sources` WHERE `source_key` = ? LIMIT 1");
        $idStmt->execute([$key]);
        $sourceId = (int)$idStmt->fetchColumn();
        if ($sourceId <= 0) {
            throw new RuntimeException('Could not resolve the indexed source id.');
        }

        $pdo->prepare("DELETE FROM `ai_index_chunks` WHERE `source_id` = ?")->execute([$sourceId]);
        $insertChunk = $pdo->prepare("INSERT INTO `ai_index_chunks` (`source_id`,`chunk_index`,`content`,`char_count`,`content_hash`) VALUES (?,?,?,?,?)");
        foreach ($chunks as $index => $chunk) {
            $insertChunk->execute([$sourceId, $index, $chunk, mb_strlen($chunk), hash('sha256', $chunk)]);
        }

        $pdo->commit();
        return ['status' => 'indexed', 'title' => $title, 'error' => '', 'source_id' => $sourceId, 'chunks' => count($chunks)];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('YEI AI index store error: ' . $e->getMessage());
        return ['status' => 'failed', 'title' => $title, 'error' => 'The source could not be written to the index.'];
    }
}

function yeiAiIndexMarkFailed(PDO $pdo, string $key, string $type, string $title, string $url, string $relPath, string $ctype, string $version, string $error): void {
    try {
        $pdo->prepare("INSERT INTO `ai_index_sources`
            (`source_key`,`source_type`,`title`,`url`,`file_path`,`content_type`,`content_version`,`is_public`,`status`,`error_message`)
            VALUES (?,?,?,?,?,?,?,0,'failed',?)
            ON DUPLICATE KEY UPDATE
                `title` = VALUES(`title`),
                `url` = VALUES(`url`),
                `file_path` = VALUES(`file_path`),
                `content_type` = VALUES(`content_type`),
                `content_version` = VALUES(`content_version`),
                `is_public` = 0,
                `status` = 'failed',
                `error_message` = VALUES(`error_message`)")
            ->execute([$key, $type, $title, $url, $relPath, $ctype, $version, mb_substr($error, 0, 500)]);
    } catch (Throwable $e) {
        // The failure marker is best-effort.
    }
}

/* ─────────────────────────────────────────────────────────────
 * Index run orchestration
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexNormalizeTypes(array $types): array {
    $out = [];
    foreach ($types as $type) {
        $type = strtolower(trim((string)$type));
        if ($type === 'all') {
            return ['pages', 'documents', 'database'];
        }
        if (in_array($type, ['pages', 'documents', 'database'], true)) {
            $out[$type] = true;
        }
    }
    $out = array_keys($out);
    return $out ?: ['pages', 'documents', 'database'];
}

function yeiAiIndexRun(array $types = ['all'], int $createdBy = 0): array {
    if (!yeiAiEnsureIndexSchema()) {
        return ['ok' => false, 'message' => 'The knowledge index tables are unavailable.', 'stats' => [], 'failures' => []];
    }

    $types = yeiAiIndexNormalizeTypes($types);
    if (function_exists('set_time_limit')) {
        @set_time_limit(180);
    }
    if (function_exists('ignore_user_abort')) {
        @ignore_user_abort(true);
    }

    $pdo = db();
    $runId = 0;
    try {
        $stmt = $pdo->prepare("INSERT INTO `ai_index_runs` (`run_type`,`status`,`created_by`) VALUES (?, 'running', ?)");
        $stmt->execute([implode('+', $types), $createdBy > 0 ? $createdBy : null]);
        $runId = (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        // A missing run log must not stop indexing.
    }

    $sources = [];
    try {
        if (in_array('pages', $types, true)) {
            $sources = array_merge($sources, yeiAiIndexPageSources());
        }
        if (in_array('database', $types, true)) {
            $sources = array_merge($sources, yeiAiIndexDbSources());
        }
        if (in_array('documents', $types, true)) {
            $sources = array_merge($sources, yeiAiIndexDocumentSources());
        }
    } catch (Throwable $e) {
        error_log('YEI AI source discovery error: ' . $e->getMessage());
        if ($runId > 0) {
            try {
                $pdo->prepare("UPDATE `ai_index_runs` SET `status`='failed', `message`=?, `finished_at`=NOW() WHERE `id`=?")
                    ->execute(['Source discovery failed. Check server logs.', $runId]);
            } catch (Throwable $ignored) {
            }
        }
        return ['ok' => false, 'message' => 'The knowledge sources could not be discovered.', 'stats' => [], 'failures' => []];
    }

    $stats = ['total' => count($sources), 'indexed' => 0, 'skipped' => 0, 'failed' => 0];
    $failures = [];
    foreach ($sources as $source) {
        try {
            $result = yeiAiIndexStoreSource($source);
        } catch (Throwable $e) {
            error_log('YEI AI index source error: ' . $e->getMessage());
            $result = ['status' => 'failed', 'title' => (string)($source['title'] ?? ''), 'error' => 'Unexpected indexing error.'];
        }
        $status = (string)($result['status'] ?? 'failed');
        if ($status === 'indexed') {
            $stats['indexed']++;
        } elseif ($status === 'skipped') {
            $stats['skipped']++;
        } else {
            $stats['failed']++;
            $failures[] = ['title' => (string)($result['title'] ?? ''), 'error' => (string)($result['error'] ?? '')];
        }
    }

    $message = 'Indexed ' . $stats['indexed'] . ', unchanged ' . $stats['skipped'] . ', failed ' . $stats['failed'] . ' of ' . $stats['total'] . ' sources.';
    if ($runId > 0) {
        try {
            $pdo->prepare("UPDATE `ai_index_runs` SET `status`=?, `sources_total`=?, `indexed_count`=?, `skipped_count`=?, `failed_count`=?, `message`=?, `finished_at`=NOW() WHERE `id`=?")
                ->execute([$stats['failed'] > 0 ? 'completed_with_errors' : 'completed', $stats['total'], $stats['indexed'], $stats['skipped'], $stats['failed'], mb_substr($message, 0, 500), $runId]);
        } catch (Throwable $e) {
        }
    }

    return ['ok' => true, 'message' => $message, 'stats' => $stats, 'failures' => $failures, 'run_id' => $runId];
}

/* ─────────────────────────────────────────────────────────────
 * Admin status
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexStatus(): array {
    $empty = [
        'sources' => 0, 'chunks' => 0, 'failed' => 0, 'last_indexed' => null,
        'by_type' => [], 'failed_sources' => [], 'last_run' => null,
    ];
    if (!yeiAiEnsureIndexSchema()) {
        return $empty;
    }
    try {
        $pdo = db();
        $out = $empty;
        $out['sources'] = (int)$pdo->query("SELECT COUNT(*) FROM `ai_index_sources`")->fetchColumn();
        $out['chunks']  = (int)$pdo->query("SELECT COUNT(*) FROM `ai_index_chunks`")->fetchColumn();
        $out['failed']  = (int)$pdo->query("SELECT COUNT(*) FROM `ai_index_sources` WHERE `status` = 'failed'")->fetchColumn();
        $out['last_indexed'] = $pdo->query("SELECT MAX(`last_indexed_at`) FROM `ai_index_sources`")->fetchColumn() ?: null;

        $rows = $pdo->query("SELECT `source_type`,`status`,COUNT(*) AS `c` FROM `ai_index_sources` GROUP BY `source_type`,`status` ORDER BY `source_type` ASC")->fetchAll(PDO::FETCH_ASSOC);
        $byType = [];
        foreach ($rows as $row) {
            $type = (string)$row['source_type'];
            if (!isset($byType[$type])) {
                $byType[$type] = ['indexed' => 0, 'failed' => 0, 'other' => 0, 'total' => 0];
            }
            $count = (int)$row['c'];
            $byType[$type]['total'] += $count;
            if ($row['status'] === 'indexed') {
                $byType[$type]['indexed'] += $count;
            } elseif ($row['status'] === 'failed') {
                $byType[$type]['failed'] += $count;
            } else {
                $byType[$type]['other'] += $count;
            }
        }
        $out['by_type'] = $byType;

        $out['failed_sources'] = $pdo->query("SELECT `id`,`title`,`source_type`,`file_path`,`url`,`error_message`,`updated_at` FROM `ai_index_sources` WHERE `status` = 'failed' ORDER BY `updated_at` DESC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out['last_run'] = $pdo->query("SELECT * FROM `ai_index_runs` ORDER BY `id` DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;

        return $out;
    } catch (Throwable $e) {
        return $empty;
    }
}

function yeiAiIndexClear(string $type = 'all'): int {
    if (!yeiAiEnsureIndexSchema()) {
        return 0;
    }
    $type = strtolower(trim($type));
    $map = [
        'pages'     => ['page'],
        'documents' => ['document'],
        'database'  => ['article', 'resource', 'opportunity', 'session', 'course', 'department', 'leadership', 'knowledge', 'activity'],
    ];
    try {
        $pdo = db();
        if ($type === 'all' || !isset($map[$type])) {
            $count = (int)$pdo->query("SELECT COUNT(*) FROM `ai_index_sources`")->fetchColumn();
            $pdo->exec("DELETE FROM `ai_index_chunks`");
            $pdo->exec("DELETE FROM `ai_index_sources`");
            return $count;
        }
        $types = $map[$type];
        $in = implode(',', array_fill(0, count($types), '?'));
        $stmt = $pdo->prepare("SELECT `id` FROM `ai_index_sources` WHERE `source_type` IN ($in)");
        $stmt->execute($types);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) {
            return 0;
        }
        $idIn = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `ai_index_chunks` WHERE `source_id` IN ($idIn)")->execute($ids);
        $pdo->prepare("DELETE FROM `ai_index_sources` WHERE `id` IN ($idIn)")->execute($ids);
        return count($ids);
    } catch (Throwable $e) {
        return 0;
    }
}

/* ─────────────────────────────────────────────────────────────
 * Retrieval (keyword scoring over indexed chunks)
 * ───────────────────────────────────────────────────────────── */
function yeiAiIndexSearch(string $question, int $max = 6): array {
    $question = trim($question);
    if ($question === '' || !yeiAiEnsureIndexSchema()) {
        return [];
    }
    $tokens = array_slice(ymdep_ai_tokenize($question), 0, 6);
    if (!$tokens) {
        return [];
    }

    try {
        $pdo = db();
        $where = [];
        $params = [];
        foreach ($tokens as $token) {
            $where[] = "(`c`.`content` LIKE ? OR `s`.`title` LIKE ?)";
            $params[] = '%' . $token . '%';
            $params[] = '%' . $token . '%';
        }
        $sql = "SELECT `c`.`id`,`c`.`source_id`,`c`.`content`,`c`.`chunk_index`,
                       `s`.`title`,`s`.`url`,`s`.`source_type`,`s`.`content_type`
                FROM `ai_index_chunks` `c`
                INNER JOIN `ai_index_sources` `s` ON `s`.`id` = `c`.`source_id`
                WHERE `s`.`status` = 'indexed' AND `s`.`is_public` = 1
                  AND (" . implode(' OR ', $where) . ")
                LIMIT 400";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }

    $boost = [
        'document' => 5, 'page' => 4, 'article' => 3, 'knowledge' => 3,
        'resource' => 2, 'opportunity' => 2, 'session' => 2, 'course' => 2,
        'department' => 1, 'leadership' => 1, 'activity' => 1,
    ];

    $scored = [];
    foreach ($rows as $row) {
        $score = ymdep_ai_score($question, (string)$row['title'], (string)$row['content']);
        $score += $boost[(string)$row['source_type']] ?? 0;
        if ($score <= 0) {
            continue;
        }
        $scored[] = [
            'source_id'    => (int)$row['source_id'],
            'chunk_id'     => (int)$row['id'],
            'chunk_index'  => (int)$row['chunk_index'],
            'type'         => 'ymdep',
            'source_type'  => (string)$row['source_type'],
            'content_type' => (string)$row['content_type'],
            'title'        => (string)$row['title'],
            'url'          => (string)$row['url'],
            'snippet'      => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$row['content']) ?? ''), 0, 240),
            'content'      => (string)$row['content'],
            'score'        => $score,
        ];
    }

    usort($scored, static function (array $a, array $b): int {
        if ($b['score'] === $a['score']) {
            return $a['chunk_index'] <=> $b['chunk_index'];
        }
        return $b['score'] <=> $a['score'];
    });

    // Keep at most two passages per source so one long document cannot crowd
    // out every other source.
    $perSource = [];
    $out = [];
    $topScore = $scored[0]['score'] ?? 0;
    $floor = max(4, (int)round($topScore * 0.35));
    foreach ($scored as $item) {
        if ($item['score'] < $floor) {
            continue;
        }
        $sid = $item['source_id'];
        $perSource[$sid] = ($perSource[$sid] ?? 0) + 1;
        if ($perSource[$sid] > 2) {
            continue;
        }
        $out[] = $item;
        if (count($out) >= $max) {
            break;
        }
    }

    return $out;
}
