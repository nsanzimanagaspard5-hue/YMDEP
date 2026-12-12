<?php
/**
 * includes/ai/web_search.php
 * YMDEP AI — legitimate live-web research.
 *
 * Strategy (all public / official, no scraping of private content, no
 * bypassing of auth, paywalls, robots or rate limits):
 *   • If AI_TAVILY_API_KEY is set → use the official Tavily Search API.
 *   • Otherwise → authoritative public sources:
 *       1) Wikipedia API (search + extract) — reliable encyclopedic info.
 *       2) DuckDuckGo Instant Answer API (topic summaries) — zero key.
 *   Each source is returned with name + link so answers can be
 *   source-aware and clearly separated from YMDEP knowledge.
 */

function ymdep_ai_http_get(string $url, array $headers = [], int $timeout = 12): ?string {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (YMDEP-AI/1.0; +' . (defined('APP_URL') ? APP_URL : 'https://ymdep.rw') . ')',
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) return null;
    return (string)$body;
}

function ymdep_ai_http_get_post(string $url, string $payload, int $timeout = 12): ?string {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (YMDEP-AI/1.0; +' . (defined('APP_URL') ? APP_URL : 'https://ymdep.rw') . ')',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) return null;
    return (string)$body;
}

/* ── Tavily (authoritative search API; only if a key is configured) ── */
function ymdep_ai_search_tavily_post(string $payload, int $max): array {
    $url = 'https://api.tavily.com/search';
    $body = ymdep_ai_http_get_post($url, $payload, 15);
    if ($body === null) return [];
    $data = json_decode($body, true);
    if (!is_array($data)) return [];
    $out = [];
    foreach (($data['results'] ?? []) as $r) {
        if (empty($r['title']) || empty($r['url'])) continue;
        $out[] = [
            'name' => (string)$r['title'],
            'url' => (string)$r['url'],
            'snippet' => mb_substr((string)($r['content'] ?? ''), 0, 300),
            'type' => 'web',
            'date' => $r['published_date'] ?? null,
        ];
        if (count($out) >= $max) break;
    }
    return $out;
}

function ymdep_ai_search_tavily(string $q, int $max): array {
    $key = defined('AI_TAVILY_API_KEY') ? AI_TAVILY_API_KEY : '';
    if ($key === '') return [];
    $payload = json_encode([
        'api_key' => $key,
        'query' => $q,
        'search_depth' => 'basic',
        'max_results' => min($max, AI_TAVILY_MAX_RESULTS),
        'include_answer' => false,
    ]);
    return ymdep_ai_search_tavily_post($payload, $max);
}

/* ── Wikipedia (authoritative, official API) ── */
function ymdep_ai_search_wikipedia(string $q, int $max): array {
    $search = 'https://en.wikipedia.org/w/api.php?action=query&list=search&srsearch='
        . rawurlencode($q) . '&srlimit=5&format=json&origin=*';
    $body = ymdep_ai_http_get($search);
    if ($body === null) return [];
    $data = json_decode($body, true);
    $hits = $data['query']['search'] ?? [];
    $out = [];
    foreach ($hits as $h) {
        $title = (string)($h['title'] ?? '');
        if ($title === '') continue;
        $url = 'https://en.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $title));
        $snippet = trim(html_entity_decode(strip_tags((string)($h['snippet'] ?? ''))));
        $out[] = ['name' => $title . ' (Wikipedia)', 'url' => $url, 'snippet' => mb_substr($snippet, 0, 260), 'type' => 'web', 'date' => null];
        if (count($out) >= $max) break;
    }
    return $out;
}

/* ── DuckDuckGo Instant Answer (official, zero-key topic summary) ── */
function ymdep_ai_search_ddg(string $q, int $max): array {
    $url = 'https://api.duckduckgo.com/?q=' . rawurlencode($q) . '&format=json&no_html=1&skip_disambig=1';
    $body = ymdep_ai_http_get($url);
    if ($body === null) return [];
    $data = json_decode($body, true);
    if (!is_array($data)) return [];
    $out = [];
    $abstract = (string)($data['AbstractText'] ?? '');
    if ($abstract !== '') {
        $src = (string)($data['AbstractSource'] ?? '');
        $srcUrl = (string)($data['AbstractURL'] ?? '');
        $out[] = [
            'name' => $src !== '' ? $src . ' — ' . (string)($data['Heading'] ?? 'Topic') : (string)($data['Heading'] ?? 'Topic summary'),
            'url' => $srcUrl !== '' ? $srcUrl : 'https://duckduckgo.com/?q=' . rawurlencode($q),
            'snippet' => mb_substr($abstract, 0, 300), 'type' => 'web', 'date' => null,
        ];
    }
    foreach ((array)($data['RelatedTopics'] ?? []) as $rt) {
        if (empty($rt['Text']) || empty($rt['FirstURL'])) continue;
        $out[] = [
            'name' => (string)($rt['Text'] ?? 'Related topic'),
            'url' => (string)$rt['FirstURL'],
            'snippet' => mb_substr((string)($rt['Text'] ?? ''), 0, 260), 'type' => 'web', 'date' => null,
        ];
        if (count($out) >= $max) break;
    }
    return $out;
}

/**
 * Public entry point: run live web research and return source-aware results.
 * Returns [] if web search is disabled or no source returned anything.
 * Each source is isolated in its own try/catch so one unreliable provider
 * never breaks the whole assistant (no "temporarily unavailable" surprises).
 */
function ymdep_ai_web_search(string $q, int $max = 5): array {
    if (!defined('AI_WEB_SEARCH_ENABLED') || !AI_WEB_SEARCH_ENABLED) return [];
    $provider = defined('AI_WEB_SEARCH_PROVIDER') ? AI_WEB_SEARCH_PROVIDER : 'auto';
    $max = max(1, min($max, 6));

    $results = [];

    // Prefer a configured API provider if available.
    $hasTavily = defined('AI_TAVILY_API_KEY') && AI_TAVILY_API_KEY !== '';
    if ($provider === 'tavily' || ($provider === 'auto' && $hasTavily)) {
        try {
            $res = ymdep_ai_search_tavily($q, $max);
            if ($res) return $res;
        } catch (Throwable $e) {
            error_log('YMDEP AI Tavily error: ' . $e->getMessage());
        }
    }

    // Public authoritative fallbacks.
    try {
        $results = array_merge($results, ymdep_ai_search_wikipedia($q, $max));
    } catch (Throwable $e) {
        error_log('YMDEP AI Wikipedia error: ' . $e->getMessage());
    }
    if (count($results) < $max) {
        try {
            foreach (ymdep_ai_search_ddg($q, $max - count($results)) as $d) $results[] = $d;
        } catch (Throwable $e) {
            error_log('YMDEP AI DuckDuckGo error: ' . $e->getMessage());
        }
    }

    // De-duplicate by url, cap and return.
    $seen = []; $clean = [];
    foreach ($results as $r) {
        $k = md5($r['url'] ?? $r['name']);
        if (isset($seen[$k])) continue;
        $seen[$k] = 1; $clean[] = $r;
    }
    return array_slice($clean, 0, $max);
}