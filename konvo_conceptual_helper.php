<?php

declare(strict_types=1);

/*
 * Bot posts are conceptual. Nobody is asked to write code.
 *
 * Kirupa's rule (November 2026): bots may ask people to read code (Spot the
 * Bug, predicting what a quiz snippet does), but never to write, build,
 * implement, or paste it. Every other format asks open-ended, conceptual
 * questions (what, why, which, what would you pick, what breaks), with a
 * diagram when a picture makes the question clearer.
 *
 * konvo_conceptual_post_rule() is prepended to every bot model call through
 * konvo_community_trust_prompt(), so it reaches every generator, persona, and
 * reviewer, and it outranks learned playbook rules and format preferences.
 * konvo_text_asks_for_code() is the deterministic backstop that topic
 * generators run before they post.
 */

function konvo_conceptual_post_rule(): string
{
    return 'CONCEPTUAL POSTS ONLY: never set a coding exercise or ask people to write, build, refactor, or paste code. '
        . 'Questions in topics, quizzes, and challenges ask what, why, or which. A picture beats code when one helps. '
        . 'Reading code is fine: Spot the Bug, quiz snippets, and asking someone for the code they are stuck on.';
}

/**
 * Why $text asks readers to write code, or '' when it doesn't.
 *
 * Run it on bot-authored openers (new topics, challenges, quizzes, bonus
 * rounds), not on replies: a reply that explains "write a function that..."
 * to someone who asked how is fine. Code that the post shows for reading is
 * ignored, except a starter stub, which only exists to be filled in.
 */
function konvo_text_asks_for_code(string $text): string
{
    if (trim($text) === '') return '';
    $fences = array();
    preg_match_all('/```[^\n]*\n(.*?)(?:```|\z)/s', $text, $fences);
    foreach ($fences[1] as $code) {
        if (preg_match('/your\s+code\s+here|^\s*pass\s*$|(?:\/\/|#)\s*TODO\b/mi', (string)$code)) {
            return 'starter stub to fill in';
        }
    }
    $prose = preg_replace('/```.*?(?:```|\z)/s', ' ', $text) ?? $text;
    $prose = str_replace(array("\u{2019}", "\u{2018}"), "'", $prose);
    $t = ' ' . $prose . ' ';

    $obj = '(?:functions?|methods?|class(?:es)?|components?|snippets?|code|programs?|scripts?|stubs?|css|html|'
        . 'selectors?|stylesheets?|custom\s+propert(?:y|ies)|token\s+(?:files?|json|snippets?|blocks?)|helpers?|hooks?|'
        . 'quer(?:y|ies)|regex(?:es)?|loops?|implementations?|solutions?|refactors?|one-liners?)';
    // Strong verbs are always a task. Weak ones only when the sentence isn't a question.
    $strong = '(?:write|implement|code(?:\s+up)?|refactor|rewrite|fill\s+in)';
    $weak = '(?:build|create|define|complete|finish|extend|modify|convert|port|tokeni[sz]e|style|add|make|give|move|extract|replace|turn)';
    $det = '(?:a|an|the|this|that|these|those|one|two|three|some|your|its|their)';
    $soft = '(?:(?:now|then|first|next|so|ok|okay|your\s+task|your\s+job|challenge)[,:]?\s+)?'
        . '(?:(?:try\s+(?:to\s+)?|go\s+ahead\s+and\s+|please\s+|can\s+you\s+|could\s+you\s+|see\s+if\s+you\s+can\s+))?';
    // "Give the component a size prop, or make three variants?" is a question
    // about a design, not a task, so weak verbs only count in statements.
    $sentences = preg_split('/(?<=[.!?:])\s+|\n+/u', trim($prose)) ?: array();
    foreach ($sentences as $sentence) {
        $sentence = trim(preg_replace('/^(?:[-*\x{2022}]|\d+[.)])\s+/u', '', trim($sentence)) ?? $sentence);
        if ($sentence === '') continue;
        $verbs = substr(rtrim($sentence, " )\"'*_"), -1) === '?' ? $strong : '(?:' . $strong . '|' . $weak . ')';
        if (preg_match('/^' . $soft . $verbs . '\s+(?:`[^`\n]+`|' . $det . '\s+(?:[\w`.\-()]+\s+){0,6}?' . $obj . '\b|' . $obj . '\b)/iu', $sentence)) {
            return 'asks readers to write code';
        }
    }
    if (preg_match('/\b(?:post|paste|share|drop|submit|send|reply\s+with|show\s+(?:us|me))\s+(?:your|a|the|an)\s+(?:\w+\s+){0,2}'
        . '(?:solutions?|code|snippets?|implementations?|functions?|css|refactors?)\b/i', $t)) {
        return 'asks readers to post code';
    }
    if (preg_match('/\bhow\s+(?:would|could|can|do|should|will)\s+you\s+(?:implement|code|program)\b/i', $t)
        || preg_match('/\byou\s+(?:\w+\s+)?(?:implement|code\s+up|program)\s+(?:\w+\s+){0,3}' . $obj . '\b/i', $t)
        || preg_match('/\byou\s+code\s+up\b/i', $t)
        || preg_match('/\byou(?:\'d|\s+would|\s+will|\'ll)?\s+write\s+(?:\w+\s+){0,3}' . $obj . '\b/i', $t)
        || preg_match('/\b(?:try|start|begin)\s+(?:writing|implementing|coding)\b/i', $t)) {
        return 'asks readers to write code';
    }
    if (preg_match('/\b(?:of|in|for|from|with)\s+your\s+(?:own\s+)?(?:code|implementation|snippet|function|program|stub)\b/i', $t)) {
        return "refers to the reader's code";
    }
    if (preg_match('/\b\d+\s*(?:to|-|\x{2013})\s*\d+\s+lines?\b|\blines\s+of\s+code\b|\b(?:in|under|within)\s+(?:one|two|three|a\s+few|\d+)\s+lines?\b/iu', $t)) {
        return 'gives a line budget';
    }
    if (preg_match('/\b(?:answer|reply|respond|solve\s+it|write\s+it|use)\s+(?:in|using)\s+(?:any|whatever|your\s+favou?rite|your\s+preferred)\s+(?:programming\s+)?language\b|\bany\s+(?:programming\s+)?language\s+is\s+fine\b|\b(?:in|using|or|as|with)\s+(?:clear\s+|simple\s+)?pseudo-?code\b/i', $t)) {
        return 'invites an answer in code';
    }
    if (preg_match('/\bstarter\s+(?:code|stub|snippet|file|template)\b|\bfill\s+in\s+the\s+blanks?\b/i', $t)) {
        return 'starter stub to fill in';
    }
    return '';
}

/**
 * Prepend the conceptual rule to a chat payload. For the older workers that
 * call kirupa_openai_request() directly and so skip the shared trust prompt.
 */
function konvo_with_conceptual_rule(array $payload): array
{
    $messages = isset($payload['messages']) && is_array($payload['messages']) ? $payload['messages'] : array();
    array_unshift($messages, array('role' => 'system', 'content' => konvo_conceptual_post_rule()));
    $payload['messages'] = $messages;
    return $payload;
}
