<?php

declare(strict_types=1);

/*
 * Bot replies never end on a question.
 *
 * Kirupa's rule (November 2026): a bot reply ends on its point. No discussion
 * prompts ("Thoughts?", "What do you think?"), no multi-option survey
 * questions, and no offers ("If you want, I can sketch..."). The only
 * exception is a short, genuine request for missing information that is
 * needed to help someone who is stuck ("Can you post the error text?").
 *
 * konvo_closing_question_rule() goes into every reply prompt.
 * konvo_strip_closing_questions() is the deterministic backstop: it drops
 * trailing question sentences and offers from a reply that has something else
 * to say, and leaves code, quotes, and URLs alone.
 * konvo_community_before_publish() runs it on every bot reply.
 */

require_once __DIR__ . '/konvo_article_reply_helper.php';

function konvo_closing_question_rule(): string
{
    return 'REPLY ENDINGS: end on your point, not a question. No "Thoughts?", no "which would you pick", no "if you want, '
        . 'I can...", no "let me know". The one exception: when someone is stuck, ask for the one detail you need, like '
        . '"Can you post the error text?"';
}

/** True when $text (a title plus the post being answered) reads like someone asking for help. */
function konvo_thread_is_help_seeking(string $text): bool
{
    return (bool)preg_match('/\b(?:help|stuck|error|errors|broken|bug|crash(?:es|ing)?|exception|fails?|failing|'
        . 'not\s+working|does\s*n[o\']?t\s+work|won\'?t\s+(?:work|load|run|show)|can\'?t\s+(?:get|figure|make)|'
        . 'how\s+(?:do|can|should|would)\s+i|why\s+(?:does|is|do|did|won\'?t|isn\'?t|doesn\'?t)|issue|problem|fix)\b/iu',
        str_replace(["\u{2019}", "\u{2018}"], "'", $text));
}

/** True when one sentence is a short, direct ask for a detail needed to help. */
function konvo_is_missing_info_ask(string $sentence): bool
{
    $s = trim(konvo_article_reply_prose($sentence));
    if ($s === '' || mb_strlen($s) > 160 || substr_count($s, '?') !== 1) return false;
    $detail = '(?:error|message|log|logs|console|stack|trace|output|code|snippet|markup|html|css|config|screenshot|'
        . 'version|browser|os|url|link|repo|codepen|demo|repro|setup|steps)';
    return (bool)preg_match('/^(?:can|could|would)\s+you\s+(?:please\s+)?(?:post|share|paste|show|send|add|include|'
        . 'drop|link|check|copy)\b[^?]*\b' . $detail . '\b/i', $s)
        || (bool)preg_match('/^(?:what|which)\s+(?:exact\s+)?' . $detail . '\b/i', $s)
        || (bool)preg_match('/^what\s+(?:does|do|did)\s+the\s+' . $detail . '\b/i', $s);
}

/** Why one sentence is a closing question, prompt, or offer, or ''. */
function konvo_closing_sentence_problem(string $sentence): string
{
    $s = trim(konvo_article_reply_prose($sentence));
    if ($s === '') return '';
    $end = preg_replace('/(?:[\s\p{So}\p{Sk}\p{Pe}\p{Pf}"\'*_~]|:[a-z0-9_+-]{2,40}:)+$/iu', '', $s) ?? $s;
    if (preg_match('/\?[!?.]*$/u', $end)) return 'question';
    if (preg_match('/\bif\s+(?:you|anyone|folks|people)(?:\s+all)?(?:\'d|\s+would)?\s+(?:want|like|prefer|are\s+curious|need)\b'
        . '|\b(?:want|like)\s+me\s+to\b|\bhappy\s+to\s+(?:help|explain|walk|dig|go|share|break|expand|sketch|write|put)\b'
        . '|\b(?:i|we)\s+(?:can|could)\s+(?:also\s+)?(?:lay\s+out|walk|break|explain|dig|go\s+(?:deeper|through|over)|compare|'
        . 'share|show|sketch|expand|unpack|talk|put\s+together|write\s+up|follow\s+up|draft|mock\s+up)\b'
        . '|\blet\s+me\s+know\b|\bfeel\s+free\b|\bthoughts\s+welcome\b|\b(?:drop|share)\s+your\b'
        . '|\b(?:curious|keen|interested|love)\s+to\s+(?:hear|know|see)\b|\bcurious\s+(?:what|how|whether|if|which)\b'
        . '|\bwhat\s+do\s+you\s+(?:all\s+)?think\b|\b(?:your|any)\s+thoughts\b|^thoughts\W*$/iu', $s)) {
        return 'offer or discussion prompt';
    }
    return '';
}

/**
 * Drop trailing question sentences, discussion prompts, and offers from $text,
 * plus a lead-in left dangling on a colon. Stops at the first sentence that
 * makes a point. Code blocks, quotes, and anything before them stay untouched.
 * A reply that is nothing but a question is returned as is. When $helpSeeking,
 * a short final ask for a missing detail is kept.
 */
function konvo_strip_closing_questions(string $text, bool $helpSeeking = false): string
{
    $text = trim($text);
    if ($text === '') return $text;
    // Only whole lines after the last code block, quote, image, or tag are eligible.
    // Inline code is masked first so a tag like `<div>` inside backticks never sets the cut.
    $scan = preg_replace_callback('/`[^`\n]*`/', static function ($m) { return str_repeat('x', strlen($m[0])); }, $text) ?? $text;
    $cut = 0;
    if (preg_match_all('/```.*?(?:```|\z)|~~~.*?(?:~~~|\z)|\[quote[^\]]*\].*?\[\/quote\]|^>(?-s:.*)$|!\[[^\]]*\]\([^)]*\)|<[a-z][^>]*>/ims',
        $scan, $m, PREG_OFFSET_CAPTURE)) {
        $last = end($m[0]);
        $lineEnd = strpos($text, "\n", $last[1] + strlen($last[0]));
        $cut = $lineEnd === false ? strlen($text) : $lineEnd;
    }
    $head = substr($text, 0, $cut);
    preg_match('/^\s*/', substr($text, $cut), $gap);
    $sep = $gap[0] !== '' ? $gap[0] : "\n\n";
    $paras = preg_split('/\n{2,}/', trim(substr($text, $cut))) ?: [];
    $paras = array_values(array_filter(array_map('trim', $paras), 'strlen'));
    $removed = false;
    while ($paras) {
        $i = count($paras) - 1;
        $lines = preg_split('/\n/', $paras[$i]) ?: [];
        $lastLine = rtrim((string)array_pop($lines));
        preg_match('/^(\s*(?:[-*+]|\d+[.)])\s+)?(.*)$/su', $lastLine, $parts);
        $sentences = preg_split('/(?<=[.!?…])\s+(?=\S)/u', trim($parts[2])) ?: [];
        // A trailing emoji, symbol, or :shortcode: belongs to the sentence before it.
        while (count($sentences) > 1 && !preg_match('/[\p{L}\p{N}]/u', (string)preg_replace('/:[a-z0-9_+-]{2,40}:/i', '', (string)end($sentences)))) {
            $symbols = array_pop($sentences);
            $sentences[count($sentences) - 1] .= ' ' . $symbols;
        }
        while ($sentences) {
            $tail = (string)end($sentences);
            if ($helpSeeking && !$removed && konvo_is_missing_info_ask($tail)) break 2;
            if (konvo_closing_sentence_problem($tail) !== ''
                || ($removed && preg_match('/:\s*$/u', trim(konvo_article_reply_prose($tail))))) {
                array_pop($sentences);
                $removed = true;
                continue;
            }
            break;
        }
        $rest = trim(implode(' ', $sentences));
        if ($rest !== '') {
            $lines[] = ($parts[1] ?? '') . $rest;
            $paras[$i] = implode("\n", $lines);
            break;
        }
        if ($lines) {
            // That line was all question; keep checking the line above it.
            $paras[$i] = implode("\n", $lines);
            continue;
        }
        array_pop($paras);
    }
    if (!$removed) return $text;
    $out = trim($head . ($head !== '' && $paras ? $sep : '') . implode("\n\n", $paras));
    if (trim(konvo_article_reply_prose($out)) === '' || !preg_match('/[\p{L}\p{N}]/u', konvo_article_reply_prose($out))) {
        // Nothing but the question: leave it for the prompt rules and review to judge.
        return $text;
    }
    return $out;
}

/** Why $text ends on a question, prompt, or offer, or ''. */
function konvo_closing_question_problem(string $text, bool $helpSeeking = false): string
{
    $stripped = konvo_strip_closing_questions($text, $helpSeeking);
    return $stripped !== trim($text) ? 'ends with a question or offer' : '';
}
