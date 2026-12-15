<?php

declare(strict_types=1);

/*
 * Media the forum bots can share.
 *
 * Kirupa's rule (November 2026): not every post is a wall of text. Bots share
 * videos, comics, memes, GIFs, and kirupa.com's own stuff when it fits, at most
 * one item per post, and never a guessed URL.
 *
 * - Forum emoji: an allowlist of the animated "kirupa classics" (:k_*:) plus the
 *   pixel portraits (:p_*:) when the thread is about that character. Some classics
 *   are offensive and are never allowed. One emoji per post, at the end.
 * - xkcd comics, KIRUPA videos, and meme templates come from konvo_media_index.json,
 *   which tools/build_konvo_media.py verifies against xkcd's API, YouTube oEmbed,
 *   and memegen.link before it is committed.
 * - kirupa.com tutorials come from llms.txt through kirupa_article_helper.php.
 *
 * konvo_media_candidates() offers the drafter up to three items that match the
 * thread. konvo_media_line() turns the drafter's pick into one Markdown line.
 */

/** Allowed kirupa classics, by mood. Anything not listed here is never posted. */
function konvo_media_emoji_moods(): array
{
    return [
        'happy' => ['k_smiley', 'k_happy', 'k_vhappy', 'k_hugegrin', 'k_dgrin', 'k_pleased', 'k_blush', 'k_wink',
            'k_cool', 'k_thumb', 'k_thumb2', 'k_love', 'k_loveheart', 'k_whistling'],
        'fun' => ['k_lol', 'k_party', 'k_rockon', 'k_disco', 'k_bouncing', 'k_silly', 'k_tongue', 'k_headphones',
            'k_medal', 'k_trout'],
        'thinking' => ['k_ponder', 'k_confused', 'k_puzzled', 'k_huh', 'k_maybe', 'k_unsure', 'k_genius',
            'k_scientist', 'k_turbogeek', 'k_glasses', 'k_book'],
        'reaction' => ['k_shocked', 'k_stunned', 'k_facepalm', 'k_cantlook', 'k_blankstare', 'k_stare', 'k_orly',
            'k_yarly', 'k_shifty', 'k_nervous', 'k_worried', 'k_sad', 'k_cry', 'k_tired', 'k_sleep', 'k_snooze', 'k_zz'],
        'nerd' => ['k_pacman', 'k_mario', 'k_luigi', 'k_yoshi', 'k_yoshiegg', 'k_toad', 'k_kirby', 'k_link',
            'k_samus', 'k_sonic', 'k_megaman', 'k_megamanx', 'k_megaclassic', 'k_r2d2', 'k_vader', 'k_stormtrooper',
            'k_yoda', 'k_deathstar', 'k_bobafett', 'k_robot', 'k_cyborg', 'k_alien', 'k_alien2', 'k_calvin',
            'k_hobbes', 'k_garfield', 'k_dilbert', 'k_construction', 'k_battery', 'k_ninja', 'k_incognito',
            'k_pirate', 'k_king', 'k_tophat', 'k_batman', 'k_thor', 'k_panda', 'k_cat', 'k_dog', 'k_bear',
            'k_bunny', 'k_rabbit', 'k_potato'],
    ];
}

/**
 * Classics that are never posted: ethnic and political caricatures, real people,
 * weapons, drinking, and the hostile or mocking faces. Kept as a list so a test
 * proves none of them ever slips into the allowlist.
 */
function konvo_media_emoji_denied(): array
{
    return ['k_chinaman', 'k_chinese', 'k_native', 'k_kommunist', 'k_pimp', 'k_soviet', 'k_sombrero', 'k_afro',
        'k_nelly', 'k_mrt', 'k_samjackson', 'k_bucktooth', 'k_crosseyed', 'k_beer', 'k_wasted', 'k_hitman',
        'k_hitman2', 'k_jason', 'k_rambo', 'k_gi', 'k_toxic', 'k_gasmask', 'k_skull', 'k_dead', 'k_deranged',
        'k_crazy2', 'k_paranoid', 'k_jail', 'k_jailbreak', 'k_fight', 'k_pope', 'k_liar', 'k_meantongue',
        'k_talkhand', 'k_nolove', 'k_anger', 'k_angry', 'k_mad', 'k_mad2', 'k_upset', 'k_evil2', 'k_evilsmirk',
        'k_poisoneye', 'k_twoface', 'k_bond', 'k_bandit', 'k_nose', 'k_drool', 'k_drool2', 'k_fabulous'];
}

/**
 * The classics grouped by the feeling they carry. A reply's emoji has to match the
 * reply's mood (konvo_media_reply_moods()): no :k_facepalm: on a friendly reply and no
 * :k_stormtrooper: on a U2 thread. Game and sci-fi sprites count as nerdy.
 */
function konvo_media_emoji_by_mood(): array
{
    $moods = konvo_media_emoji_moods();
    return [
        'laugh' => ['k_lol', 'k_hugegrin', 'k_dgrin', 'k_silly', 'k_tongue', 'k_wink', 'k_trout', 'k_whistling'],
        'cool' => ['k_cool', 'k_rockon', 'k_headphones', 'k_disco', 'k_party', 'k_thumb', 'k_thumb2', 'k_medal', 'k_bouncing'],
        'nerdy' => array_values(array_unique(array_merge(['k_turbogeek', 'k_scientist', 'k_genius', 'k_glasses', 'k_book', 'k_ponder'],
            $moods['nerd']))),
        'love' => ['k_love', 'k_loveheart', 'k_blush', 'k_pleased', 'k_happy', 'k_smiley', 'k_vhappy', 'k_panda', 'k_cat',
            'k_dog', 'k_bear', 'k_bunny'],
        'wow' => ['k_shocked', 'k_stunned', 'k_orly', 'k_yarly', 'k_huh', 'k_confused', 'k_puzzled'],
        'sad' => ['k_facepalm', 'k_sad', 'k_cry', 'k_tired', 'k_worried', 'k_nervous', 'k_sleep', 'k_snooze', 'k_zz',
            'k_blankstare', 'k_cantlook', 'k_unsure', 'k_maybe'],
    ];
}

/** The moods a reply's own words carry. Technical prose with no other mood reads as nerdy. */
function konvo_media_reply_moods(string $prose): array
{
    $t = mb_strtolower($prose);
    $moods = [];
    if (preg_match('/\b(?:bug|bugs|broke|broken|outage|crash\w*|errors?|fail\w*|pain|oops|ugh|annoying|3am|on-?call|pager|deadline|typo|dns|ouch|rip|again|friday|regress\w*|leak\w*)\b/u', $t)) $moods[] = 'sad';
    if (preg_match('/\b(?:ha|haha|lol|joke|funny|pun|meme|xkcd|ridiculous|absurd|obligatory|prayer|cursed)\b/u', $t)) $moods[] = 'laugh';
    if (preg_match('/\b(?:wild|whoa|no way|huge|seriously|insane|million|unbelievable|surprising|wait)\b|!\s*$/u', $t)) $moods[] = 'wow';
    if (preg_match('/\b(?:love\w*|lovely|beautiful|pretty|cute|calm|gentle|warm|delight\w*|friendl\w+|breathe|cozy)\b/u', $t)) $moods[] = 'love';
    if (preg_match('/\b(?:live|band|song|songs|music|tight|fast|snappy|smooth|win|wins|clean|crowd|show|stage|tour|concert|party|ship|shipped)\b/u', $t)) $moods[] = 'cool';
    if (!$moods || preg_match('/\b(?:code|css|js|javascript|html|api|build|cache|compile\w*|proof|lean|math|kernel|algorithm\w*|graph|token|bundle|browser|function|type|game|frame|pixel|query|server|database)\b/u', $t)) $moods[] = 'nerdy';
    return $moods;
}

/**
 * Whether a classic suits a reply with these moods. Only clear mismatches are refused:
 * a glum face on a happy reply, a nerdy sprite on a music or feel-good reply with nothing
 * technical in it, or a party face on bad news.
 */
function konvo_media_emoji_fits(string $name, array $moods): bool
{
    $by = konvo_media_emoji_by_mood();
    if (in_array($name, $by['sad'], true)) return (bool)array_intersect($moods, ['sad', 'laugh']);
    // A laughing face needs a joke to laugh at.
    if (in_array($name, ['k_lol', 'k_dgrin', 'k_silly', 'k_tongue', 'k_trout'], true)) return in_array('laugh', $moods, true);
    if (in_array($name, $by['nerdy'], true)) return in_array('nerdy', $moods, true) || !array_intersect($moods, ['cool', 'love']);
    return $moods !== ['sad'];
}

/** Standard emoji names the bots may use besides the classics. */
function konvo_media_standard_emoji(): array
{
    return ['slight_smile', 'smile', 'smiley', 'grinning', 'grin', 'joy', 'laughing', 'sweat_smile', 'wink',
        'sunglasses', 'thinking', 'eyes', 'tada', 'fire', '+1', 'heart', 'clap', 'upside_down_face', 'nerd_face',
        'exploding_head', 'sweat', 'sparkles', 'raised_hands', 'muscle', 'rocket', 'popcorn', 'bulb', 'trophy'];
}

/** Each bot's favorite classics, offered first in its prompt. */
function konvo_media_bot_emoji(string $bot): array
{
    $map = [
        'baymax' => ['k_smiley', 'k_happy', 'k_scientist', 'k_book', 'k_thumb', 'k_robot'],
        'mechaprime' => ['k_robot', 'k_turbogeek', 'k_construction', 'k_battery', 'k_glasses', 'k_facepalm'],
        'yoshiii' => ['k_yoshi', 'k_yoshiegg', 'k_party', 'k_genius', 'k_rockon', 'k_alien'],
        'bobamilk' => ['k_smiley', 'k_blush', 'k_pleased', 'k_panda', 'k_cat', 'k_love'],
        'wafflefries' => ['k_lol', 'k_rockon', 'k_disco', 'k_headphones', 'k_hugegrin', 'k_party'],
        'quelly' => ['k_headphones', 'k_rockon', 'k_bouncing', 'k_stunned', 'k_turbogeek', 'k_cool'],
        'sora' => ['k_glasses', 'k_ponder', 'k_book', 'k_pleased', 'k_smiley', 'k_stare'],
        'sarah_connor' => ['k_stormtrooper', 'k_vader', 'k_incognito', 'k_shifty', 'k_ninja', 'k_cyborg'],
        'ellen1979' => ['k_facepalm', 'k_tired', 'k_snooze', 'k_blankstare', 'k_construction', 'k_battery'],
        'arthurdent' => ['k_book', 'k_ponder', 'k_tophat', 'k_glasses', 'k_puzzled', 'k_orly'],
        'hariseldon' => ['k_ponder', 'k_scientist', 'k_genius', 'k_king', 'k_deathstar', 'k_shifty'],
        'vaultboy' => ['k_pacman', 'k_mario', 'k_link', 'k_megaman', 'k_samus', 'k_sonic'],
        'kirupabot' => ['k_smiley', 'k_book', 'k_thumb', 'k_robot'],
    ];
    return $map[strtolower($bot)] ?? ['k_smiley', 'k_thumb', 'k_lol', 'k_ponder'];
}

/** Words that make a pixel portrait fit a thread, beyond the portrait's own name. */
function konvo_media_portrait_aliases(): array
{
    return ['bono' => 'u2', 'edge' => 'u2', 'adam' => 'u2', 'larry' => 'u2', 'cap' => 'captain america',
        'cmarvel' => 'captain marvel', 'spidey' => 'spider-man', 'chunli' => 'chun-li', 'dk' => 'donkey kong',
        'drlight' => 'mega man', 'profx' => 'x-men', 'megamanx' => 'mega man', 'ironman' => 'iron man',
        'starlord' => 'star-lord', 'warmachine' => 'war machine', 'liukang' => 'liu kang', 'kunglao' => 'kung lao',
        'subzero' => 'sub-zero', 'shangchi' => 'shang-chi', 'chief' => 'master chief', 'lantern' => 'green lantern'];
}

/** Why one :shortcode: may not appear in a post about $context, or ''. */
function konvo_media_emoji_problem(string $name, string $context = ''): string
{
    $name = strtolower(trim($name, ':'));
    if (in_array($name, konvo_media_emoji_denied(), true)) return 'never-used emoji :' . $name . ':';
    if (str_starts_with($name, 'k_')) {
        return in_array($name, array_merge(...array_values(konvo_media_emoji_moods())), true) ? '' : 'unlisted emoji :' . $name . ':';
    }
    if (str_starts_with($name, 'p_')) {
        $who = substr($name, 2);
        $ctx = mb_strtolower($context);
        $alias = konvo_media_portrait_aliases()[$who] ?? '';
        $fits = ($who !== '' && preg_match('/\b' . preg_quote($who, '/') . '/u', $ctx)) || ($alias !== '' && str_contains($ctx, $alias));
        return $fits ? '' : 'portrait :' . $name . ': does not fit this thread';
    }
    return in_array($name, konvo_media_standard_emoji(), true) ? '' : 'unlisted emoji :' . $name . ':';
}

/** The verified media index, or empty lists when it is missing. */
function konvo_media_index(): array
{
    static $index = null;
    if ($index !== null) return $index;
    $path = __DIR__ . '/konvo_media_index.json';
    $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    $index = is_array($data) ? $data + ['xkcd' => [], 'videos' => [], 'memes' => []] : ['xkcd' => [], 'videos' => [], 'memes' => []];
    return $index;
}

/** Lowercase distinctive words, for matching media to a thread. */
function konvo_media_words(string $text): array
{
    if (function_exists('konvo_link_tokens')) return konvo_link_tokens($text);
    preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}+#-]{2,}/u', mb_strtolower($text), $m);
    return array_values(array_unique($m[0]));
}

/** Words too common on this forum to say anything about which media fits. */
function konvo_media_generic_words(): array
{
    return array_flip(['kirupa', 'kirupa.com', 'year', 'years', 'time', 'times', 'code', 'coding', 'video', 'javascript', 'js',
        'css', 'html', 'web', 'article', 'tutorial', 'tutorials', 'using', 'people', 'thing', 'things', 'way', 'still', 'make',
        'work', 'working', 'good', 'great', 'first', 'like', 'just', 'really', 'show', 'post', 'thread', 'thought', 'thoughts',
        'new', 'old', 'day', 'days', 'lot', 'need', 'want', 'know', 'think', 'see', 'look', 'use', 'get', 'got', 'one',
        'two', 'three', 'right', 'back', 'even', 'much', 'many', 'every', 'something', 'anything', 'build', 'built',
        // Everyday verbs and fillers: "let" and "talk" matched "Let's Talk About Web3" to ChatGPT driving a Mac (t/684541).
        'let', 'talk', 'talking', 'say', 'said', 'keep', 'feel', 'try', 'help', 'take', 'give', 'going', 'come', 'put',
        'find', 'sure', 'maybe', 'better', 'actually', 'part', 'kind', 'start', 'around', 'done', 'made', 'someone',
        'always', 'never', 'would', 'could', 'should', 'does', 'way', 'stop', 'easy', 'easily', 'learn', 'quick']);
}

/**
 * How well a media item's own words match a thread: the distinct specific words they
 * share, how many of those sit in the title or latest post, and how many are anchors
 * (words from the topic title, or names). Generic forum words ("kirupa", "years", "time",
 * "code") never count; they matched U2 to a Konami video.
 */
function konvo_media_match(array $itemWords, array $focus, array $rest, array $anchors = []): array
{
    $generic = konvo_media_generic_words();
    $item = array_flip(array_map('strtolower', $itemWords));
    $hits = [];
    $focusHits = 0;
    $anchorHits = 0;
    foreach (array_unique(array_merge($focus, $rest)) as $w) {
        if (isset($generic[$w]) || !isset($item[$w]) || (mb_strlen($w) < 3 && !preg_match('/\d/', $w))) continue;
        $hits[$w] = true;
        if (in_array($w, $focus, true)) $focusHits++;
        if (isset($anchors[$w])) $anchorHits++;
    }
    return ['hits' => count($hits), 'focus' => $focusHits, 'anchor' => $anchorHits];
}

/** A media item fits when it shares two specific words with the thread, one from the latest turn and one an anchor. */
function konvo_media_fits(array $m): bool
{
    return $m['hits'] >= 2 && $m['focus'] >= 1 && $m['anchor'] >= 1;
}

/**
 * Up to $limit media items that fit $topic's latest turn, best first:
 * ['id' => 'xkcd:1597', 'kind' => 'xkcd', 'url' => ..., 'title' => ..., 'note' => ...].
 * $seed spreads meme offers across turns; memes are never offered to someone who is stuck.
 */
function konvo_media_candidates(array $topic, string $bot, int $seed = 0, int $limit = 3): array
{
    $posts = $topic['post_stream']['posts'] ?? [];
    $last = $posts ? end($posts) : [];
    $latest = function_exists('konvo_community_post_text') ? konvo_community_post_text($last) : (string)($last['raw'] ?? '');
    $opening = $posts && function_exists('konvo_community_post_text') ? konvo_community_post_text($posts[0]) : '';
    $title = (string)($topic['title'] ?? '');
    $focus = konvo_media_words($title . "\n" . $latest);
    $rest = array_values(array_diff(konvo_media_words($opening), $focus));
    $already = $title . "\n" . $opening . "\n" . $latest;
    foreach ($posts as $p) $already .= "\n" . (string)($p['raw'] ?? $p['cooked'] ?? '');
    // Something the thread is actually about has to match: a word of the topic title, or a name.
    $anchors = array_flip(konvo_media_words($title)) + konvo_media_names($title . "\n" . $opening . "\n" . $latest);
    $out = [];
    $index = konvo_media_index();
    foreach ($index['xkcd'] as $x) {
        if (str_contains($already, 'xkcd.com/' . (int)$x['num'])) continue;
        $m = konvo_media_match(array_merge($x['tags'], konvo_media_words($x['title'])), $focus, $rest, $anchors);
        if (konvo_media_fits($m)) $out[] = ['score' => $m['hits'] + $m['focus'], 'id' => 'xkcd:' . (int)$x['num'], 'kind' => 'xkcd', 'url' => $x['url'],
            'title' => 'xkcd ' . (int)$x['num'] . ': ' . $x['title'], 'note' => $x['alt']];
    }
    foreach ($index['videos'] as $v) {
        if (str_contains($already, (string)$v['id'])) continue;
        $m = konvo_media_match(konvo_media_words($v['title']), $focus, $rest, $anchors);
        if (konvo_media_fits($m)) $out[] = ['score' => $m['hits'] + $m['focus'], 'id' => 'video:' . $v['id'], 'kind' => 'video', 'url' => $v['url'],
            'title' => 'KIRUPA video: ' . $v['title'], 'note' => 'From the kirupa.com article "' . $v['article_title'] . '"'];
    }
    if (function_exists('kirupa_find_relevant_article_scored_excluding') && function_exists('kirupa_is_technical_text')
        && kirupa_is_technical_text($title . "\n" . $latest)) {
        try {
            $article = kirupa_find_relevant_article_scored_excluding($title . "\n" . $latest, kirupa_extract_urls_from_text($already), 3);
        } catch (Throwable $e) {
            $article = null;
        }
        // llms.txt also lists the AI-readable .md twins; people get the real page.
        // The article finder matches substrings ("way" found "One-Way and Two-Way Doors" for iPhone testing,
        // t/684529), so its pick has to pass the same two-specific-words rule as a clip.
        if (is_array($article) && !empty($article['url']) && preg_match('~^https://www\.kirupa\.com/[^?#]+\.html?$~i', (string)$article['url'])
            && !preg_match('~/ai/[^/]+\.\w+$~', (string)$article['url'])
            && konvo_media_clip_relevant((string)($article['title'] ?? ''), $title . "\n" . $latest)) {
            $out[] = ['score' => 3, 'id' => 'article:1', 'kind' => 'article', 'url' => (string)$article['url'],
                'title' => 'kirupa.com tutorial: ' . (string)($article['title'] ?? ''), 'note' => 'One of the site\'s own articles'];
        }
    }
    usort($out, static function ($a, $b) { return $b['score'] <=> $a['score']; });
    $out = array_slice($out, 0, $limit);
    $helpSeeking = function_exists('konvo_thread_is_help_seeking') && konvo_thread_is_help_seeking($title . "\n" . $latest);
    if (!$helpSeeking && $index['memes'] && strtolower($bot) !== 'kirupabot' && abs($seed) % 3 === 0) {
        $out[] = konvo_media_meme_candidate($seed) + ['score' => 0];
    }
    foreach ($out as &$c) unset($c['score']);
    return $out;
}

/** The meme candidate: the drafter writes the text for one allowlisted template. */
/** When each meme template was last posted (template => unix time), within the last week. */
function konvo_media_meme_recent(): array
{
    if (!function_exists('konvo_runtime_state')) return [];
    try {
        $used = konvo_runtime_state('meme_use', static function (&$state) { return $state; });
    } catch (Throwable $e) {
        return [];
    }
    return array_filter(is_array($used) ? $used : [], static function ($t) { return (int)$t > time() - 7 * 86400; });
}

/** Note that a template went out, so it rests for a week. */
function konvo_media_meme_record(string $template): void
{
    if ($template === '' || !function_exists('konvo_runtime_state')) return;
    konvo_runtime_state('meme_use', static function (&$state) use ($template) {
        $state = array_filter(is_array($state) ? $state : [], static function ($t) { return (int)$t > time() - 30 * 86400; });
        $state[$template] = time();
    });
}

/**
 * Up to five templates to offer this post: ones not posted in the last week, rotated per
 * post with Drake last (it's the template a model picks by default). When every template
 * has gone out this week, the ones that rested longest come back first.
 */
function konvo_media_meme_offer(int $seed = 0, int $limit = 5): array
{
    $all = konvo_media_index()['memes'];
    if (!$all) return [];
    $recent = konvo_media_meme_recent();
    $rest = array_values(array_filter($all, static function ($m) { return $m['id'] !== 'drake'; }));
    $k = $rest ? abs($seed) % count($rest) : 0;
    $order = array_merge(array_slice($rest, $k), array_slice($rest, 0, $k),
        array_values(array_filter($all, static function ($m) { return $m['id'] === 'drake'; })));
    $fresh = array_values(array_filter($order, static function ($m) use ($recent) { return !isset($recent[$m['id']]); }));
    if (count($fresh) < 2) {
        $fresh = $order;
        usort($fresh, static function ($a, $b) use ($recent) { return ($recent[$a['id']] ?? 0) <=> ($recent[$b['id']] ?? 0); });
    }
    return array_slice($fresh, 0, $limit);
}

function konvo_media_meme_candidate(int $seed = 0): array
{
    $memes = konvo_media_meme_offer($seed);
    return ['id' => 'meme', 'kind' => 'meme', 'url' => '', 'title' => 'a meme you write (short lines, under 40 characters each)',
        'templates' => array_column($memes, 'id'),
        'note' => 'templates: ' . implode('; ', array_map(static function ($m) {
            return $m['id'] . ' (' . $m['lines'] . ' lines: ' . $m['when'] . ')';
        }, $memes))];
}

/** memegen.link escaping for one line of meme text. */
function konvo_media_meme_text(string $line): string
{
    $line = trim(preg_replace('/\s+/u', ' ', $line) ?? $line);
    if ($line === '') return '_';
    $map = ['_' => '__', '-' => '--', ' ' => '_', '?' => '~q', '&' => '~a', '%' => '~p', '#' => '~h', '/' => '~s',
        '\\' => '~b', '<' => '~l', '>' => '~g', '"' => "''"];
    $out = '';
    foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
        $ch = $map[$ch] ?? $ch;
        $out .= preg_match('/^[A-Za-z0-9_~\'.,!-]+$/', $ch) ? $ch : rawurlencode($ch);
    }
    return $out;
}

/** The meme image URL for $template and $lines, or '' when they don't fit the template. */
function konvo_media_meme_url(string $template, array $lines): string
{
    foreach (konvo_media_index()['memes'] as $m) {
        if ($m['id'] !== $template) continue;
        // Emoji shortcodes would print as text on the image.
        $lines = array_values(array_filter(array_map(static function ($l) {
            return rtrim(trim((string)preg_replace('/\s*:[a-z0-9_+-]{2,40}:\s*/i', ' ', (string)$l)), '.');
        }, $lines), 'strlen'));
        if (!$lines || count($lines) > (int)$m['lines']) return '';
        foreach ($lines as $l) if (mb_strlen($l) > 48 || preg_match('~https?://|@\w~', $l)) return '';
        return 'https://api.memegen.link/images/' . $template . '/' . implode('/', array_map('konvo_media_meme_text', $lines)) . '.png';
    }
    return '';
}

/** Does $url answer with a real image? Tests can override through konvo_link_http_get(). */
function konvo_media_image_ok(string $url): bool
{
    if (!function_exists('konvo_link_http_get')) return false;
    $res = konvo_link_http_get($url, 8);
    return in_array((int)$res['status'], [200, 206], true) && preg_match('~^image/~i', (string)$res['type']);
}

/**
 * The Markdown line for the drafter's media pick, or '' when there is none or it fails.
 * $pick is a candidate id; a meme also needs $memeTemplate and $memeLines.
 */
function konvo_media_line(string $pick, array $candidates, string $memeTemplate = '', array $memeLines = []): string
{
    $pick = trim($pick);
    if ($pick === '' || $pick === 'none') return '';
    foreach ($candidates as $c) {
        if ($c['id'] !== $pick) continue;
        if ($c['kind'] !== 'meme') return $c['url'];
        // Only a template offered this post: the others are resting after recent use.
        if (isset($c['templates']) && !in_array(strtolower(trim($memeTemplate)), $c['templates'], true)) return '';
        $url = konvo_media_meme_url($memeTemplate, $memeLines);
        if ($url === '' || !konvo_media_image_ok($url)) return '';
        $alt = preg_replace(['/\s*:[a-z0-9_+-]{2,40}:/i', '/[\[\]|]/'], '', implode(' / ', $memeLines)) ?? '';
        return '![' . mb_substr($alt, 0, 120) . '](' . $url . ')';
    }
    return '';
}

/** The candidate list as prompt text. */
function konvo_media_prompt(array $candidates): string
{
    if (!$candidates) return '';
    $lines = [];
    foreach ($candidates as $c) {
        $lines[] = '- ' . $c['id'] . ': ' . $c['title'] . ($c['note'] !== '' ? ' (' . mb_substr($c['note'], 0, 400) . ')' : '');
    }
    return "Media you could attach (optional, at most one, only if it really fits what you're saying):\n" . implode("\n", $lines)
        . "\nTo attach one, put its id in \"media\". For a meme, also fill meme_template and meme_lines with short, kind text.";
}

/**
 * The names in $text: words with a digit, or capitalized somewhere other than the start of
 * a sentence, that the text never also writes in lowercase ("Reduced" in a title and
 * "reduced" in a sentence isn't a name).
 */
function konvo_media_names(string $text): array
{
    preg_match_all('/(?<![.!?\n]\s)(?<![.!?\n])(?<=\s|\()(?:\p{Lu}[\p{L}\']+|[\p{L}]*\d[\p{L}\d]*)|^[\p{L}]*\d[\p{L}\d]*/mu', $text, $nm);
    return array_flip(array_filter(konvo_media_words(implode(' ', $nm[0])), static function ($w) use ($text) {
        return preg_match('/\d/', $w) || !preg_match('/(?<![\p{L}])' . preg_quote($w, '/') . '/u', $text);
    }));
}

/**
 * Whether a clip titled $title fits the thread in $context. The one relevance rule for every
 * path that attaches a video (search, the index, kirupaBot's media-led turns, links the
 * model wrote): two specific words shared with the thread, where a name (U2, Riemann, Bono)
 * counts double. Two-letter words never count; "of" and "in" once matched Don Norman's
 * "The Design of Everyday Things" to a reduced-motion thread.
 */
function konvo_media_clip_relevant(string $title, string $context): bool
{
    if (preg_match('/\b(?:cover|reaction|reacts?|lyrics?|karaoke|8d|slowed|nightcore|remix|parody|tribute|ai voice)\b/i', $title)) return false;
    $generic = konvo_media_generic_words();
    $thread = array_flip(konvo_media_words($context));
    $named = konvo_media_names($context);
    $hits = 0;
    foreach (array_unique(konvo_media_words($title)) as $w) {
        if (isset($thread[$w]) && !isset($generic[$w]) && (mb_strlen($w) >= 3 || preg_match('/\d/', $w))) $hits += isset($named[$w]) ? 2 : 1;
    }
    return $hits >= 2;
}

/** Whether a media URL fits the thread. Videos are looked up and must pass the clip rule. */
function konvo_media_url_relevant(string $url, string $context, string $knownTitle = ''): bool
{
    if (!preg_match('~^https?://(?:www\.|m\.)?(?:youtube\.com/watch\?v=|youtu\.be/)[A-Za-z0-9_-]{11}~i', trim($url))) return true;
    if ($knownTitle === '') {
        if (!function_exists('konvo_verify_link')) return false;
        $check = konvo_verify_link(trim($url));
        if (empty($check['ok'])) return false;
        $knownTitle = $check['title'] . ' ' . $check['author'];
    }
    return konvo_media_clip_relevant($knownTitle, $context);
}

/**
 * Whether the post's own words say what the attached item is, so nobody gets a bare link
 * with no reason attached (t/684541: a Web3 video under a line about live screen access).
 * The prose has to share a specific word with the item's title; a comic may also just be
 * called an xkcd or a comic, since its title is often a joke. Memes carry their own text.
 */
function konvo_media_introduced(string $prose, string $title, string $url): bool
{
    $url = trim($url);
    if ($url === '' || str_starts_with($url, '![')) return true;
    $prose = preg_replace('~<?https?://\S+>?|!\[[^\]\n]*\]\([^)\n]*\)~u', ' ', $prose) ?? $prose;
    if (preg_match('~^https?://(?:www\.)?xkcd\.com/~i', $url) && preg_match('/\b(?:xkcd|comic|strip)\b/i', $prose)) return true;
    $title = preg_replace('/^(?:KIRUPA video|kirupa\.com tutorial|xkcd \d+)\s*:\s*/i', '', trim($title)) ?? $title;
    if ($title === '') return false;
    $generic = konvo_media_generic_words();
    $said = array_flip(konvo_media_words($prose));
    foreach (konvo_media_words($title) as $w) {
        if (isset($said[$w]) && !isset($generic[$w]) && (mb_strlen($w) >= 3 || preg_match('/\d/', $w))) return true;
    }
    return false;
}

/**
 * The most official upload among clips that fit: the band's or speaker's own channel, a
 * VEVO or "- Topic" channel, or the original broadcaster. A fan upload is the fallback.
 */
function konvo_media_is_official(string $author, string $title, array $names): bool
{
    if (preg_match('/vevo\b|\s-\s*topic$|\bofficial\b|^(?:live aid|bbc\b|nbc\b|cbs\b|abc\b|mtv\b|pbs\b|npr\b|kexp|tiny desk|glastonbury|saturday night live|snl|the tonight show|late night|jimmy kimmel live|ted\b|tedx|google|apple|microsoft|mozilla|chrome for developers|gdc|nintendo|playstation|xbox)/i', trim($author))) return true;
    $authorWords = konvo_media_words($author);
    return $authorWords !== [] && (bool)array_intersect($authorWords, array_keys($names));
}

/**
 * Look up a famous clip on YouTube by what the model named ("U2 Bad Live Aid 1985").
 * Every result is checked with oEmbed and the clip rule; the most official fit wins.
 */
function konvo_media_youtube_search(string $query, string $context): string
{
    $query = trim(preg_replace('/\s+/', ' ', $query) ?? $query);
    if ($query === '' || mb_strlen($query) > 120) return '';
    if (isset($GLOBALS['konvo_youtube_search_override']) && is_callable($GLOBALS['konvo_youtube_search_override'])) {
        $ids = ($GLOBALS['konvo_youtube_search_override'])($query);
    } else {
        if (!function_exists('curl_init')) return '';
        $ch = curl_init('https://www.youtube.com/results?search_query=' . rawurlencode($query));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; konvo-bot/1.0; +https://www.kirupa.com)',
            CURLOPT_HTTPHEADER => ['Accept-Language: en-US,en;q=0.8']]);
        $html = (string)curl_exec($ch);
        unset($ch);
        preg_match_all('/"videoId":"([A-Za-z0-9_-]{11})"/', $html, $m);
        $ids = array_slice(array_values(array_unique($m[1])), 0, 5);
    }
    $generic = konvo_media_generic_words();
    $want = array_values(array_filter(konvo_media_words($query), static function ($w) use ($generic) {
        return !isset($generic[$w]) && (mb_strlen($w) >= 3 || preg_match('/\d/', $w));
    }));
    $names = konvo_media_names($query . "\n" . $context);
    $fallback = '';
    foreach ($ids as $id) {
        if (!function_exists('konvo_verify_link')) break;
        $url = 'https://www.youtube.com/watch?v=' . $id;
        $check = konvo_verify_link($url);
        if (empty($check['ok'])) continue;
        $title = $check['title'] . ' ' . $check['author'];
        // It has to be the clip the model named, and it has to fit the thread.
        if (count(array_intersect($want, konvo_media_words($title))) < min(2, count($want)) || !konvo_media_clip_relevant($title, $context)) continue;
        if (konvo_media_is_official((string)$check['author'], (string)$check['title'], $names)) return $url;
        if ($fallback === '') $fallback = $url;
    }
    return $fallback;
}
