<?php
/**
 * includes/mail_text.php
 * ────────────────────────────────────────────────────────────────────────────
 * Builds a CORRECT plain-text alternative for every YMDEP email.
 *
 * WHY THIS FILE EXISTS — the actual reason Gmail rejected YMDEP mail
 * ────────────────────────────────────────────────────────────────────────────
 * The transport used to build its text/plain part like this:
 *
 *     $altBody = trim(preg_replace('/\s+/', ' ', strip_tags($html)));
 *
 * That is wrong in two separate, provable ways:
 *
 *  1. strip_tags() does NOT remove the CONTENT of a <style> element. The
 *     YMDEP layout puts its whole stylesheet in <head><style>, so every email
 *     was sent with a text/plain part that begins with a raw block of CSS:
 *
 *         body{margin:0;padding:0;background:#F0F4FA;...} .wrap{...} ...
 *
 *  2. strip_tags() also throws away the href of every <a>. The verification
 *     button is an <a>, so the plain-text version of the verification email
 *     contained the words "Confirm My Email" and NO URL AT ALL. The user
 *     literally could not complete registration from a text-only client, and
 *     Gmail received a text/plain part with zero links against a text/html
 *     part with a link — a well-known spam heuristic.
 *
 * On top of that the message was base64 encoded, which hides the body from
 * Gmail's content scanners. Together this is what produced
 * "Your email is flagged as spam or temporarily rejected" / "Message blocked".
 *
 * ymdep_html_to_text() below fixes both: it drops <style>/<script>/<head>
 * entirely, converts block elements to real line breaks, and renders every
 * link as "Label <https://real/url>" so the genuine URL is present in the
 * plain-text part exactly once.
 *
 * No credentials, no output — this file is pure string handling.
 * ────────────────────────────────────────────────────────────────────────────
 */

if (!function_exists('ymdep_normalize_text')) {
    /**
     * Collapse whitespace and tidy a hand-written plain-text body.
     * Keeps paragraph breaks (max one blank line), removes trailing spaces.
     */
    function ymdep_normalize_text(string $text): string {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = str_replace("\t", ' ', $text);
        // Trim trailing spaces on every line (keeps the hard line breaks).
        $text = preg_replace('/[ \t]+$/m', '', $text);
        // 3+ newlines collapse to a single blank line.
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }
}

if (!function_exists('YMDEP_URL_TOKEN')) {
    /**
     * Sentinels used while converting HTML to text.
     * They survive strip_tags() and are swapped for "<url>" only at the very
     * end. The terminator is a control character (not "/") because a URL
     * legitimately contains "//" as in "https://".
     */
    define('YMDEP_URL_TOKEN',  "\x02YMDEPURL\x02");
    define('YMDEP_URL_CLOSE', "\x03");
}

if (!function_exists('ymdep_html_to_text')) {
    /**
     * Render an email HTML document as readable, link-complete plain text.
     *
     * This is the generic fallback used whenever a caller does not supply its
     * own hand-written text version. It is intentionally conservative: it only
     * produces text that is genuinely visible in the HTML part.
     */
    function ymdep_html_to_text(string $html): string {
        if ($html === '') return '';

        // 1) Remove the parts that are never visible content.
        $html = preg_replace('#<head\b[^>]*>.*?</head>#is', '', $html);
        $html = preg_replace('#<style\b[^>]*>.*?</style>#is', '', $html);
        $html = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html);
        $html = preg_replace('#<title\b[^>]*>.*?</title>#is', '', $html);
        // Preheader blocks are display:none — hidden text, never shown.
        $html = preg_replace('#<div[^>]*class="[^"]*\bpreheader\b[^"]*"[^>]*>.*?</div>#is', '', $html);

        // 2) Turn every link into "Label <real url>" so no URL is ever lost.
        //
        // IMPORTANT: the URL is parked behind a sentinel token during
        // processing and only turned into "<url>" at the very END. Writing a
        // literal "<https://…>" here would be silently deleted by the
        // strip_tags() call in step 4, because it looks exactly like a tag —
        // which is precisely how the verification link kept disappearing from
        // the plain-text part.
        $html = preg_replace_callback(
            '#<a\b[^>]*?href\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))[^>]*>(.*?)</a>#is',
            static function (array $m): string {
                $url = trim($m[1] !== '' ? $m[1] : ($m[2] !== '' ? $m[2] : ($m[3] ?? '')));
                // Decode here, not later: the footer buttons use numeric
                // entities for their icons (&#128172; etc). Decoding only in
                // step 4 would leave the raw entity text visible in the
                // plain-text part, because the entity has no surrounding tag.
                $txt = trim((string)preg_replace(
                    '/\s+/',
                    ' ',
                    html_entity_decode(strip_tags($m[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')
                ));
                if ($url === '') return $txt;
                if (stripos($url, 'mailto:') === 0) {
                    $addr = trim(substr($url, 7));
                    return $txt !== '' && strcasecmp($txt, $addr) !== 0
                        ? $txt . ' ' . YMDEP_URL_TOKEN . $addr . YMDEP_URL_CLOSE
                        : YMDEP_URL_TOKEN . $addr . YMDEP_URL_CLOSE;
                }
                if ($txt === '' || strcasecmp($txt, $url) === 0) {
                    return YMDEP_URL_TOKEN . $url . YMDEP_URL_CLOSE;
                }
                return $txt . ' ' . YMDEP_URL_TOKEN . $url . YMDEP_URL_CLOSE;
            },
            $html
        );

        // 3) Block-level elements become real line breaks so the text is
        //    readable instead of one enormous run-on paragraph.
        $html = preg_replace('#<(br|hr)\b[^>]*>#i', "\n", $html);
        $html = preg_replace('#</(p|div|h1|h2|h3|h4|h5|h6|tr|table|li|ul|ol|section|article|header|footer|blockquote)>#i', "\n\n", $html);
        $html = preg_replace('#<(p|div|h1|h2|h3|h4|h5|h6|li|tr|table|ul|ol|section|article|header|footer|blockquote)\b[^>]*>#i', "\n", $html);
        // Table cells read better separated by a space than a newline.
        $html = preg_replace('#</t[dh]>#i', ' | ', $html);

        // 4) Drop the remaining markup, decode entities, normalise whitespace.
        $html = strip_tags($html);
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = preg_replace('/[ \t]+/', ' ', $html);
        $html = preg_replace('/ *\n */', "\n", $html);
        $html = preg_replace("/\n{3,}/", "\n\n", $html);

        // 5) NOW restore the URLs as "<url>" (safe: strip_tags has already run).
        $html = (string)preg_replace(
            '/' . preg_quote(YMDEP_URL_TOKEN . '([^' . YMDEP_URL_CLOSE . ']*)' . YMDEP_URL_CLOSE, '/') . '/',
            '<$1>',
            $html
        );
        // Any leftover sentinel (malformed link) is removed rather than shown.
        $html = str_replace([YMDEP_URL_TOKEN, YMDEP_URL_CLOSE], '', $html);

        return trim($html);
    }
}

if (!function_exists('ymdep_verify_text_has_url')) {
    /**
     * Self-check used by the mail-test tool: does the plain-text part actually
     * contain the URL that the HTML button points at?
     *
     * This is the exact assertion that used to fail, which is why the
     * verification link "did not work" in text-only mail clients.
     */
    function ymdep_verify_text_has_url(string $text, string $url): bool {
        if ($url === '') return false;
        return stripos($text, $url) !== false;
    }
}
