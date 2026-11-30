<?php

/*
 * Inline code formatting.
 *
 * Code mentioned in prose should be marked as code:
 *   Write a function findDuplicates(arr) ... should return [2,1].
 * becomes
 *   Write a function `findDuplicates(arr)` ... should return `[2,1]`.
 *
 * Deliberately conservative. Wrapping ordinary English in backticks looks far
 * worse than missing one token, so every pattern here requires a code-ish
 * signal (no space before the paren, digits or quotes or commas inside a
 * bracket, a colon inside braces).
 */

declare(strict_types=1);

/**
 * Split only at line-delimited Markdown fences. Keep source bytes, including
 * whitespace and shorter backtick runs inside a longer fence, unchanged.
 *
 * @return array<array{text:string, code:bool, closed:bool}>
 */
function konvo_code_fence_segments(string $text): array
{
    $segments = [];
    $chunk = '';
    $marker = '';
    foreach (preg_split('/(?<=\n)/', $text) as $line) {
        if ($marker === '') {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})([^\r\n]*)(?:\r?\n)?$/D', $line, $m)
                && ($m[1][0] !== '`' || strpos($m[2], '`') === false)) {
                if ($chunk !== '') $segments[] = ['text' => $chunk, 'code' => false, 'closed' => true];
                $chunk = $line;
                $marker = $m[1];
            } else {
                $chunk .= $line;
            }
        } else {
            $chunk .= $line;
            if (preg_match('/^ {0,3}' . preg_quote($marker[0], '/') . '{' . strlen($marker) . ',}[ \t]*(?:\r?\n)?$/D', $line)) {
                $segments[] = ['text' => $chunk, 'code' => true, 'closed' => true];
                $chunk = '';
                $marker = '';
            }
        }
    }
    if ($chunk !== '') $segments[] = ['text' => $chunk, 'code' => $marker !== '', 'closed' => $marker === ''];
    return $segments;
}

function konvo_code_markdown_rule(): string
{
    return 'CODE: inline code goes in backticks. Multi-line code goes in a fenced block with its language (```js), '
        . 'fences on their own lines. Never leave raw HTML or JS in prose, and never change code characters while '
        . 'tidying prose. In JSON, Markdown goes inside the text fields.';
}

function konvo_fenced_code(string $code, string $language = 'text'): string
{
    preg_match_all('/`+/', $code, $runs);
    $length = 3;
    foreach ($runs[0] as $run) $length = max($length, strlen($run) + 1);
    $fence = str_repeat('`', $length);
    $language = preg_replace('/[^a-z0-9_+#.-]/i', '', $language);
    return $fence . ($language !== '' ? $language : 'text') . "\n" . $code
        . (str_ends_with($code, "\n") ? '' : "\n") . $fence;
}

/**
 * Reject recognizable unfenced source rather than guessing where prose ends.
 * This is a formatting guard, not a parser for every programming language.
 */
function konvo_code_markdown_check(string $text): array
{
    $deny = static function (string $reason): array {
        return ['ok' => false, 'status' => 422, 'error' => 'Code formatting: ' . $reason . ' Publication withheld.'];
    };
    foreach (konvo_code_fence_segments($text) as $segment) {
        if (!$segment['closed']) return $deny('unclosed code fence.');
        if ($segment['code']) continue;
        $prose = $segment['text'];
        $multilineInline = false;
        $prose = preg_replace_callback('/(?<!`)(`+)(?!`)([\s\S]*?)(?<!`)\1(?!`)/',
            static function ($m) use (&$multilineInline) {
                if (strpbrk($m[2], "\r\n") !== false) $multilineInline = true;
                return ' ';
            }, $prose);
        if ($multilineInline) return $deny('multi-line code needs a fenced block, not inline backticks.');
        if (preg_match('/(?:\\\\`){3}|`{3,}|~{3,}/', $prose)) {
            return $deny('code fences must be unescaped and on separate lines.');
        }
        if (strpos($prose, '`') !== false) return $deny('unmatched inline backtick.');
        // Remove links before scanning syntax so URL query parameters are prose.
        $prose = preg_replace('~!?\[[^\]\n]*\]\([^)\s]+\)|https?://[^\s<>]+~', ' ', $prose);
        if (preg_match('~</?[A-Za-z][A-Za-z0-9:-]*(?=[\s/>])[^>]*>~', $prose)) {
            return $deny('HTML source must be inside inline code or a fenced block.');
        }
        $patterns = [
            '/\b(?:const|let|var)\s+[\w$]+\s*=/',
            '/\b(?:function|class)\s+[\w$]+\s*(?:\(|\{)/',
            '/\b(?:document|window|console)\s*\.\s*[\w$]+\s*\(/',
            '/\b[\w$]+(?:\.[\w$]+)+\s*\(/',
            '/=>|===|!==/',
            '/^\s*(?:if|for|while|switch|catch)\s*\(/m',
            '/^\s*(?:async\s+)?def\s+\w+\s*\(/m',
            '/(?:^|[;{}])\s*[\w.$]+\s*=(?!=)/m',
            '/^\s*[\w$]+\([^()\n]*\)\s*;/m',
            '/^\s*(?:return|throw|import|export)\b[^\n]*[;{}]/m',
            '/^\s*[.#][\w-]+\s*\{/m',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $prose)) return $deny('program source outside code markup.');
        }
    }
    return ['ok' => true];
}

function konvo_prepare_code_markdown(string $text): array
{
    $out = '';
    foreach (konvo_code_fence_segments($text) as $segment) {
        // Legacy workers used escaped HTML code wrappers. Convert only those
        // wrappers, never HTML examples already protected by Markdown fences.
        $out .= $segment['code'] ? $segment['text'] : preg_replace_callback(
            '~<pre\b[^>]*>\s*<code\b([^>]*)>([\s\S]*?)</code>\s*</pre>~i',
            static function ($m) {
                preg_match('/\b(?:language|lang)-([a-z0-9_+#.-]+)/i', $m[1], $language);
                return "\n\n" . konvo_fenced_code(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    $language[1] ?? 'text') . "\n\n";
            }, $segment['text']);
    }
    $check = konvo_code_markdown_check($out);
    return $check['ok'] ? ['ok' => true, 'text' => $out] : $check;
}

if (!function_exists('konvo_format_inline_code')) {
    function konvo_format_inline_code(string $text): string
    {
        if (trim($text) === '') return $text;

        $slots = array();
        $stash = static function (string $chunk) use (&$slots): string {
            $token = "\x01KCF" . count($slots) . "\x02";
            $slots[$token] = $chunk;
            return $token;
        };

        // 1. Protect what must never be touched: fenced blocks, existing inline
        //    code, markdown links and images. Links matter most here, since a
        //    link's [label] would otherwise look exactly like an array literal.
        $protected = '';
        foreach (konvo_code_fence_segments($text) as $segment) {
            $protected .= $segment['code'] ? $stash($segment['text']) : $segment['text'];
        }
        $text = $protected;
        foreach (array('/(?<!`)(`+)(?!`)[\s\S]*?(?<!`)\1(?!`)/', '/!?\[[^\]\n]*\]\([^)\s]+\)/') as $pattern) {
            $text = preg_replace_callback($pattern, static function ($m) use ($stash) {
                return $stash($m[0]);
            }, $text) ?? $text;
        }

        // 2. Function calls: name(...) with no space before the paren. English
        //    such as "the piece (see below)" has a space and is left alone.
        $text = preg_replace_callback(
            // A receiver chain ("document.getElementById") stays inside the same span.
            '/(?<![\w`$.])((?:[A-Za-z_$][A-Za-z0-9_$]*\.){0,3}[A-Za-z_$][A-Za-z0-9_$]{1,40})\(([^()\n]{0,90})\)/',
            static function ($m) use ($stash) {
                $name = $m[1];
                $args = $m[2];
                $looksCode = (bool)preg_match('/[A-Z]/', substr($name, 1))   // camelCase
                    || strpos($name, '_') !== false
                    || strpos($name, '$') !== false
                    || $args === ''
                    || (bool)preg_match('/[\d\'"\[\]{}=><.,]/', $args);
                // A run of ordinary words inside the parens means it is prose.
                if ($looksCode && preg_match('/^[A-Za-z]+(?:\s+[A-Za-z]+){2,}$/', trim($args))) {
                    $looksCode = false;
                }
                if (!$looksCode) return $m[0];
                return $stash('`' . $name . '(' . $args . ')`');
            },
            $text
        ) ?? $text;

        // 3. Array literals: need a digit or quote plus a comma, so "[2,1]" and
        //    "['a','b']" qualify while "[see the docs]" does not.
        $text = preg_replace_callback(
            '/(?<![\w`\]])\[([^\[\]\n]{1,70})\](?!\()/',
            static function ($m) use ($stash) {
                $inner = trim($m[1]);
                if ($inner === '') return $m[0];
                $hasData = (bool)preg_match('/[\d\'"]/', $inner);
                $hasComma = strpos($inner, ',') !== false;
                if (!$hasData || !$hasComma) return $m[0];
                if (preg_match('/[A-Za-z]{4,}\s+[A-Za-z]{4,}\s+[A-Za-z]{4,}/', $inner)) return $m[0];
                return $stash('`[' . $m[1] . ']`');
            },
            $text
        ) ?? $text;

        // 4. Object literals: braces containing a colon.
        $text = preg_replace_callback(
            '/(?<![\w`])\{([^{}\n]{1,70})\}/',
            static function ($m) use ($stash) {
                if (strpos($m[1], ':') === false) return $m[0];
                return $stash('`{' . $m[1] . '}`');
            },
            $text
        ) ?? $text;

        // 5. Property and method mentions written bare: .length, .push()
        $text = preg_replace_callback(
            '/(?<![\w`.])\.([A-Za-z_$][A-Za-z0-9_$]{1,30})\b(?!`)/',
            static function ($m) use ($stash) {
                return $stash('`.' . $m[1] . '`');
            },
            $text
        ) ?? $text;

        foreach ($slots as $token => $chunk) {
            $text = str_replace($token, $chunk, $text);
        }
        return $text;
    }
}
