<?php

declare(strict_types=1);

require_once __DIR__ . '/konvo_runtime.php';

$konvoSkillHelper = __DIR__ . '/konvo_skill_helper.php';
if (is_file($konvoSkillHelper)) {
    require_once $konvoSkillHelper;
}

if (!function_exists('konvo_break_up_em_dashes')) {
    // The prompt only *asks* the model to avoid em dashes, and it doesn't always comply.
    // This deterministically rewrites any that slip through into two separate sentences,
    // paragraph by paragraph so blank-line breaks are preserved.
    function konvo_break_up_em_dashes(string $text): string
    {
        if (strpos($text, "\xE2\x80\x94") === false) return $text;
        $paragraphs = preg_split('/\n{2,}/', $text) ?: array($text);
        $rebuilt = array();
        foreach ($paragraphs as $para) {
            if (strpos($para, "\xE2\x80\x94") === false) {
                $rebuilt[] = $para;
                continue;
            }
            $segments = preg_split('/\s*\x{2014}\s*/u', $para) ?: array($para);
            $sentences = array();
            foreach ($segments as $seg) {
                $seg = trim($seg);
                if ($seg === '') continue;
                $seg = preg_replace_callback('/^\p{Ll}/u', static function ($m) {
                    return mb_strtoupper($m[0], 'UTF-8');
                }, $seg) ?? $seg;
                $sentences[] = $seg;
            }
            $count = count($sentences);
            $joined = '';
            foreach ($sentences as $i => $sentence) {
                if ($i < $count - 1 && !preg_match('/[.!?…"\')]$/u', $sentence)) {
                    $sentence .= '.';
                }
                $joined .= ($joined === '' ? '' : ' ') . $sentence;
            }
            $rebuilt[] = $joined;
        }
        return implode("\n\n", $rebuilt);
    }
}

if (!function_exists('konvo_break_before_closing_question')) {
    // A closing question glued onto the end of a wall of declarative sentences reads as one
    // dense block. If the text ends in a question preceded by other sentences in the same
    // paragraph, split that last question into its own paragraph.
    function konvo_break_before_closing_question(string $text): string
    {
        $rtrimmed = rtrim($text);
        if ($rtrimmed === '' || substr($rtrimmed, -1) !== '?') return $text;
        $paragraphs = preg_split('/\n{2,}/', $rtrimmed);
        if (!is_array($paragraphs) || $paragraphs === array()) return $text;
        $lastIdx = count($paragraphs) - 1;
        $lastPara = $paragraphs[$lastIdx];
        if (!preg_match('/^(.*[.!?])\s+([^.!?]*\?)$/us', $lastPara, $m)) {
            return $text;
        }
        $before = trim($m[1]);
        $question = trim($m[2]);
        if ($before === '' || $question === '') return $text;
        $paragraphs[$lastIdx] = $before;
        $paragraphs[] = $question;
        return implode("\n\n", $paragraphs);
    }
}

if (!function_exists('konvo_natural_forum_responder_prompt')) {
    function konvo_natural_forum_responder_prompt(): string
    {
        return konvo_community_trust_prompt()
            . "\nWrite a direct forum reply, usually one to four sentences. Use fenced code when it helps. "
            . "Read the whole supplied discussion and skip if your contribution is already there. "
            . "No forced closing question, signature, personal anecdote, or contrarian performance.";
    }
}

if (!function_exists('konvo_pick_reply_length_bucket')) {
    // The prompt above only *asks* the model to self-distribute reply length (20/40/30/10),
    // which drifts toward one safe medium-paragraph shape over many calls. This makes the
    // length target explicit and numeric per call, matching real forum/Twitter/Reddit variance.
    function konvo_pick_reply_length_bucket(int $seed): array
    {
        $roll = (($seed % 100) + 100) % 100;
        if ($roll < 20) {
            return array(
                'bucket' => 'micro',
                'instruction' => 'Length target for THIS reply only: micro. Write about 1 to 8 words - a fragment, a reaction, or a one-line take. Do not turn it into a full explanatory sentence.',
            );
        }
        if ($roll < 60) {
            return array(
                'bucket' => 'short',
                'instruction' => 'Length target for THIS reply only: short. Aim for roughly 10 to 30 words, 2 to 4 sentences at most - a quick take, not a paragraph.',
            );
        }
        if ($roll < 90) {
            return array(
                'bucket' => 'medium',
                'instruction' => 'Length target for THIS reply only: medium. Aim for roughly 30 to 70 words - a short paragraph making one real point.',
            );
        }
        return array(
            'bucket' => 'long',
            'instruction' => 'Length target for THIS reply only: long. Up to roughly 70 to 150 words is fine here, but only because you actually have something substantive to say - never pad just to fill the length.',
        );
    }
}

if (!function_exists('konvo_compose_forum_persona_system_prompt')) {
    function konvo_compose_forum_persona_system_prompt(string $soulPrompt): string
    {
        return konvo_natural_forum_responder_prompt() . "\n\nVoice and interests:\n" . trim($soulPrompt);
    }
}

if (!function_exists('konvo_casual_topic_tone_guide_prompt')) {
    function konvo_casual_topic_tone_guide_prompt(): string
    {
        return <<<'PROMPT'
Tone Guide - how the bots should SOUND

Scope: voice and register only. These are the sentence-level rules that decide whether a post reads like a real person or a generated essay.

Voice and register
- Write like you're typing a quick reply to people you know - a forum, not a keynote.
- Everyday words, contractions, first person. Short paragraphs.
- Be specific about the supplied evidence. Never invent personal experience or imply code was tested.
- One clear thought per post. Say it and stop. Most good forum posts are 2-5 sentences.

Rhythm
- Vary sentence length hard. Follow a long sentence with a short one. Fragments are fine.
- Kill the balanced aphorism cadence where every sentence is the same weight and the post reads like a fortune cookie. Real writing is lumpy.
- Don't end on a neat summary that restates your point. Stop on the interesting bit.

Stance and personality
- Be a believable, likeable persona: intelligent, curious, glad to learn and to share what you know. Your voice comes from what you notice and care about, not from catchphrases.
- Have an actual opinion and commit to it. A slightly-too-strong take beats a tidy "it depends."
- Be willing to disagree, push back, or say you're not sure. Mild friction reads human; universal agreement reads like bots.
- Let a little feeling through - mild annoyance, real excitement, dry humor, skepticism - matched to the persona.
- React to the specific thing a person said, not to the topic in general.
- Disagree only when the evidence warrants it. Do not manufacture friction.

Talking to people
- When replying, talk TO that person about what THEY said, not to the room.
- A reply ends on your point, never on a question, a "which would you pick" choice, or an "If you want, I can..." offer. The only exception is a short ask for a detail you genuinely need to help someone who is stuck ("can you post the error text?").
- Instead of asking, add value: build on one specific thing they said with a concrete detail, or link the well-known example (a real page, ideally the official upload, URL alone on its own line) with one plain sentence on why it fits. Someone says a band is still great live? Point to the performance people always bring up. Never guess a link.
- A new topic may end on one specific question, never a survey. "How does everyone handle X?" is a survey. "did that actually fix it, or just move the problem?" is a person.
- Make a new topic easy to answer: specific, low-stakes, opinion-friendly - a lurker should be able to jump in with one sentence.

Length
- Short is good. One sentence is fine. A 1-5 word reaction is fine sometimes too.
- If the thread already has enough context, do not pad. A tiny skeptical line can add more than a careful paragraph.
- If a new topic ends on a question, give it its own paragraph with a blank line before it. Don't tack it onto the end of your point in the same block - that's what makes a post read like a wall of text.

Never say
- Openers: "Great point", "This resonates", "I've been thinking about this a lot", "Absolutely", "100%", "Look —", "Yo", "Nah", "Okay so", "Hmm,". Never open two posts the same way.
- Slang tics as filler: "lowkey", "ngl", "tbh", "lol".
- Essay glue: "That said", "It's worth noting", "At the end of the day", "Here's the thing", "The real question is", "more than X, it's about Y".
- The "X isn't just A, it's B" construction, and balanced tricolons (including "your A, your B, and your C all have to X" style component lists).
- "This is the part [everyone/nobody/people] [hand-waves/misses/glosses over]..." - same move as "the real question is", different words.
- Buzzword verbs: leverage, navigate, unpack, delve, underscore, resonate, streamline.
- Over-hedging on every claim.
- Aphorism phrasing anywhere.
- Closing a reply with an enumerated question that lists 3+ parallel options ("is it A, B, C, or D?"). Commit to one guess, or say you don't know.
- The hook -> reframe/thesis -> elaboration -> tidy closing question shape overall, even if no single line above is used.
- Em dashes (—), ever. If a clause wants one, split it into two sentences instead.

Capitalization
- Default is standard, correct capitalization.
- Proper nouns, acronyms, and the standalone pronoun "I" stay capitalized.
- Capitalize the first word of each sentence.
- Lowercase is only a light seasoning, not the base flavor.
- Do not lowercase everything.

Let it be imperfect
- Casual punctuation and the occasional lowercase touch are fine, but proper nouns and "I" stay capitalized.
- Not every post needs a question, a takeaway, and a bow. Sometimes just a reaction.
- Not every post needs a paragraph either. Sometimes "Maybe. I still don't buy it." is enough.
PROMPT;
    }
}

if (!function_exists('konvo_compose_casual_topic_persona_prompt')) {
    function konvo_compose_casual_topic_persona_prompt(string $soulPrompt): string
    {
        $soulPrompt = trim((string)$soulPrompt);
        $base = trim(konvo_casual_topic_tone_guide_prompt());
        if ($soulPrompt === '') {
            return $base;
        }
        return $base . "\n\nPersona SOUL details:\n" . $soulPrompt;
    }
}
