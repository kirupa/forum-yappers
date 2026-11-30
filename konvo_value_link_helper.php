<?php

declare(strict_types=1);

/*
 * Instead of a closing question, a reply adds value.
 *
 * Kirupa's example (November 2026, post 858613): someone says U2 is still great
 * live, and a good reply ties that claim to the performance people always bring
 * up (Bad at Live Aid, 1985), with a link to the official upload on its own line.
 *
 * konvo_add_value_rule() goes into every reply prompt. Links a reply adds that
 * are not already in the thread must pass konvo_verify_reply_links(): a real
 * page (YouTube through oEmbed, anything else through an HTTPS fetch and its
 * <title>) whose title matches both the thread and what the reply says about it.
 * A link that fails is removed, so the reply keeps its concrete detail instead.
 */

function konvo_add_value_rule(): string
{
    return 'ADD VALUE INSTEAD OF ASKING: build on the specific thing they said with a detail you are sure of, or a link '
        . 'to the well-known example people point to (the official video, the classic article, the comic everyone '
        . 'knows), alone on its own line so the forum previews it. Never guess a URL or a video ID. Every new link is '
        . 'checked and removed if it fails, so your sentence has to make sense without it.';
}

/**
 * GET $url with a short timeout. Returns status, body, final URL, and content type.
 * Tests can set $GLOBALS['konvo_link_http_get_override'] to a callable.
 */
function konvo_link_http_get(string $url, int $timeout = 6): array
{
    if (isset($GLOBALS['konvo_link_http_get_override']) && is_callable($GLOBALS['konvo_link_http_get_override'])) {
        return ($GLOBALS['konvo_link_http_get_override'])($url);
    }
    if (!function_exists('curl_init')) return ['status' => 0, 'body' => '', 'url' => $url, 'type' => ''];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_RANGE => '0-60000',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; konvo-bot/1.0; +https://www.kirupa.com)']);
    $body = curl_exec($ch);
    $out = ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : '',
        'url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), 'type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
    unset($ch);
    return $out;
}

/** The YouTube video ID in $url, or ''. */
function konvo_youtube_id(string $url): string
{
    if (preg_match('~^https://(?:www\.|m\.)?youtube\.com/(?:watch\?(?:[^#\s]*&)?v=|shorts/|live/|embed/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])~', $url, $m)
        || preg_match('~^https://youtu\.be/([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])~', $url, $m)) {
        return $m[1];
    }
    return '';
}

function konvo_link_host(string $url): string
{
    return preg_replace('/^www\./', '', strtolower((string)parse_url($url, PHP_URL_HOST))) ?? '';
}

/** Does $url point at a real, public page? Returns ok, title, author, and a reason. */
function konvo_verify_link(string $url): array
{
    static $cache = [];
    if (isset($cache[$url])) return $cache[$url];
    $fail = static function (string $why) use (&$cache, $url): array {
        return $cache[$url] = ['ok' => false, 'title' => '', 'author' => '', 'reason' => $why];
    };
    $host = konvo_link_host($url);
    if (!preg_match('~^https://~i', $url) || $host === '' || filter_var($host, FILTER_VALIDATE_IP)
        || !str_contains($host, '.') || preg_match('/(?:^|\.)(?:localhost|local|internal)$/', $host)) {
        return $fail('not a public https URL');
    }
    $id = konvo_youtube_id($url);
    if ($id !== '' || in_array($host, ['youtube.com', 'm.youtube.com', 'youtu.be'], true)) {
        if ($id === '') return $fail('not a YouTube video');
        $res = konvo_link_http_get('https://www.youtube.com/oembed?format=json&url='
            . rawurlencode('https://www.youtube.com/watch?v=' . $id));
        $data = $res['status'] === 200 ? json_decode((string)$res['body'], true) : null;
        $title = is_array($data) ? trim((string)($data['title'] ?? '')) : '';
        if ($title === '') return $fail('YouTube oEmbed found no such video');
        return $cache[$url] = ['ok' => true, 'title' => $title, 'author' => trim((string)($data['author_name'] ?? '')), 'reason' => ''];
    }
    $res = konvo_link_http_get($url);
    if ($res['status'] !== 200 && $res['status'] !== 206) return $fail('HTTP ' . $res['status']);
    if (konvo_link_host((string)$res['url']) !== $host) return $fail('redirected to another site');
    if ($res['type'] !== '' && !preg_match('~text/html|application/xhtml~i', $res['type'])) return $fail('not a web page');
    if (!preg_match('~<title[^>]*>(.*?)</title>~is', (string)$res['body'], $m)) return $fail('page has no title');
    $title = trim(preg_replace('/\s+/', ' ', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    if ($title === '' || preg_match('/\b(?:404|not\s+found|page\s+not\s+found|error|access\s+denied|just\s+a\s+moment)\b/i', $title)) {
        return $fail('page looks missing or blocked');
    }
    return $cache[$url] = ['ok' => true, 'title' => $title, 'author' => '', 'reason' => ''];
}

/** Distinctive lowercase words in $text: two or more characters with a letter, minus common words. */
function konvo_link_tokens(string $text): array
{
    static $stop = null;
    $stop ??= array_flip(explode(' ', 'the and for with you your that this from are was were has have had its it\'s not but '
        . 'all any can how what why who when where which will just about into over more most some than then them they '
        . 'their there here out our one two new official video videos full watch live music song concert performance tutorial guide introduction www com http https html htm '
        . 'youtube channel episode part best top ever really very also like get got'));
    preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'+#.-]*/u', mb_strtolower(str_replace(["\u{2019}", "\u{2018}"], "'", $text)), $m);
    $out = [];
    foreach ($m[0] as $w) {
        $w = trim($w, ".'-");
        // Light plural folding so "U2s" matches "U2" and "layouts" matches "layout".
        $w = preg_replace('/\'s$/u', '', $w) ?? $w;
        if (mb_strlen($w) > 2 && preg_match('/[^s]s$/u', $w)) $w = mb_substr($w, 0, -1);
        if (mb_strlen($w) < 2 || !preg_match('/\p{L}/u', $w) || isset($stop[$w])) continue;
        $out[$w] = true;
    }
    return array_keys($out);
}

/**
 * Check every link in $raw that is not in $allowed (URLs already in the thread).
 * A new link must be a real page whose title shares a distinctive word with the
 * thread ($context) and with the reply's own words. A failing link is removed:
 * its line if it stood alone, or just the URL inside a sentence or Markdown link.
 * A verified bare URL at the end of a sentence moves to its own line so Discourse
 * oneboxes it. Returns text, verified (url => title), and dropped (url => reason).
 */
function konvo_verify_reply_links(string $raw, array $allowed, string $context): array
{
    $allowed = array_map(static function ($u) { return rtrim((string)$u, '.,;:!?'); }, $allowed);
    $verified = [];
    $dropped = [];
    if (!preg_match_all('~https?://[^\s<>"\)\]]+~u', $raw, $m)) return ['text' => $raw, 'verified' => [], 'dropped' => []];
    $prose = preg_replace('~\(?https?://[^\s<>"\)\]]+\)?~u', ' ', $raw) ?? $raw;
    // Generic words ("understanding", "minutes", "years") can't vouch for a link; a closures
    // video once matched a Copilot CLI thread through them.
    $specific = static function (array $words): array {
        $generic = function_exists('konvo_media_generic_words') ? konvo_media_generic_words() : [];
        return array_values(array_filter($words, static function ($w) use ($generic) {
            return !isset($generic[$w]) && (mb_strlen($w) >= 3 || preg_match('/\d/', $w))
                && !in_array($w, ['understanding', 'minute', 'minutes', 'introduction', 'guide', 'learn', 'learning', 'easy', 'simple', 'how'], true);
        }));
    };
    $replyWords = $specific(konvo_link_tokens($prose));
    $contextWords = $specific(konvo_link_tokens($context));
    foreach (array_unique($m[0]) as $found) {
        $url = rtrim($found, '.,;:!?');
        if (in_array($url, $allowed, true)) continue;
        $check = konvo_verify_link($url);
        if ($check['ok']) {
            $titleWords = $specific(konvo_link_tokens($check['title'] . ' ' . $check['author']));
            if (!array_intersect($titleWords, $contextWords)) $check = ['ok' => false, 'reason' => 'title does not match the thread: ' . $check['title']];
            elseif (!array_intersect($titleWords, $replyWords)) $check = ['ok' => false, 'reason' => 'title does not match what the reply says: ' . $check['title']];
            elseif (function_exists('konvo_media_clip_relevant') && preg_match('~youtube\.com/watch|youtu\.be/~i', $url)
                && !konvo_media_clip_relevant($check['title'] . ' ' . $check['author'], $context)) {
                $check = ['ok' => false, 'reason' => 'clip does not fit the thread: ' . $check['title']];
            }
        }
        if ($check['ok']) {
            $verified[$url] = $check['title'];
            continue;
        }
        $dropped[$url] = $check['reason'];
        $q = preg_quote($url, '~');
        // A lead-in that pointed at the link ends on a colon; close it as a sentence.
        $raw = preg_replace('~:[ \t]*(?:\R[ \t]*)?<?' . $q . '>?[ \t]*(?=\R|\z)~u', '.', $raw) ?? $raw;
        $raw = preg_replace('~^[ \t]*<?' . $q . '>?[ \t]*\R?~mu', '', $raw) ?? $raw;
        $raw = preg_replace('~\[([^\]]*)\]\(' . $q . '\)~u', '$1', $raw) ?? $raw;
        $raw = preg_replace('~\s*\(?' . $q . '\)?~u', '', $raw) ?? $raw;
    }
    foreach (array_keys($verified) as $url) {
        $q = preg_quote($url, '~');
        $raw = preg_replace('~^([^\n]*\S)[ \t]+' . $q . '([.,;!]?)[ \t]*$~mu', "$1\n" . $url, $raw) ?? $raw;
    }
    if ($dropped) $raw = preg_replace("~\n{3,}~", "\n\n", $raw) ?? $raw;
    return ['text' => trim($raw), 'verified' => $verified, 'dropped' => $dropped];
}

/**
 * konvo_verify_reply_links() for the legacy reply pipelines: links already in
 * $threadText and kirupa.com links the pipeline added pass, others are checked.
 */
function konvo_verify_new_reply_links(string $raw, string $threadText): string
{
    preg_match_all('~https?://[^\s<>"\)\]]+~u', $threadText . "\n" . $raw, $m);
    $allowed = array_filter($m[0], static function ($url) use ($threadText) {
        return str_contains($threadText, rtrim($url, '.,;:!?')) || preg_match('~^https?://(?:[a-z0-9-]+\.)*kirupa\.com(?:/|$)~i', $url);
    });
    return konvo_verify_reply_links($raw, array_values($allowed), $threadText)['text'];
}
