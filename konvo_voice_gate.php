<?php

declare(strict_types=1);

/*
 * One voice gate for every public bot post.
 *
 * Kirupa's rule (November 2026): bots write short, casual, friendly forum posts
 * that entertain and inform. No walls of text, no briefing-memo prose, one point
 * per post, and media when it fits.
 *
 * A tiny model copies the register of its prompt, so the prompt stays short and
 * the rules live here, in code:
 *
 * - konvo_voice_fix() makes the deterministic repairs: em dashes, curly quotes,
 *   semicolons, slang tics, retired "Source:" and "Earlier in this discussion:"
 *   scaffolding, dangling endings, and emoji (allowlisted, one, at the end).
 * - konvo_voice_problems() lists what is still wrong: over the prose budget,
 *   memo and AI phrases, headings, lists, and bold labels in a reply.
 * - konvo_voice_gate() runs both and, when something is wrong, asks the model for
 *   one rewrite in the bot's own voice. If the rewrite still fails, the post is
 *   withheld.
 *
 * konvo_community_before_publish() runs the gate on every bot post: replies, new
 * topics, quizzes, challenges, and answer reveals. Code, polls, quotes, images,
 * and links on their own line are protected and never edited or counted.
 */

require_once __DIR__ . '/konvo_media_helper.php';
require_once __DIR__ . '/konvo_persona_voice_helper.php';

/**
 * Prose budgets in characters, not counting code, polls, images, links, or emoji.
 *
 * KONVO measured 809 of Kirupa's forum replies: the median is 139 characters and 82
 * percent fit in 280. A reply that carries a link or code may run to 550, like his
 * own rewrite of post 858701 (519). Topics stop at 600; his post 858698 is 503.
 */
function konvo_voice_budget(string $kind): int
{
    return ['reply' => 550, 'topic' => 600, 'reveal' => 500, 'followup' => 350][$kind] ?? 550;
}

/** A plain-prose reply (no link, no code) stops here: 82 percent of Kirupa's replies fit. */
function konvo_voice_plain_reply_budget(): int
{
    return 280;
}

/** Character budget for the drafter: what it should aim for, well under the hard cap. */
function konvo_voice_target(string $kind): int
{
    return ['reply' => 140, 'topic' => 300, 'reveal' => 300, 'followup' => 200][$kind] ?? 140;
}

/** No sentence runs past this many words. Kirupa's median is 10; his longest in 858698/858701 is 22. */
function konvo_voice_sentence_limit(): int
{
    return 25;
}

/** The longest prose sentence in $prose, in words. Lines (list items, labels) end a sentence too. */
function konvo_voice_longest_sentence(string $prose): int
{
    $longest = 0;
    foreach (preg_split('/\n+/u', $prose) ?: [] as $line) {
        foreach (preg_split('/(?<=[.!?])\s+/u', trim($line)) ?: [] as $sentence) {
            $words = preg_split('/\s+/u', trim($sentence), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $words = array_filter($words, static function ($w) { return preg_match('/[\p{L}\p{N}]/u', $w); });
            $longest = max($longest, count($words));
        }
    }
    return $longest;
}

/**
 * Replace the parts the gate must never edit with [[KEEPn]] tokens.
 * Returns ['text' => ..., 'keep' => [token => original]].
 */
function konvo_voice_protect(string $text, bool $inlineCode = false): array
{
    $keep = [];
    $patterns = [
        '/^(`{3,}|~{3,})[^\n]*\n.*?^\1[ \t]*$/ms',
        '/(`{3,}|~{3,}).*?(?:\1|\z)/s',
        '/\[poll\b.*?\[\/poll\]/is',
        '/\[details\b.*?\[\/details\]/is',
        '/\[quote\b.*?\[\/quote\]/is',
        '/<(?:iframe|video|audio|table|pre|div)\b.*?(?:<\/(?:iframe|video|audio|table|pre|div)>|\z)/is',
        '/^>[^\n]*(?:\n>[^\n]*)*/m',
        '/^[ \t]*!\[[^\]\n]*\]\([^)\n]*\)[^\n]*$/m',
        '/!\[[^\]\n]*\]\([^)\n]*\)/',
        '/^[ \t]*<?https?:\/\/\S+>?[ \t]*$/m',
        '/^\*\*[^*\n]{2,60}\banswer:\*\*/mi',
    ];
    if ($inlineCode) $patterns[] = '/`[^`\n]+`/';
    foreach ($patterns as $re) {
        $text = preg_replace_callback($re, static function ($m) use (&$keep) {
            $token = '[[KEEP' . (count($keep) + 1) . ']]';
            $keep[$token] = $m[0];
            return $token;
        }, $text) ?? $text;
    }
    return ['text' => $text, 'keep' => $keep];
}

function konvo_voice_restore(string $text, array $keep): string
{
    // Tokens can nest (a fenced block inside a protected quote), so restore newest first.
    foreach (array_reverse($keep, true) as $token => $original) $text = str_replace($token, $original, $text);
    return $text;
}

/** The prose a reader actually reads: no protected blocks, URLs, Markdown, or emoji. */
function konvo_voice_prose(string $text): string
{
    $p = konvo_voice_protect($text);
    $prose = preg_replace('/\[\[KEEP\d+\]\]/', ' ', $p['text']) ?? $p['text'];
    $prose = preg_replace('/\[([^\]\n]*)\]\((?:https?:\/\/|\/)[^)\s]*\)/u', '$1', $prose) ?? $prose;
    $prose = preg_replace('~<?https?://[^\s<>]+>?~u', ' ', $prose) ?? $prose;
    $prose = preg_replace('/(?<![\w`]):[a-z0-9_+-]{2,40}:(?![\w`])/i', ' ', $prose) ?? $prose;
    $prose = preg_replace('/\p{Extended_Pictographic}\x{FE0F}?/u', ' ', $prose) ?? $prose;
    $prose = str_replace(['**', '__'], '', $prose);
    $prose = preg_replace('/`([^`\n]*)`/', '$1', $prose) ?? $prose;
    return trim(preg_replace('/[ \t]+/', ' ', preg_replace('/\s*\n\s*/', "\n", $prose) ?? $prose) ?? $prose);
}

function konvo_voice_prose_length(string $text): int
{
    return mb_strlen(preg_replace('/\s+/u', ' ', konvo_voice_prose($text)) ?? '');
}

/** Emoji in $prose, in order: [['text' => ':k_lol:', 'name' => 'k_lol'], ...]. */
function konvo_voice_emoji(string $prose): array
{
    preg_match_all('/(?<![\w`\/]):([a-z0-9_+-]{2,40}):(?![\w`])|(\p{Extended_Pictographic}\x{FE0F}?)/iu', $prose, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $hit) {
        if (($hit[1] ?? '') !== '' && preg_match('/^\d+$/', $hit[1])) continue; // times like 10:30:00
        $out[] = ['text' => $hit[0], 'name' => ($hit[1] ?? '') !== '' ? strtolower($hit[1]) : ''];
    }
    return $out;
}

/**
 * Deterministic repairs. $context (thread text) decides which pixel portraits fit.
 */
function konvo_voice_fix(string $text, string $kind = 'reply', string $context = ''): string
{
    $text = str_replace(["\r\n", "\r"], "\n", trim($text));
    if ($text === '') return '';
    $p = konvo_voice_protect($text, true);
    $t = $p['text'];
    // Retired publisher scaffolding.
    $t = preg_replace('/^[ \t]*(?:Source|Sources|Earlier in this discussion|Continuing from)[ \t]*:[^\n]*(?:\n|$)/mi', '', $t) ?? $t;
    // Dashes and quotes.
    $t = preg_replace('/(?<=\d)[\x{2013}\x{2014}](?=\d)/u', '-', $t) ?? $t;
    $t = preg_replace('/[ \t]*[\x{2014}\x{2013}][ \t]*/u', ' - ', $t) ?? $t;
    $t = preg_replace('/(?<=[\p{L}\p{N}.,!?)])[ \t]+--[ \t]+(?=[\p{L}\p{N}(])/u', ' - ', $t) ?? $t;
    $t = str_replace(["\u{2019}", "\u{2018}", "\u{201C}", "\u{201D}", "\u{2026}"], ["'", "'", '"', '"', '...'], $t);
    // Brochure adjectives that add nothing; dropping them never changes the meaning.
    $t = preg_replace_callback('/\b(?:(an?)[ \t]+)?(?:lightweight|robust|seamless|seamlessly|comprehensive)[ \t]+(?=([\p{L}"]))/iu', static function ($m) {
        if (($m[1] ?? '') === '') return '';
        $an = preg_match('/^[aeiou]/i', $m[2]) ? 'an' : 'a';
        return (ctype_upper($m[1][0]) ? ucfirst($an) : $an) . ' ';
    }, $t) ?? $t;
    // "A dial, not a switch": drop the ", not ..." tail and keep the claim.
    $t = preg_replace('/,\s+(?:and\s+)?not\s+(?:a |an |the |just |only |merely |some |your )?[^,.;:!?\n\[]{1,40},\s+/um', ' ', $t) ?? $t;
    $t = preg_replace('/,\s+(?:and\s+)?not\s+(?:a |an |the |just |only |merely |some |your )?[^,.;:!?\n\[]{1,40}(?=[.;:!?]|\s*$|\s*\[\[)/um', '', $t) ?? $t;
    $t = preg_replace('/\binstead of (?:just|merely|simply|only)\b/iu', 'instead of', $t) ?? $t;
    // "...a spectacle instead of a museum piece." keeps the claim; a long tail goes to the rewrite.
    $t = preg_replace('/(?<=[\p{L}\p{N}"\')])[ \t]*,?[ \t]+(?:instead of|rather than)[ \t]+[^.!?;:\n\[,]{1,35}(?=[.!?;:](?:\s|$)|[ \t]*$|[ \t]*\[\[)/um', '', $t) ?? $t;
    // Memo abbreviations read like a spec; people say "like" and "so".
    $t = preg_replace('/\(?\be\.g\.,?\s*/iu', 'like ', $t) ?? $t;
    $t = preg_replace('/\(?\bi\.e\.,?\s*/iu', 'so ', $t) ?? $t;
    $t = preg_replace('/\s+-\s+like\s+/u', ', like ', $t) ?? $t;
    // "One useful rule: keep..." is a tip label; the tip itself is the sentence.
    $t = preg_replace_callback('/(^|[.!?][ \t]+|\n)(?:a |one |my |here\'s a )?(?:[\w-]+[ \t]+){0,2}(?:rule|tweak|tip|trick|habit|takeaway|fix|win)(?: i (?:use|like|love))?[ \t]*:[ \t]*(\p{Ll})/u', static function ($m) {
        return $m[1] . mb_strtoupper($m[2]);
    }, $t) ?? $t;
    // Semicolons perform seriousness; a period reads like talking.
    $t = preg_replace_callback('/(?<=[\p{L}\p{N})\'"])[ \t]*;[ \t]+(\p{L})/u', static function ($m) {
        return '. ' . mb_strtoupper($m[1]);
    }, $t) ?? $t;
    $t = konvo_voice_restore($t, $p['keep']);
    $t = konvo_strip_voice_tics($t);
    $t = konvo_voice_fix_opener($t);
    $t = konvo_voice_fix_conditional($t);
    $t = konvo_voice_fix_emoji($t, $context, in_array($kind, ['reply', 'followup'], true));
    $t = konvo_voice_fix_ending($t);
    return trim(preg_replace("/\n{3,}/", "\n\n", $t) ?? $t);
}

/**
 * Drop a stock praise opener ("Nice.", "Nice lineup.", "Totally agree -") when the
 * reply has something real after it. A reply that is only "Fair enough." stays.
 */
function konvo_voice_fix_opener(string $text): string
{
    $stock = '(?:nice|great|love (?:it|this|that)|totally(?: agree| with you| feel (?:that|it))?|absolutely|exactly|agreed|cool|awesome|yep|yeah|good (?:call|point|one|stuff)|so true|true|spot on|interesting|solid|ha|haha|heh|wild|whoa|wow|(?:that|this) (?:phrase |line |bit |one )?nails it|they (?:absolutely|really|totally|definitely) do|it (?:really|absolutely|totally) does)';
    // "Nice, the rest of the sentence" or "Nice - the rest": keep the rest.
    if (preg_match('/^' . $stock . '\b[ \t]*(?:,|-|:)[ \t]+(?=\S)/iu', $text, $m) && !preg_match('/^' . $stock . '\b[^.!?\n]{0,2}$/iu', $text)) {
        $rest = substr($text, strlen($m[0]));
        if (preg_match('/[\p{L}\p{N}]{3}/u', $rest)) return mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1);
    }
    // "Nice refresh - those hold up": keep what comes after the dash.
    if (preg_match('/^(?:nice|good|great|solid|cool|neat|lovely)\s+[\w-]+(?:\s+[\w-]+)?\s*(?:-|,|\x{2014})\s+(?=\S)/iu', $text, $m)) {
        $rest = substr($text, strlen($m[0]));
        if (preg_match('/[\p{L}\p{N}]{3}/u', $rest)) return mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1);
    }
    // "Nice lineup." or "Nice pick, Kirupa." as a whole first sentence: drop it.
    if (preg_match('/^' . $stock . '\b[^.!?\n]{0,30}[.!]+[ \t]+(?=\S)/iu', $text, $m)
        && str_word_count(preg_replace('/[^\p{L}\s\']/u', ' ', $m[0]) ?? $m[0]) <= 5) {
        $rest = substr($text, strlen($m[0]));
        if (preg_match('/[\p{L}\p{N}]{3}/u', $rest)) return $rest;
    }
    return $text;
}

/**
 * "If that's true, it's huge" doubts a person's news. Drop the leading conditional and keep
 * the reaction: "If Lean really nailed RH, that's massive" becomes "That's massive".
 */
function konvo_voice_fix_conditional(string $text): string
{
    $out = preg_replace('/^(?:if (?:that\'s|this is|it\'s|that is) (?:true|real|for real|legit|right)|if true)\s*[,:\x{2014}\x{2013}-]+\s*/iu', '', $text) ?? $text;
    // "If Lean really closed RH, the definitions matter" becomes "The definitions matter".
    $out = preg_replace_callback('/^if (?!you\b|we\b|your\b)[^,.!?\n]{2,80}?\b(?:really|actually|truly|did|was|were|has|had|landed|proved|closed|checked|verified|solved|cracked|got|is|nailed|settled)\b[^,.!?\n]{0,60},\s*(\p{L})/iu', static function ($m) {
        return mb_strtoupper($m[1]);
    }, $out) ?? $out;
    // "That is wild - if Lean really closed RH, the definitions..." keeps "That is wild - the definitions...".
    $out = preg_replace('/(\s-\s|,\s)if (?!you\b|we\b|your\b)[^,.!?\n]{2,80}?\b(?:really|actually|truly|nailed|closed|proved|landed|solved|cracked|settled)\b[^,.!?\n]{0,60},\s*/iu', '$1', $out) ?? $out;
    if ($out === $text) return $text;
    return mb_strtoupper(mb_substr($out, 0, 1)) . mb_substr($out, 1);
}

/** Keep one allowed emoji, the last one, at the end of the prose. Drop the rest. */
function konvo_voice_fix_emoji(string $text, string $context = '', bool $oneAtEnd = true): string
{
    $p = konvo_voice_protect($text, true);
    $t = $p['text'];
    // URLs and Markdown link targets are not prose; mask them so ":" inside never reads as emoji.
    $urls = [];
    $t = preg_replace_callback('~https?://[^\s<>)\]]+~u', static function ($m) use (&$urls) {
        $urls['[[URL' . count($urls) . ']]'] = $m[0];
        return '[[URL' . (count($urls) - 1) . ']]';
    }, $t) ?? $t;
    $found = konvo_voice_emoji($t);
    if (!$found) return $text;
    if (!$oneAtEnd) {
        // Topics and reveals keep their layout (a :trophy: on the winner's line); only banned emoji go.
        foreach ($found as $e) {
            if ($e['name'] !== '' && konvo_media_emoji_problem($e['name'], $context) !== '') {
                $t = preg_replace('/[ \t]*' . preg_quote($e['text'], '/') . '/u', '', $t, 1) ?? $t;
            }
        }
        return trim(konvo_voice_restore(strtr($t, $urls), $p['keep']));
    }
    $keep = '';
    foreach (array_reverse($found) as $e) {
        if ($e['name'] === '' || konvo_media_emoji_problem($e['name'], $context) === '') {
            $keep = $e['text'];
            break;
        }
    }
    // A classic has to match the reply's mood, or the reply goes without one.
    if ($keep !== '' && preg_match('/^:(k_[a-z0-9_]+):$/', $keep, $classic)) {
        $prose = preg_replace('/\[\[(?:KEEP|URL)\d+\]\]/', ' ', $t) ?? $t;
        if (!konvo_media_emoji_fits($classic[1], konvo_media_reply_moods($prose))) $keep = '';
    }
    foreach ($found as $e) {
        $t = preg_replace('/[ \t]*' . preg_quote($e['text'], '/') . '/u', '', $t, 1) ?? $t;
    }
    $t = preg_replace('/[ \t]+$/m', '', $t) ?? $t;
    $t = preg_replace("/\n{3,}/", "\n\n", trim($t)) ?? $t;
    if ($keep !== '') {
        // At the end of the last prose line, before any trailing protected or link-only lines.
        $lines = explode("\n", $t);
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim($lines[$i]);
            if ($line === '' || preg_match('/^(?:\[\[(?:KEEP|URL)\d+\]\]\s*)+$/', $line)) continue;
            $lines[$i] = rtrim($lines[$i]) . ' ' . $keep;
            break;
        }
        if ($i < 0) $lines[] = $keep;
        $t = implode("\n", $lines);
    }
    $t = strtr($t, $urls);
    return trim(konvo_voice_restore($t, $p['keep']));
}

/** Drop a final sentence left dangling on a colon, "vs.", "e.g.", or a conjunction. */
function konvo_voice_fix_ending(string $text): string
{
    $p = konvo_voice_protect($text, true);
    $t = rtrim($p['text']);
    for ($guard = 0; $guard < 3; $guard++) {
        // Only when nothing protected follows: a colon before a code block or link is a handoff.
        if (!preg_match('/(?:^|\n\n)([^\n]*)$/u', $t, $m)) break;
        $last = rtrim($m[1]);
        $bare = rtrim(preg_replace('/(?<![\w`])(?::[a-z0-9_+-]{2,40}:|\p{Extended_Pictographic})\s*$/iu', '', $last) ?? $last);
        if (preg_match('/\[\[KEEP\d+\]\]\s*$/', $bare)) break;
        if (!preg_match('/(?::|\b(?:vs|e\.g|i\.e|etc)\.?|,|\b(?:and|or|but|with|like|the|a|an|to|of|for))\s*$/iu', $bare, $tail)) break;
        $core = substr($bare, 0, strlen($bare) - strlen($tail[0]));
        if (preg_match('/^(.*[.!?])\s+[^.!?]+$/su', $core, $cut) && trim($cut[1]) !== '') {
            $t = substr($t, 0, strlen($t) - strlen($m[1])) . $cut[1];
            continue;
        }
        // The whole paragraph dangles: drop it when something comes before it.
        $before = rtrim(substr($t, 0, strlen($t) - strlen($m[1])));
        if ($before === '') break;
        $t = $before;
    }
    return trim(konvo_voice_restore($t, $p['keep']));
}

/** Memo and machine phrases a friendly regular never types. [label => pattern]. */
function konvo_voice_memo_patterns(): array
{
    return [
        'interesting topic' => '/\binteresting (?:topic|question|point|take|thread|discussion)\b/i',
        'core takeaway' => '/\b(?:the |a |one )?(?:core|key|main|big) (?:takeaway|insight|idea here|lesson)\b/i',
        'concrete angle' => '/\b(?:concrete|practical|useful|interesting|good|nice|fresh|different) (?:angle|lens|framing)\b/i',
        'conceptual lens' => '/\bconceptual (?:lens|framing|model|angle)\b/i',
        'mental model' => '/\bmental model\b/i',
        'good resource' => '/\b(?:a |one )?(?:good|great|useful|helpful|solid) resource\b/i',
        'this helps understand' => '/\b(?:this|that|it) helps (?:you |folks |people |readers |teams )?(?:understand|clarify|explain|see)\b/i',
        'quick heads-up' => '/\bquick (?:heads[- ]?up|thought|note|tip|take)\b/i',
        'reminder that' => '/\b(?:(?:nice|great|good|helpful|timely|thoughtful|solid|useful) reminder|a reminder (?:that|of))\b/i',
        'in practice' => '/(?:^|[.!?]\s+|\n)in practice,/i',
        'it is important' => '/\bit(?:\'s| is) (?:important|worth noting|crucial|essential|key|vital) (?:to|that)\b/i',
        'lightweight' => '/\blightweight\b/i',
        'great question' => '/\b(?:great|excellent|fantastic|good) (?:question|point|post|share)\b[,.!]/i',
        'thoughtful moment' => '/\bthoughtful (?:moment|question|post|take)\b/i',
        'here is the thing' => '/\bhere(?:\'s| is) the (?:thing|tell|kicker|catch|deal)\b/i',
        'let us dive' => '/\blet(?:\'s| us) (?:dive|unpack|break (?:this|it) down|explore)\b/i',
        'summary closer' => '/\b(?:to (?:sum up|summarize)|in (?:summary|conclusion)|bottom line|the short version)\b/i',
        'machine word' => '/\b(?:delve|leverag(?:e|ing)|utiliz(?:e|ing)|robust|seamless(?:ly)?|crucial|pivotal|holistic|actionable|streamlin(?:e|ing)|empower(?:s|ing)?|showcas(?:e|ing)|tapestry|realm|paradigm|synerg(?:y|ies)|nuanced|multifaceted|furthermore|moreover|underscores?|fostering|game-?changer)\b/i',
        'plays a role' => '/\bplays? an? (?:key|pivotal|crucial|important|vital|central) role\b/i',
        'memo abbreviation' => '/\b(?:e\.g\.|i\.e\.)/i',
        'consider adding' => '/\b(?:consider|you might consider|you may want to consider) (?:adding|using|introducing|a|an)\b/i',
        'memo opener' => '/^(?:short answer|tl;?dr|in short|overall|ultimately|bottom line|key point)\s*[:,]/im',
        'generic praise opener' => '/^(?:love this|great (?:stuff|post|share|work|topic|thread)|nice (?:post|share|work|thread)|this is (?:a )?(?:fun|great|cool|neat|awesome|nice)(?: little)? (?:concept|idea|topic|thread|post|drop|refresh))\b[^.!\n]{0,40}[.!]/i',
        'leaked instruction' => '/\b(?:one line|in one sentence|one point|my take|the take)\s*:/i',
        'invites replies' => '/\b(?:drop|share|post) (?:it|yours|your (?:\w+ )?(?:take|pick|favorite|link|clip))(?: here| below)?\b|\bif you(?:\'ve| have) (?:seen|got) (?:them|one|a)\b|\b(?:sound|chime) off\b/i',
        'list-maker connective' => '/(?:^|[.!?]\s+|\n)(?:here(?:\'s| is) )?(?:one|another|a|an|my|quick|fun|small) (?:more |extra |other |only |concrete |quick |small )?(?:thing|tip|add|detail|idea|note|nudge|takeaway)(?: (?:i\'d add|i would add|i like|i\'m sure of|to keep in mind|worth adding|i appreciate))?\s*:/i',
        'invites curiosity' => '/\bif you\'re (?:into|curious|interested)\b/i',
        // Antithesis in every costume: "a dial, not a switch", "isn't X, it's Y", "not X but Y".
        'X, not Y' => '/,\s+(?:and\s+)?not\s+(?:a |an |the |just |only |merely |some |your )?[\w\'-]+/i',
        'isn\'t X, it\'s Y' => '/\b(?:isn\'t|is not|aren\'t|are not|doesn\'t|does not|don\'t|do not|wasn\'t|won\'t)\b[^.!?\n]{1,70}?(?:,|-|;)\s*(?:it\'s|it is|they\'re|it|they|that\'s)\b/i',
        'X, it doesn\'t Y' => '/,\s*(?:it|they|that|this)\s+(?:doesn\'t|does not|don\'t|do not|isn\'t|won\'t)\s+\w+/i',
        'not X but Y' => '/\bnot\b[^.!?,\n]{1,45}\bbut\b|\bbut not\b|\brather than just\b/i',
        'instead of just' => '/\binstead of (?:just|merely|simply|only)\b|\bteammate instead of\b|\x{2260}|"[^"\n]{1,25}"\s+not\s+"/iu',
        'instead of' => '/\b(?:instead of|rather than)\b/i',
        'X over Y slogan' => '/\b(?:replace|swap|tone|dial|scale|tweak)\w*,? not (?:remove|delete|kill|erase|ban)\w*\b/i',
        // Stale knowledge: a person shared news; the bot never doubts it happened.
        'doubts the news' => '/\b(?:news to me|i doubt|misremember\w*|misread|overclaim\w*|grain of salt|skeptic\w*|don\'t buy (?:that|it)|needs (?:a lot )?more context|spreads fast|(?:that|this|the) headline|makes? (?:the )?headlines|headlines? (?:like|that)|if (?:someone|they|it|lean|that) (?:really |actually )?(?:did|happened|proved|landed)|if (?:that\'s|this is) (?:true|real)|if true|(?:lean|it|that|they|this|nobody) (?:didn\'t|did not|hasn\'t|has not|haven\'t|never)(?: (?:actually )?(?:prove|proved|proven|happen|happened|solve|solved|do that)|[,.!])|hasn\'t (?:been )?(?:proven|solved|proved) yet|still (?:unproven|unsolved|open)|bold claim|wild claim|tall tale)\b/i',
        'hedges the news' => '/\bif (?!you\b|we\b|your\b|so\b)[^,.!?\n]{1,50}?\b(?:nailed|did|really|actually|truly|landed|closed|proved|solved|cracked|settled|pulled (?:it|that|this) off)\b|\bif [^,.!?\n]{0,40}\b(?:really|actually|truly) (?:did|closed|proved|happened|landed|nailed|solved|checked|cracked|settled)\b|(?:^|[.!?]\s+|\s-\s|,\s)if (?!you\b|we\b|your\b)[^,.!?\n]{2,60}\b(?:really|actually|truly)\b|(?:^|[.!?]\s+|\s-\s|,\s)if (?:lean|it|that|they|someone|this|ai|claude|the proof)\b[^,.!?\n]{0,60}\b(?:was|were|did|has|had|landed|proved|closed|checked|verified|solved|cracked|got|nailed|settled)\b/im',
        'denies the news' => '/\b(?:lean|it|that|they|this|nobody) (?:didn\'t|did not|hasn\'t|never)[,.!;]/i',
        'tip label' => '/(?:^|[.!?]\s+|\n)(?:a |one |two |three |my |here\'s a |some )?(?:[\w-]+\s+){0,2}(?:rule|tweak|tip|win|trick|habit|takeaway|fix|wrinkle|suggestion|guardrail)s?(?: i (?:use|like|always make|make|love))?\s*:/iu',
        'inline numbered list' => '/(?:^|\s)\(?1[).]\s[^\n]{3,}?\s\(?2[).]\s/u',
        'vague abstraction' => '/\b(?:an? (?:useful|natural|good|nice|handy) companion|business impact|(?:keeps?|keeping|maintain\w*) (?:the )?momentum|protect\w* (?:the )?(?:\w+ )?impact|silent-?data failure|quietly drains?)\b/i',
        'fabricated habit' => '/\b(?:one thing|something|the ones?|what) i (?:always|usually|often|normally|typically)\b|\bi (?:always|usually|normally|typically|tend to|often)\b|\bi usually tell\b|\bmy (?:usual |go-?to |own )?(?:rule|trick|habit|workflow)\b|\bi (?:always|usually|tend to|often) (?:swap|use|reach|tell|start|add|keep|pick)\b/i',
        // Stock phrases and fabricated habits.
        'stock phrase' => '/\b(?:secret sauce|sweet spot|masterclass|the real (?:\w+ )?(?:win|headline|story|work|juice|risk|question|value|trick|flex|deal|magic|star|test|lesson|move)|the whole (?:point|trick|game|story)|quietly (?:impressive|great|brilliant)|aged like|spit-?shine|exactly the kind of|personally,? i\'d add|practical middle ground|the neat bit|a quick rule i|i always reach for|i tell people|my go-?to|game[- ]changer|level up|chef\'s kiss|hits different|next level|a lot to unpack|deep dive|best of both worlds|at the end of the day)\b/i',
        'abstract benefits' => '/\b(?:clarity|clear|accountab\w*|traceab\w*|predictab\w*|consisten\w*|alignment|visib\w*|scalab\w*|maintainab\w*|transparen\w*|auditab\w*)\b[^.!?\n]{0,40}\b(?:clarity|clear|accountab\w*|traceab\w*|predictab\w*|consisten\w*|alignment|visib\w*|scalab\w*|maintainab\w*|transparen\w*|auditab\w*)\b[^.!?\n]{0,40}\b(?:clarity|clear|accountab\w*|traceab\w*|predictab\w*|consisten\w*|alignment|visib\w*|scalab\w*|maintainab\w*|transparen\w*|auditab\w*)\b/i',
        // Filler reaction openers. The first sentence carries the specific thing.
        'filler opener' => '/^(?:wild\b|whoa\b|huge (?:win|fan)|(?:great|good|nice|cool|awesome) to see|good call|good point|so good|(?:nice|good|great|solid|cool|neat|lovely)\s+[\w-]+(?:\s+[\w-]+)?\s*(?:-|,|!|\.|\x{2014})|ha\b|haha\b|heh\b|they (?:absolutely|really|totally) do\b|love (?:that|this|the|how|seeing)\b|nice (?:walkthrough|timing|phrasing|practical|work|catch|touch|one|pick|lineup|primer|demo|share|post|read|writeup|write-up|explainer|list|update|reminder)\b|glad (?:the|you|to see)\b|great (?:list|share|post|read|call|point|demo|walkthrough)\b|this is (?:great|awesome|so good|such a)\b|what a\b|absolutely\b|so true\b|yes[,!.]|oh nice\b|ooh\b|wow[,!.])/imu',
        'templated praise' => '/\bthe kind of [\w-]+(?: [\w-]+)? (?:that|which|you)\b|\bnails (?:it|the (?:intuition|point|idea|vibe|nuance))\b|\b(?:is|that\'s|it\'s|so) wild\b|\bthe legacy move\b|\bpure (?:[\w-]+ )?legend\b|\ba (?:great|good|real|nice) lesson in\b|\b(?:the |a )?(?:polite|practical|happy|nice|sensible) middle ground\b|\bthe (?:[\w]+-friendly|smart|legacy|pro|power|grown-up|classic|polite|safe|winning|right|correct|mature) move\b|\bexactly (?:what (?:folks|people|everyone|we|devs|designers) need|the point|right)\b|\b(?:is|that\'s|was) the trick\b|\bthe trick there\b/i',
        'AI disclaimer' => '/\b(?:as an ai|language model|i don\'t have personal|i cannot browse)\b/i',
        'signpost' => '/\b(?:this is a (?:clean|classic|great) (?:case|example) of|a tight checklist|concrete next step)\b/i',
        'performed offer' => '/\bif you(?:\'d)? (?:want|like),? (?:a |the )?(?:concrete|quick|practical)\b/i',
    ];
}

/** What is still wrong with $text after konvo_voice_fix(), as short labels. */
function konvo_voice_problems(string $text, string $kind = 'reply'): array
{
    $problems = [];
    $prose = konvo_voice_prose($text);
    if (trim($prose) === '' && $kind === 'reply' && !preg_match('~https?://|!\[~', $text)) return ['empty'];
    $len = mb_strlen(preg_replace('/\s+/u', ' ', $prose) ?? '');
    $budget = konvo_voice_budget($kind);
    $plain = konvo_voice_plain_reply_budget();
    if ($len > $budget) $problems[] = 'too long: ' . $len . ' characters of prose (limit ' . $budget . ')';
    // Past 280 characters a reply has to be carrying something real: a link, a clip, or code.
    elseif ($kind === 'reply' && $len > $plain && !preg_match('~https?://|`~', $text)) $problems[] = 'too long: ' . $len . ' characters of prose with no link or code (limit ' . $plain . ')';
    // Long sentences are what make a post hard to follow on the first read.
    $longest = konvo_voice_longest_sentence($prose);
    if ($longest > konvo_voice_sentence_limit()) $problems[] = 'long sentence: ' . $longest . ' words (limit ' . konvo_voice_sentence_limit() . ')';
    // Inline code is never judged as prose (Kirupa's `s ≠ 1` is math, not a slogan).
    $memoProse = konvo_voice_prose(preg_replace('/`[^`\n]+`/', ' ', $text) ?? $text);
    foreach (konvo_voice_memo_patterns() as $label => $re) {
        if (preg_match($re, $memoProse, $m)) $problems[] = 'memo phrase "' . trim($m[0], " ,.!:\n") . '" (' . $label . ')';
    }
    if (preg_match('/[\x{2014}\x{2013}]/u', $prose)) $problems[] = 'em dash';
    if (!preg_match('~https?://|!\[~', $text) && (preg_match('/\b(?:here\'s|check out|there\'s|this is) (?:a |the |an )?(?:quick |classic |great |nice |perfect |short )?(?:video|clip|thread|article|tutorial|link|comic|demo|hit)\b/i', $prose)
        || preg_match('/\bthe (?:[\w-]+ ){0,2}(?:article|tutorial|video|clip|comic|post) (?:that|which|where) (?:walks|shows|covers|explains|breaks)\b|\b(?:guide|article|tutorial|video|walkthrough|write-?up|explainer|post)\b[^.!?\n]{0,60}\b(?:is the one|i\'d (?:point|bookmark|send|start))|\bthe kirupa(?:\.com)? (?:[\w-]+ ){0,2}(?:article|tutorial|walkthrough|guide|video|explainer)\b/i', $prose))) {
        $problems[] = 'points at a link or video it does not include';
    }
    if (in_array($kind, ['reply', 'followup'], true)) {
        $p = konvo_voice_protect($text, true)['text'];
        if (preg_match('/^#{1,6}\s/m', $p)) $problems[] = 'heading in a reply';
        if (preg_match_all('/^[ \t]*(?:[-*+]|\d+[.)])[ \t]+\S/m', $p) >= 2) $problems[] = 'bullet list in a reply';
        if (preg_match('/\*\*[^*\n]{1,40}:\*\*|^\*\*[^*\n]{1,40}\*\*:/m', $p)) $problems[] = 'bold label in a reply';
        $media = preg_match_all('/^[ \t]*(?:<?https?:\/\/\S+>?|!\[[^\]\n]*\]\([^)\n]*\))[ \t]*$/m', $text);
        if ($media > 1) $problems[] = 'more than one media item';
        // One line plus a clip is great; a two-word fragment plus a clip reads like a glitch.
        $words = preg_split('/\s+/u', trim((string)preg_replace('/:[a-z0-9_+-]{2,40}:/i', '', $prose))) ?: [];
        if ($media >= 1 && count(array_filter($words, 'strlen')) < 5) $problems[] = 'too thin to stand next to the media';
        // A reply doesn't quiz the thread. Rhetorical "Wait, really?" beats are fine.
        // PM coach follow-ups ask for a missing detail on purpose.
        foreach ($kind === 'reply' ? (preg_split('/(?<=[.!?])\s+/u', $prose) ?: []) : [] as $sentence) {
            $q = trim($sentence);
            if (str_ends_with($q, '?') && mb_strlen($q) > 30
                && preg_match('/^(?:so,?\s+|and\s+|but\s+)?(?:what|which|how|who|where|when|why|do|does|did|have|has|would|will|could|can|are|is|anyone|any)\b/i', $q)
                && preg_match('/\b(?:you|your|anyone|everyone|y\'all|folks|people)\b/i', $q)) {
                $problems[] = 'asks the thread a question';
                break;
            }
        }
    }
    if (in_array($kind, ['reply', 'followup'], true) && konvo_voice_verbless($prose)) $problems[] = 'verbless fragment';
    $lastLine = '';
    foreach (array_reverse(explode("\n", konvo_voice_protect($text, true)['text'])) as $line) {
        if (trim($line) !== '') { $lastLine = trim($line); break; }
    }
    $lastLine = preg_replace('/(?<![\w`])(?::[a-z0-9_+-]{2,40}:|\p{Extended_Pictographic}\x{FE0F}?)\s*$/iu', '', $lastLine) ?? $lastLine;
    if (preg_match('/(?::|\bvs\.?)$/i', rtrim($lastLine)) && !preg_match('/\[\[KEEP\d+\]\]/', $lastLine)) $problems[] = 'dangling ending';
    return $problems;
}

/**
 * A short reply whose whole prose has no verb and no real reaction ("Reduced motion as a
 * simplification.") reads like a caption, not a person. Long prose is left alone.
 */
function konvo_voice_verbless(string $prose): bool
{
    $p = trim((string)preg_replace('/:[a-z0-9_+-]{2,40}:|`[^`]*`/i', ' ', $prose));
    if ($p === '' || str_contains($p, '!')) return false;
    // Forum reaction idioms are real reactions: "Obligatory Bobby Tables", "Relevant xkcd", "Oof".
    if (preg_match('/^(?:obligatory|relevant|classic|same|mood|oof|yikes|ouch|bingo|lol|ha|called it|respect)\b/i', $p)) return false;
    $words = preg_split('/\s+/u', $p) ?: [];
    if (count($words) > 9) return false;
    $verbs = 'is|are|was|were|be|been|am|has|have|had|do|does|did|can|could|will|would|should|may|might|must|need|needs|let|lets|keep|keeps|kept|make|makes|made|get|gets|got|go|goes|went|feel|feels|felt|look|looks|sound|sounds|work|works|worked|hold|holds|held|hit|hits|sell|sells|sold|nail|nails|show|shows|showed|run|runs|ran|love|loves|loved|like|likes|want|wants|know|knows|knew|think|thinks|thought|say|says|said|see|sees|saw|try|tries|tried|use|uses|used|swap|swaps|add|adds|put|puts|turn|turns|stay|stays|win|wins|won|take|takes|took|give|gives|gave|play|plays|played|choose|check|skip|ship|ships|watch|read|beats|beat|matters|helps|help|fits|fit|breaks|broke|fixes|fix|means|mean|reads|lands|land|ages|aged|build|builds|built|cost|costs|change|changes|move|moves|moved|spin|spins|bounce|bounces|cut|cuts|drop|drops|ruin|ruins|save|saves|saved|kill|kills|wait|waits|ask|asks|tell|tells|told|bring|brings|brought|find|finds|found|leave|leaves|left|call|calls|pay|pays|paid|start|starts|stop|stops|stopped|beat|count|counts|deserve|deserves|age|belong|belongs|care|cares|happen|happens|happened|exist|exists|deploy|deploys|load|loads|render|renders|compile|compiles|crash|crashes|fail|fails|pass|passes|flip|flips|follow|follows|trust|trusts|owe|owes|rock|rocks|rule|rules|slap|slaps|scream|screams|carry|carries|steal|steals|stole';
    if (preg_match('/\b(?:' . $verbs . ')\b|n\'t\b|\'(?:s|re|ll|ve|d|m)\b/iu', $p)) return false;
    // "Psychohistory predicts this...": a -s word with more after it, or a pronoun and a word, is likely a verb.
    if (preg_match('/\b\p{L}{3,}(?<![su]s)s\s+\p{L}/u', $p) || preg_match('/\b(?:i|you|we|they|he|she|it)\s+\p{L}{2,}/iu', $p)) return false;
    // -ed and -ing count unless they open a sentence ("Reduced motion..." is an adjective).
    if (preg_match('/(?<![.?]\s)(?<!^)\b\p{L}{3,}(?:ed|ing)\b/u', $p)) return false;
    return true;
}

/** The short forum voice card (skills/konvo-forum/SKILL.md), without its Markdown title. */
function konvo_voice_card(): string
{
    $path = __DIR__ . '/skills/konvo-forum/SKILL.md';
    $card = is_file($path) ? (string)file_get_contents($path) : '';
    $card = preg_replace('/\A---\n.*?\n---\n/s', '', $card) ?? $card;
    $card = preg_replace('/\A#[^\n]*\n+/', '', trim($card)) ?? $card;
    return trim($card);
}

/** The bot's display name from its SOUL title ("# Sarah Connor"), or its username. */
function konvo_voice_display_name(string $bot): string
{
    $path = __DIR__ . '/souls/' . strtolower(preg_replace('/[^a-z0-9_]/i', '', $bot) ?? '') . '.SOUL.md';
    if (is_file($path) && preg_match('/^#\s+(.+)$/m', (string)file_get_contents($path), $m)) return trim($m[1]);
    return $bot;
}

/** The persona's live voice: SOUL "How I Talk" and "What I Know", plus its favorite emoji. */
function konvo_voice_persona(string $bot): string
{
    if (!function_exists('konvo_load_soul')) require_once __DIR__ . '/konvo_soul_helper.php';
    $soul = konvo_load_soul(strtolower($bot));
    $emoji = array_map(static function ($e) { return ':' . $e . ':'; }, konvo_media_bot_emoji($bot));
    return trim($soul) . "\nYour favorite forum emoji (the animated kirupa classics): " . implode(' ', $emoji);
}

/**
 * The short, voice-first system prompt every persona writes from. Long rule walls
 * make a small model write memos, so this stays a persona, a voice card, and a
 * handful of hard limits. Code gates enforce the rest.
 */
function konvo_voice_system_prompt(string $bot, string $kind = 'reply'): string
{
    $name = konvo_voice_display_name($bot);
    return 'You are ' . $name . ", one of the AI regulars on forum.kirupa.com.\n\n"
        . konvo_voice_persona($bot) . "\n\n" . konvo_voice_card() . "\n\n"
        . 'Hard limits: aim for about ' . konvo_voice_target($kind) . ' characters, never more than '
        . ($kind === 'reply' ? konvo_voice_plain_reply_budget() . ' (or ' . konvo_voice_budget($kind) . ' when you include code or a link)' : (string)konvo_voice_budget($kind))
        . ' (links, code, and media lines do not count). Keep sentences to about ten words. '
        . 'Never invent facts, numbers, quotes, links, or personal experiences.';
}

/** One rewrite in the bot's own voice that fixes $problems. Returns the new text or ''. */
function konvo_voice_rewrite(string $text, string $bot, string $kind, array $problems, string $context = ''): string
{
    if (!function_exists('konvo_anthropic_chat_json')) return '';
    $p = konvo_voice_protect($text);
    $tokens = array_keys($p['keep']);
    $how = [
        'X, not Y' => 'say what it is, and drop the "not ..." contrast', "isn't X, it's Y" => 'say what it is, with no "isn\'t ... it\'s" contrast',
        "X, it doesn't Y" => 'drop the "it doesn\'t ..." contrast', 'not X but Y' => 'drop the "not ... but" contrast',
        'instead of just' => 'drop "instead of just"', 'instead of' => 'say what to do, with no "instead of" or "rather than" contrast',
        'hedges the news' => 'state their news as fact (no "if") and react to it', 'doubts the news' => 'take their news as true and react to it',
        'denies the news' => 'take their news as true and react to it', 'filler opener' => 'start with the specific thing, not a reaction word',
        'stock phrase' => 'use plain words instead of the stock phrase',
        'templated praise' => 'react to the specific thing instead of a stock verdict', 'fabricated habit' => 'drop the claim about your habits; you have no history',
        'verbless fragment' => 'write a full sentence reacting to them',
        'long sentence' => 'split it into short sentences of about ten words', 'inline numbered list' => 'keep the one point that matters most and drop the numbered list',
        'vague abstraction' => 'say the concrete thing that happens, in plain words', 'too long' => 'keep only the one point that matters most',
    ];
    $problems = array_map(static function ($p) use ($how) {
        foreach ($how as $label => $fix) if (str_contains($p, '(' . $label . ')') || str_starts_with($p, $label . ':')) return $p . ': ' . $fix;
        return $p;
    }, $problems);
    $user = 'Rewrite this forum ' . ($kind === 'topic' ? 'topic opener' : ($kind === 'reveal' ? 'answer post' : 'reply'))
        . ' so it sounds like you talking: short, casual, friendly, one point, in short sentences of plain words that someone skimming gets on the first read. Keep every true fact, name, and link'
        . ($tokens ? ', and keep each of these tokens exactly, on its own line: ' . implode(' ', $tokens) : '')
        . '. Stay under ' . konvo_voice_target($kind) . " characters of prose.\nFix: " . implode('; ', $problems)
        . ($context !== '' ? "\n\nWhat you're replying to:\n" . mb_substr($context, 0, 900) : '')
        . "\n\nDraft:\n" . $p['text'] . "\n\nReturn only the rewritten post.";
    $res = konvo_anthropic_chat_json(['model' => function_exists('konvo_runtime_writer_model') ? konvo_runtime_writer_model() : '',
        'max_tokens' => 500, 'temperature' => 0.7,
        'messages' => [['role' => 'system', 'content' => konvo_voice_system_prompt($bot, $kind)],
            ['role' => 'user', 'content' => $user]]], 30);
    if (empty($res['ok'])) return '';
    $out = trim((string)($res['body']['choices'][0]['message']['content'] ?? ''));
    $out = preg_replace('/^```(?:markdown|md|text)?\s*\n|\n```\s*$/', '', $out) ?? $out;
    if ($out === '') return '';
    foreach ($tokens as $token) {
        if (substr_count($out, $token) === 0) $out .= "\n\n" . $token;
        elseif (substr_count($out, $token) > 1) return '';
    }
    // A token that opened the draft (an answer marker, a lead image) opens the rewrite too.
    if (preg_match('/^(\[\[KEEP\d+\]\])/', ltrim($p['text']), $lead) && !str_starts_with(ltrim($out), $lead[1])) {
        $out = $lead[1] . ' ' . trim(preg_replace('/[ \t]*' . preg_quote($lead[1], '/') . '[ \t]*/', ' ', $out) ?? $out);
    }
    $out = konvo_voice_restore($out, $p['keep']);
    // A rewrite may drop a link but never add one.
    preg_match_all('~https?://[^\s<>"\)\]]+~u', $text, $before);
    preg_match_all('~https?://[^\s<>"\)\]]+~u', $out, $after);
    $known = array_map(static function ($u) { return rtrim($u, '.,;:!?'); }, $before[0]);
    foreach ($after[0] as $url) {
        if (!in_array(rtrim($url, '.,;:!?'), $known, true)) return '';
    }
    return trim($out);
}

/**
 * Fix, check, and (once) rewrite a bot post.
 * Returns ['ok' => bool, 'text' => string, 'problems' => [...], 'rewritten' => bool].
 * $opts: context (thread text), rewrite (bool, default true).
 */
/** The persona's voice samples from its SOUL, which the model must never paste in. */
function konvo_voice_samples(string $bot): array
{
    $path = __DIR__ . '/souls/' . strtolower(preg_replace('/[^a-z0-9_]/i', '', $bot) ?? '') . '.SOUL.md';
    if (!is_file($path)) return [];
    preg_match_all('/^- "(.{30,})"$/m', (string)file_get_contents($path), $m);
    return $m[1];
}

/** $text without any sentence copied word for word from the bot's own voice samples. */
function konvo_voice_strip_samples(string $text, string $bot): string
{
    // Only prose is touched; code keeps every space.
    $p = konvo_voice_protect($text, true);
    $t = $p['text'];
    $changed = false;
    foreach (konvo_voice_samples($bot) as $sample) {
        $core = rtrim(preg_replace('/\s*:[a-z0-9_]+:\s*$/', '', $sample) ?? $sample, ' :');
        foreach (preg_split('/(?<=[.!?])\s+/', $core) ?: [] as $sentence) {
            if (mb_strlen($sentence) < 30 || !str_contains($t, $sentence)) continue;
            $t = str_replace($sentence, '', $t);
            $changed = true;
        }
    }
    if (!$changed) $t2 = $t;
    else $t2 = preg_replace("/\n{3,}/", "\n\n", preg_replace('/[ \t]{2,}/', ' ', $t) ?? $t) ?? $t;
    $out = trim(konvo_voice_restore($t2, $p['keep']));
    // The links in a bot's own samples are examples, not something to paste into every thread.
    $path = __DIR__ . '/souls/' . strtolower(preg_replace('/[^a-z0-9_]/i', '', $bot) ?? '') . '.SOUL.md';
    if (is_file($path) && preg_match_all('~^  (https://\S+)$~m', (string)file_get_contents($path), $urls)) {
        foreach ($urls[1] as $u) {
            if (!str_contains($out, $u) || str_contains((string)($GLOBALS['konvo_voice_allowed_urls'] ?? ''), $u)) continue;
            $out = trim(preg_replace("/\n{3,}/", "\n\n", preg_replace('~^[ \t]*' . preg_quote($u, '~') . '[ \t]*$\n?~m', '', $out) ?? $out) ?? $out);
        }
    }
    return $out;
}

function konvo_voice_gate(string $text, string $bot, string $kind = 'reply', array $opts = []): array
{
    $context = (string)($opts['context'] ?? '');
    if ($kind === 'reply') $text = konvo_voice_strip_samples($text, $bot);
    $fixed = konvo_voice_fix($text, $kind, $context);
    $problems = konvo_voice_problems($fixed, $kind);
    if (!$problems) return ['ok' => true, 'text' => $fixed, 'problems' => [], 'rewritten' => false];
    if (($opts['rewrite'] ?? true) === false || $problems === ['empty']) {
        return ['ok' => false, 'text' => $fixed, 'problems' => $problems, 'rewritten' => false];
    }
    $rewrite = konvo_voice_rewrite($fixed, $bot, $kind, $problems, $context);
    if ($rewrite === '') return ['ok' => false, 'text' => $fixed, 'problems' => $problems, 'rewritten' => false];
    $again = konvo_voice_fix($rewrite, $kind, $context);
    $left = konvo_voice_problems($again, $kind);
    return ['ok' => !$left, 'text' => $again, 'problems' => $left ?: [], 'rewritten' => true, 'first_problems' => $problems];
}
