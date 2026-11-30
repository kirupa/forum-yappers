<?php

/*
 * Shared link formatting.
 *
 * Posts should link the destination's title, not paste a raw URL:
 *   [Debounce Click Counter](https://forum.kirupa.com/t/.../682928)
 * rather than
 *   https://forum.kirupa.com/t/coding-challenge-2-debounce-click-counter/682928/2
 *
 * Two entry points:
 *   konvo_markdown_link()      - build one link when the title is known (or resolvable)
 *   konvo_linkify_bare_urls()  - deterministic cleanup pass over generated text
 */

declare(strict_types=1);

if (!function_exists('konvo_link_title_cache_path')) {
    function konvo_link_title_cache_path(): string
    {
        $dir = __DIR__ . '/.konvo_state';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        return $dir . '/link_titles.json';
    }
}

if (!function_exists('konvo_link_title_cache')) {
    function konvo_link_title_cache(?array $set = null): array
    {
        static $cache = null;
        if ($set !== null) {
            $cache = $set;
            $json = json_encode($cache, JSON_UNESCAPED_SLASHES);
            if (is_string($json)) {
                $path = konvo_link_title_cache_path();
                $tmp = $path . '.tmp.' . getmypid();
                if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
                    if (!@rename($tmp, $path)) @unlink($tmp);
                }
            }
            return $cache;
        }
        if (is_array($cache)) return $cache;
        $raw = @file_get_contents(konvo_link_title_cache_path());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        $cache = is_array($d) ? $d : array();
        return $cache;
    }
}

/**
 * Human-readable fallback derived from the URL itself, used when the page has
 * no usable title. "coding-challenge-2-debounce-click-counter" becomes
 * "Coding Challenge 2 Debounce Click Counter".
 */
if (!function_exists('konvo_title_from_url')) {
    function konvo_title_from_url(string $url): string
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        $path = trim($path, '/');
        if ($path === '') {
            $host = (string)parse_url($url, PHP_URL_HOST);
            return $host !== '' ? preg_replace('/^www\./i', '', $host) : '';
        }
        $parts = array_values(array_filter(explode('/', $path)));
        // Trailing numeric ids (Discourse post numbers, topic ids) are not titles.
        while ($parts !== array() && preg_match('/^\d+$/', (string)end($parts))) {
            array_pop($parts);
        }
        if ($parts === array()) return '';
        $slug = (string)end($parts);
        $slug = preg_replace('/\.(htm|html|php|md|txt)$/i', '', $slug) ?? $slug;
        $slug = str_replace(array('_', '-', '+'), ' ', $slug);
        $slug = trim(preg_replace('/\s+/', ' ', $slug) ?? $slug);
        if ($slug === '' || preg_match('/^\d+$/', $slug)) return '';
        return ucwords($slug);
    }
}

/**
 * Fetch the destination's <title>. Cached, short timeout, and never fatal:
 * a link with a slug-derived title is far better than a failed post.
 */
if (!function_exists('konvo_fetch_page_title')) {
    function konvo_fetch_page_title(string $url, int $timeout = 6): string
    {
        $cache = konvo_link_title_cache();
        $key = md5($url);
        if (isset($cache[$key])) return (string)$cache[$key];

        $title = '';
        if (function_exists('curl_init') && preg_match('#^https?://#i', $url)) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_USERAGENT => 'konvo-link-helper/1.0',
                CURLOPT_RANGE => '0-40000', // the <title> lives near the top
            ));
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if (is_string($body) && $status >= 200 && $status < 400) {
                if (preg_match('#<title[^>]*>(.*?)</title>#is', $body, $m)) {
                    $t = html_entity_decode((string)$m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $t = trim(preg_replace('/\s+/', ' ', $t) ?? $t);
                    // Drop trailing site branding: "Some Article | Site Name"
                    $t = preg_replace('/\s*[|\x{2013}\x{2014}]\s*[^|]{2,40}$/u', '', $t) ?? $t;
                    $title = trim($t);
                }
            }
        }

        if ($title === '') $title = konvo_title_from_url($url);
        $cache[$key] = $title;
        if (count($cache) > 400) $cache = array_slice($cache, -400, 400, true);
        konvo_link_title_cache($cache);
        return $title;
    }
}

if (!function_exists('konvo_clean_link_text')) {
    function konvo_clean_link_text(string $title): string
    {
        $t = trim(preg_replace('/\s+/', ' ', $title) ?? $title);
        // Square brackets would break the markdown link.
        $t = str_replace(array('[', ']'), array('(', ')'), $t);

        // Aggregator headlines are long and get cut mid-phrase ("...continue as
        // an"). Prefer a clause boundary, then a word boundary, and never slice
        // through a word.
        $max = 62;
        if (mb_strlen($t) > $max) {
            $head = mb_substr($t, 0, $max);
            $cut = '';
            foreach (array(': ', ' - ', ', ') as $sep) {
                $pos = mb_strrpos($head, $sep);
                if ($pos !== false && $pos >= 24) {
                    $cut = rtrim(mb_substr($head, 0, $pos), " ,-:");
                    break;
                }
            }
            if ($cut === '') {
                $sp = mb_strrpos($head, ' ');
                $cut = ($sp !== false && $sp >= 24) ? mb_substr($head, 0, $sp) : $head;
            }
            $t = rtrim($cut, " ,;:-") . '...';
        }
        return trim($t);
    }
}

/**
 * Build [Title](url). Falls back to the bare URL only when no title can be
 * derived at all, since a link with no text is worse than a visible URL.
 */
if (!function_exists('konvo_markdown_link')) {
    function konvo_markdown_link(string $url, string $title = '', bool $allowFetch = true): string
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) return $url;

        $title = konvo_clean_link_text($title);
        if ($title === '') $title = konvo_clean_link_text(konvo_title_from_url($url));
        if ($title === '' && $allowFetch) $title = konvo_clean_link_text(konvo_fetch_page_title($url));
        if ($title === '') return $url;

        return '[' . $title . '](' . $url . ')';
    }
}

/**
 * Convert bare URLs in generated text into titled markdown links.
 *
 * Skips fenced and inline code, anything already inside a markdown link or an
 * image, and bare-domain mentions. $titleMap lets a caller supply titles it
 * already knows (feed items, article records) so no fetch is needed.
 */
if (!function_exists('konvo_linkify_bare_urls')) {
    function konvo_linkify_bare_urls(string $text, array $titleMap = array(), bool $allowFetch = false): string
    {
        if (trim($text) === '' || stripos($text, 'http') === false) return $text;

        // Protect fenced code blocks and inline code from rewriting.
        $placeholders = array();
        $protect = static function (string $pattern) use (&$text, &$placeholders): void {
            $text = preg_replace_callback($pattern, static function ($m) use (&$placeholders) {
                $token = "\x01KLP" . count($placeholders) . "\x02";
                $placeholders[$token] = $m[0];
                return $token;
            }, $text) ?? $text;
        };
        $protect('/```[\s\S]*?```/');
        $protect('/`[^`\n]+`/');
        // Already-formed markdown links and images.
        $protect('/!?\[[^\]\n]*\]\([^)\s]+\)/');

        $normalized = array();
        foreach ($titleMap as $u => $t) {
            $normalized[rtrim((string)$u, '/')] = (string)$t;
        }

        $text = preg_replace_callback(
            '#(?<![\(\[<])https?://[^\s<>()\[\]]+#i',
            static function ($m) use ($normalized, $allowFetch) {
                $url = rtrim((string)$m[0], '.,;:!?');
                $trailing = substr((string)$m[0], strlen($url));
                // A host with no dot is not a real URL. This happens when an
                // earlier rewrite splits "https://www.example.com/x" across a
                // line break: the leftover "https://www." would otherwise become
                // [www](https://www) and nest inside the real link.
                $host = preg_replace('#^https?://#i', '', $url) ?? $url;
                $host = preg_split('#[/?\#]#', $host)[0] ?? $host;
                if (strpos($host, '.') === false) {
                    return (string)$m[0];
                }
                $known = $normalized[rtrim($url, '/')] ?? '';
                $link = konvo_markdown_link($url, $known, $allowFetch);
                return $link . $trailing;
            },
            $text
        ) ?? $text;

        foreach ($placeholders as $token => $original) {
            $text = str_replace($token, $original, $text);
        }
        return $text;
    }
}

/*
 * Repair URLs that a later rewrite pass chewed up.
 *
 * Reference-article links are appended as text and then travel through the
 * quality-rewrite and rescue passes, which are LLM calls. Those passes treat a
 * URL as prose: they insert spaces after the dots ("kirupa. com"), wrap lines
 * inside the link target, and drop the scheme. The result renders as a broken
 * link. No prompt rule reliably prevents it, so the damage is undone here,
 * after every rewrite and immediately before posting.
 */
if (!function_exists('konvo_repair_mangled_urls')) {
    function konvo_repair_mangled_urls(string $text): string
    {
        if (trim($text) === '') return $text;

        // 0. Flatten degenerate links first. When a URL gets split across lines,
        //    linkify can see a stray fragment like "www." and emit
        //    [www](https://www), which then nests inside the real link and makes
        //    the whole construct unparseable. A target with no dot in its host is
        //    never a real link, so unwrap it back to plain text.
        $text = preg_replace_callback(
            '/\[([^\]\n]{0,40})\]\((https?:\/\/[^)\s\/]*)\)/i',
            static function ($m) {
                $host = $m[2];
                $host = preg_replace('/^https?:\/\//i', '', $host) ?? $host;
                return strpos($host, '.') === false ? $m[1] : $m[0];
            },
            $text
        ) ?? $text;

        // 1. Markdown links: collapse whitespace inside the target, and inside
        //    label text that is itself a bare URL rather than a real title.
        $text = preg_replace_callback(
            '/\[([^\]]*)\]\(([^)]*)\)/s',
            static function ($m) {
                $label = $m[1];
                $target = konvo_repair_url_token($m[2]);
                if (konvo_looks_like_url_text($label)) {
                    // A URL as its own link text is the thing we were asked to
                    // stop doing, so name the destination instead.
                    $title = function_exists('konvo_title_from_url')
                        ? trim((string)konvo_title_from_url($target))
                        : '';
                    $label = $title !== '' ? $title : konvo_repair_url_token($label);
                }
                return '[' . $label . '](' . $target . ')';
            },
            $text
        ) ?? $text;

        // 2. Bare kirupa/www hosts left in prose with a space wedged after the
        //    dot. Only domains are touched, so ordinary sentences ending in a
        //    period keep their spacing.
        $text = preg_replace_callback(
            '/\b((?:https?:\/\/)?(?:www\.\s*)?[A-Za-z0-9-]+)\.\s+(com|net|org|io|dev|htm|html)\b/i',
            static function ($m) {
                return preg_replace('/\s+/', '', $m[1]) . '.' . strtolower($m[2]);
            },
            $text
        ) ?? $text;

        return $text;
    }
}

if (!function_exists('konvo_looks_like_url_text')) {
    function konvo_looks_like_url_text(string $s): bool
    {
        $t = preg_replace('/\s+/', '', $s) ?? $s;
        return (bool)preg_match('/^(https?:\/\/|www\.)/i', $t);
    }
}

if (!function_exists('konvo_repair_url_token')) {
    function konvo_repair_url_token(string $url): string
    {
        // Strip every space and newline the rewrite introduced. A real URL has
        // none, so this cannot damage a well-formed one.
        $u = preg_replace('/\s+/', '', trim($url)) ?? trim($url);
        if ($u === '') return $u;
        // Re-space nothing, but restore the scheme so the link resolves instead
        // of being treated as a relative path by Discourse.
        if (!preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $u) && !str_starts_with($u, '/') && !str_starts_with($u, '#')) {
            if (preg_match('/^(www\.|[A-Za-z0-9-]+\.(com|net|org|io|dev)\b)/i', $u)) {
                $u = 'https://' . $u;
            }
        }
        return $u;
    }
}

if (!function_exists('konvo_is_video_url')) {
    /** Hosts Discourse can embed as a player. */
    function konvo_is_video_url($url)
    {
        $u = trim((string)$url);
        return (bool)preg_match(
            '~^https?://(?:www\.|m\.)?(?:'
            . 'youtube\.com/(?:watch\?|shorts/|embed/|live/)'
            . '|youtu\.be/'
            . '|vimeo\.com/\d'
            . '|dailymotion\.com/video/'
            . '|twitch\.tv/videos/'
            . '|streamable\.com/'
            . '|tiktok\.com/@[^/]+/video/'
            . ')~i',
            $u
        );
    }
}

if (!function_exists('konvo_promote_video_links')) {
    /*
     * Discourse only renders a playable embed when the URL sits bare on a line
     * of its own. The house rule everywhere else is to link a destination's
     * title rather than paste a URL, which is right for articles and exactly
     * wrong for video: it turns a watchable clip into a dead "Watch" link.
     *
     * So video URLs get the opposite treatment, and this runs AFTER
     * konvo_linkify_bare_urls() so it also undoes what that just did.
     *
     * Code spans, block quotes and spoilers are left untouched. Those are the
     * places where someone deliberately does not want the thing to play.
     */
    function konvo_promote_video_links($text)
    {
        $text = (string)$text;
        if (trim($text) === '') return $text;

        $slots = array();
        $stash = function ($chunk) use (&$slots) {
            $t = "\x01KVL" . count($slots) . "\x02";
            $slots[$t] = $chunk;
            return $t;
        };
        foreach (array(
            '/```[\s\S]*?```/',
            '/`[^`\n]*`/',
            '/\[spoiler\][\s\S]*?\[\/spoiler\]/i',
            '/^[ \t]*>.*$/m',
        ) as $pattern) {
            $text = preg_replace_callback($pattern, function ($m) use ($stash) {
                return $stash($m[0]);
            }, $text);
        }

        // Unwrap [label](video-url) down to the bare URL.
        $text = preg_replace_callback(
            '/!?\[[^\]\n]*\]\((https?:\/\/[^)\s]+)\)/',
            function ($m) {
                return konvo_is_video_url($m[1]) ? $m[1] : $m[0];
            },
            (string)$text
        );

        // Then give every video URL a line to itself.
        $lines = explode("\n", (string)$text);
        $rebuilt = array();
        foreach ($lines as $line) {
            $vids = array();
            if (preg_match_all('~https?://[^\s<>\[\]()]+~', $line, $mm)) {
                foreach ($mm[0] as $cand) {
                    // Sentence punctuation must not ride along on the URL: a
                    // trailing "." makes the link 404 and kills the embed.
                    $clean = rtrim($cand, '.,;:!?');
                    if (konvo_is_video_url($clean)) $vids[] = $clean;
                }
            }
            if ($vids === array()) { $rebuilt[] = $line; continue; }
            if (count($vids) === 1 && trim($line) === $vids[0]) { $rebuilt[] = $line; continue; }

            $rest = $line;
            foreach ($vids as $v) $rest = str_replace($v, '', $rest);
            $rest = preg_replace('/[ \t]{2,}/', ' ', $rest);
            // Pulling a URL out of the middle of a sentence leaves debris:
            // "Compare  and ." or a stranded colon. Tidy the seam.
            $rest = preg_replace('/\s+([.,;:!?])/', '$1', (string)$rest);
            // \s+ (not \s*) is load-bearing: without it "at" matches inside
            // "great" and silently eats the end of the sentence.
            $rest = preg_replace('/\s+(?:and|or|at|via|here|watch|see)\b\s*([.,;:]?)\s*$/i', '$1', (string)$rest);
            $rest = rtrim((string)$rest);
            $rest = preg_replace('/[\s,;:-]+$/', '', (string)$rest);
            if (trim((string)$rest) !== '' && preg_match('/[A-Za-z0-9]/', (string)$rest)) {
                // Restore a sentence-ending period if trimming removed it.
                if (!preg_match('/[.!?*_`)\]]$/', (string)$rest)) $rest .= '.';
                $rebuilt[] = $rest;
            }
            foreach ($vids as $v) {
                $rebuilt[] = '';
                $rebuilt[] = $v;
            }
        }
        $text = implode("\n", $rebuilt);

        foreach ($slots as $t => $chunk) $text = str_replace($t, $chunk, $text);

        $text = preg_replace("/[ \t]+\n/", "\n", (string)$text);
        $text = preg_replace("/\n{3,}/", "\n\n", (string)$text);
        return trim((string)$text);
    }
}

/*
 * Remove a link promise that has no link behind it.
 *
 * In general reply mode the model is told "Do not include external links" when no
 * candidate URL was found. It sometimes writes the lead-in anyway -- "I found a
 * related article on kirupa.com that goes deeper into this:" -- and then stops,
 * because it has no URL to give. The reader sees a bot promising a link and
 * delivering nothing.
 *
 * Only a trailing promise is removed, and only when the reply contains no URL at
 * all. A colon-ending line followed by real content (a code block, a list, an
 * actual link) is left alone.
 */
if (!function_exists('konvo_strip_dangling_link_promise')) {
    function konvo_strip_dangling_link_promise(string $text): string
    {
        $t = rtrim($text);
        if ($t === '') return $text;

        // If the reply contains any real link, there is nothing dangling.
        if (preg_match('#https?://#i', $t) || preg_match('/\]\([^)\s]+\)/', $t)) {
            return $text;
        }

        $linkish = '/(link|article|write[- ]?up|tutorial|guide|post|video|resource|read|docs?|documentation|reference)/i';

        // Strip repeatedly: a promise can span two short trailing lines.
        for ($i = 0; $i < 3; $i++) {
            $t = rtrim($t);
            // Last non-empty line.
            $pos = strrpos($t, "\n");
            $last = $pos === false ? $t : substr($t, $pos + 1);
            $lastTrim = trim($last);
            if ($lastTrim === '') break;
            // A promise ends with a colon and mentions something link-shaped.
            if (substr($lastTrim, -1) !== ':' || !preg_match($linkish, $lastTrim)) break;
            $t = $pos === false ? '' : substr($t, 0, $pos);
        }

        $t = rtrim($t);
        // Never return an empty reply; if the promise was the whole post, keep the
        // original and let the caller's own emptiness checks handle it.
        return $t === '' ? $text : $t;
    }
}
